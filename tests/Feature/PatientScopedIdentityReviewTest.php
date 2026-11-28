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

final class PatientScopedIdentityReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['patient_identity_review.enabled' => true]);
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

    public function test_local_review_flag_is_off_by_default_and_denies_services(): void
    {
        $this->assertFalse((require config_path('patient_identity_review.php'))['enabled']);
        [$owner, $patient, $clinic] = $this->reviewFixture();
        $reviewer = $this->clinicReviewer($clinic);
        $request = $this->submitContactReview($owner, $patient, $clinic);
        config(['patient_identity_review.enabled' => false]);
        $this->statusDenied(404, fn () => $this->profileReviewService()->previewScoped($reviewer, $clinic->id, 'administration', $request->id));
        $this->statusDenied(404, fn () => $this->linkingReviewService()->startScopedReview($owner, 123, $clinic->id, 'administration'));
        $this->assertSame('pending', $request->fresh()->status);
    }

    public function test_clinic_admin_approves_only_attested_changed_contact_fields_and_records_audit(): void
    {
        [$owner, $patient, $clinic] = $this->reviewFixture();
        $reviewer = $this->clinicReviewer($clinic);
        $service = $this->profileReviewService();
        $request = $this->submitContactReview($owner, $patient, $clinic, ['email' => 'old@example.test', 'snils' => '11223344595']);
        $preview = $service->previewScoped($reviewer, $clinic->id, 'administration', $request->id);
        $this->assertTrue($preview['can_approve']);
        $this->assertSame(['phone'], array_keys($preview['changes']));
        $this->assertArrayNotHasKey('payload', $preview);
        $this->assertStringNotContainsString('11223344595', json_encode($preview));
        $before = (array) DB::table('patients')->where('id', $patient->id)->first();
        $this->statusDenied(422, fn () => $service->decideScoped($reviewer, $clinic->id, 'administration', $request->id, $preview['version'], 'approve', false, ''));
        $service->decideScoped($reviewer, $clinic->id, 'administration', $request->id, $preview['version'], 'approve', true, '');
        $after = (array) DB::table('patients')->where('id', $patient->id)->first();
        $this->assertSame('+70000000002', $after['phone']);
        unset($before['phone'], $before['updated_at'], $after['phone'], $after['updated_at']);
        $this->assertEquals($before, $after);
        $this->assertDatabaseHas('patient_profile_change_requests', ['id' => $request->id, 'status' => 'approved', 'reviewed_by_user_id' => $reviewer->id, 'reviewed_by_role' => 'administration']);
        $this->assertDatabaseHas('patient_profile_events', ['patient_id' => $patient->id, 'actor_user_id' => $reviewer->id, 'event_type' => 'profile_change_approved']);
        $this->statusDenied(409, fn () => $service->decideScoped($reviewer, $clinic->id, 'administration', $request->id, $preview['version'], 'approve', true, ''));
    }

    public function test_global_inherited_permission_foreign_membership_and_missing_direct_permission_do_not_grant_review(): void
    {
        [$owner, $patient, $clinic] = $this->reviewFixture();
        $request = $this->submitContactReview($owner, $patient, $clinic);
        $service = $this->profileReviewService();
        $noDirect = $this->clinicReviewer($clinic, false);
        Role::findByName('clinic_admin', 'web')->givePermissionTo(Permission::findOrCreate(PatientIdentityReviewAccess::PERMISSION, 'web'));
        $platform = $this->clinicReviewer($clinic, true, 'admins');
        $foreign = $this->clinicReviewer($this->clinicForReview());
        foreach ([$noDirect, $platform, $foreign, $owner] as $actor) {
            $this->statusDenied(403, fn () => $service->previewScoped($actor, $clinic->id, 'administration', $request->id));
        }
        $this->assertSame('pending', $request->fresh()->status);
    }

    public function test_doctor_must_be_registered_qualified_current_and_exactly_assigned(): void
    {
        [$owner, $patient, $clinic, $doctor, $doctorUser] = $this->reviewFixture();
        $service = $this->profileReviewService();
        $request = $this->submitContactReview($owner, $patient, $clinic, ['review_target' => 'doctor']);
        $this->directReviewPermission($doctorUser);
        $this->statusDenied(403, fn () => $service->previewScoped($doctorUser, $clinic->id, 'doctor', $request->id));
        $this->registerReviewDoctor($clinic, $doctor, $doctorUser);
        $preview = $service->previewScoped($doctorUser, $clinic->id, 'doctor', $request->id);
        $this->assertTrue($preview['can_approve']);
        $other = $this->clinicReviewer($clinic);
        $this->statusDenied(404, fn () => $service->previewScoped($other, $clinic->id, 'administration', $request->id));
        DB::table('clinic_doctors')->where('clinic_id', $clinic->id)->where('doctor_id', $doctor->id)->update([
            'status' => 'ended', 'is_primary' => false, 'ended_at' => now(),
        ]);
        $this->statusDenied(403, fn () => $service->decideScoped($doctorUser, $clinic->id, 'doctor', $request->id, $preview['version'], 'approve', true, ''));
        $this->assertSame('pending', $request->fresh()->status);
    }

    public function test_profile_changed_since_submission_cannot_be_overwritten_even_with_new_preview(): void
    {
        [$owner, $patient, $clinic] = $this->reviewFixture();
        $reviewer = $this->clinicReviewer($clinic);
        $service = $this->profileReviewService();
        $request = $this->submitContactReview($owner, $patient, $clinic);
        $preview = $service->previewScoped($reviewer, $clinic->id, 'administration', $request->id);
        DB::table('patients')->where('id', $patient->id)->update(['phone' => '+70000000009']);
        $this->statusDenied(409, fn () => $service->decideScoped($reviewer, $clinic->id, 'administration', $request->id, $preview['version'], 'approve', true, ''));
        $new = $service->previewScoped($reviewer, $clinic->id, 'administration', $request->id);
        $this->assertFalse($new['can_approve']);
        $this->statusDenied(409, fn () => $service->decideScoped($reviewer, $clinic->id, 'administration', $request->id, $new['version'], 'approve', true, ''));
        $service->decideScoped($reviewer, $clinic->id, 'administration', $request->id, $new['version'], 'reject', true, 'Данные изменились');
        $this->assertDatabaseHas('patients', ['id' => $patient->id, 'phone' => '+70000000009']);
        $this->assertSame('rejected', $request->fresh()->status);
    }

    public function test_identity_field_change_is_not_approved_or_disclosed_by_contact_review(): void
    {
        [$owner, $patient, $clinic] = $this->reviewFixture();
        $reviewer = $this->clinicReviewer($clinic);
        $service = $this->profileReviewService();
        $request = $this->submitContactReview($owner, $patient, $clinic, ['email' => 'new@example.test']);
        $preview = $service->previewScoped($reviewer, $clinic->id, 'administration', $request->id);
        $this->assertFalse($preview['can_approve']);
        $this->assertArrayNotHasKey('email', $preview['changes']);
        $this->assertStringNotContainsString('new@example.test', json_encode($preview));
        $this->statusDenied(409, fn () => $service->decideScoped($reviewer, $clinic->id, 'administration', $request->id, $preview['version'], 'approve', true, ''));
        $this->assertDatabaseHas('patients', ['id' => $patient->id, 'email' => 'old@example.test', 'phone' => '+70000000001']);
    }

    public function test_old_profile_requests_without_scope_snapshot_fail_closed(): void
    {
        [$owner, $patient, $clinic] = $this->reviewFixture();
        $reviewer = $this->clinicReviewer($clinic);
        $request = $this->submitContactReview($owner, $patient, $clinic);
        $payload = $request->payload;
        unset($payload['_scoped_review']);
        $request->forceFill(['payload' => $payload])->save();
        $this->statusDenied(404, fn () => $this->profileReviewService()->previewScoped($reviewer, $clinic->id, 'administration', $request->id));
    }

    public function test_profile_review_revocation_and_reattachment_do_not_restore_old_consent(): void
    {
        [$owner, $patient, $clinic] = $this->reviewFixture();
        $reviewer = $this->clinicReviewer($clinic);
        $service = $this->profileReviewService();
        $request = $this->submitContactReview($owner, $patient, $clinic);
        $preview = $service->previewScoped($reviewer, $clinic->id, 'administration', $request->id);
        $link = DB::table('patient_clinics')->where('patient_id', $patient->id)->where('clinic_id', $clinic->id)->first();
        DB::table('patient_clinics')->where('id', $link->id)->update(['is_active' => false, 'detached_at' => now()]);
        $this->statusDenied(404, fn () => $service->previewScoped($reviewer, $clinic->id, 'administration', $request->id));
        DB::table('patient_clinic_revocation_events')->insert(['patient_id' => $patient->id, 'clinic_id' => $clinic->id,
            'patient_clinic_id' => $link->id, 'actor_user_id' => $owner->id, 'action' => 'detached',
            'previous_membership' => json_encode(['id' => $link->id]), 'occurred_at' => now()]);
        DB::table('patient_clinics')->where('id', $link->id)->update(['is_active' => true, 'detached_at' => null]);
        $this->statusDenied(404, fn () => $service->decideScoped($reviewer, $clinic->id, 'administration', $request->id, $preview['version'], 'approve', true, ''));
        $this->assertSame('pending', $request->fresh()->status);
    }

    public function test_manual_link_requires_consent_code_attestation_original_identifier_and_never_overwrites_card(): void
    {
        [$owner, $patient, $clinic] = $this->reviewFixture(false);
        $reviewer = $this->clinicReviewer($clinic);
        $service = $this->linkingReviewService();
        $request = $service->submit($owner, $this->manualPayloadForReview());
        $this->assertSame('pending_review', $request->status);
        $code = $service->startScopedReview($owner, $request->id, $clinic->id, 'administration');
        $this->assertMatchesRegularExpression('/^[A-F0-9]{24}$/D', $code);
        $this->assertStringNotContainsString($code, json_encode($request->fresh()->payload));
        $this->assertStringNotContainsString($code, (string) DB::table('patient_link_requests')->where('id', $request->id)->value('payload'));
        $wrongCode = str_repeat($code[0] === 'A' ? 'B' : 'A', 24);
        $this->statusDenied(404, fn () => $service->previewScopedReview($reviewer, $clinic->id, 'administration', $request->id, $wrongCode));
        $preview = $service->previewScopedReview($reviewer, $clinic->id, 'administration', $request->id, $code);
        $this->assertSame('4595', $preview['snils_suffix']);
        $this->assertStringNotContainsString('11223344595', json_encode($preview));
        $this->assertArrayNotHasKey('payload', $preview);
        $this->statusDenied(422, fn () => $service->decideScopedReview($reviewer, $clinic->id, 'administration', $request->id, $code, $preview['version'], 'approve', false, ['kind' => 'snils', 'number' => '11223344595']));
        $this->statusDenied(422, fn () => $service->decideScopedReview($reviewer, $clinic->id, 'administration', $request->id, $code, $preview['version'], 'approve', true, ['kind' => 'snils', 'number' => '11223344500']));
        $before = (array) DB::table('patients')->where('id', $patient->id)->first();
        $service->decideScopedReview($reviewer, $clinic->id, 'administration', $request->id, $code, $preview['version'], 'approve', true, ['kind' => 'snils', 'number' => '112-233-445 95']);
        $after = (array) DB::table('patients')->where('id', $patient->id)->first();
        $this->assertSame((int) $owner->id, (int) $after['user_id']);
        unset($before['user_id'], $before['updated_at'], $after['user_id'], $after['updated_at']);
        $this->assertEquals($before, $after);
        $this->assertSame('approved', $request->fresh()->status);
        $this->assertArrayNotHasKey('_scoped_review', $request->fresh()->payload);
        $this->assertDatabaseHas('patient_profile_events', ['patient_id' => $patient->id, 'actor_user_id' => $reviewer->id, 'event_type' => 'identity_link_approved']);
        $this->statusDenied(404, fn () => $service->previewScopedReview($reviewer, $clinic->id, 'administration', $request->id, $code));
    }

    public function test_manual_review_code_expires_and_new_submission_invalidates_previous_code(): void
    {
        [$owner, , $clinic] = $this->reviewFixture(false);
        $reviewer = $this->clinicReviewer($clinic);
        $service = $this->linkingReviewService();
        $request = $service->submit($owner, $this->manualPayloadForReview());
        $first = $service->startScopedReview($owner, $request->id, $clinic->id, 'administration');
        $this->statusDenied(429, fn () => $service->startScopedReview($owner, $request->id, $clinic->id, 'administration'));
        $this->travel(16)->minutes();
        $this->statusDenied(404, fn () => $service->previewScopedReview($reviewer, $clinic->id, 'administration', $request->id, $first));
        $second = $service->startScopedReview($owner, $request->id, $clinic->id, 'administration');
        $this->assertNotSame($first, $second);
        $this->assertSame((int) $request->id, $service->previewScopedReview($reviewer, $clinic->id, 'administration', $request->id, $second)['id']);
        $service->submit($owner, $this->manualPayloadForReview() + ['_scoped_review' => $request->fresh()->payload['_scoped_review']]);
        $this->statusDenied(404, fn () => $service->previewScopedReview($reviewer, $clinic->id, 'administration', $request->id, $second));
        $this->travelBack();
    }

    public function test_manual_review_never_exposes_unmatched_or_duplicate_chart_and_denies_other_clinic(): void
    {
        [$owner, $patient, $clinic, $doctor] = $this->reviewFixture(false);
        $otherClinic = $this->clinicForReview();
        $otherReviewer = $this->clinicReviewer($otherClinic);
        $reviewer = $this->clinicReviewer($clinic);
        $service = $this->linkingReviewService();
        $request = $service->submit($owner, $this->manualPayloadForReview());
        $code = $service->startScopedReview($owner, $request->id, $clinic->id, 'administration');
        $this->statusDenied(404, fn () => $service->previewScopedReview($otherReviewer, $otherClinic->id, 'administration', $request->id, $code));
        $duplicate = DB::table('patients')->insertGetId(['surname' => 'Scopedtest', 'name' => 'Patient',
            'birth_at' => '1990-01-01', 'gender' => 'M', 'snils' => '11223344595', 'doctor_id' => $doctor->id,
            'created_at' => now(), 'updated_at' => now()]);
        $this->statusDenied(404, fn () => $service->previewScopedReview($reviewer, $clinic->id, 'administration', $request->id, $code));
        $request = $service->submit($owner, $this->manualPayloadForReview());
        $this->assertNull($request->patient_id);
        $unmatchedCode = $service->startScopedReview($owner, $request->id, $clinic->id, 'administration');
        $this->assertSame(strlen($code), strlen($unmatchedCode));
        $this->statusDenied(404, fn () => $service->previewScopedReview($reviewer, $clinic->id, 'administration', $request->id, $unmatchedCode));
        $this->assertDatabaseHas('patients', ['id' => $patient->id, 'user_id' => null]);
        $this->assertDatabaseHas('patients', ['id' => $duplicate, 'user_id' => null]);
    }

    public function test_manual_review_revoked_reviewer_cannot_decide_and_scoped_rejection_is_audited(): void
    {
        [$owner, $patient, $clinic] = $this->reviewFixture(false);
        $reviewer = $this->clinicReviewer($clinic);
        $service = $this->linkingReviewService();
        $request = $service->submit($owner, $this->manualPayloadForReview());
        $code = $service->startScopedReview($owner, $request->id, $clinic->id, 'administration');
        $preview = $service->previewScopedReview($reviewer, $clinic->id, 'administration', $request->id, $code);
        DB::table('clinic_user_memberships')->where('user_id', $reviewer->id)->update(['status' => 'suspended']);
        $this->statusDenied(403, fn () => $service->decideScopedReview($reviewer, $clinic->id, 'administration', $request->id, $code, $preview['version'], 'reject', true, [], 'document_invalid'));
        DB::table('clinic_user_memberships')->where('user_id', $reviewer->id)->update(['status' => 'active']);
        $service->decideScopedReview($reviewer, $clinic->id, 'administration', $request->id, $code, $preview['version'], 'reject', true, [], 'document_invalid');
        $this->assertSame('rejected', $request->fresh()->status);
        $this->assertNull($patient->fresh()->user_id);
        $this->assertDatabaseHas('patient_profile_events', ['patient_id' => $patient->id, 'actor_user_id' => $reviewer->id, 'event_type' => 'identity_link_rejected']);
    }
}
