<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Banned;
use App\Models\Clinic;
use App\Models\Patient;
use App\Models\RegistrationRequest;
use App\Models\User;
use App\Support\ClinicAppointmentTime;
use App\Support\DevelopmentAuthAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Scope only. No global patient search or platform authority. */
final class PatientIdentityReviewAccess
{
    public const PERMISSION = 'patients.identity.review';

    public function context(User $actor, int $clinicId, string $target): array
    {
        abort_unless(DB::transactionLevel() > 0, 500);
        abort_unless(config('patient_identity_review.enabled') === true, 404);
        abort_unless(Schema::hasTable(PatientIdentityReviewGrantManagement::TABLE), 503);
        $context = $this->eligibleContext($actor, $clinicId, $target);
        // Both keys are mandatory. The latest audited grant is bound to this exact clinic and role.
        abort_unless($context['user']->permissions()->where('permissions.name', self::PERMISSION)
            ->where('permissions.guard_name', 'web')->exists(), 403);
        $grant = PatientIdentityReviewGrantManagement::latest((int) $actor->id, $clinicId, $target);
        abort_unless($grant && $grant->action === 'grant', 403);
        $context['grantId'] = (int) $grant->id;
        return $context;
    }

    /** Eligibility only, for management; does not authorize any patient access. */
    public function eligibleContext(User $actor, int $clinicId, string $target): array
    {
        abort_unless(DB::transactionLevel() > 0, 500);
        abort_unless(in_array($target, ['administration', 'doctor'], true), 403);
        $role = $target === 'doctor' ? 'doctors' : 'clinic_admin';
        $user = User::query()->whereKey($actor->id)->lockForUpdate()->first();
        abort_unless($user && $user->hasVerifiedEmail() && $user->hasRole($role)
            && !$user->hasRole('admins') && DevelopmentAuthAccess::allowsAccount($user->email)
            && !Banned::isActiveFor($user->id), 403);
        abort_unless($clinicId > 0, 404);
        $clinic = Clinic::query()->whereKey($clinicId)->where('registration_status', 'active')
            ->where('clinic_type', Clinic::TYPE_OUTPATIENT)->whereNull('deleted_at')->lockForUpdate()->first();
        abort_unless($clinic, 404);
        $application = RegistrationRequest::query()->where('user_id', $user->id)->oldest('id')->lockForUpdate()->first();
        $doctorId = null;
        if ($target === 'doctor') {
            // Legacy doctors without verified professional activation do not enter this new workflow.
            $access = app(RegisteredClinicalAccess::class);
            $context = $access->context($user, $clinicId, true);
            $access->assertMedicalAction($context);
            $doctor = $context['doctor'];
            $date = now(ClinicAppointmentTime::timezone($clinic))->toDateString();
            abort_unless(!$doctor->accreditation_valid_from
                || substr((string) $doctor->getRawOriginal('accreditation_valid_from'), 0, 10) <= $date, 403);
            $doctorId = (int) $doctor->id;
        } else {
            abort_unless(!$application || ($application->request_type === 'clinic' && $application->status === 'approved'), 403);
            abort_unless(DB::table('clinic_user_memberships')->where('clinic_id', $clinicId)
                ->where('user_id', $user->id)->where('role', 'clinic_admin')->where('status', 'active')
                ->lockForUpdate()->first(), 403);
        }
        return ['user' => $user, 'clinic' => $clinic, 'target' => $target, 'doctorId' => $doctorId];
    }

    /** Return only clinic names and categories for which the full live gate succeeds. */
    public function portalScopes(?User $actor): array
    {
        if (!$actor || config('patient_identity_review.enabled') !== true
            || !Schema::hasTable(PatientIdentityReviewGrantManagement::TABLE)) return [];
        $user = User::query()->find($actor->id);
        if (!$user || !$user->hasVerifiedEmail() || $user->hasRole('admins')
            || !DevelopmentAuthAccess::allowsAccount($user->email) || Banned::isActiveFor($user->id)
            || !$user->permissions()->where('permissions.name', self::PERMISSION)
                ->where('permissions.guard_name', 'web')->exists()) return [];
        $candidates = [];
        if ($user->hasRole('clinic_admin')) {
            $candidates['administration'] = DB::table('clinic_user_memberships')->where('user_id', $user->id)
                ->where('role', 'clinic_admin')->where('status', 'active')->where('clinic_id', '>', 0)->distinct()->pluck('clinic_id');
        }
        if ($user->hasRole('doctors') && ($doctor = $user->doctor()->first())) {
            $candidates['doctor'] = DB::table('clinic_doctors')->where('doctor_id', $doctor->id)
                ->where('status', 'active')->where('clinic_id', '>', 0)->distinct()->pluck('clinic_id');
        }
        $scopes = [];
        foreach ($candidates as $target => $ids) {
            foreach ($ids as $id) {
                try {
                    $context = DB::transaction(fn () => $this->context($user, (int) $id, $target), 3);
                    $scopes[] = ['clinic_id' => (int) $context['clinic']->id,
                        'name' => (string) $context['clinic']->name, 'target' => $target];
                } catch (HttpExceptionInterface $error) {
                    if (!in_array($error->getStatusCode(), [403, 404, 409], true)) throw $error;
                } catch (ModelNotFoundException) {
                    // A concurrently missing registered profile is not a valid scope.
                }
            }
        }
        return $scopes;
    }

    public function canOpenPortal(?User $actor): bool
    {
        return $this->portalScopes($actor) !== [];
    }

    /** The caller locks the patient first. This snapshot binds consent to one attachment generation. */
    public function attachmentSnapshot(Patient $patient, int $clinicId): ?array
    {
        abort_unless(DB::transactionLevel() > 0, 500);
        $link = DB::table('patient_clinics')->where('patient_id', $patient->id)->where('clinic_id', $clinicId)
            ->where('is_active', true)->whereNull('detached_at')->lockForUpdate()->first();
        if (!$link) return null;
        return [
            'id' => (int) $link->id,
            'clinic_id' => (int) $link->clinic_id,
            'doctor_id' => $link->doctor_id === null ? null : (int) $link->doctor_id,
            'attached_at' => $link->attached_at === null ? null : (string) $link->attached_at,
            'revocation_id' => (int) DB::table('patient_clinic_revocation_events')
                ->where('patient_id', $patient->id)->where('clinic_id', $clinicId)->max('id'),
        ];
    }

    public function assertAttachment(array $context, Patient $patient, ?array $expected): array
    {
        $actual = $this->attachmentSnapshot($patient, (int) $context['clinic']->id);
        abort_unless($actual && $expected && $actual == $expected, 404);
        if ($context['target'] === 'doctor') {
            abort_unless($actual['doctor_id'] === $context['doctorId'], 404);
        }
        return $actual;
    }
}
