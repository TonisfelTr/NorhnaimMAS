<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\RegistryRecord;
use App\Models\User;
use App\Services\LegacyTelemedicineClinicalAccess;
use App\Services\RegistrationBookingHolds;
use App\Services\RegistrationClinicalHolds;
use App\Services\TelemedicineProviderSessionService;
use App\Services\TelemedicineProviderTransport;
use App\Services\TelemedicineSessionReminderService;
use App\Support\ClinicAppointmentTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class LegacyTelemedicineHoldTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(?int $organizationId = null): array
    {
        config(['registration_registry.clinical_hold_management_enabled'=>false,
            'registration_registry.booking_hold_management_enabled'=>false,
            'registration_registry.booking_eligibility_required'=>false,
            'clinic_telemedicine.webrtc_url'=>'https://video.example.test/call',
            'clinic_telemedicine.signaling_secret'=>str_repeat('a',64),
            'clinic_telemedicine.join_before_minutes'=>15,'clinic_telemedicine.join_after_minutes'=>120,
            'medical_visit_audit.secret'=>str_repeat('b',48),
            'telemedicine_reminders.doctor_notice_minutes_before'=>30,
            'telemedicine_reminders.sms_driver'=>'disabled','broadcasting.connections.reverb.key'=>null]);
        Http::fake();
        $clinic=Clinic::query()->create(['name'=>'Тестовая клиника','address'=>'Тестовый адрес',
            'clinic_type'=>'outpatient','registration_status'=>'active','timezone'=>'UTC',
            'medical_organization_id'=>$organizationId,'services'=>['in_person','telemedicine']]);
        $actor=User::factory()->create();
        $actor->assignRole(Role::findOrCreate('doctors','web'));
        $doctor=Doctor::factory()->create(['user_id'=>$actor->id,'clinic_id'=>$clinic->id,
            'appointment_timezone'=>'UTC','ready_for_telemedicine'=>true]);
        $patientUser=User::factory()->create();
        $patientUser->assignRole(Role::findOrCreate('patients','web'));
        $patientId=DB::table('patients')->insertGetId(['user_id'=>$patientUser->id,'surname'=>'Тестов','name'=>'Пациент',
            'birth_at'=>'1990-01-01','clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'created_at'=>now(),'updated_at'=>now()]);
        $patient=Patient::query()->findOrFail($patientId);
        $record=new RegistryRecord(['clinic_id'=>$clinic->id,'doctor_id'=>$doctor->id,'patient_id'=>$patientId,
            'appointment_format'=>'telemedicine','appointment'=>false,'appointment_duration_minutes'=>30]);
        ClinicAppointmentTime::stamp($record,now('UTC')->addMinutes(5)->startOfMinute(),(int)$clinic->id);
        $record->save();
        return [$actor,$doctor,$clinic,$patient,$record->fresh(),$patientUser];
    }

    private function event(string $type,int $id,string $decision='hold',string $table=RegistrationClinicalHolds::TABLE): void
    {
        DB::table($table)->insert(['target_type'=>$type,'target_id'=>$id,'actor_user_id'=>User::factory()->create()->id,
            'decision'=>$decision,'encrypted_reference'=>Crypt::encryptString('Тестовый акт'),
            'subject_fingerprint'=>str_repeat('a',64),'decided_at'=>now()]);
    }

    private function createProviderSession(RegistryRecord $record, User $actor, string $provider='webrtc'): object
    {
        $url='https://telemost.yandex.ru/j/1234567890';
        $id=DB::table('telemedicine_provider_sessions')->insertGetId(['public_id'=>(string)Str::uuid(),
            'registry_record_id'=>$record->id,'patient_id'=>$record->patient_id,'clinic_id'=>$record->clinic_id,
            'doctor_id'=>$record->doctor_id,'provider'=>$provider,'mode'=>$provider==='webrtc'?'self_hosted':'manual',
            'status'=>'ready','preparation_started_epoch'=>time(),'created_by_user_id'=>$actor->id,
            'room_id'=>$provider==='webrtc'?'visit_'.bin2hex(random_bytes(24)):null,
            'webrtc_url'=>$provider==='webrtc'?'https://video.example.test/call':null,
            'join_url_ciphertext'=>$provider==='telemost'?Crypt::encryptString($url):null,
            'join_url_hash'=>$provider==='telemost'?TelemedicineProviderTransport::telemostUrlHash($url):null,
            'prepared_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        return DB::table('telemedicine_provider_sessions')->where('id',$id)->first();
    }

    private function start(RegistryRecord $record): int
    {
        return ClinicAppointmentTime::startInstant($record)->getTimestamp();
    }

    private function gate(RegistryRecord $record, ?string $room, ?int $start, bool $allowed): void
    {
        $data=['audience'=>'telemedicine-journal-v1','registry_record_id'=>(int)$record->id,'room'=>$room,'appointment_start'=>$start];
        $stamp=(string)time();
        $signature=hash_hmac('sha256','telemedicine-journal-v1'."\n".$stamp.'.'.json_encode($data),config('medical_visit_audit.secret'));
        $this->app['auth']->guard('web')->logout();
        $this->postJson(route('internal.telemedicine.journal.authorize'),$data,[
            'X-Telemedicine-Timestamp'=>$stamp,'X-Telemedicine-Signature'=>$signature])
            ->assertOk()->assertJsonPath('allowed',$allowed);
    }

    private function assertDenied(callable $action, string $reason): void
    {
        try { $action(); $this->fail('Подключение должно быть запрещено.'); }
        catch (ValidationException $error) { $this->assertSame([$reason],$error->errors()['telemedicine']); }
    }

    public function test_booking_hold_does_not_close_existing_video_but_clinical_hold_blocks_all_join_paths(): void
    {
        [$actor,$doctor,,$patient,$record,$patientUser]=$this->fixture();
        $session=$this->createProviderSession($record,$actor);
        $service=app(TelemedicineProviderSessionService::class);
        $this->event('doctor',$doctor->id,'hold',RegistrationBookingHolds::TABLE);
        $this->assertStringStartsWith('https://video.example.test/call#token=',$service->doctorJoin($actor,$patient,$record->id));
        $this->assertStringStartsWith('https://video.example.test/call#token=',$service->patientJoin($session->public_id,$this->start($record)));
        $this->gate($record,$session->room_id,$this->start($record),true);
        $this->event('doctor',$doctor->id);
        $this->assertDenied(fn()=> $service->doctorJoin($actor,$patient,$record->id),LegacyTelemedicineClinicalAccess::UNAVAILABLE);
        $this->assertDenied(fn()=> $service->patientJoin($session->public_id,$this->start($record)),LegacyTelemedicineClinicalAccess::UNAVAILABLE);
        $context=$service->staffContext($actor,$patient,$record->id);
        $this->assertFalse($context['can_doctor_join']);
        $this->assertNull($context['patient_invitation_url']);
        $this->assertNull($context['patient_short_url']);
        $this->gate($record,$session->room_id,$this->start($record),false);
        foreach (['show','join'] as $action) {
            $url=URL::temporarySignedRoute('telemedicine.invitation.'.$action,now()->addMinutes(10),['meeting'=>$session->public_id,'start'=>$this->start($record)]);
            $response=$action==='show'?$this->get($url):$this->post($url);
            $response->assertStatus(410);
            $this->assertStringContainsString('no-store',(string)$response->headers->get('Cache-Control'));
        }
        $this->actingAs($patientUser)->postJson(route('patients.telemedicine.join',$record->id))->assertUnprocessable();
        $this->assertDatabaseHas('telemedicine_provider_sessions',['id'=>$session->id,'status'=>'ready']);
        $this->assertDatabaseHas('registry_records',['id'=>$record->id,'deleted_at'=>null]);
    }

    public function test_organization_hold_blocks_only_its_legacy_sessions_and_release_cannot_revive_old_room(): void
    {
        $organization=DB::table('medical_organizations')->insertGetId(['organization_type'=>'legal_entity',
            'name'=>'Тестовая организация','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        [$actor,,$clinic,,$record]=$this->fixture($organization);
        [$otherActor,,,,$other]=$this->fixture();
        $session=$this->createProviderSession($record,$actor);$otherSession=$this->createProviderSession($other,$otherActor);
        $this->gate($record,$session->room_id,$this->start($record),true);
        $this->event('organization',$organization);
        $this->gate($record,$session->room_id,$this->start($record),false);
        $this->gate($other,$otherSession->room_id,$this->start($other),true);
        $this->event('organization',$organization,'release');
        $this->gate($record,$session->room_id,$this->start($record),false);
        $this->assertDenied(fn()=>app(TelemedicineProviderSessionService::class)->patientJoin($session->public_id,$this->start($record)),LegacyTelemedicineClinicalAccess::OLD_ROOM);
    }

    public function test_unmanaged_signaling_fallback_cannot_bypass_hold_or_revive_after_release(): void
    {
        [,$doctor,,,$record]=$this->fixture();
        $this->gate($record,null,null,true);
        $this->event('doctor',$doctor->id);
        $this->gate($record,null,null,false);
        $this->event('doctor',$doctor->id,'release');
        $this->gate($record,null,null,false);
        $this->assertDatabaseCount('telemedicine_provider_sessions',0);
    }

    public function test_preparation_requires_current_permissions_and_new_snapshot_is_revoked_by_next_decision(): void
    {
        [$actor,$doctor,,$patient,$record]=$this->fixture();
        $service=app(TelemedicineProviderSessionService::class);
        $this->event('doctor',$doctor->id);
        $this->assertDenied(fn()=> $service->prepare($actor,$patient,$record->id,null),LegacyTelemedicineClinicalAccess::UNAVAILABLE);
        $this->assertDatabaseCount('telemedicine_provider_sessions',0);
        $this->event('doctor',$doctor->id,'release');
        $service->prepare($actor,$patient,$record->id,null);
        $session=DB::table('telemedicine_provider_sessions')->where('registry_record_id',$record->id)->first();
        $this->assertNotNull($session);
        $this->assertSame(LegacyTelemedicineClinicalAccess::currentSnapshot($record),$session->clinical_hold_revision);
        $this->gate($record,$session->room_id,$this->start($record),true);
        $this->event('doctor',$doctor->id);
        $this->event('doctor',$doctor->id,'release');
        $this->gate($record,$session->room_id,$this->start($record),false);
        $this->assertDenied(fn()=> $service->prepare($actor,$patient,$record->id,null),LegacyTelemedicineClinicalAccess::OLD_ROOM);
        $this->assertDatabaseCount('telemedicine_provider_sessions',1);
    }

    public function test_telemost_platform_redirect_and_reminders_are_blocked_without_deleting_session(): void
    {
        [$actor,$doctor,,$patient,$record]=$this->fixture();
        $session=$this->createProviderSession($record,$actor,'telemost');
        $service=app(TelemedicineProviderSessionService::class);
        $this->assertSame('https://telemost.yandex.ru/j/1234567890',$service->patientJoin($session->public_id,$this->start($record)));
        $reminders=app(TelemedicineSessionReminderService::class);
        $this->assertSame(1,$reminders->run(true)['doctor_notices']);
        $this->event('doctor',$doctor->id);
        $this->assertDenied(fn()=> $service->patientJoin($session->public_id,$this->start($record)),LegacyTelemedicineClinicalAccess::UNAVAILABLE);
        $stats=$reminders->run(true);
        $this->assertSame(0,$stats['doctor_notices']);
        $this->assertSame(0,$stats['patient_sms']);
        $this->assertSame(0,$stats['doctor_sms']);
        $this->assertSame(0,$stats['errors']);
        $this->assertDatabaseHas('telemedicine_provider_sessions',['id'=>$session->id,'status'=>'ready']);
    }
}
