<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Banned;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\RegistrationRequest;
use App\Models\RegistryRecord;
use App\Models\User;
use App\Services\PatientClinicAttachmentRequests as Requests;
use App\Services\RegisteredClinicalAccess;
use App\Services\TelemedicineProviderSessionService;
use App\Support\PatientClinicRevocation as Revocation;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use App\Support\ClinicAppointmentTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class PatientClinicDetachmentTest extends TestCase
{
    use RefreshDatabase;

    private function account(string ...$roles): User
    {
        $user = User::factory()->create();
        foreach ($roles as $role) $user->assignRole(Role::findOrCreate($role, 'web'));
        return $user;
    }

    private function clinic(): array
    {
        $clinic = Clinic::query()->create(['name'=>'Тестовая клиника','address'=>'Тестовый адрес',
            'clinic_type'=>'outpatient','registration_status'=>'active','timezone'=>'UTC']);
        $admin = $this->account('clinic_admin');
        $this->grant($admin, $clinic);
        return [$clinic, $admin, $this->doctor($clinic)];
    }

    private function grant(User $user, Clinic $clinic): void
    {
        DB::table('clinic_user_memberships')->insert(['clinic_id'=>$clinic->id,'user_id'=>$user->id,
            'role'=>'clinic_admin','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
    }

    private function doctor(Clinic $clinic): Doctor
    {
        $user = $this->account('doctors');
        // The current relation is explicit, not inferred from doctors.clinic_id.
        $doctor = Doctor::factory()->create(['user_id'=>$user->id,'clinic_id'=>null,
            'registration_status'=>null,'appointment_timezone'=>'UTC']);
        DB::table('clinic_doctors')->updateOrInsert(['clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id],
            ['status'=>'active','is_primary'=>true,'source'=>'manual','created_at'=>now(),'updated_at'=>now()]);
        return $doctor;
    }

    private function patient(Clinic $clinic, Doctor $doctor): array
    {
        $user = $this->account('patients');
        $id = DB::table('patients')->insertGetId(['surname'=>'Тестов','name'=>'Пациент','birth_at'=>'1990-01-01',
            'clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'user_id'=>$user->id,'created_at'=>now(),'updated_at'=>now()]);
        $patient = Patient::query()->without('doctor')->findOrFail($id);
        $this->link($patient, $clinic, $doctor, true, true);
        return [$user, $patient];
    }

    private function link(Patient $patient, Clinic $clinic, ?Doctor $doctor, bool $active, bool $primary = false): void
    {
        DB::table('patient_clinics')->updateOrInsert(['patient_id'=>$patient->id,'clinic_id'=>$clinic->id],[
            'doctor_id'=>$doctor?->id,'is_active'=>$active,'is_primary'=>$primary,
            'attached_at'=>now()->subDays(10),'detached_at'=>$active ? null : now()->subDay(),
            'created_at'=>now()->subDays(10),'updated_at'=>now()->subDay(),
        ]);
    }

    private function snapshot(Patient $patient, Clinic $clinic): ?array
    {
        $row = DB::table('patient_clinics')->where('patient_id',$patient->id)->where('clinic_id',$clinic->id)->first();
        return $row ? (array)$row : null;
    }

    private function identity(Patient $patient): array
    {
        return (array) DB::table('patients')->where('id',$patient->id)->first();
    }

    private function denied(int $status, callable $action): void
    {
        try {
            $action();
            $this->fail('Expected HTTP exception '.$status);
        } catch (HttpExceptionInterface $e) {
            $this->assertSame($status, $e->getStatusCode(), $e->getMessage());
        }
    }


    private function makeVisit(Clinic $clinic, Doctor $doctor, Patient $patient, string $format = 'telemedicine', ?string $local = null): RegistryRecord
    {
        $record = new RegistryRecord(['patient_id'=>$patient->id,'clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,
            'appointment_format'=>$format,'appointment'=>false,'appointment_duration_minutes'=>30]);
        ClinicAppointmentTime::stamp($record, ClinicAppointmentTime::parseLocal($local ?? now('UTC')->subDays(3)->toDateString().'T09:00',$clinic),(int)$clinic->id);
        $record->save();
        return $record;
    }

    private function makeProviderSnapshot(RegistryRecord $record, Doctor $doctor, string $provider): object
    {
        $id = DB::table('telemedicine_provider_sessions')->insertGetId([
            'public_id'=>(string)Str::uuid(),'registry_record_id'=>$record->id,
            'patient_id'=>$record->patient_id,'clinic_id'=>$record->clinic_id,'doctor_id'=>$doctor->id,
            'provider'=>$provider,'mode'=>$provider==='webrtc'?'self_hosted':'manual','status'=>'ready',
            'preparation_started_epoch'=>time(),'created_by_user_id'=>$doctor->user_id,
            'clinical_hold_revision'=>str_repeat('0',64),
            'room_id'=>$provider==='webrtc'?'visit_'.bin2hex(random_bytes(24)):null,
            'webrtc_url'=>$provider==='webrtc'?'https://example.invalid/video':null,
            'prepared_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
        ]);
        return DB::table('telemedicine_provider_sessions')->where('id',$id)->first();
    }

    private function assertInvitationClosed(RegistryRecord $record, object $session): void
    {
        $provider = app(TelemedicineProviderSessionService::class);
        $start = ClinicAppointmentTime::startInstant($record)->getTimestamp();
        foreach ([fn()=>$provider->invitationContext($session->public_id,$start),fn()=>$provider->patientJoin($session->public_id,$start)] as $call) {
            try { $call(); $this->fail('Old invitation was accepted.'); }
            catch (ValidationException $e) {
                $this->assertSame(['Приглашение отозвано. Для новой консультации необходима новая запись на приём.'], $e->errors()['telemedicine'] ?? []);
            }
        }
        $this->assertFalse($provider->signalingAllowed($record,$session->room_id,$start));
    }

    public function test_patient_detaches_only_selected_clinic_and_preserves_records_and_identity(): void
    {
        [$a,,$da]=$this->clinic(); [$b,,$db]=$this->clinic();
        [$user,$patient]=$this->patient($a,$da); $this->link($patient,$b,$db,true);
        $visit=$this->makeVisit($a,$da,$patient,'in_person');
        $other=$this->makeVisit($b,$db,$patient);
        $old=$this->snapshot($patient,$a); $otherLink=$this->snapshot($patient,$b);
        $identity=$this->identity($patient); $record=(array)DB::table('registry_records')->where('id',$visit->id)->first();
        $service=app(Requests::class); $event=$service->detach($user,$a->id);
        $this->assertDatabaseHas('patient_clinics',['id'=>$old['id'],'is_active'=>false,'is_primary'=>false,'doctor_id'=>$da->id]);
        $after=$this->snapshot($patient,$a); $this->assertNotNull($after['detached_at']);
        $this->assertSame($old['attached_at'],$after['attached_at']);
        $this->assertSame($otherLink,$this->snapshot($patient,$b)); $this->assertSame($identity,$this->identity($patient));
        $this->assertSame($record,(array)DB::table('registry_records')->where('id',$visit->id)->first());
        $this->assertDatabaseHas(Revocation::EVENTS,['id'=>$event,'patient_id'=>$patient->id,'clinic_id'=>$a->id,
            'actor_user_id'=>$user->id,'action'=>'detached']);
        $snapshot=json_decode(DB::table(Revocation::EVENTS)->where('id',$event)->value('previous_membership'),true,512,JSON_THROW_ON_ERROR);
        $this->assertTrue($snapshot['is_active']); $this->assertTrue($snapshot['is_primary']);
        $this->assertTrue(Revocation::invitationRevoked($visit->id)); $this->assertFalse(Revocation::invitationRevoked($other->id));
        $this->denied(404,fn()=>app(RegisteredClinicalAccess::class)->patient(['clinicId'=>(int)$a->id,'doctor'=>$da],$patient->id));
        $this->assertSame((int)$patient->id,(int)app(RegisteredClinicalAccess::class)->patient(['clinicId'=>(int)$b->id,'doctor'=>$db],$patient->id)->id);
        $this->denied(409,fn()=>$service->detach($user,$a->id));
        $this->assertDatabaseCount(Revocation::EVENTS,1);
    }

    public function test_detachment_denies_foreign_account_platform_admin_and_private_sentinel(): void
    {
        [$a,$admin,$da]=$this->clinic(); [$b,,$db]=$this->clinic();
        [$user,$patient]=$this->patient($a,$da); [$other]=$this->patient($b,$db);
        $service=app(Requests::class);
        $this->denied(404,fn()=>$service->detach($other,$a->id));
        $this->denied(403,fn()=>$service->detach($admin,$a->id));
        $this->denied(404,fn()=>$service->detach($user,0));
        $user->assignRole(Role::findOrCreate('admins','web'));
        $this->denied(403,fn()=>$service->detach($user,$a->id));
        $this->assertDatabaseCount(Revocation::EVENTS,0);
        $this->assertTrue((bool)$this->snapshot($patient,$a)['is_active']);
    }

    public function test_detachment_rechecks_patient_verification_and_ban(): void
    {
        [$a,,$da]=$this->clinic(); [$user,$patient]=$this->patient($a,$da);
        $service=app(Requests::class);
        $user->forceFill(['email_verified_at'=>null])->save();
        $this->denied(403,fn()=>$service->detach($user,$a->id));
        $user->forceFill(['email_verified_at'=>now()])->save();
        $admin=$this->account('admins');
        $rule=DB::table('rules')->insertGetId(['point'=>'DETACH-TEST','text'=>'Тест','created_at'=>now(),'updated_at'=>now()]);
        Banned::query()->forceCreate(['user_id'=>$user->id,'admin_id'=>$admin->id,'rule_id'=>$rule,'from'=>now()->subHour(),'to'=>null]);
        $this->denied(403,fn()=>$service->detach($user,$a->id));
        $this->assertTrue((bool)$this->snapshot($patient,$a)['is_active']);
        $this->assertDatabaseCount(Revocation::EVENTS,0);
    }

    public function test_detach_withdraws_pending_change_only_for_target_clinic(): void
    {
        [$a,$admin,$da]=$this->clinic(); [$b,,$db]=$this->clinic();
        [$user,$patient]=$this->patient($a,$da); $new=$this->doctor($a); $service=app(Requests::class);
        $change=$service->submit($user,$a->id,$new->id); $other=$service->submit($user,$b->id,$db->id);
        $service->detach($user,$a->id);
        $this->assertDatabaseHas(Requests::TABLE,['id'=>$change,'status'=>'withdrawn','decided_by_user_id'=>$user->id]);
        $this->assertDatabaseHas(Requests::TABLE,['id'=>$other,'status'=>'pending','decided_at'=>null]);
        $this->denied(409,fn()=>$service->approve($admin,$change));
        $this->assertFalse((bool)$this->snapshot($patient,$a)['is_active']);
    }

    public function test_reattachment_never_revives_managed_or_unmanaged_old_invitations(): void
    {
        [$a,$admin,$da]=$this->clinic(); [$user,$patient]=$this->patient($a,$da);
        $webrtc=$this->makeVisit($a,$da,$patient); $web=$this->makeProviderSnapshot($webrtc,$da,'webrtc');
        $telemost=$this->makeVisit($a,$da,$patient); $tm=$this->makeProviderSnapshot($telemost,$da,'telemost');
        $old=$this->makeVisit($a,$da,$patient); $archive=$this->makeVisit($a,$da,$patient,'in_person'); $archive->delete();
        $service=app(Requests::class); $event=$service->detach($user,$a->id);
        $this->assertInvitationClosed($webrtc,$web); $this->assertInvitationClosed($telemost,$tm);
        $request=$service->submit($user,$a->id,$da->id); $service->approve($admin,$request);
        $this->assertTrue((bool)$this->snapshot($patient,$a)['is_active']);
        $this->assertInvitationClosed($webrtc,$web); $this->assertInvitationClosed($telemost,$tm);
        $this->assertFalse(app(TelemedicineProviderSessionService::class)->signalingAllowed($old,'legacy-room',ClinicAppointmentTime::startInstant($old)->getTimestamp()));
        $this->assertTrue(Revocation::invitationRevoked($archive->id));
        $this->assertDatabaseHas(Revocation::VISITS,['registry_record_id'=>$webrtc->id,'revocation_id'=>$event]);
        $this->assertDatabaseHas('telemedicine_provider_sessions',['id'=>$web->id,'status'=>'ready']);
        $this->assertDatabaseMissing('medical_visit_events',['registry_record_id'=>$webrtc->id,'event_type'=>'provider_opened']);
        $new=$this->makeVisit($a,$da,$patient); $this->assertFalse(Revocation::invitationRevoked($new->id));
        $event2=$service->detach($user,$a->id);
        $this->assertDatabaseHas(Revocation::VISITS,['registry_record_id'=>$new->id,'revocation_id'=>$event2]);
        $this->assertDatabaseHas(Revocation::VISITS,['registry_record_id'=>$webrtc->id,'revocation_id'=>$event]);
    }

    public function test_reactivation_of_legacy_inactive_link_also_seals_old_visits(): void
    {
        [$a,$admin,$da]=$this->clinic(); [$user,$patient]=$this->patient($a,$da);
        $record=$this->makeVisit($a,$da,$patient); $session=$this->makeProviderSnapshot($record,$da,'telemost');
        $this->link($patient,$a,$da,false);
        $this->assertFalse(Revocation::invitationRevoked($record->id));
        $service=app(Requests::class); $request=$service->submit($user,$a->id,$da->id); $service->approve($admin,$request);
        $this->assertTrue(Revocation::invitationRevoked($record->id));
        $this->assertDatabaseHas(Revocation::EVENTS,['patient_id'=>$patient->id,'clinic_id'=>$a->id,'action'=>'reattachment_guard','actor_user_id'=>$admin->id]);
        $this->assertInvitationClosed($record,$session);
    }

    public function test_rollback_keeps_link_pending_request_and_invitation_state_unchanged(): void
    {
        [$a,,$da]=$this->clinic(); [$user,$patient]=$this->patient($a,$da);
        $new=$this->doctor($a); $visit=$this->makeVisit($a,$da,$patient,'in_person',now('UTC')->addDays(3)->toDateString().'T09:00'); $service=app(Requests::class);
        $request=$service->submit($user,$a->id,$new->id); $before=$this->snapshot($patient,$a);
        $plan = $service->previewDetachment($user,$a->id);
        try {
            DB::transaction(function() use($service,$user,$a,$plan): void {
                $service->detach($user,$a->id,$plan['confirmation_token']);
                throw new \RuntimeException('rollback-detach-test');
            });
            $this->fail('Expected rollback');
        } catch (\RuntimeException $e) { $this->assertSame('rollback-detach-test',$e->getMessage()); }
        $this->assertSame($before,$this->snapshot($patient,$a));
        $this->assertDatabaseHas(Requests::TABLE,['id'=>$request,'status'=>'pending']);
        $this->assertFalse(Revocation::invitationRevoked($visit->id));
        $this->assertDatabaseHas('registry_records',['id'=>$visit->id,'deleted_at'=>null]);
        $this->assertDatabaseMissing('registry_scheduling_audits',['registry_record_id'=>$visit->id,'action'=>'cancelled']);
        $this->assertDatabaseCount(Revocation::EVENTS,0); $this->assertDatabaseCount(Revocation::VISITS,0);
    }

    public function test_patient_can_detach_from_soft_deleted_outpatient_clinic(): void
    {
        [$a,,$da]=$this->clinic(); [$user,$patient]=$this->patient($a,$da);
        // A soft-deleted site still has a persistent patient membership and audit identity.
        DB::table('clinics')->where('id',$a->id)->update(['deleted_at'=>now()]);
        $event=app(Requests::class)->detach($user,$a->id);
        $this->assertDatabaseHas(Revocation::EVENTS,['id'=>$event,'action'=>'detached']);
        $this->assertFalse((bool)$this->snapshot($patient,$a)['is_active']);
    }

    public function test_future_reservations_need_explicit_confirmation_and_only_selected_clinic_is_cancelled(): void
    {
        [$a,,$da]=$this->clinic(); [$b,,$db]=$this->clinic();
        [$user,$patient]=$this->patient($a,$da); $this->link($patient,$b,$db,true);
        $day=now('UTC')->addDays(3)->toDateString();
        $first=$this->makeVisit($a,$da,$patient,'in_person',$day.'T09:00');
        $second=$this->makeVisit($a,$da,$patient,'telemedicine',$day.'T10:00');
        app(\App\Services\MedicalVisitAuditService::class)->appendEvent($second->id,$patient->id,
            'session_scheduled','staff','system',$da->user_id);
        $history=$this->makeVisit($a,$da,$patient,'in_person');
        $other=$this->makeVisit($b,$db,$patient,'in_person',$day.'T11:00');
        $service=app(Requests::class); $plan=$service->previewDetachment($user,$a->id);
        $this->assertSame([], $plan['blockers']);
        $this->assertSame([$first->id,$second->id],array_column($plan['cancellable'],'record_id'));
        $this->assertDatabaseCount(Revocation::EVENTS,0);
        $this->denied(409,fn()=>$service->detach($user,$a->id));
        $this->assertDatabaseHas('registry_records',['id'=>$first->id,'deleted_at'=>null]);
        $event=$service->detach($user,$a->id,$plan['confirmation_token']);
        foreach ([$first,$second] as $record) {
            $this->assertSoftDeleted('registry_records',['id'=>$record->id]);
            $this->assertDatabaseHas('registry_scheduling_audits',['registry_record_id'=>$record->id,
                'clinic_id'=>$a->id,'actor_user_id'=>$user->id,'action'=>'cancelled']);
            $this->assertDatabaseHas(Revocation::VISITS,['registry_record_id'=>$record->id,'revocation_id'=>$event]);
        }
        $this->assertDatabaseHas('medical_visit_events',['registry_record_id'=>$second->id,'event_type'=>'session_scheduled']);
        $this->assertDatabaseHas('registry_records',['id'=>$history->id,'deleted_at'=>null]);
        $this->assertDatabaseHas('registry_records',['id'=>$other->id,'deleted_at'=>null]);
        $this->assertTrue((bool)$this->snapshot($patient,$b)['is_active']);
        $this->assertFalse((bool)$this->snapshot($patient,$a)['is_active']);
    }

    public function test_confirmation_becomes_stale_if_a_visit_is_rescheduled_or_added(): void
    {
        [$a,,$da]=$this->clinic(); [$user,$patient]=$this->patient($a,$da);
        $day=now('UTC')->addDays(3)->toDateString(); $service=app(Requests::class);
        $visit=$this->makeVisit($a,$da,$patient,'in_person',$day.'T09:00');
        $old=$service->previewDetachment($user,$a->id);
        ClinicAppointmentTime::stamp($visit,ClinicAppointmentTime::parseLocal($day.'T10:00',$a),(int)$a->id);
        $visit->save();
        $this->denied(409,fn()=>$service->detach($user,$a->id,$old['confirmation_token']));
        $next=$service->previewDetachment($user,$a->id);
        $extra=$this->makeVisit($a,$da,$patient,'in_person',$day.'T11:00');
        $this->denied(409,fn()=>$service->detach($user,$a->id,$next['confirmation_token']));
        $this->assertTrue((bool)$this->snapshot($patient,$a)['is_active']);
        $this->assertDatabaseCount(Revocation::EVENTS,0);
        $this->assertDatabaseHas('registry_records',['id'=>$visit->id,'deleted_at'=>null]);
        $this->assertDatabaseHas('registry_records',['id'=>$extra->id,'deleted_at'=>null]);
        $fresh=$service->previewDetachment($user,$a->id);
        $service->detach($user,$a->id,$fresh['confirmation_token']);
        $this->assertSoftDeleted('registry_records',['id'=>$visit->id]);
        $this->assertSoftDeleted('registry_records',['id'=>$extra->id]);
    }

    public function test_prepared_video_blocks_automatic_detachment_without_partial_cancellation(): void
    {
        [$a,,$da]=$this->clinic(); [$user,$patient]=$this->patient($a,$da);
        $day=now('UTC')->addDays(3)->toDateString(); $service=app(Requests::class);
        $plain=$this->makeVisit($a,$da,$patient,'in_person',$day.'T09:00');
        $video=$this->makeVisit($a,$da,$patient,'telemedicine',$day.'T10:00');
        $provider=$this->makeProviderSnapshot($video,$da,'telemost');
        $plan=$service->previewDetachment($user,$a->id);
        $this->assertSame([$plain->id],array_column($plan['cancellable'],'record_id'));
        $this->assertSame([['record_id'=>$video->id,'reason'=>'future_visit_requires_review']],$plan['blockers']);
        $this->denied(409,fn()=>$service->detach($user,$a->id,$plan['confirmation_token']));
        $this->assertTrue((bool)$this->snapshot($patient,$a)['is_active']);
        $this->assertDatabaseHas('registry_records',['id'=>$plain->id,'deleted_at'=>null]);
        $this->assertDatabaseHas('registry_records',['id'=>$video->id,'deleted_at'=>null]);
        $this->assertDatabaseHas('telemedicine_provider_sessions',['id'=>$provider->id,'status'=>'ready']);
        $this->assertDatabaseCount(Revocation::EVENTS,0);
    }

    public function test_ongoing_visit_and_archived_unfinished_protocol_require_manual_review(): void
    {
        [$a,,$da]=$this->clinic(); [$user,$patient]=$this->patient($a,$da); $service=app(Requests::class);
        $ongoing=$this->makeVisit($a,$da,$patient,'in_person',now('UTC')->subMinutes(5)->format('Y-m-d\TH:i'));
        $archived=$this->makeVisit($a,$da,$patient,'in_person');
        DB::table('medical_encounters')->insert(['registry_record_id'=>$archived->id,
            'consultation_status'=>'in_progress','created_at'=>now(),'updated_at'=>now()]);
        $archived->delete();
        $plan=$service->previewDetachment($user,$a->id);
        $this->assertSame([['record_id'=>$ongoing->id,'reason'=>'appointment_in_progress'],
            ['record_id'=>$archived->id,'reason'=>'unfinished_clinical_record']],$plan['blockers']);
        $this->denied(409,fn()=>$service->detach($user,$a->id,$plan['confirmation_token']));
        $this->assertTrue((bool)$this->snapshot($patient,$a)['is_active']);
        $this->assertDatabaseHas('medical_encounters',['registry_record_id'=>$archived->id,'consultation_status'=>'in_progress']);
        $this->assertDatabaseHas('registry_records',['id'=>$ongoing->id,'deleted_at'=>null]);
        $this->assertDatabaseCount(Revocation::EVENTS,0);
    }

    public function test_preparing_provider_remains_blocker_even_for_historical_visit(): void
    {
        [$a,,$da]=$this->clinic(); [$user,$patient]=$this->patient($a,$da);
        $record=$this->makeVisit($a,$da,$patient); $provider=$this->makeProviderSnapshot($record,$da,'telemost');
        DB::table('telemedicine_provider_sessions')->where('id',$provider->id)->update(['status'=>'preparing']);
        $service=app(Requests::class); $plan=$service->previewDetachment($user,$a->id);
        $this->assertSame([['record_id'=>$record->id,'reason'=>'unresolved_video_session']],$plan['blockers']);
        $this->denied(409,fn()=>$service->detach($user,$a->id));
        $this->assertDatabaseHas('telemedicine_provider_sessions',['id'=>$provider->id,'status'=>'preparing']);
        $this->assertDatabaseCount(Revocation::EVENTS,0);
    }

    public function test_inactive_legacy_link_cannot_be_approved_over_unresolved_future_booking(): void
    {
        [$a,$admin,$da]=$this->clinic(); [$user,$patient]=$this->patient($a,$da);
        $record=$this->makeVisit($a,$da,$patient,'in_person',now('UTC')->addDays(3)->toDateString().'T09:00');
        $this->link($patient,$a,$da,false);
        $service=app(Requests::class); $request=$service->submit($user,$a->id,$da->id);
        $this->denied(409,fn()=>$service->approve($admin,$request));
        $this->assertDatabaseHas(Requests::TABLE,['id'=>$request,'status'=>'pending']);
        $this->assertFalse((bool)$this->snapshot($patient,$a)['is_active']);
        $this->assertDatabaseHas('registry_records',['id'=>$record->id,'deleted_at'=>null]);
        $this->assertDatabaseCount(Revocation::EVENTS,0);
    }

    public function test_preview_does_not_disclose_other_patients_reservations(): void
    {
        [$a,$admin,$da]=$this->clinic(); [$b,,$db]=$this->clinic();
        [$owner,$patient]=$this->patient($a,$da); [$other]=$this->patient($b,$db);
        $this->makeVisit($a,$da,$patient,'in_person',now('UTC')->addDays(3)->toDateString().'T09:00');
        $service=app(Requests::class);
        $this->denied(404,fn()=>$service->previewDetachment($other,$a->id));
        $this->denied(403,fn()=>$service->previewDetachment($admin,$a->id));
        $this->assertCount(1,$service->previewDetachment($owner,$a->id)['cancellable']);
        $this->assertDatabaseCount(Revocation::EVENTS,0);
    }
}
