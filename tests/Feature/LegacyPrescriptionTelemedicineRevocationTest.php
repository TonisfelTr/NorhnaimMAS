<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\MedicalPrescription;
use App\Models\Patient;
use App\Models\RegistryRecord;
use App\Models\User;
use App\Services\TelemedicineJournalService;
use App\Support\ClinicAppointmentTime;
use App\Support\LegacyPrescriptionAccess;
use App\Support\TelemedicineJournalAccess;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class LegacyPrescriptionTelemedicineRevocationTest extends TestCase
{
    use RefreshDatabase;

    private function clinic(): array
    {
        $clinic=Clinic::query()->create(['name'=>'Тестовая клиника','address'=>'Тестовый адрес',
            'clinic_type'=>'outpatient','registration_status'=>'active','timezone'=>'UTC',
            'services'=>['in_person','telemedicine']]);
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
        return [$clinic,$user,$doctor,$patient,$this->record($clinic,$doctor,$patient)];
    }

    private function record(Clinic $clinic, Doctor $doctor, Patient $patient): RegistryRecord
    {
        $record=new RegistryRecord(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,
            'clinic_id'=>$clinic->id,'appointment_format'=>'telemedicine','appointment'=>false,
            'appointment_duration_minutes'=>30]);
        ClinicAppointmentTime::stamp($record,ClinicAppointmentTime::parseLocal(
            now('UTC')->addDay()->toDateString().'T09:00',$clinic),(int)$clinic->id);
        $record->save();
        return $record;
    }

    private function revoke(Clinic $clinic, Patient $patient): void
    {
        $this->assertSame(1, DB::table('patient_clinics')->where('clinic_id',$clinic->id)
            ->where('patient_id',$patient->id)->update(['is_active'=>false,'detached_at'=>now(),'updated_at'=>now()]));
    }

    private function admin(Clinic $clinic): User
    {
        $user=User::factory()->create();
        $user->assignRole(Role::findOrCreate('clinic_admin','web'));
        DB::table('clinic_user_memberships')->insert(['clinic_id'=>$clinic->id,'user_id'=>$user->id,
            'role'=>'clinic_admin','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        return $user;
    }

    public function test_legacy_patient_search_and_prebuilt_query_respect_explicit_revocation(): void
    {
        [$clinic,$user,$doctor,$patient]=$this->fixture();
        $this->actingAs($user);
        $access=app(LegacyPrescriptionAccess::class);
        $query=$access->patients($doctor)->whereKey($patient->id);
        $this->assertTrue((clone $query)->exists());
        $this->assertTrue($access->searchPatients($user)->whereKey($patient->id)->exists());
        $this->revoke($clinic,$patient);
        config(['app.debug'=>true]);
        $this->assertFalse($query->exists());
        $this->assertFalse($access->searchPatients($user)->whereKey($patient->id)->exists());
        $this->expectException(ModelNotFoundException::class);
        $access->patient($doctor,(int)$patient->id);
    }

    public function test_prescription_policy_denies_existing_record_without_rewriting_it(): void
    {
        [$clinic,$user,$doctor,$patient]=$this->fixture();
        $this->actingAs($user);
        $prescription=new MedicalPrescription();
        // Only authorization is tested here, no clinical data or prescription is created.
        $prescription->forceFill(['id'=>999999,'patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'clinic_id'=>$clinic->id]);
        $access=app(LegacyPrescriptionAccess::class);
        $access->prescription($doctor,$prescription);
        $this->revoke($clinic,$patient);
        $this->expectException(ModelNotFoundException::class);
        $access->prescription($doctor,$prescription);
    }

    public function test_missing_legacy_link_and_unrelated_revocation_do_not_remove_existing_access(): void
    {
        [$clinic,$user,$doctor,$patient]=$this->fixture();
        [$other,,$otherDoctor]=$this->clinic();
        $this->record($other,$otherDoctor,$patient);
        $this->revoke($other,$patient);
        DB::table('patient_clinics')->where('clinic_id',$clinic->id)->where('patient_id',$patient->id)->delete();
        $this->actingAs($user);
        $this->assertTrue(app(LegacyPrescriptionAccess::class)->patients($doctor)->whereKey($patient->id)->exists());
        $this->assertTrue(app(TelemedicineJournalAccess::class)->canManage($user,$patient));
    }

    public function test_attending_and_local_clinic_admin_lose_journal_management_after_revocation(): void
    {
        [$clinic,$user,,$patient,$record]=$this->fixture();
        $admin=$this->admin($clinic);
        [$other]=$this->clinic();
        $foreign=$this->admin($other);
        $policy=app(TelemedicineJournalAccess::class);
        $this->assertSame('attending',$policy->explain($user,$patient)['mode']);
        $this->assertSame('clinic_admin',$policy->explain($admin,$patient)['mode']);
        $this->assertFalse($policy->canManage($foreign,$patient));
        $query=$policy->manageableAppointments($user,$patient)->whereKey($record->id);
        $this->assertTrue((clone $query)->exists());
        $this->revoke($clinic,$patient);
        foreach ([false,true] as $debug) {
            config(['app.debug'=>$debug]);
            foreach ([$user,$admin] as $actor) {
                $this->assertFalse($policy->canManage($actor,$patient));
                $this->assertFalse($policy->manageableAppointments($actor,$patient)->whereKey($record->id)->exists());
            }
        }
        $this->assertFalse($query->exists());
        $this->assertDatabaseHas('registry_records',['id'=>$record->id,'deleted_at'=>null]);
    }

    public function test_platform_admin_including_mixed_roles_has_no_clinical_journal_authority(): void
    {
        [$clinic,$user,,$patient,$record]=$this->fixture();
        $platform=$this->admin($clinic);
        $role=Role::findOrCreate('admins','web');
        $platform->assignRole($role);
        $user->assignRole($role);
        $policy=app(TelemedicineJournalAccess::class);
        $journal=app(TelemedicineJournalService::class);
        config(['app.debug'=>true]);
        foreach ([$platform,$user] as $actor) {
            $this->actingAs($actor);
            $this->assertSame([],$policy->adminClinicIds($actor));
            $this->assertFalse($policy->hasAdministrativeClinic($actor));
            $this->assertFalse($policy->canManage($actor,$patient));
            $this->assertFalse($journal->journalAppointments($actor,$patient)->whereKey($record->id)->exists());
        }
    }

    public function test_fallback_record_filter_excludes_only_revoked_clinic_and_keeps_other_history(): void
    {
        [$clinic,$user,,$patient,$record]=$this->fixture();
        [$other,,$otherDoctor]=$this->clinic();
        $otherRecord=$this->record($other,$otherDoctor,$patient);
        $this->revoke($clinic,$patient);
        $this->actingAs($user);
        $policy=app(TelemedicineJournalAccess::class);
        // This filter is deny-only: this isolated query is not a grant of other-clinic authority.
        $query=$policy->restrictJournalRead($user,RegistryRecord::query()->where('patient_id',$patient->id));
        $this->assertFalse((clone $query)->whereKey($record->id)->exists());
        $this->assertTrue((clone $query)->whereKey($otherRecord->id)->exists());
        $this->assertFalse(app(TelemedicineJournalService::class)->journalAppointments($user,$patient)->whereKey($record->id)->exists());
        $this->assertDatabaseHas('patient_clinics',['patient_id'=>$patient->id,'clinic_id'=>$other->id,'is_active'=>true]);
    }

    public function test_journal_service_authorization_denies_revoked_attending_doctor(): void
    {
        [$clinic,$user,,$patient]=$this->fixture();
        $this->actingAs($user);
        $journal=app(TelemedicineJournalService::class);
        $journal->authorize($user,$patient);
        $this->revoke($clinic,$patient);
        try {
            $journal->authorize($user,$patient);
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(403,$e->getStatusCode());
            return;
        }
        $this->fail('Revoked journal authority was not denied.');
    }
}
