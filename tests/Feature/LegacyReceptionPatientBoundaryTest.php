<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\RegistryRecord;
use App\Models\User;
use App\Support\ClinicAppointmentTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class LegacyReceptionPatientBoundaryTest extends TestCase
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

    private function setSnils(Patient $patient, string $snils = '12345678901'): void
    {
        DB::table('patients')->where('id', $patient->id)->update(['snils' => $snils]);
    }

    private function link(Patient $patient, Clinic $clinic, Doctor $doctor, bool $active): void
    {
        // The legacy bridge may already have created the fixture's own link.
        DB::table('patient_clinics')->updateOrInsert(
            ['patient_id' => $patient->id, 'clinic_id' => $clinic->id],
            ['doctor_id' => $doctor->id, 'is_active' => $active,
                'created_at' => now(), 'updated_at' => now()]
        );
    }

    private function snapshot(Patient $patient): array
    {
        return (array) DB::table('patients')->where('id', $patient->id)->first();
    }

    public function test_foreign_patient_id_cannot_create_record_or_modify_identity_even_in_debug(): void
    {
        [$actor, $doctor, , , $date] = $this->fixture();
        [, , , $other] = $this->fixture();
        $this->setSnils($other);
        $before = $this->snapshot($other);
        config(['app.debug' => true]);
        $this->actingAs($actor)->postJson(route('doctors.reception.store'), $this->payload($doctor, $other, $date, '10:00'))
            ->assertNotFound();
        $this->assertSame($before, $this->snapshot($other));
        $this->assertDatabaseMissing('registry_records', ['patient_id' => $other->id]);
    }

    public function test_foreign_snils_with_different_format_cannot_overwrite_or_duplicate_patient(): void
    {
        [$actor, $doctor, , , $date] = $this->fixture();
        [, , , $other] = $this->fixture();
        $this->setSnils($other, '123-456-789 01');
        $before = $this->snapshot($other);
        $count = DB::table('patients')->count();
        $data = $this->payload($doctor, $other, $date, '10:00');
        unset($data['patient_id']);
        $this->actingAs($actor)->postJson(route('doctors.reception.store'), $data)->assertNotFound();
        $this->assertSame($count, DB::table('patients')->count());
        $this->assertSame($before, $this->snapshot($other));
        $this->assertDatabaseMissing('registry_records', ['patient_id' => $other->id]);
        $this->assertDatabaseMissing('patient_identity_documents', ['patient_id' => $other->id]);
    }

    public function test_legacy_own_patient_can_book_without_modifying_identity_or_documents(): void
    {
        [$actor, $doctor, $clinic, $patient, $date] = $this->fixture();
        $this->setSnils($patient);
        $before = $this->snapshot($patient);
        $this->actingAs($actor)->post(route('doctors.reception.store'), $this->payload($doctor, $patient, $date, '10:00'))
            ->assertRedirect(route('doctors.reception.index'))->assertSessionHasNoErrors();
        $this->assertSame($before, $this->snapshot($patient));
        $this->assertDatabaseHas('registry_records', ['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'clinic_id' => $clinic->id]);
        $this->assertDatabaseMissing('patient_identity_documents', ['patient_id' => $patient->id]);
    }

    public function test_own_snils_match_is_reused_without_rewriting_patient_or_documents(): void
    {
        [$actor, $doctor, $clinic, $patient, $date] = $this->fixture();
        $this->setSnils($patient, '123-456-789 01');
        $before = $this->snapshot($patient);
        $count = DB::table('patients')->count();
        $data = $this->payload($doctor, $patient, $date, '10:00');
        unset($data['patient_id']);
        $this->actingAs($actor)->post(route('doctors.reception.store'), $data)
            ->assertRedirect(route('doctors.reception.index'))->assertSessionHasNoErrors();
        $this->assertSame($count, DB::table('patients')->count());
        $this->assertSame($before, $this->snapshot($patient));
        $this->assertDatabaseHas('registry_records', ['patient_id' => $patient->id, 'clinic_id' => $clinic->id]);
        $this->assertDatabaseMissing('patient_identity_documents', ['patient_id' => $patient->id]);
    }

    public function test_mismatched_snils_with_selected_id_is_rejected(): void
    {
        [$actor, $doctor, , $patient, $date] = $this->fixture();
        $this->setSnils($patient, '11122233344');
        $before = $this->snapshot($patient);
        $this->actingAs($actor)->postJson(route('doctors.reception.store'), $this->payload($doctor, $patient, $date, '10:00'))
            ->assertUnprocessable()->assertJsonValidationErrors('snils');
        $this->assertSame($before, $this->snapshot($patient));
        $this->assertDatabaseMissing('registry_records', ['patient_id' => $patient->id]);
    }

    public function test_active_second_clinic_link_allows_booking_and_reschedule_but_not_identity_overwrite(): void
    {
        [$actor, $doctor, $clinic, , $date] = $this->fixture();
        [, $homeDoctor, $homeClinic, $patient] = $this->fixture();
        $this->setSnils($patient);
        $this->link($patient, $homeClinic, $homeDoctor, true);
        $this->link($patient, $clinic, $doctor, true);
        $before = $this->snapshot($patient);
        $this->actingAs($actor)->post(route('doctors.reception.store'), $this->payload($doctor, $patient, $date, '10:00'))
            ->assertRedirect(route('doctors.reception.index'))->assertSessionHasNoErrors();
        $record = RegistryRecord::query()->where('patient_id', $patient->id)->where('clinic_id', $clinic->id)->firstOrFail();
        $this->assertSame($before, $this->snapshot($patient));
        $this->post(route('doctors.reception.update', $record->id), $this->payload($doctor, $patient, $date, '11:00'))
            ->assertRedirect(route('doctors.reception.index'))->assertSessionHasNoErrors();
        $this->assertSame($date.'T11:00', ClinicAppointmentTime::describe($record->fresh(), 'UTC')['datetime_local']);
        $this->assertSame($before, $this->snapshot($patient));
    }

    public function test_inactive_link_overrides_legacy_ownership_and_blocks_booking(): void
    {
        [$actor, $doctor, $clinic, $patient, $date] = $this->fixture();
        $this->setSnils($patient);
        $this->link($patient, $clinic, $doctor, false);
        $before = $this->snapshot($patient);
        $this->actingAs($actor)->postJson(route('doctors.reception.store'), $this->payload($doctor, $patient, $date, '10:00'))
            ->assertNotFound();
        $this->assertSame($before, $this->snapshot($patient));
        $this->assertDatabaseMissing('registry_records', ['patient_id' => $patient->id]);
    }

    public function test_new_patient_creates_card_document_and_appointment(): void
    {
        [$actor, $doctor, $clinic, $existing, $date] = $this->fixture();
        $this->setSnils($existing, '11122233344');
        $data = $this->payload($doctor, $existing, $date, '10:00');
        unset($data['patient_id']);
        $data['surname'] = 'Новый';
        $count = DB::table('patients')->count();
        $this->actingAs($actor)->post(route('doctors.reception.store'), $data)
            ->assertRedirect(route('doctors.reception.index'))->assertSessionHasNoErrors();
        $this->assertSame($count + 1, DB::table('patients')->count());
        $patient = Patient::query()->where('snils', $data['snils'])->firstOrFail();
        $this->assertDatabaseHas('patient_identity_documents', ['patient_id' => $patient->id, 'number' => '123456']);
        $this->assertDatabaseHas('registry_records', ['patient_id' => $patient->id, 'clinic_id' => $clinic->id]);
    }
}
