<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\PatientLinkRequestResource;
use App\Filament\Resources\PatientLinkRequestResource\Pages\ListPatientLinkRequests;
use App\Mail\PatientLinkVerificationMail;
use App\Models\Banned;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PatientLinkRequest;
use App\Models\RegistrationRequest;
use App\Models\Rule;
use App\Models\User;
use App\Services\PatientLinkingService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class PatientLinkingServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Mail::fake();
        Notification::fake();
    }

    private function identityService(): PatientLinkingService
    {
        return app(PatientLinkingService::class);
    }

    private function makeIdentityAccount(bool $verified = true, string ...$roles): User
    {
        $account = User::factory()->create(['email_verified_at' => $verified ? now() : null]);
        foreach ($roles as $role) {
            $account->assignRole(Role::findOrCreate($role, 'web'));
        }
        return $account;
    }

    private function identityPayload(array $overrides = []): array
    {
        return array_replace([
            'surname' => 'Linktest', 'name' => 'Patient', 'birth_at' => '1990-01-01',
            'gender' => 'M', 'snils' => '11223344595', 'email' => 'submitted@example.test',
        ], $overrides);
    }

    private function makeIdentityChart(array $overrides = [], ?int $doctorId = null): Patient
    {
        $doctorId ??= (int) Doctor::factory()->create(['clinic_id' => null])->id;
        $id = DB::table('patients')->insertGetId(array_replace([
            'surname' => 'Linktest', 'name' => 'Patient', 'birth_at' => '1990-01-01',
            'gender' => 'M', 'snils' => '11223344595', 'email' => 'chart-contact@example.test',
            'phone' => null, 'clinic_id' => null, 'doctor_id' => $doctorId, 'user_id' => null,
            'created_at' => now(), 'updated_at' => now(),
        ], $overrides));
        return Patient::query()->without('doctor')->findOrFail($id);
    }

    private function knownIdentityCode(PatientLinkRequest $request, string $code = '000000'): void
    {
        // Deterministic test-only challenge after asserting issuance and recipient. Never used by production code.
        $this->assertSame(PatientLinkRequest::STATUS_PENDING_EMAIL, $request->status);
        $this->assertNotNull($request->verification_code_hash);
        $request->forceFill(['verification_code_hash' => Hash::make($code)])->save();
    }

    private function assertIdentityForbidden(callable $call): void
    {
        try {
            $call();
            $this->fail('Expected HTTP 403.');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
    }

    private function assertManualIdentity(PatientLinkRequest $request, ?Patient $patient = null): void
    {
        $request->refresh();
        $this->assertSame(PatientLinkRequest::STATUS_PENDING_REVIEW, $request->status);
        $this->assertNull($request->verification_code_hash);
        $this->assertNull($request->verification_expires_at);
        if ($patient) $this->assertNull($patient->fresh()->user_id);
    }

    private function banIdentityAccount(User $account): void
    {
        $rule = Rule::query()->create(['point' => 'Identity test', 'text' => 'Test account restriction']);
        $admin = $this->makeIdentityAccount(true, 'admins');
        Banned::query()->create([
            'user_id' => $account->id, 'admin_id' => $admin->id, 'rule_id' => $rule->id,
            'from' => now()->subMinute(), 'to' => null,
        ]);
    }

    private function makeIdentityDocument(Patient $patient, bool $active): void
    {
        DB::table('patient_identity_documents')->insert([
            'patient_id' => $patient->id, 'document_type' => 'passport_rf', 'series' => '1234',
            'number' => '123456', 'is_active' => $active, 'is_primary' => $active,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function passportIdentityPayload(): array
    {
        return $this->identityPayload([
            'snils' => null, 'document_type' => 'passport_rf', 'document_series' => '1234',
            'document_number' => '123456', 'document_issued_by' => 'Synthetic test',
            'document_issued_at' => '2010-01-01',
        ]);
    }

    public function test_public_registration_verified_account_links_only_existing_chart_without_creating_affiliations(): void
    {
        config(['registration.recaptcha_secret'=>'fake','registration.recaptcha_hostname'=>'','registration.recaptcha_action'=>'']);
        Http::fake(['https://www.google.com/recaptcha/api/siteverify' => Http::response(['success'=>true])]);
        Role::findOrCreate('patients', 'web');
        $chart = $this->makeIdentityChart();
        $before = (array) DB::table('patients')->where('id', $chart->id)->first();
        $this->post(route('actions.register'), [
            'request_type'=>'patient','login'=>'identity-flow','email'=>'identity-flow@example.test',
            'password'=>'TestPassword-123','password_confirmation'=>'TestPassword-123',
            'accept_privacy'=>'1','g-recaptcha-response'=>'test-token',
        ])->assertRedirect(route('main.index'))->assertSessionHasNoErrors();
        $account = User::query()->where('email','identity-flow@example.test')->firstOrFail();
        $this->assertFalse(PatientLinkingService::canUseIdentity($account));
        $this->assertDatabaseMissing('patients', ['user_id'=>$account->id]);
        $signed = URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), [
            'id'=>$account->id,'hash'=>sha1($account->email),
        ]);
        $this->actingAs($account)->get($signed)->assertRedirect(route('registration.status'));
        $this->assertTrue(PatientLinkingService::canUseIdentity($account->fresh()));
        $this->actingAs($account->fresh())->post(route('patients.identity.submit'), $this->identityPayload([
            'phone'=>'+70000000000', 'snils'=>'112-233-445 95',
        ]))->assertRedirect(route('patients.profile.index',['tab'=>'identity']))->assertSessionHasNoErrors();
        $request = PatientLinkRequest::query()->where('user_id',$account->id)->firstOrFail();
        $this->assertSame((int)$chart->id, (int)$request->patient_id);
        $this->assertSame('chart-contact@example.test', $request->verification_email);
        Mail::assertSent(PatientLinkVerificationMail::class, fn ($mail) => $mail->hasTo('chart-contact@example.test'));
        Mail::assertNotSent(PatientLinkVerificationMail::class, fn ($mail) => $mail->hasTo('submitted@example.test') || $mail->hasTo($account->email));
        $this->assertStringNotContainsString('11223344595', (string)DB::table('patient_link_requests')->where('id',$request->id)->value('payload'));
        $this->assertNull($chart->fresh()->user_id);
        $this->knownIdentityCode($request);
        $this->post(route('patients.identity.verify'), ['request_id'=>$request->id,'code'=>'000000'])
            ->assertRedirect(route('patients.profile.index',['tab'=>'identity']))->assertSessionHasNoErrors();
        $this->assertSame(PatientLinkRequest::STATUS_APPROVED, $request->fresh()->status);
        $this->assertNotNull($request->fresh()->verified_at);
        $this->assertNull($request->fresh()->verification_code_hash);
        $after = (array)DB::table('patients')->where('id',$chart->id)->first();
        $this->assertSame((int)$account->id, (int)$after['user_id']);
        unset($before['user_id'],$after['user_id'],$before['updated_at'],$after['updated_at']);
        $this->assertSame($before, $after);
        $this->assertDatabaseMissing('patient_clinics',['patient_id'=>$chart->id]);
        $this->assertDatabaseMissing('private_practice_patients',['patient_id'=>$chart->id]);
        $this->assertDatabaseMissing('patient_identity_documents',['patient_id'=>$chart->id]);
    }

    public function test_ineligible_accounts_cannot_submit_or_verify_even_via_direct_service(): void
    {
        $pending = $this->makeIdentityAccount(true,'patients');
        RegistrationRequest::query()->create(['user_id'=>$pending->id,'request_type'=>'patient','status'=>'pending','payload'=>[],'submitted_at'=>now()]);
        $banned = $this->makeIdentityAccount(true,'patients');
        $this->banIdentityAccount($banned);
        foreach ([$this->makeIdentityAccount(false,'patients'),$this->makeIdentityAccount(true,'patients','admins'),
                  $this->makeIdentityAccount(true,'doctors'),$pending,$banned] as $account) {
            $this->assertFalse(PatientLinkingService::canUseIdentity($account));
            $this->assertIdentityForbidden(fn () => $this->identityService()->submit($account,$this->identityPayload()));
            $this->assertIdentityForbidden(fn () => $this->identityService()->verify($account,999999,'000000'));
        }
        $this->assertDatabaseCount('patient_link_requests',0);
        Mail::assertNothingSent();
    }

    public function test_legacy_unverified_patient_cannot_submit_identity_over_http(): void
    {
        $account = $this->makeIdentityAccount(false,'patients');
        $this->actingAs($account)->postJson(route('patients.identity.submit'),$this->identityPayload())->assertForbidden();
        $this->assertDatabaseCount('patient_link_requests',0);
        Mail::assertNothingSent();
    }

    public function test_mismatching_identity_and_oms_only_match_do_not_send_code(): void
    {
        $chart = $this->makeIdentityChart(['snils'=>null,'oms'=>'1234567890123456']);
        $account = $this->makeIdentityAccount(true,'patients');
        $request = $this->identityService()->submit($account,$this->identityPayload(['birth_at'=>'1991-01-01','oms'=>'1234567890123456']));
        $this->assertNull($request->patient_id);
        $this->assertManualIdentity($request,$chart);
        $request = $this->identityService()->submit($account,$this->identityPayload(['oms'=>'1234567890123456']));
        $this->assertManualIdentity($request,$chart);
        Mail::assertNothingSent();
    }

    public function test_minor_and_inactive_document_never_receive_automatic_identity_code(): void
    {
        $minor = $this->makeIdentityChart(['birth_at'=>today()->subYears(10)->toDateString()]);
        $account = $this->makeIdentityAccount(true,'patients');
        $request = $this->identityService()->submit($account,$this->identityPayload(['birth_at'=>today()->subYears(10)->toDateString()]));
        $this->assertManualIdentity($request,$minor);
        $adult = $this->makeIdentityChart(['snils'=>null]);
        $this->makeIdentityDocument($adult,false);
        $request = $this->identityService()->submit($account,$this->passportIdentityPayload());
        $this->assertManualIdentity($request,$adult);
        Mail::assertNothingSent();
    }

    public function test_active_document_match_can_link_and_does_not_replace_document(): void
    {
        $chart = $this->makeIdentityChart(['snils'=>null]);
        $this->makeIdentityDocument($chart,true);
        $before = (array)DB::table('patient_identity_documents')->where('patient_id',$chart->id)->first();
        $account = $this->makeIdentityAccount(true,'patients');
        $request = $this->identityService()->submit($account,$this->passportIdentityPayload());
        $this->knownIdentityCode($request);
        $this->assertSame('linked',$this->identityService()->verify($account,$request->id,'000000'));
        $this->assertSame($before,(array)DB::table('patient_identity_documents')->where('patient_id',$chart->id)->first());
        $this->assertDatabaseHas('patients',['id'=>$chart->id,'user_id'=>$account->id]);
    }

    public function test_duplicate_document_after_code_issuance_blocks_linkage(): void
    {
        $chart = $this->makeIdentityChart(['snils'=>null]);
        $this->makeIdentityDocument($chart,true);
        $account = $this->makeIdentityAccount(true,'patients');
        $request = $this->identityService()->submit($account,$this->passportIdentityPayload());
        $this->knownIdentityCode($request);
        $duplicate = $this->makeIdentityChart(['snils'=>null],(int)$chart->doctor_id);
        $this->makeIdentityDocument($duplicate,true);
        $this->assertSame('manual',$this->identityService()->verify($account,$request->id,'000000'));
        $this->assertManualIdentity($request,$chart);
        $this->assertNull($duplicate->fresh()->user_id);
    }

    public function test_truncated_candidate_search_cannot_prove_unique_match(): void
    {
        $chart = $this->makeIdentityChart(['oms'=>'1234567890123456']);
        // These raw candidates match OMS and names but conflict on SNILS. A capped search must not auto-link.
        for ($i=1;$i<=49;$i++) {
            $this->makeIdentityChart(['oms'=>'1234567890123456','snils'=>sprintf('900000%05d',$i)],(int)$chart->doctor_id);
        }
        $account = $this->makeIdentityAccount(true,'patients');
        $request = $this->identityService()->submit($account,$this->identityPayload(['oms'=>'1234567890123456']));
        $this->assertNull($request->patient_id);
        $this->assertManualIdentity($request,$chart);
        Mail::assertNothingSent();
    }

    public function test_changed_chart_email_invalidates_previously_issued_code(): void
    {
        $chart = $this->makeIdentityChart();
        $account = $this->makeIdentityAccount(true,'patients');
        $request = $this->identityService()->submit($account,$this->identityPayload());
        $this->knownIdentityCode($request);
        DB::table('patients')->where('id',$chart->id)->update(['email'=>'changed@example.test']);
        $this->assertSame('manual',$this->identityService()->verify($account,$request->id,'000000'));
        $this->assertManualIdentity($request,$chart);
        $this->assertNull($request->fresh()->verification_email);
    }

    public function test_changed_identity_invalidates_previously_issued_code(): void
    {
        $chart = $this->makeIdentityChart();
        $account = $this->makeIdentityAccount(true,'patients');
        $request = $this->identityService()->submit($account,$this->identityPayload());
        $this->knownIdentityCode($request);
        DB::table('patients')->where('id',$chart->id)->update(['birth_at'=>'1991-01-01']);
        $this->assertSame('manual',$this->identityService()->verify($account,$request->id,'000000'));
        $this->assertManualIdentity($request,$chart);
    }

    public function test_code_is_bound_to_account_and_cannot_replace_existing_owner(): void
    {
        $chart = $this->makeIdentityChart();
        $account = $this->makeIdentityAccount(true,'patients');
        $other = $this->makeIdentityAccount(true,'patients');
        $request = $this->identityService()->submit($account,$this->identityPayload());
        $this->knownIdentityCode($request);
        try {
            $this->identityService()->verify($other,$request->id,'000000');
            $this->fail('Expected request ownership restriction');
        } catch (ModelNotFoundException $error) {
            $this->assertSame(PatientLinkRequest::class,$error->getModel());
        }
        DB::table('patients')->where('id',$chart->id)->update(['user_id'=>$other->id]);
        $this->assertSame('manual',$this->identityService()->verify($account,$request->id,'000000'));
        $this->assertManualIdentity($request);
        $this->assertDatabaseHas('patients',['id'=>$chart->id,'user_id'=>$other->id]);
    }

    public function test_expired_code_and_attempt_limit_clear_challenge_without_linking(): void
    {
        $chart = $this->makeIdentityChart();
        $account = $this->makeIdentityAccount(true,'patients');
        $request = $this->identityService()->submit($account,$this->identityPayload());
        $this->knownIdentityCode($request);
        $request->forceFill(['verification_expires_at'=>now()->subSecond()])->save();
        $this->assertSame('manual',$this->identityService()->verify($account,$request->id,'000000'));
        $this->assertManualIdentity($request,$chart);
        $request = $this->identityService()->submit($account,$this->identityPayload());
        $this->knownIdentityCode($request);
        for ($i=1;$i<=5;$i++) {
            $this->assertSame($i===5?'manual':'invalid',$this->identityService()->verify($account,$request->id,'000001'));
        }
        $this->assertSame(5,(int)$request->fresh()->verification_attempts);
        $this->assertManualIdentity($request,$chart);
        $this->assertSame('manual',$this->identityService()->verify($account,$request->id,'000000'));
        $this->assertNull($chart->fresh()->user_id);
    }

    public function test_resubmission_replaces_old_code_and_replay_cannot_link_again(): void
    {
        $chart = $this->makeIdentityChart();
        $account = $this->makeIdentityAccount(true,'patients');
        $request = $this->identityService()->submit($account,$this->identityPayload());
        $this->knownIdentityCode($request);
        $new = $this->identityService()->submit($account,$this->identityPayload());
        $this->assertSame((int)$request->id,(int)$new->id);
        $this->assertDatabaseCount('patient_link_requests',1);
        // Generated codes are in [100000, 999999], so the old deterministic 000000 cannot recur.
        $this->assertSame('invalid',$this->identityService()->verify($account,$new->id,'000000'));
        $this->knownIdentityCode($new,'000001');
        $this->assertSame('linked',$this->identityService()->verify($account,$new->id,'000001'));
        $this->assertSame('manual',$this->identityService()->verify($account,$new->id,'000001'));
        $this->assertDatabaseHas('patients',['id'=>$chart->id,'user_id'=>$account->id]);
        $this->assertSame(PatientLinkRequest::STATUS_APPROVED,$new->fresh()->status);
    }

    public function test_account_that_acquired_another_chart_cannot_link_a_second_chart(): void
    {
        $chart = $this->makeIdentityChart();
        $account = $this->makeIdentityAccount(true,'patients');
        $request = $this->identityService()->submit($account,$this->identityPayload());
        $this->knownIdentityCode($request);
        $other = $this->makeIdentityChart(['surname'=>'Other','snils'=>null,'user_id'=>$account->id],(int)$chart->doctor_id);
        $this->assertSame('manual',$this->identityService()->verify($account,$request->id,'000000'));
        $this->assertManualIdentity($request,$chart);
        $this->assertDatabaseHas('patients',['id'=>$other->id,'user_id'=>$account->id]);
        $this->assertSame(1,DB::table('patients')->where('user_id',$account->id)->count());
    }

    public function test_account_blocked_after_code_issuance_cannot_complete_linkage(): void
    {
        $chart = $this->makeIdentityChart();
        $account = $this->makeIdentityAccount(true,'patients');
        $request = $this->identityService()->submit($account,$this->identityPayload());
        $this->knownIdentityCode($request);
        $this->banIdentityAccount($account);
        $this->assertIdentityForbidden(fn () => $this->identityService()->verify($account,$request->id,'000000'));
        $this->assertNull($chart->fresh()->user_id);
        $this->assertSame(PatientLinkRequest::STATUS_PENDING_EMAIL,$request->fresh()->status);
    }

    public function test_legacy_global_review_denies_every_actor_and_old_page_hydration(): void
    {
        $chart = $this->makeIdentityChart(['email'=>null]);
        $account = $this->makeIdentityAccount(true,'patients');
        $request = $this->identityService()->submit($account,$this->identityPayload());
        $permission = Permission::findOrCreate('adminpanel_see','web');
        $admin = $this->makeIdentityAccount(true,'admins','clinic_admin','doctors');
        $admin->givePermissionTo($permission);
        $delegated = $this->makeIdentityAccount();
        $delegated->givePermissionTo($permission);
        foreach ([$admin,$delegated,$this->makeIdentityAccount(true,'clinic_admin'),$this->makeIdentityAccount(true,'doctors')] as $actor) {
            $this->actingAs($actor);
            $this->assertFalse(PatientLinkRequestResource::canViewAny());
            $this->assertFalse(PatientLinkRequestResource::canView($request));
            $this->assertFalse(PatientLinkRequestResource::getEloquentQuery()->exists());
            $this->assertIdentityForbidden(fn () => $this->identityService()->approveManually($request,$chart,$actor,true));
            $this->assertIdentityForbidden(fn () => $this->identityService()->rejectManually($request,$actor,'Synthetic reason'));
            $this->assertIdentityForbidden(fn () => $this->identityService()->approveForDoctor($request,$actor));
            $this->assertIdentityForbidden(fn () => $this->identityService()->rejectForDoctor($request,$actor,'Synthetic reason'));
            $this->assertIdentityForbidden(fn () => (new ListPatientLinkRequests())->mount());
            $this->assertIdentityForbidden(fn () => (new ListPatientLinkRequests())->hydrate());
        }
        $this->actingAs($admin,'web')->get('/admin/patient-link-requests')->assertForbidden();
        $this->actingAs($delegated,'web')->get('/admin/patient-link-requests')->assertForbidden();
        $this->assertManualIdentity($request,$chart);
    }
}
