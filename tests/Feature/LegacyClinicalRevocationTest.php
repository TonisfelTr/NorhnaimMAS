<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Anamnesis;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\RegistryRecord;
use App\Models\User;
use App\Services\LegacyClinicalAction;
use App\Support\ClinicAppointmentTime;
use App\Support\HospitalPatientAccess;
use App\Support\LegacyMedicalCardScope;
use App\Support\LegacyMedicalRecordAccess;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class LegacyClinicalRevocationTest extends TestCase
{
    use RefreshDatabase;

    private function clinic(): array
    {
        config(['registration_registry.booking_eligibility_required'=>false,
            'registration_registry.clinical_hold_management_enabled'=>false]);
        $clinic=Clinic::query()->create(['name'=>'Тестовая клиника','address'=>'Тестовый адрес',
            'clinic_type'=>'outpatient','registration_status'=>'active','timezone'=>'UTC',
            'services'=>['in_person']]);
        $user=User::factory()->create();
        $user->assignRole(Role::findOrCreate('doctors','web'));
        $doctor=Doctor::factory()->create(['user_id'=>$user->id,'clinic_id'=>$clinic->id,
            'registration_status'=>null,'appointment_timezone'=>'UTC']);
        return [$clinic,$user,$doctor];
    }

    private function fixture(): array
    {
        [$clinic,$user,$doctor]=$this->clinic();
        $id=DB::table('patients')->insertGetId(['surname'=>'Тестов','name'=>'Пациент',
            'birth_at'=>'1990-01-01','clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,
            'created_at'=>now(),'updated_at'=>now()]);
        $patient=Patient::query()->findOrFail($id);
        $record=$this->record($clinic,$doctor,$patient);
        return [$clinic,$user,$doctor,$patient,$record];
    }

    private function record(Clinic $clinic, Doctor $doctor, Patient $patient): RegistryRecord
    {
        $record=new RegistryRecord(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,
            'clinic_id'=>$clinic->id,'appointment_format'=>'in_person','appointment'=>false,
            'appointment_duration_minutes'=>30]);
        ClinicAppointmentTime::stamp($record,ClinicAppointmentTime::parseLocal(
            now('UTC')->subDay()->toDateString().'T09:00',$clinic),(int)$clinic->id);
        $record->save();
        return $record;
    }

    private function revoke(Clinic $clinic, Patient $patient): void
    {
        $this->assertSame(1,DB::table('patient_clinics')->where('clinic_id',$clinic->id)
            ->where('patient_id',$patient->id)->update(['is_active'=>false,'detached_at'=>now(),'updated_at'=>now()]));
    }

    private function assertDenied(callable $action, int $status=404): void
    {
        try {
            $action();
        } catch (HttpExceptionInterface $e) {
            $this->assertSame($status,$e->getStatusCode());
            return;
        }
        $this->fail('Revoked clinical access was not denied.');
    }

    public function test_revocation_overrides_direct_doctor_clinic_and_registry_history(): void
    {
        [$clinic,$user,,$patient,$record]=$this->fixture();
        $this->actingAs($user);
        $access=app(HospitalPatientAccess::class);
        $this->assertTrue($access->canRead($user,$patient));
        $this->assertTrue($access->canEdit($user,$patient));
        $this->revoke($clinic,$patient);
        foreach ([false,true] as $debug) {
            config(['app.debug'=>$debug]);
            $this->assertFalse($access->canRead($user,$patient));
            $this->assertFalse($access->canEdit($user,$patient));
        }
        $this->assertDatabaseHas('registry_records',['id'=>$record->id,'deleted_at'=>null]);
        $this->assertDatabaseHas('patients',['id'=>$patient->id,'clinic_id'=>$clinic->id]);
    }

    public function test_another_clinic_retains_existing_read_authority_without_receiving_edit_authority(): void
    {
        [$a,$userA,,$patient]=$this->fixture();
        [$b,$userB,$doctorB]=$this->clinic();
        $this->record($b,$doctorB,$patient);
        $this->revoke($a,$patient);
        $access=app(HospitalPatientAccess::class);
        $this->actingAs($userA);
        $this->assertFalse($access->canRead($userA,$patient));
        $this->actingAs($userB);
        $this->assertTrue($access->canRead($userB,$patient));
        $this->assertFalse($access->canEdit($userB,$patient));
        $this->assertDatabaseHas('patient_clinics',['clinic_id'=>$b->id,'patient_id'=>$patient->id,'is_active'=>true]);
    }

    public function test_scope_and_record_authorization_reject_revoked_patient(): void
    {
        [$clinic,$user,$doctor,$patient]=$this->fixture();
        $this->actingAs($user);
        $scope=new LegacyMedicalCardScope($user,$patient);
        $this->assertStringContainsString('revoked_pc',$scope->apply(Anamnesis::query())->toSql());
        $this->revoke($clinic,$patient);
        $this->assertDenied(fn()=>new LegacyMedicalCardScope($user,$patient),403);
        // Patient gate is evaluated before any record query. No clinical row is written.
        $record=new Anamnesis();
        $record->forceFill(['id'=>999999,'patient_id'=>$patient->id,'doctor_id'=>$doctor->id]);
        $this->assertDenied(fn()=>app(LegacyMedicalRecordAccess::class)->authorize($user,$record,$patient,false));
    }

    public function test_locked_clinical_action_rejects_revocation(): void
    {
        [$clinic,$user,,$patient]=$this->fixture();
        $this->actingAs($user);
        // Positive control: the same fixture is allowed before the explicit revocation.
        $context=DB::transaction(fn()=>LegacyClinicalAction::lock($user,(int)$patient->id));
        $this->assertSame((int)$patient->id,(int)$context['patient']->id);
        $this->revoke($clinic,$patient);
        // The prescription patient query now excludes revoked links before
        // firstOrFail(), so this direct service call raises ModelNotFoundException.
        // Laravel converts it to HTTP 404 at the HTTP boundary.
        try {
            DB::transaction(fn()=>LegacyClinicalAction::lock($user,(int)$patient->id));
        } catch (ModelNotFoundException $e) {
            $this->assertSame(Patient::class,$e->getModel());
            $this->assertDatabaseHas('patients',['id'=>$patient->id,'clinic_id'=>$clinic->id]);
            $this->assertDatabaseHas('patient_clinics',['patient_id'=>$patient->id,
                'clinic_id'=>$clinic->id,'is_active'=>false]);
            return;
        }
        $this->fail('Revoked clinical action did not fail at the patient scope.');
    }

    public function test_direct_document_upload_is_denied_before_creation(): void
    {
        [$clinic,$user,,$patient]=$this->fixture();
        $this->revoke($clinic,$patient);
        $this->actingAs($user)->postJson(route('doctors.patients.documents.upload',['patient'=>$patient->id]),[])
            ->assertNotFound();
        $this->assertDatabaseHas('patient_clinics',['clinic_id'=>$clinic->id,'patient_id'=>$patient->id,'is_active'=>false]);
    }

    public function test_no_explicit_link_preserves_legacy_direct_access(): void
    {
        [$clinic,$user,,$patient]=$this->fixture();
        DB::table('patient_clinics')->where('clinic_id',$clinic->id)->where('patient_id',$patient->id)->delete();
        $this->actingAs($user);
        $access=app(HospitalPatientAccess::class);
        $this->assertTrue($access->canRead($user,$patient));
        $this->assertTrue($access->canEdit($user,$patient));
    }
}
