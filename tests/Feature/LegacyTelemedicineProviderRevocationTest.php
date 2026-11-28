<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\RegistryRecord;
use App\Models\User;
use App\Services\MedicalVisitAuditService;
use App\Services\TelemedicineProviderSessionService;
use App\Support\ClinicAppointmentTime;
use App\Support\HospitalPatientAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class LegacyTelemedicineProviderRevocationTest extends TestCase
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

    private function createProviderSession(RegistryRecord $record, User $user, string $provider='webrtc'): object
    {
        // No real conference, no provider API call, no live credentials.
        $id = DB::table('telemedicine_provider_sessions')->insertGetId([
            'public_id'=>(string) Str::uuid(), 'registry_record_id'=>$record->id,
            'patient_id'=>$record->patient_id,'clinic_id'=>$record->clinic_id,'doctor_id'=>$record->doctor_id,
            'provider'=>$provider,'mode'=>$provider==='webrtc'?'self_hosted':'manual','status'=>'ready',
            'preparation_started_epoch'=>time(), 'created_by_user_id'=>$user->id,
            'clinical_hold_revision'=>str_repeat('0',64),
            'room_id'=>$provider==='webrtc'?'visit_'.bin2hex(random_bytes(24)):null,
            'webrtc_url'=>$provider==='webrtc'?'https://example.invalid/video':null,
            'prepared_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
        ]);
        return DB::table('telemedicine_provider_sessions')->where('id',$id)->first();
    }

    private function denied(callable $call, array $statuses=[403,404]): void
    {
        try { $call(); }
        catch (HttpExceptionInterface $e) {
            $this->assertContains($e->getStatusCode(),$statuses);
            return;
        }
        $this->fail('Expected authorization denial.');
    }

    private function closed(callable $call): void
    {
        try { $call(); }
        catch (ValidationException $e) {
            $this->assertSame(['Прикрепление пациента к клинике прекращено. Подключение закрыто.'],
                $e->errors()['telemedicine'] ?? []);
            return;
        }
        $this->fail('Expected attachment revocation denial.');
    }

    public function test_direct_audit_query_is_deny_only_and_rechecks_revocation(): void
    {
        [$clinic,$user,,$patient,$record]=$this->fixture();
        [$other,$otherUser,$otherDoctor]=$this->clinic();
        $otherRecord=$this->record($other,$otherDoctor,$patient);
        $audit=app(MedicalVisitAuditService::class);
        $access=app(HospitalPatientAccess::class);
        $this->actingAs($user);
        $query=$audit->visibleAppointments($user,$patient,$access);
        $this->assertTrue((clone $query)->whereKey($record->id)->exists());
        $this->assertFalse((clone $query)->whereKey($otherRecord->id)->exists());
        $this->revoke($clinic,$patient);
        $this->assertFalse((clone $query)->whereKey($record->id)->exists());
        $this->actingAs($otherUser);
        $this->assertTrue($audit->visibleAppointments($otherUser,$patient,$access)->whereKey($otherRecord->id)->exists());
        $this->assertDatabaseHas('registry_records',['id'=>$record->id,'deleted_at'=>null]);
    }

    public function test_direct_audit_and_provider_deny_platform_admin_even_with_doctor_role(): void
    {
        [$clinic,$user,,$patient,$record]=$this->fixture();
        $user->assignRole(Role::findOrCreate('admins','web'));
        $this->actingAs($user);
        $audit=app(MedicalVisitAuditService::class);
        $access=app(HospitalPatientAccess::class);
        $service=app(TelemedicineProviderSessionService::class);
        foreach ([false,true] as $debug) {
            config(['app.debug'=>$debug]);
            $this->assertFalse($audit->visibleAppointments($user,$patient,$access)->whereKey($record->id)->exists());
            $this->denied(fn()=>$service->staffContext($user,$patient,(int)$record->id),[403]);
        }
    }

    public function test_revoked_staff_cannot_prepare_view_or_join(): void
    {
        [$clinic,$user,,$patient,$record]=$this->fixture();
        $this->actingAs($user);
        $admin=$this->admin($clinic);
        $service=app(TelemedicineProviderSessionService::class);
        $this->revoke($clinic,$patient);
        $this->denied(fn()=>$service->prepare($user,$patient,(int)$record->id,null),[403]);
        $this->denied(fn()=>$service->prepare($admin,$patient,(int)$record->id,null),[403]);
        $this->assertDatabaseMissing('telemedicine_provider_sessions',['registry_record_id'=>$record->id]);
        $this->denied(fn()=>$service->staffContext($user,$patient,(int)$record->id));
        $this->denied(fn()=>$service->doctorJoin($user,$patient,(int)$record->id));
        $this->assertDatabaseMissing('medical_visit_events',['registry_record_id'=>$record->id,'event_type'=>'provider_opened']);
    }

    public function test_public_invitation_context_and_join_deny_revoked_clinic_for_both_providers(): void
    {
        foreach (['telemost','webrtc'] as $provider) {
            [$clinic,$user,,$patient,$record]=$this->fixture();
            $session=$this->createProviderSession($record,$user,$provider);
            $start=ClinicAppointmentTime::startInstant($record)->getTimestamp();
            $service=app(TelemedicineProviderSessionService::class);
            $this->revoke($clinic,$patient);
            $this->closed(fn()=>$service->invitationContext($session->public_id,$start));
            $this->closed(fn()=>$service->patientJoin($session->public_id,$start));
            $this->assertDatabaseHas('telemedicine_provider_sessions',['id'=>$session->id,'status'=>'ready']);
            $this->assertDatabaseMissing('medical_visit_events',['registry_record_id'=>$record->id,'event_type'=>'provider_opened']);
        }
    }

    public function test_managed_webrtc_signaling_rechecks_revocation_even_with_preloaded_record(): void
    {
        [$clinic,$user,,$patient,$record]=$this->fixture();
        $session=$this->createProviderSession($record,$user);
        $start=ClinicAppointmentTime::startInstant($record)->getTimestamp();
        $service=app(TelemedicineProviderSessionService::class);
        $this->revoke($clinic,$patient);
        $this->assertFalse($service->signalingAllowed($record,$session->room_id,$start));
        $this->assertDatabaseHas('telemedicine_provider_sessions',['id'=>$session->id,'status'=>'ready']);
    }

    public function test_unmanaged_legacy_room_cannot_bypass_explicit_revocation(): void
    {
        [$clinic,$user,,$patient,$record]=$this->fixture();
        $this->assertDatabaseMissing('telemedicine_provider_sessions',['registry_record_id'=>$record->id]);
        $this->revoke($clinic,$patient);
        $this->assertFalse(app(TelemedicineProviderSessionService::class)->signalingAllowed(
            $record,'legacy-room',ClinicAppointmentTime::startInstant($record)->getTimestamp()));
    }
}
