<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Patients\AppointmentBookingController;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\RegistryRecord;
use App\Models\User;
use App\Observers\RegistryRecordObserver;
use App\Support\ClinicAppointmentTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class PatientClinicAttachmentBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function clinicAndDoctor(): array
    {
        $clinic = Clinic::query()->create([
            'name'=>'Тестовая клиника', 'address'=>'Тестовый адрес', 'clinic_type'=>'outpatient',
            'registration_status'=>'active', 'timezone'=>'UTC', 'services'=>['in_person'],
        ]);
        $actor = User::factory()->create();
        $actor->assignRole(Role::findOrCreate('doctors','web'));
        $doctor = Doctor::factory()->create([
            'user_id'=>$actor->id, 'clinic_id'=>$clinic->id, 'appointment_timezone'=>'UTC',
        ]);
        return [$clinic,$doctor];
    }

    private function patient(Clinic $clinic, Doctor $doctor, ?User $user = null): Patient
    {
        $id = DB::table('patients')->insertGetId([
            'surname'=>'Тестов', 'name'=>'Пациент', 'patronym'=>'Тестович', 'birth_at'=>'1990-01-01',
            'clinic_id'=>$clinic->id, 'doctor_id'=>$doctor->id, 'user_id'=>$user?->id,
            'created_at'=>now(), 'updated_at'=>now(),
        ]);
        return Patient::query()->without('doctor')->findOrFail($id);
    }

    private function record(Patient $patient, Clinic $clinic, Doctor $doctor, bool $quiet = false, string $clock='09:00'): RegistryRecord
    {
        $record = new RegistryRecord([
            'patient_id'=>$patient->id, 'clinic_id'=>$clinic->id, 'doctor_id'=>$doctor->id,
            'appointment'=>false, 'appointment_format'=>'in_person', 'appointment_duration_minutes'=>30,
        ]);
        $date = now('UTC')->addDays(7)->startOfWeek()->addWeek()->toDateString();
        ClinicAppointmentTime::stamp($record,ClinicAppointmentTime::parseLocal($date.'T'.$clock,$clinic),(int)$clinic->id);
        $quiet ? $record->saveQuietly() : $record->save();
        return $record;
    }

    private function link(Patient $patient, Clinic $clinic, Doctor $doctor, bool $active, bool $primary = false): void
    {
        DB::table('patient_clinics')->updateOrInsert(['patient_id'=>$patient->id,'clinic_id'=>$clinic->id],[
            'doctor_id'=>$doctor->id,'is_active'=>$active,'is_primary'=>$primary,
            'attached_at'=>now()->subDays(10),'detached_at'=>$active ? null : now()->subDay(),
            'created_at'=>now()->subDays(10),'updated_at'=>now()->subDay(),
        ]);
    }

    private function snapshot(Patient $patient, Clinic $clinic): array
    {
        return (array) DB::table('patient_clinics')->where('patient_id',$patient->id)->where('clinic_id',$clinic->id)->first();
    }

    public function test_first_appointment_creates_only_the_missing_clinic_attachment(): void
    {
        [$a,$doctorA]=$this->clinicAndDoctor();
        [$b,$doctorB]=$this->clinicAndDoctor();
        $patient=$this->patient($a,$doctorA);
        $this->link($patient,$a,$doctorA,true,true);
        $original=$this->snapshot($patient,$a);
        $identity=(array)DB::table('patients')->where('id',$patient->id)->first();
        $this->record($patient,$b,$doctorB);
        $this->assertDatabaseHas('patient_clinics',['patient_id'=>$patient->id,'clinic_id'=>$b->id,
            'doctor_id'=>null,'is_primary'=>false,'is_active'=>true,'detached_at'=>null]);
        $this->assertNotNull($this->snapshot($patient,$b)['attached_at']);
        $this->assertSame($original,$this->snapshot($patient,$a));
        $this->assertSame($identity,(array)DB::table('patients')->where('id',$patient->id)->first());
        $this->assertSame(2,DB::table('patient_clinics')->where('patient_id',$patient->id)->count());
    }

    public function test_existing_active_link_keeps_doctor_primary_flag_and_timestamps(): void
    {
        [$clinic,$doctor]=$this->clinicAndDoctor();
        $patient=$this->patient($clinic,$doctor);
        $this->link($patient,$clinic,$doctor,true,true);
        $before=$this->snapshot($patient,$clinic);
        $record=$this->record($patient,$clinic,$doctor);
        $record->appointment=true;
        $record->save();
        $this->assertSame($before,$this->snapshot($patient,$clinic));
        $this->assertSame(1,DB::table('patient_clinics')->where('patient_id',$patient->id)->count());
    }

    public function test_saving_rescheduling_and_restoring_old_appointment_cannot_reactivate_revoked_link(): void
    {
        [$clinic,$doctor]=$this->clinicAndDoctor();
        $patient=$this->patient($clinic,$doctor);
        $record=$this->record($patient,$clinic,$doctor);
        $this->link($patient,$clinic,$doctor,false);
        $before=$this->snapshot($patient,$clinic);
        $record->appointment=true;
        $record->save();
        $this->assertSame($before,$this->snapshot($patient,$clinic));
        $date=now('UTC')->addDays(14)->startOfWeek()->addWeek()->toDateString();
        ClinicAppointmentTime::stamp($record,ClinicAppointmentTime::parseLocal($date.'T10:00',$clinic),(int)$clinic->id);
        $record->save();
        $this->assertSame($before,$this->snapshot($patient,$clinic));
        $record->delete();
        $record->restore();
        $this->assertSame($before,$this->snapshot($patient,$clinic));
        $this->assertDatabaseHas('registry_records',['id'=>$record->id,'deleted_at'=>null]);
    }

    public function test_creating_a_record_at_model_level_cannot_reactivate_revoked_link(): void
    {
        [$clinic,$doctor]=$this->clinicAndDoctor();
        $patient=$this->patient($clinic,$doctor);
        $this->link($patient,$clinic,$doctor,false);
        $before=$this->snapshot($patient,$clinic);
        // Model-level event defense: upstream booking authorization is separate.
        $this->record($patient,$clinic,$doctor);
        $this->assertSame($before,$this->snapshot($patient,$clinic));
        $this->assertSame(1,DB::table('patient_clinics')->where('patient_id',$patient->id)->count());
    }

    public function test_saving_historical_record_without_link_does_not_create_access(): void
    {
        [$clinic,$doctor]=$this->clinicAndDoctor();
        $patient=$this->patient($clinic,$doctor);
        $record=$this->record($patient,$clinic,$doctor,true);
        $this->assertDatabaseMissing('patient_clinics',['patient_id'=>$patient->id,'clinic_id'=>$clinic->id]);
        $record->appointment=true;
        $record->save();
        $this->assertDatabaseMissing('patient_clinics',['patient_id'=>$patient->id,'clinic_id'=>$clinic->id]);
    }

    public function test_private_or_unspecified_clinic_does_not_grant_shared_membership(): void
    {
        [$clinic,$doctor]=$this->clinicAndDoctor();
        $patient=$this->patient($clinic,$doctor);
        foreach ([0,null] as $clinicId) {
            $record=new RegistryRecord(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'clinic_id'=>$clinicId]);
            app(RegistryRecordObserver::class)->created($record);
        }
        $this->assertDatabaseMissing('patient_clinics',['patient_id'=>$patient->id]);
        $this->assertDatabaseMissing('private_practice_patients',['patient_id'=>$patient->id]);
    }

    public function test_self_booking_rejects_revoked_attachment_and_does_not_write_record(): void
    {
        [$clinic,$doctor]=$this->clinicAndDoctor();
        $user=User::factory()->create();
        $user->assignRole(Role::findOrCreate('patients','web'));
        $patient=$this->patient($clinic,$doctor,$user);
        $this->link($patient,$clinic,$doctor,false);
        $before=$this->snapshot($patient,$clinic);
        $date=now('UTC')->addDays(7)->startOfWeek()->addWeek()->toDateString();
        $payload=['clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'appointment_format'=>'in_person',
            'appointment_datetime'=>$date.'T09:00'];
        $this->actingAs($user)->postJson(action([AppointmentBookingController::class,'store']),$payload)
            ->assertUnprocessable()->assertJsonValidationErrors('clinic_id');
        $this->getJson(action([AppointmentBookingController::class,'availability']).'?'.http_build_query([
            'clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'appointment_format'=>'in_person',
            'from_date'=>$date,'patient_timezone'=>'UTC',
        ]))->assertUnprocessable()->assertJsonValidationErrors('clinic_id');
        $this->assertSame($before,$this->snapshot($patient,$clinic));
        $this->assertDatabaseMissing('registry_records',['patient_id'=>$patient->id]);
    }

    public function test_first_self_booking_in_another_clinic_preserves_existing_membership(): void
    {
        config(['registration_registry.booking_eligibility_required'=>false,
            'registration_registry.booking_hold_management_enabled'=>false,
            'registration_registry.clinical_hold_management_enabled'=>false,
            'doctor_appointment_availability.default_duration_minutes'=>30,
            'doctor_appointment_availability.slot_step_minutes'=>15]);
        [$first,$doctorA]=$this->clinicAndDoctor();
        [$clinic,$doctor]=$this->clinicAndDoctor();
        $user=User::factory()->create();
        $user->assignRole(Role::findOrCreate('patients','web'));
        $patient=$this->patient($first,$doctorA,$user);
        $this->link($patient,$first,$doctorA,true,true);
        $before=$this->snapshot($patient,$first);
        $building=DB::table('clinic_buildings')->insertGetId(['clinic_id'=>$clinic->id,'number'=>'1',
            'name'=>'Корпус','address'=>'Тестовый адрес','enabled'=>true,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('clinic_cabinets')->insert(['clinic_id'=>$clinic->id,'building_id'=>$building,
            'doctor_id'=>$doctor->id,'cabinet'=>'101','cabinet_type'=>'doctor','enabled'=>true,
            'count_107'=>0,'count_148'=>0,'created_at'=>now(),'updated_at'=>now()]);
        DB::table('employee_work_schedules')->insert(['clinic_id'=>$clinic->id,'employee_type'=>'doctor',
            'employee_id'=>$doctor->id,'day_number'=>1,'enabled'=>true,'start_time'=>'09:00:00','end_time'=>'12:00:00',
            'created_at'=>now(),'updated_at'=>now()]);
        $date=now('UTC')->addDays(7)->startOfWeek()->addWeek()->toDateString();
        $this->actingAs($user)->post(action([AppointmentBookingController::class,'store']),[
            'clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'appointment_format'=>'in_person',
            'appointment_datetime'=>$date.'T09:00',
        ])->assertRedirect(route('patients.calendar'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('registry_records',['patient_id'=>$patient->id,'clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id]);
        $this->assertDatabaseHas('patient_clinics',['patient_id'=>$patient->id,'clinic_id'=>$clinic->id,'is_active'=>true,'is_primary'=>false]);
        $this->assertSame($before,$this->snapshot($patient,$first));
    }
}
