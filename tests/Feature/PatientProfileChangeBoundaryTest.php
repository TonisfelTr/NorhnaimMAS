<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\PatientProfileChangeRequestResource as Resource;
use App\Filament\Resources\PatientProfileChangeRequestResource\Pages\ListPatientProfileChangeRequests;
use App\Http\Controllers\Doctors\DisabledPatientIdentityReviewController;
use App\Models\Banned;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PatientProfileChangeRequest;
use App\Models\RegistrationRequest;
use App\Models\Rule;
use App\Models\User;
use App\Services\PatientProfileChangeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class PatientProfileChangeBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function profileAccount(bool $verified, string ...$roles): User
    {
        $user = User::factory()->create(['email_verified_at' => $verified ? now() : null]);
        foreach ($roles as $role) $user->assignRole(Role::findOrCreate($role, 'web'));
        return $user;
    }

    private function profileFixture(?User $owner = null): array
    {
        $owner ??= $this->profileAccount(true, 'patients');
        $clinic = Clinic::query()->create(['name' => 'Profile review test', 'address' => 'Synthetic',
            'clinic_type' => 'outpatient', 'registration_status' => 'active', 'timezone' => 'UTC']);
        $doctorUser = $this->profileAccount(true, 'doctors');
        $doctor = Doctor::factory()->create(['user_id' => $doctorUser->id, 'clinic_id' => $clinic->id,
            'registration_status' => null, 'appointment_timezone' => 'UTC']);
        DB::table('clinic_doctors')->updateOrInsert(['clinic_id' => $clinic->id, 'doctor_id' => $doctor->id], [
            'status' => 'active', 'is_primary' => true, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = DB::table('patients')->insertGetId([
            'surname' => 'Profiletest', 'name' => 'Patient', 'birth_at' => '1990-01-01', 'gender' => 'M',
            'snils' => '11223344595', 'email' => 'old@example.test', 'clinic_id' => $clinic->id,
            'doctor_id' => $doctor->id, 'user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('patient_clinics')->updateOrInsert(['patient_id' => $id, 'clinic_id' => $clinic->id], [
            'doctor_id' => $doctor->id, 'is_active' => true, 'is_primary' => true, 'attached_at' => now(),
            'detached_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return [$owner, Patient::query()->without('doctor')->findOrFail($id), $clinic, $doctor, $doctorUser];
    }

    private function profilePayload(Clinic $clinic, array $overrides = []): array
    {
        return array_replace(['review_clinic_id' => $clinic->id, 'review_target' => 'administration',
            'reason' => 'Synthetic correction', 'email' => 'new@example.test'], $overrides);
    }

    private function profileService(): PatientProfileChangeService
    {
        return app(PatientProfileChangeService::class);
    }

    private function profileForbidden(callable $call): void
    {
        try {
            $call();
            $this->fail('Expected HTTP 403');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
    }

    private function profileInvalid(callable $call, string $field): void
    {
        try {
            $call();
            $this->fail('Expected validation failure');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors());
        }
    }

    public function test_patient_submits_encrypted_pending_request_without_changing_chart_or_documents(): void
    {
        [$owner, $patient, $clinic] = $this->profileFixture();
        DB::table('patient_identity_documents')->insert([
            'patient_id' => $patient->id, 'document_type' => 'passport_rf', 'series' => '1234',
            'number' => '123456', 'is_active' => true, 'is_primary' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $before = (array) DB::table('patients')->where('id', $patient->id)->first();
        $documents = DB::table('patient_identity_documents')->where('patient_id', $patient->id)->get()->toArray();
        $request = $this->profileService()->submit($owner, $patient, $this->profilePayload($clinic, [
            'user_id' => 99999, 'patient_id' => 99999, 'status' => 'approved', 'review_doctor_id' => 99999,
        ]));
        $this->assertSame('pending', $request->status);
        $this->assertSame((int) $owner->id, (int) $request->user_id);
        $this->assertSame((int) $patient->id, (int) $request->patient_id);
        $this->assertSame((int) $clinic->id, (int) $request->review_clinic_id);
        $this->assertNull($request->review_doctor_id);
        $this->assertSame(['email'], $request->changed_fields);
        $this->assertSame([], $request->payload['document']);
        $this->assertStringNotContainsString('new@example.test', (string) DB::table('patient_profile_change_requests')->where('id', $request->id)->value('payload'));
        $this->assertSame($before, (array) DB::table('patients')->where('id', $patient->id)->first());
        $this->assertEquals($documents, DB::table('patient_identity_documents')->where('patient_id', $patient->id)->get()->toArray());
        $this->assertDatabaseHas('patient_profile_events', ['patient_id' => $patient->id,
            'actor_user_id' => $owner->id, 'event_type' => 'profile_change_requested']);
    }

    public function test_ineligible_accounts_cannot_submit_even_when_linked_to_card(): void
    {
        $accounts = [$this->profileAccount(false, 'patients'), $this->profileAccount(true, 'doctors'),
            $this->profileAccount(true, 'patients', 'admins'), $this->profileAccount(true, 'patients')];
        RegistrationRequest::query()->create(['user_id' => $accounts[3]->id, 'request_type' => 'patient',
            'status' => 'pending', 'payload' => [], 'submitted_at' => now()]);
        foreach ($accounts as $account) {
            [, $patient, $clinic] = $this->profileFixture($account);
            $this->profileForbidden(fn () => $this->profileService()->submit($account, $patient, $this->profilePayload($clinic)));
        }
        $this->assertDatabaseCount('patient_profile_change_requests', 0);
    }

    public function test_live_account_ban_and_foreign_card_are_denied(): void
    {
        [$owner, $patient, $clinic] = $this->profileFixture();
        $other = $this->profileAccount(true, 'patients');
        $this->profileForbidden(fn () => $this->profileService()->submit($other, $patient, $this->profilePayload($clinic)));
        $rule = Rule::query()->create(['point' => 'Profile test', 'text' => 'Synthetic restriction']);
        $admin = $this->profileAccount(true, 'admins');
        Banned::query()->create(['user_id' => $owner->id, 'admin_id' => $admin->id, 'rule_id' => $rule->id,
            'from' => now()->subMinute(), 'to' => null]);
        $this->profileForbidden(fn () => $this->profileService()->submit($owner, $patient, $this->profilePayload($clinic)));
        $this->assertDatabaseCount('patient_profile_change_requests', 0);
    }

    public function test_submission_requires_positive_active_clinic_and_current_attachment(): void
    {
        [$owner, $patient, $clinic] = $this->profileFixture();
        [, , $foreignClinic] = $this->profileFixture();
        $service = $this->profileService();
        foreach ([['review_clinic_id' => 0], ['review_target' => 'platform'], ['review_clinic_id' => $foreignClinic->id]] as $overrides) {
            $this->profileInvalid(fn () => $service->submit($owner, $patient, $this->profilePayload($clinic, $overrides)), 'review_route');
        }
        DB::table('patient_clinics')->where('patient_id', $patient->id)->update(['is_active' => false, 'detached_at' => now()]);
        $this->profileInvalid(fn () => $service->submit($owner, $patient, $this->profilePayload($clinic)), 'review_route');
        DB::table('patient_clinics')->where('patient_id', $patient->id)->update(['is_active' => true, 'detached_at' => null]);
        DB::table('clinics')->where('id', $clinic->id)->update(['deleted_at' => now()]);
        $this->profileInvalid(fn () => $service->submit($owner, $patient, $this->profilePayload($clinic)), 'review_route');
        $this->assertDatabaseCount('patient_profile_change_requests', 0);
    }

    public function test_doctor_target_uses_current_attached_doctor_and_not_submitted_id(): void
    {
        [$owner, $patient, $clinic, $doctor] = $this->profileFixture();
        $data = $this->profilePayload($clinic, ['review_target' => 'doctor', 'review_doctor_id' => 99999]);
        DB::table('clinic_doctors')->where('doctor_id', $doctor->id)->where('clinic_id', $clinic->id)
            ->update(['ended_at' => now('UTC')->subDay()]);
        $this->profileInvalid(fn () => $this->profileService()->submit($owner, $patient, $data), 'review_route');
        DB::table('clinic_doctors')->where('doctor_id', $doctor->id)->where('clinic_id', $clinic->id)
            ->update(['ended_at' => null]);
        $request = $this->profileService()->submit($owner, $patient, $data);
        $this->assertSame((int) $doctor->id, (int) $request->review_doctor_id);
        $this->assertSame('doctor', $request->review_target);
    }

    public function test_no_change_and_second_pending_request_are_rejected(): void
    {
        [$owner, $patient, $clinic] = $this->profileFixture();
        $service = $this->profileService();
        $this->profileInvalid(fn () => $service->submit($owner, $patient, $this->profilePayload($clinic, ['email' => 'old@example.test'])), 'request');
        $request = $service->submit($owner, $patient, $this->profilePayload($clinic));
        $this->profileInvalid(fn () => $service->submit($owner, $patient, $this->profilePayload($clinic, ['email' => 'second@example.test'])), 'request');
        $this->assertDatabaseCount('patient_profile_change_requests', 1);
        $this->assertSame('new@example.test', $request->fresh()->payload['patient']['email']);
    }

    public function test_legacy_review_methods_deny_platform_delegated_and_even_own_doctor(): void
    {
        [$owner, $patient, $clinic, , $doctorUser] = $this->profileFixture();
        $service = $this->profileService();
        $request = $service->submit($owner, $patient, $this->profilePayload($clinic, ['review_target' => 'doctor']));
        $permission = Permission::findOrCreate('adminpanel_see', 'web');
        $admin = $this->profileAccount(true, 'admins', 'doctors', 'clinic_admin');
        $admin->givePermissionTo($permission);
        $delegated = $this->profileAccount(true); $delegated->givePermissionTo($permission);
        $local = $this->profileAccount(true, 'clinic_admin');
        DB::table('clinic_user_memberships')->insert(['clinic_id' => $clinic->id, 'user_id' => $local->id,
            'role' => 'clinic_admin', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$admin, $delegated, $doctorUser, $local, $owner] as $actor) {
            $this->profileForbidden(fn () => $service->approve($request, $actor, 'Synthetic approval'));
            $this->profileForbidden(fn () => $service->reject($request, $actor, 'Synthetic rejection'));
        }
        $this->assertSame('pending', $request->fresh()->status);
        $this->assertNull($request->fresh()->reviewed_by_user_id);
        $this->assertDatabaseHas('patients', ['id' => $patient->id, 'email' => 'old@example.test']);
        $this->assertDatabaseMissing('patient_profile_events', ['patient_id' => $patient->id, 'event_type' => 'profile_change_approved']);
        $this->assertDatabaseMissing('patient_profile_events', ['patient_id' => $patient->id, 'event_type' => 'profile_change_rejected']);
    }

    public function test_global_resource_is_deny_only_even_for_admin_and_old_livewire_components(): void
    {
        [$owner, $patient, $clinic] = $this->profileFixture();
        $request = $this->profileService()->submit($owner, $patient, $this->profilePayload($clinic));
        $permission = Permission::findOrCreate('adminpanel_see', 'web');
        $admin = $this->profileAccount(true, 'admins'); $admin->givePermissionTo($permission);
        $delegated = $this->profileAccount(true); $delegated->givePermissionTo($permission);
        foreach ([$admin, $delegated] as $actor) {
            $this->actingAs($actor, 'web');
            $this->assertFalse(Resource::canViewAny());
            $this->assertFalse(Resource::canView($request));
            $this->assertFalse(Resource::canEdit($request));
            $this->assertFalse(Resource::getEloquentQuery()->exists());
            $this->profileForbidden(fn () => (new ListPatientProfileChangeRequests())->mount());
            $this->profileForbidden(fn () => (new ListPatientProfileChangeRequests())->hydrate());
            $this->get('/admin/patient-profile-change-requests')->assertForbidden();
        }
    }

    public function test_all_five_legacy_doctor_routes_are_wired_to_deny_only_actions(): void
    {
        $actions = [];
        // This is a dispatch/wiring test, not a bypass of authorization in production.
        // The deny-only action itself must reject even if all route middleware were absent.
        $this->withoutMiddleware();
        foreach (Route::getRoutes() as $route) {
            $action = $route->getActionName();
            $this->assertFalse(str_starts_with($action, 'App\\Http\\Controllers\\Doctors\\PatientProfileChangeRequestController@'));
            if (!str_starts_with($action, DisabledPatientIdentityReviewController::class.'@')) continue;
            $method = substr($action, strlen(DisabledPatientIdentityReviewController::class)+1);
            $actions[] = $method;
            $url = '/'.ltrim(preg_replace('/\{[^}]+\}/', '987654321', $route->uri()), '/');
            $this->call($route->methods()[0], $url)->assertForbidden();
        }
        sort($actions);
        $this->assertSame(['approve', 'approveLink', 'index', 'reject', 'rejectLink'], $actions);
    }
}
