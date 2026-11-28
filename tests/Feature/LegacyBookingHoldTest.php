<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\RegistryRecord;
use App\Models\User;
use App\Services\RegistrationBookingEligibility;
use App\Services\RegistrationBookingHolds;
use App\Services\RegistrationClinicalHolds;
use App\Services\TelemedicineAvailableSlotService;
use App\Support\ClinicAppointmentTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class LegacyBookingHoldTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        config(['registration_registry.booking_eligibility_required'=>false,
            'registration_registry.booking_hold_management_enabled'=>false,
            'registration_registry.clinical_hold_management_enabled'=>false,
            'doctor_appointment_availability.slot_step_minutes'=>15]);
        $clinic=Clinic::query()->create(['name'=>'Тестовая клиника','address'=>'Тестовый адрес',
            'clinic_type'=>'outpatient','registration_status'=>'active','timezone'=>'UTC',
            'services'=>['in_person','telemedicine']]);
        $actor=User::factory()->create();
        $actor->assignRole(Role::findOrCreate('doctors','web'));
        $doctor=Doctor::factory()->create(['user_id'=>$actor->id,'clinic_id'=>$clinic->id,
            'appointment_timezone'=>'UTC','ready_for_telemedicine'=>true]);
        $patientId=DB::table('patients')->insertGetId(['surname'=>'Тестов','name'=>'Пациент','patronym'=>'Тестович',
            'birth_at'=>'1990-01-01','clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,
            'created_at'=>now(),'updated_at'=>now()]);
        $patient=Patient::query()->findOrFail($patientId);
        $date=now('UTC')->addDays(7)->startOfWeek()->addWeek()->toDateString();
        $buildingId=DB::table('clinic_buildings')->insertGetId(['clinic_id'=>$clinic->id,'number'=>'1',
            'name'=>'Корпус','address'=>'Тестовый адрес','enabled'=>true,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('clinic_cabinets')->insert(['clinic_id'=>$clinic->id,'building_id'=>$buildingId,
            'doctor_id'=>$doctor->id,'cabinet'=>'101','cabinet_type'=>'doctor','enabled'=>true,
            'count_107'=>0,'count_148'=>0,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('employee_work_schedules')->insert(['clinic_id'=>$clinic->id,'employee_type'=>'doctor',
            'employee_id'=>$doctor->id,'day_number'=>1,'enabled'=>true,'start_time'=>'09:00:00','end_time'=>'12:00:00',
            'created_at'=>now(),'updated_at'=>now()]);
        return [$actor,$doctor,$clinic,$patient,$date];
    }

    private function event(string $table,string $type,int $id,string $decision='hold'): void
    {
        DB::table($table)->insert(['target_type'=>$type,'target_id'=>$id,'actor_user_id'=>User::factory()->create()->id,
            'decision'=>$decision,'encrypted_reference'=>Crypt::encryptString('Тестовый акт'),
            'subject_fingerprint'=>str_repeat('a',64),'decided_at'=>now()]);
    }

    private function payload(Doctor $doctor,Patient $patient,string $date,string $clock): array
    {
        return ['doctor_id'=>$doctor->id,'patient_id'=>$patient->id,'surname'=>'Тестов','name'=>'Обновлённый',
            'patronym'=>'Тестович','birth_at'=>'1990-01-01','gender'=>'M','appointment_datetime'=>$date.'T'.$clock,
            'appointment_format'=>'in_person','appointment_duration_minutes'=>30,'address_registration'=>'Тестовый адрес',
            'address_residence'=>'Тестовый адрес','birth_place'=>'Тест','snils'=>'12345678901','oms'=>'1234567890123456',
            'patient_document_type'=>'passport_rf','patient_document_series'=>'1234','patient_document_number'=>'123456',
            'patient_document_department_code'=>'123-456','patient_document_issued_by'=>'Тест',
            'patient_document_issued_at'=>'2010-01-01'];
    }

    public function test_old_reception_create_cannot_bypass_clinical_hold(): void
    {
        [$actor,$doctor,$clinic,$patient,$date]=$this->fixture();
        $this->event(RegistrationClinicalHolds::TABLE,'doctor',$doctor->id);
        $this->actingAs($actor)->postJson(route('doctors.reception.store'),$this->payload($doctor,$patient,$date,'10:00'))
            ->assertUnprocessable()->assertJsonValidationErrors('appointment_datetime')
            ->assertJsonPath('errors.appointment_datetime.0',RegistrationClinicalHolds::UNAVAILABLE);
        $this->assertDatabaseMissing('registry_records',['patient_id'=>$patient->id]);
        $this->assertDatabaseHas('patients',['id'=>$patient->id,'name'=>'Пациент']);
    }

    public function test_old_reception_reschedule_denied_without_partial_patient_update_and_can_resume_after_release(): void
    {
        $this->assertRescheduleAfterHoldRelease(false);
    }

    public function test_reschedule_after_hold_release_preserves_modern_linked_patient_identity(): void
    {
        $this->assertRescheduleAfterHoldRelease(true);
    }

    private function assertRescheduleAfterHoldRelease(bool $modernLink): void
    {
        [$actor,$doctor,$clinic,$patient,$date]=$this->fixture();
        $record=new RegistryRecord(['clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'patient_id'=>$patient->id,
            'appointment_format'=>'in_person','appointment'=>false,'appointment_duration_minutes'=>30]);
        ClinicAppointmentTime::stamp($record,ClinicAppointmentTime::parseLocal($date.'T09:00',$clinic),(int)$clinic->id);
        $record->save();

        // Make the test fixture explicit: legacy bridge triggers may create
        // patient_clinics rows on patient or appointment insertion.
        if ($modernLink) {
            DB::table('patient_clinics')->updateOrInsert(
                ['patient_id'=>$patient->id,'clinic_id'=>$clinic->id],
                ['doctor_id'=>$doctor->id,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]
            );
            $this->assertDatabaseHas('patient_clinics',[
                'patient_id'=>$patient->id,'clinic_id'=>$clinic->id,'is_active'=>true,
            ]);
        } else {
            // Synthetic fixture only, in RefreshDatabase. Model a pre-bridge
            // legacy patient with no modern membership, preserving old coverage.
            DB::table('patient_clinics')->where('patient_id',$patient->id)->delete();
            $this->assertDatabaseMissing('patient_clinics',['patient_id'=>$patient->id]);
        }
        $before=(array) DB::table('patients')->where('id',$patient->id)->first();
        $old=$record->fresh()->getRawOriginal('appointment_starts_at_utc');
        $url=route('doctors.reception.update',$record->id);
        $payload=$this->payload($doctor,$patient,$date,'10:00');
        $this->event(RegistrationBookingHolds::TABLE,'doctor',$doctor->id);
        $this->actingAs($actor)->postJson($url,$payload)->assertUnprocessable()
            ->assertJsonPath('errors.appointment_datetime.0',RegistrationBookingHolds::UNAVAILABLE);
        $this->assertSame($old,$record->fresh()->getRawOriginal('appointment_starts_at_utc'));
        $this->assertDatabaseHas('patients',['id'=>$patient->id,'name'=>'Пациент']);
        $this->assertSame($before,(array) DB::table('patients')->where('id',$patient->id)->first());
        $this->event(RegistrationBookingHolds::TABLE,'doctor',$doctor->id,'release');
        $this->post($url,$payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($date.'T10:00',ClinicAppointmentTime::describe($record->fresh(),'UTC')['datetime_local']);
        if ($modernLink) {
            $this->assertDatabaseHas('patients',['id'=>$patient->id,'name'=>'Пациент']);
            $this->assertSame($before,(array) DB::table('patients')->where('id',$patient->id)->first());
        } else {
            $this->assertDatabaseHas('patients',['id'=>$patient->id,'name'=>'Обновлённый']);
        }
    }

    public function test_separate_telemedicine_calendar_respects_both_holds_and_does_not_block_another_practice(): void
    {
        [,$doctor,$clinic,$patient,$date]=$this->fixture();
        [,$other,$otherClinic,$otherPatient]=$this->fixture();
        $slots=app(TelemedicineAvailableSlotService::class);
        $calendar=fn()=> $slots->calendar($doctor,$patient,(int)$clinic->id,$date,30,1)['days'][0];
        $this->assertNotEmpty($calendar()['slots']);
        $this->event(RegistrationBookingHolds::TABLE,'doctor',$doctor->id);
        $this->assertSame([],$calendar()['slots']);
        $this->assertSame(RegistrationBookingHolds::UNAVAILABLE,$calendar()['message']);
        $this->event(RegistrationClinicalHolds::TABLE,'doctor',$doctor->id);
        $this->event(RegistrationBookingHolds::TABLE,'doctor',$doctor->id,'release');
        $this->assertSame([],$calendar()['slots']);
        $this->assertSame(RegistrationClinicalHolds::UNAVAILABLE,$calendar()['message']);
        $this->assertNotEmpty($slots->calendar($other,$otherPatient,(int)$otherClinic->id,$date,30,1)['days'][0]['slots']);
        $this->event(RegistrationClinicalHolds::TABLE,'doctor',$doctor->id,'release');
        $this->assertNotEmpty($calendar()['slots']);
    }

    public function test_telemedicine_slot_assertion_and_calendar_reject_organization_hold_and_strict_missing_documents(): void
    {
        [,$doctor,$clinic,$patient,$date]=$this->fixture();
        $organization=DB::table('medical_organizations')->insertGetId(['organization_type'=>'legal_entity',
            'name'=>'Тестовая организация','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $clinic->forceFill(['medical_organization_id'=>$organization])->save();
        $this->event(RegistrationClinicalHolds::TABLE,'organization',$organization);
        $slots=app(TelemedicineAvailableSlotService::class);
        $start=ClinicAppointmentTime::parseLocal($date.'T09:00',$clinic);
        $this->assertSame(RegistrationClinicalHolds::UNAVAILABLE,$slots->calendar($doctor,$patient,(int)$clinic->id,$date,30,1)['days'][0]['message']);
        try {
            DB::transaction(fn()=> $slots->assertFree($doctor,$patient,$start,30));
            $this->fail('Ограниченная организация не должна создавать новую запись.');
        } catch (ValidationException $e) {
            $this->assertSame([RegistrationClinicalHolds::UNAVAILABLE],$e->errors()['telemed_starts_at']);
        }
        $this->event(RegistrationClinicalHolds::TABLE,'organization',$organization,'release');
        config(['registration_registry.booking_eligibility_required'=>true]);
        $day=$slots->calendar($doctor,$patient,(int)$clinic->id,$date,30,1)['days'][0];
        $this->assertSame([],$day['slots']);
        $this->assertSame(RegistrationBookingEligibility::DOCTOR_UNAVAILABLE,$day['message']);
        try {
            DB::transaction(fn()=> $slots->assertFree($doctor,$patient,$start,30));
            $this->fail('Отсутствие подтверждённых документов должно исключать запись.');
        } catch (ValidationException $e) {
            $this->assertSame([RegistrationBookingEligibility::DOCTOR_UNAVAILABLE],$e->errors()['telemed_starts_at']);
        }
    }
}
