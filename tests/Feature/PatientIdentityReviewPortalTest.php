<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PatientLinkRequest;
use App\Models\PatientProfileChangeRequest;
use App\Models\RegistrationRequest;
use App\Models\User;
use App\Services\PatientIdentityReviewAccess;
use App\Services\PatientLinkingService;
use App\Services\PatientProfileChangeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class PatientIdentityReviewPortalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['patient_identity_review.enabled' => true, 'app.debug' => false]);
        Mail::fake();
    }

    private function accountForReview(string ...$roles): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        foreach ($roles as $role) $user->assignRole(Role::findOrCreate($role, 'web'));
        return $user;
    }

    private function clinicForReview(): Clinic
    {
        return Clinic::query()->create(['name' => 'Synthetic review site', 'address' => 'Synthetic address',
            'clinic_type' => 'outpatient', 'registration_status' => 'active', 'timezone' => 'UTC']);
    }

    private function directReviewPermission(User $user): void
    {
        $user->givePermissionTo(Permission::findOrCreate(PatientIdentityReviewAccess::PERMISSION, 'web'));
    }

    private function grantReviewScope(User $user, Clinic $clinic, string $target = 'administration'): void
    {
        $this->directReviewPermission($user);
        // Explicitly seed a historical grant; negative tests can still seed invalid staff combinations.
        $admin = $this->accountForReview('admins');
        DB::table('patient_identity_review_grant_events')->insert(['subject_user_id'=>$user->id,
            'actor_user_id'=>$admin->id,'clinic_id'=>$clinic->id,'target'=>$target,
            'action'=>'grant','reason_code'=>'appointment','occurred_at'=>now()]);
    }

    private function clinicReviewer(Clinic $clinic, bool $grant = true, string ...$additionalRoles): User
    {
        $user = $this->accountForReview('clinic_admin', ...$additionalRoles);
        DB::table('clinic_user_memberships')->insert(['clinic_id' => $clinic->id, 'user_id' => $user->id,
            'role' => 'clinic_admin', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        if ($grant) $this->grantReviewScope($user, $clinic);
        return $user;
    }

    private function reviewFixture(bool $linked = true): array
    {
        $owner = $this->accountForReview('patients');
        $clinic = $this->clinicForReview();
        $doctorUser = $this->accountForReview('doctors');
        $doctor = Doctor::factory()->create(['user_id' => $doctorUser->id, 'clinic_id' => $clinic->id,
            'registration_status' => null, 'appointment_timezone' => 'UTC']);
        DB::table('clinic_doctors')->updateOrInsert(['clinic_id' => $clinic->id, 'doctor_id' => $doctor->id], [
            'status' => 'active', 'is_primary' => true, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = DB::table('patients')->insertGetId([
            'surname' => 'Scopedtest', 'name' => 'Patient', 'birth_at' => '1990-01-01', 'gender' => 'M',
            'snils' => '11223344595', 'email' => $linked ? 'old@example.test' : null, 'phone' => '+70000000001',
            'clinic_id' => $clinic->id, 'doctor_id' => $doctor->id, 'user_id' => $linked ? $owner->id : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('patient_clinics')->updateOrInsert(['patient_id' => $id, 'clinic_id' => $clinic->id], [
            'doctor_id' => $doctor->id, 'is_active' => true, 'is_primary' => true, 'attached_at' => now(),
            'detached_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return [$owner, Patient::query()->without('doctor')->findOrFail($id), $clinic, $doctor, $doctorUser];
    }

    private function profileReviewService(): PatientProfileChangeService
    {
        return app(PatientProfileChangeService::class);
    }

    private function linkingReviewService(): PatientLinkingService
    {
        return app(PatientLinkingService::class);
    }

    private function submitContactReview(User $owner, Patient $patient, Clinic $clinic, array $fields = []): PatientProfileChangeRequest
    {
        return $this->profileReviewService()->submit($owner, $patient, array_replace([
            'review_target' => 'administration', 'review_clinic_id' => $clinic->id,
            'phone' => '+70000000002', 'reason' => 'Synthetic correction',
        ], $fields));
    }

    private function manualPayloadForReview(): array
    {
        return ['surname' => 'Scopedtest', 'name' => 'Patient', 'birth_at' => '1990-01-01',
            'gender' => 'M', 'snils' => '11223344595', 'email' => 'submitted@example.test', 'phone' => '+70000000003'];
    }

    private function statusDenied(int $status, callable $call): void
    {
        try {
            $call();
            $this->fail('Expected HTTP '.$status);
        } catch (HttpExceptionInterface $error) {
            $this->assertSame($status, $error->getStatusCode());
        }
    }

    private function registerReviewDoctor(Clinic $clinic, Doctor $doctor, User $user): void
    {
        $organization = DB::table('medical_organizations')->insertGetId(['organization_type' => 'legal_entity',
            'name' => 'Synthetic licensed organization', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $clinic->forceFill(['medical_organization_id' => $organization])->save();
        $license = DB::table('medical_organization_licenses')->insertGetId(['medical_organization_id' => $organization,
            'license_number' => 'SYNTHETIC-IDENTITY-TEST', 'status' => 'active', 'verified_at' => now(),
            'issued_at' => today()->subYear()->toDateString(), 'valid_until' => today()->addYear()->toDateString(),
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('medical_organization_license_clinics')->insert(['medical_organization_id' => $organization,
            'medical_organization_license_id' => $license, 'clinic_id' => $clinic->id, 'activity_address' => $clinic->address,
            'created_at' => now(), 'updated_at' => now()]);
        $doctor->forceFill(['registration_status' => 'approved', 'accreditation_status' => 'verified',
            'accreditation_valid_until' => today()->addYear()->toDateString()])->save();
        RegistrationRequest::query()->create(['user_id' => $user->id, 'request_type' => 'doctor',
            'clinic_id' => $clinic->id, 'status' => 'approved', 'payload' => ['activation' => ['doctor_id' => $doctor->id]],
            'submitted_at' => now()]);
        $this->grantReviewScope($user, $clinic, 'doctor');
    }

    private function scopeForm(Clinic $clinic, int $requestId): array
    {
        return ['clinic_id' => $clinic->id, 'target' => 'administration', 'request_id' => $requestId];
    }

    public function test_portal_is_disabled_and_legacy_review_remains_closed(): void
    {
        [$owner, $patient, $clinic] = $this->reviewFixture();
        $reviewer = $this->clinicReviewer($clinic);
        config(['patient_identity_review.enabled' => false]);
        $this->actingAs($owner)->get(route('patients.identity-review.index'))->assertNotFound();
        $this->actingAs($reviewer)->get(route('registration.identity-review.index'))->assertNotFound();
        $this->post(route('registration.identity-review.profile-preview'), $this->scopeForm($clinic, 123))->assertNotFound();
        $this->assertDatabaseHas('patients', ['id' => $patient->id, 'user_id' => $owner->id]);
    }

    public function test_only_direct_permission_and_live_membership_open_staff_portal(): void
    {
        $clinic = $this->clinicForReview();
        $user = $this->clinicReviewer($clinic, false);
        Role::findByName('clinic_admin', 'web')->givePermissionTo(Permission::findOrCreate(PatientIdentityReviewAccess::PERMISSION, 'web'));
        $this->actingAs($user)->get(route('registration.identity-review.index'))->assertForbidden();
        $this->directReviewPermission($user);
        $this->actingAs($user->fresh())->get(route('registration.identity-review.index'))->assertForbidden();
        $this->grantReviewScope($user, $clinic);
        $this->actingAs($user->fresh())->get(route('registration.identity-review.index'))->assertOk()->assertSee('Локальная проверка личности');
        DB::table('clinic_user_memberships')->where('clinic_id', $clinic->id)->where('user_id', $user->id)->update(['status' => 'suspended']);
        $this->get(route('registration.identity-review.index'))->assertForbidden();
        $dual = $this->clinicReviewer($clinic, true, 'admins');
        $this->actingAs($dual)->get(route('registration.identity-review.index'))->assertForbidden();
    }

    public function test_patient_page_and_code_are_owned_and_do_not_disclose_the_matching_card(): void
    {
        [$owner, $patient, $clinic] = $this->reviewFixture(false);
        $link = $this->linkingReviewService()->submit($owner, $this->manualPayloadForReview());
        $other = $this->accountForReview('patients');
        $form = $this->scopeForm($clinic, $link->id);
        $this->actingAs($other)->post(route('patients.identity-review.start'), $form)->assertNotFound();
        $this->post(route('patients.identity-review.withdraw-link'), ['request_id' => $link->id, 'checked' => 1])->assertNotFound();
        $page = $this->actingAs($owner)->get(route('patients.identity-review.index'))->assertOk()->assertSee('Заявка №'.$link->id);
        $page->assertDontSee('11223344595')->assertDontSee('Scopedtest Patient');
        $result = $this->post(route('patients.identity-review.start'), $form)->assertOk()->assertViewIs('registration.identity-review.code');
        $code = $result->viewData('code');
        $this->assertMatchesRegularExpression('/^[A-F0-9]{24}$/D', $code);
        $this->assertStringContainsString('no-store', $result->headers->get('Cache-Control'));
        $result->assertHeader('Referrer-Policy', 'no-referrer')->assertDontSee('Scopedtest Patient')->assertDontSee('11223344595');
        $this->assertStringNotContainsString($code, json_encode(session()->all()));
        $this->assertDatabaseHas('patients', ['id' => $patient->id, 'user_id' => null]);
    }

    public function test_in_person_link_http_preview_and_decision_are_scoped_and_do_not_flash_identifiers(): void
    {
        [$owner, $patient, $clinic] = $this->reviewFixture(false);
        $reviewer = $this->clinicReviewer($clinic);
        $otherClinic = $this->clinicForReview();
        $foreign = $this->clinicReviewer($otherClinic);
        $link = $this->linkingReviewService()->submit($owner, $this->manualPayloadForReview());
        $code = $this->linkingReviewService()->startScopedReview($owner, $link->id, $clinic->id, 'administration');
        $form = $this->scopeForm($clinic, $link->id) + ['code' => $code];
        $this->actingAs($foreign)->post(route('registration.identity-review.link-preview'), $this->scopeForm($otherClinic, $link->id) + ['code' => $code])->assertNotFound();
        $this->actingAs($reviewer)->post(route('registration.identity-review.link-preview', ['code' => $code]), $form)->assertStatus(422);
        $page = $this->post(route('registration.identity-review.link-preview'), $form)->assertOk()->assertSee('Scopedtest Patient')->assertDontSee('11223344595');
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $version = $page->viewData('preview')['version'];
        $decision = $form + ['version' => $version, 'decision' => 'approve', 'identifier' => ['kind' => 'snils', 'number' => '11223344595']];
        $this->post(route('registration.identity-review.link-decide'), $decision)->assertStatus(422);
        $this->assertStringNotContainsString('11223344595', json_encode(session()->all()));
        $this->post(route('registration.identity-review.link-decide'), $decision + ['checked' => '1'])->assertRedirect();
        $this->assertDatabaseHas('patients', ['id' => $patient->id, 'user_id' => $owner->id]);
        $this->assertSame('approved', $link->fresh()->status);
        $this->assertDatabaseHas('patient_profile_events', ['patient_id' => $patient->id, 'actor_user_id' => $reviewer->id, 'event_type' => 'identity_link_approved']);
        $this->post(route('registration.identity-review.link-preview'), $form)->assertNotFound();
    }

    public function test_withdraw_link_invalidates_existing_code_and_allows_new_request(): void
    {
        [$owner, $patient, $clinic] = $this->reviewFixture(false);
        $reviewer = $this->clinicReviewer($clinic);
        $link = $this->linkingReviewService()->submit($owner, $this->manualPayloadForReview());
        $code = $this->linkingReviewService()->startScopedReview($owner, $link->id, $clinic->id, 'administration');
        $form = $this->scopeForm($clinic, $link->id) + ['code' => $code];
        $page = $this->actingAs($reviewer)->post(route('registration.identity-review.link-preview'), $form)->assertOk();
        $version = $page->viewData('preview')['version'];
        $this->actingAs($owner)->post(route('patients.identity-review.withdraw-link'), ['request_id' => $link->id, 'checked' => '1'])->assertRedirect();
        $this->assertSame('rejected', $link->fresh()->status);
        $this->assertSame('Отозвана пациентом.', $link->fresh()->review_note);
        $this->assertArrayNotHasKey('_scoped_review', $link->fresh()->payload);
        $this->actingAs($reviewer)->post(route('registration.identity-review.link-decide'), $form + ['version' => $version, 'decision' => 'approve', 'checked' => '1', 'identifier' => ['kind' => 'snils', 'number' => '11223344595']])->assertNotFound();
        $this->assertDatabaseHas('patients', ['id' => $patient->id, 'user_id' => null]);
        $new = $this->linkingReviewService()->submit($owner, $this->manualPayloadForReview());
        $this->assertNotSame($link->id, $new->id);
    }

    public function test_profile_queue_and_preview_are_clinic_scoped_and_close_after_detachment(): void
    {
        [$owner, $patient, $clinic] = $this->reviewFixture();
        $otherClinic = $this->clinicForReview();
        $reviewer = $this->clinicReviewer($clinic);
        $foreign = $this->clinicReviewer($otherClinic);
        $change = $this->submitContactReview($owner, $patient, $clinic);
        $form = $this->scopeForm($clinic, $change->id);
        $this->actingAs($foreign)->get(route('registration.identity-review.index'))->assertOk()->assertDontSee('Scopedtest Patient');
        $this->post(route('registration.identity-review.profile-preview'), $this->scopeForm($otherClinic, $change->id))->assertNotFound();
        $this->actingAs($reviewer)->get(route('registration.identity-review.index'))->assertOk()->assertSee('Scopedtest Patient')->assertDontSee('+70000000002');
        $page = $this->post(route('registration.identity-review.profile-preview'), $form)->assertOk()->assertSee('+70000000002')->assertDontSee('11223344595');
        $version = $page->viewData('preview')['version'];
        DB::table('patient_clinics')->where('patient_id', $patient->id)->where('clinic_id', $clinic->id)->update(['is_active' => false, 'detached_at' => now()]);
        $this->get(route('registration.identity-review.index'))->assertOk()->assertDontSee('Scopedtest Patient');
        $this->post(route('registration.identity-review.profile-decide'), $form + ['version' => $version, 'decision' => 'approve', 'checked' => '1'])->assertNotFound();
        $this->assertDatabaseHas('patients', ['id' => $patient->id, 'phone' => '+70000000001']);
    }

    public function test_profile_contact_approval_and_sensitive_field_denial(): void
    {
        [$owner, $patient, $clinic] = $this->reviewFixture();
        $reviewer = $this->clinicReviewer($clinic);
        $change = $this->submitContactReview($owner, $patient, $clinic);
        $form = $this->scopeForm($clinic, $change->id);
        $page = $this->actingAs($reviewer)->post(route('registration.identity-review.profile-preview'), $form)->assertOk();
        $this->post(route('registration.identity-review.profile-decide'), $form + ['version' => $page->viewData('preview')['version'], 'decision' => 'approve', 'checked' => '1'])->assertRedirect();
        $this->assertSame('approved', $change->fresh()->status);
        $this->assertDatabaseHas('patients', ['id' => $patient->id, 'phone' => '+70000000002', 'email' => 'old@example.test']);
        $sensitive = $this->submitContactReview($owner, $patient->fresh(), $clinic, ['email' => 'new@example.test']);
        $form = $this->scopeForm($clinic, $sensitive->id);
        $page = $this->post(route('registration.identity-review.profile-preview'), $form)->assertOk()->assertDontSee('new@example.test')->assertDontSee('Подтвердить изменение');
        $this->post(route('registration.identity-review.profile-decide'), $form + ['version' => $page->viewData('preview')['version'], 'decision' => 'approve', 'checked' => '1'])->assertStatus(409);
        $this->assertDatabaseHas('patients', ['id' => $patient->id, 'email' => 'old@example.test']);
    }

    public function test_patient_can_withdraw_old_profile_request_even_without_snapshot(): void
    {
        [$owner, $patient, $clinic] = $this->reviewFixture();
        $change = $this->submitContactReview($owner, $patient, $clinic);
        $payload = $change->payload; unset($payload['_scoped_review']);
        $change->forceFill(['payload' => $payload])->save();
        $other = $this->accountForReview('patients');
        $form = ['request_id' => $change->id, 'checked' => '1'];
        $this->actingAs($other)->post(route('patients.identity-review.withdraw-profile'), $form)->assertNotFound();
        $this->actingAs($owner)->post(route('patients.identity-review.withdraw-profile'), $form)->assertRedirect();
        $this->assertSame('rejected', $change->fresh()->status);
        $this->assertSame('Отозвана пациентом.', $change->fresh()->review_note);
        $this->assertDatabaseHas('patient_profile_events', ['patient_id' => $patient->id, 'actor_user_id' => $owner->id, 'event_type' => 'profile_change_withdrawn']);
        $this->assertDatabaseHas('patients', ['id' => $patient->id, 'phone' => '+70000000001']);
        $this->assertNotSame($change->id, $this->submitContactReview($owner, $patient, $clinic)->id);
    }

    public function test_registered_doctor_can_open_only_exact_doctor_scope_not_old_routes(): void
    {
        [$owner, $patient, $clinic, $doctor, $doctorUser] = $this->reviewFixture();
        $this->registerReviewDoctor($clinic, $doctor, $doctorUser);
        $change = $this->submitContactReview($owner, $patient, $clinic, ['review_target' => 'doctor']);
        $this->actingAs($doctorUser->fresh())->get(route('registration.identity-review.index'))->assertOk()->assertSee('Scopedtest Patient');
        $form = ['clinic_id' => $clinic->id, 'target' => 'doctor', 'request_id' => $change->id];
        $this->post(route('registration.identity-review.profile-preview'), $form)->assertOk();
        $this->post(route('registration.identity-review.profile-preview'), array_replace($form, ['target' => 'administration']))->assertForbidden();
        $this->get(route('doctors.patient-profile-change-requests.index'))->assertForbidden();
    }

    public function test_sensitive_identity_portal_errors_hide_debug_input_and_do_not_flash(): void
    {
        config(['app.debug'=>true,'patient_identity_review.enabled'=>true]);
        $secret='synthetic-identity-987654321';
        $owner=$this->accountForReview('patients');
        $url=route('patients.identity-review.start');
        $this->actingAs($owner)->post($url.'?code='.$secret,['request_id'=>0])
            ->assertStatus(422)->assertHeader('Content-Type','text/plain; charset=UTF-8')
            ->assertHeader('Referrer-Policy','no-referrer')->assertDontSee($secret)->assertSessionMissing('_old_input');
        $this->get(route('patients.identity-review.index',['code'=>$secret]))->assertStatus(422)->assertDontSee($secret);
        $this->post($url,['request_id'=>0,'code'=>$secret])->assertStatus(422)->assertDontSee($secret)->assertSessionMissing('_old_input');
    }

    public function test_sensitive_identity_portal_unexpected_error_is_redacted_but_management_is_not_matched(): void
    {
        config(['app.debug'=>true,'patient_identity_review.enabled'=>true]);
        $owner=$this->accountForReview('patients');
        \Illuminate\Support\Facades\Route::middleware('web')->get('/patient/identity-review/__test_render_failure',function () {
            throw new \RuntimeException('synthetic-sensitive-identity-marker');
        });
        $result=$this->actingAs($owner)->get('/patient/identity-review/__test_render_failure')
            ->assertStatus(500)->assertHeader('Content-Type','text/plain; charset=UTF-8')->assertDontSee('synthetic-sensitive-identity-marker');
        $this->assertStringContainsString('no-store',$result->headers->get('Cache-Control'));
        $this->assertNull(\App\Http\Middleware\EnsurePatientRepresentativePortalEnabled::renderException(
            new \RuntimeException('outside'),\Illuminate\Http\Request::create('/registration/identity-review-permissions')));
    }

}
