<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Banned;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\RegistrationRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Resolves the exact doctor/clinic scope for the doctor-panel price list. */
final class DoctorPricelistAccess
{
    public const ROUTES = [
        'doctors.settings.pricelist',
        'doctors.settings.pricelist.save',
        'doctors.settings.pricelist.mode',
    ];

    public const REQUEST_CONTEXT = 'doctor_pricelist_context';

    public function context(Request $request): array
    {
        $context = $request->attributes->get(self::REQUEST_CONTEXT);

        return is_array($context) ? $context : $this->resolve($request);
    }

    /**
     * Return the clinic context for the doctor's sidebar price-list link.
     * Private doctors use the settings navigation; clinics in common mode
     * do not expose an individual price-list entry to their doctors.
     */
    public function sidebarClinicId(?User $user): ?int
    {
        if (!$user || !$user->hasVerifiedEmail() || !$user->hasRole('doctors')
            || Banned::isActiveFor($user->getKey())) {
            return null;
        }

        $application = RegistrationRequest::query()
            ->where('user_id', $user->getKey())
            ->oldest('id')
            ->first();

        $doctor = $user->doctor;
        if (!$doctor instanceof Doctor) {
            return null;
        }

        try {
            if ($application?->request_type === 'private_doctor') {
                $doctor = app(RegisteredPrivateDoctorAccess::class)->context($user)['doctor'];
                $clinicIds = $this->registeredClinicIds($doctor);
            } elseif ($application?->request_type === 'doctor') {
                $doctor = app(RegisteredDoctorAccess::class)->profile($user);
                $clinicIds = $this->registeredClinicIds($doctor);
            } else {
                $clinicIds = $this->activeClinicIds($doctor);
            }
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
            return null;
        }

        if ($clinicIds === []) {
            return null;
        }

        $day = now()->toDateString();
        $primaryId = DB::table('clinic_doctors')
            ->where('doctor_id', $doctor->getKey())
            ->whereIn('clinic_id', $clinicIds)
            ->where('status', 'active')
            ->where('is_primary', true)
            ->where(fn ($query) => $query->whereNull('started_at')->orWhereDate('started_at', '<=', $day))
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhereDate('ended_at', '>=', $day))
            ->value('clinic_id');

        $clinicId = $primaryId !== null && in_array((int) $primaryId, $clinicIds, true)
            ? (int) $primaryId
            : (int) $clinicIds[0];

        $clinic = $this->activeClinic($clinicId);

        return $clinic->pricelist_mode === Clinic::PRICELIST_MODE_INDIVIDUAL
            ? $clinicId
            : null;
    }

    public function resolve(Request $request): array
    {
        $cached = $request->attributes->get(self::REQUEST_CONTEXT);
        if (is_array($cached)) {
            return $cached;
        }

        $user = $request->user();
        abort_unless($user && $user->hasVerifiedEmail(), 403);
        abort_if(Banned::isActiveFor($user->getKey()), 403);

        $doctor = $user->doctor;
        $clinicAccess = app(ClinicAccessService::class);
        $isPlatformAdmin = $user->hasRole('admins');
        $isClinicAdmin = $user->hasRole('clinic_admin')
            && $clinicAccess->hasAnyClinicAdminAccess($user);

        if ($isPlatformAdmin || $isClinicAdmin) {
            $clinic = $this->resolveManagedClinic($request, $user, $doctor, $clinicAccess);
            $canManageAll = true;
        } else {
            abort_unless($user->hasRole('doctors') && $doctor instanceof Doctor, 403);

            $application = RegistrationRequest::query()
                ->where('user_id', $user->getKey())
                ->oldest('id')
                ->first();

            if ($application?->request_type === 'private_doctor') {
                // Private practice remains the default context even when this doctor
                // also has separately approved clinic memberships.
                $privateContext = app(RegisteredPrivateDoctorAccess::class)->context($user);
                $doctor = $privateContext['doctor'];
                $requestedClinicId = $this->positiveInteger($request->input('clinic_id'));

                if ($requestedClinicId === null) {
                    $context = [
                        'clinic' => null,
                        'doctor' => $doctor,
                        'selectedDoctor' => $doctor,
                        'availableDoctors' => collect([$doctor]),
                        'mode' => 'private',
                        'scope' => 'private',
                        'isPrivatePractice' => true,
                        'canManageAll' => false,
                        'canEdit' => true,
                    ];
                    $request->attributes->set(self::REQUEST_CONTEXT, $context);
                    return $context;
                }

                $clinicIds = $this->registeredClinicIds($doctor);
                abort_unless(in_array($requestedClinicId, $clinicIds, true), 403);
                $clinic = $this->activeClinic($requestedClinicId);
                $canManageAll = false;
            } elseif ($application?->request_type === 'doctor') {
                // Newly registered clinic doctors must still have a valid approved
                // profile, current accreditation and an active licensed membership.
                $doctor = app(RegisteredDoctorAccess::class)->profile($user);
                $clinicIds = $this->registeredClinicIds($doctor);
                abort_if($clinicIds === [], 403, 'Нет действующей лицензированной связи врача с клиникой.');
                $clinic = $this->resolveDoctorClinic($request, $doctor, $clinicIds);
                $canManageAll = false;
            } else {
                // Legacy doctor accounts retain their existing compatibility path.
                $clinicIds = $this->activeClinicIds($doctor);
                if ($clinicIds === [] && (int) ($doctor->clinic_id ?? 0) <= 0) {
                    $privateContext = app(RegisteredPrivateDoctorAccess::class)->context($user);
                    $privateDoctor = $privateContext['doctor'];

                    $context = [
                        'clinic' => null,
                        'doctor' => $privateDoctor,
                        'selectedDoctor' => $privateDoctor,
                        'availableDoctors' => collect([$privateDoctor]),
                        'mode' => 'private',
                        'scope' => 'private',
                        'isPrivatePractice' => true,
                        'canManageAll' => false,
                        'canEdit' => true,
                    ];
                    $request->attributes->set(self::REQUEST_CONTEXT, $context);
                    return $context;
                }

                abort_if($clinicIds === [], 403, 'Нет действующей связи врача с клиникой.');
                $clinic = $this->resolveDoctorClinic($request, $doctor, $clinicIds);
                $canManageAll = false;
            }
        }

        $mode = (string) ($clinic->pricelist_mode ?: Clinic::PRICELIST_MODE_COMMON);
        if (!in_array($mode, [Clinic::PRICELIST_MODE_COMMON, Clinic::PRICELIST_MODE_INDIVIDUAL], true)) {
            $mode = Clinic::PRICELIST_MODE_COMMON;
        }

        $availableDoctors = $canManageAll
            ? $this->activeDoctorsForClinic($clinic)
            : collect([$doctor])->filter();

        $selectedDoctor = null;
        if ($mode === Clinic::PRICELIST_MODE_INDIVIDUAL) {
            if ($canManageAll) {
                $requestedDoctorId = $this->positiveInteger($request->input('doctor_id'));
                if ($requestedDoctorId !== null) {
                    $selectedDoctor = $availableDoctors->firstWhere('id', $requestedDoctorId);
                    abort_unless($selectedDoctor instanceof Doctor, 404);
                } elseif ($doctor instanceof Doctor && $availableDoctors->contains('id', $doctor->getKey())) {
                    $selectedDoctor = $doctor;
                } else {
                    $selectedDoctor = $availableDoctors->first();
                }
            } else {
                $requestedDoctorId = $this->positiveInteger($request->input('doctor_id'));
                abort_if($requestedDoctorId !== null && $requestedDoctorId !== (int) $doctor->getKey(), 403);
                $selectedDoctor = $doctor;
            }
        }

        $canEdit = $mode === Clinic::PRICELIST_MODE_COMMON
            ? $canManageAll
            : ($selectedDoctor instanceof Doctor
                && ($canManageAll || (int) $selectedDoctor->getKey() === (int) $doctor?->getKey()));

        $context = [
            'clinic' => $clinic,
            'doctor' => $doctor,
            'selectedDoctor' => $selectedDoctor,
            'availableDoctors' => $availableDoctors,
            'mode' => $mode,
            'scope' => $mode === Clinic::PRICELIST_MODE_COMMON ? 'clinic_common' : 'doctor_clinic',
            'isPrivatePractice' => false,
            'canManageAll' => $canManageAll,
            'canEdit' => $canEdit,
        ];

        $request->attributes->set(self::REQUEST_CONTEXT, $context);
        $request->attributes->set(ClinicSettingsEntry::REQUEST_CLINIC, $clinic);

        // Only a clinic administrator/platform administrator receives the existing
        // general-settings navigation context. Individual-mode doctors get a sidebar link.
        if ($canManageAll) {
            $request->attributes->set('clinic_settings_id', (int) $clinic->getKey());
        }

        return $context;
    }

    private function resolveManagedClinic(
        Request $request,
        $user,
        ?Doctor $doctor,
        ClinicAccessService $clinicAccess
    ): Clinic {
        $requestedClinicId = $this->positiveInteger($request->input('clinic_id'));
        if ($requestedClinicId !== null) {
            $clinic = $this->activeClinic($requestedClinicId);
            abort_unless($clinicAccess->canManageClinic($user, $clinic), 403);

            return $clinic;
        }

        $doctorClinicId = (int) ($doctor?->clinic_id ?? 0);
        if ($doctorClinicId > 0 && $clinicAccess->canManageClinic($user, $doctorClinicId)) {
            return $this->activeClinic($doctorClinicId);
        }

        $settingsClinicId = app(ClinicSettingsEntry::class)->clinicId($user);
        if ($settingsClinicId !== null && $clinicAccess->canManageClinic($user, $settingsClinicId)) {
            return $this->activeClinic($settingsClinicId);
        }

        $accessibleIds = array_values(array_filter(
            array_map('intval', $clinicAccess->accessibleClinicIds($user)),
            static fn (int $id): bool => $id > 0
        ));

        if (count($accessibleIds) === 1) {
            return $this->activeClinic($accessibleIds[0]);
        }

        abort(409, 'Укажите клинику параметром clinic_id.');
    }

    private function resolveDoctorClinic(Request $request, Doctor $doctor, array $clinicIds): Clinic
    {
        $requestedClinicId = $this->positiveInteger($request->input('clinic_id'));
        if ($requestedClinicId !== null) {
            abort_unless(in_array($requestedClinicId, $clinicIds, true), 403);

            return $this->activeClinic($requestedClinicId);
        }

        $day = now()->toDateString();
        $primaryId = DB::table('clinic_doctors')
            ->where('doctor_id', $doctor->getKey())
            ->where('clinic_id', '>', 0)
            ->where('status', 'active')
            ->where('is_primary', true)
            ->where(fn ($query) => $query->whereNull('started_at')->orWhereDate('started_at', '<=', $day))
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhereDate('ended_at', '>=', $day))
            ->value('clinic_id');

        $clinicId = $primaryId !== null && in_array((int) $primaryId, $clinicIds, true)
            ? (int) $primaryId
            : ($clinicIds[0] ?? null);

        abort_unless($clinicId !== null, 403);

        return $this->activeClinic($clinicId);
    }

    private function activeClinic(int $clinicId): Clinic
    {
        return Clinic::query()
            ->whereKey($clinicId)
            ->where('id', '>', 0)
            ->whereNull('deleted_at')
            ->where('registration_status', 'active')
            ->firstOrFail();
    }

    /** @return array<int> */
    private function registeredClinicIds(Doctor $doctor): array
    {
        return app(RegisteredDoctorAccess::class)->clinics($doctor)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /** @return array<int> */
    private function activeClinicIds(Doctor $doctor): array
    {
        $day = now()->toDateString();
        $hasLinks = DB::table('clinic_doctors')
            ->where('doctor_id', $doctor->getKey())
            ->exists();

        $ids = DB::table('clinic_doctors')
            ->where('doctor_id', $doctor->getKey())
            ->where('clinic_id', '>', 0)
            ->where('status', 'active')
            ->where(fn ($query) => $query->whereNull('started_at')->orWhereDate('started_at', '<=', $day))
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhereDate('ended_at', '>=', $day))
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->pluck('clinic_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        // Compatibility with doctors that still use only doctors.clinic_id.
        if (!$hasLinks && (int) ($doctor->clinic_id ?? 0) > 0) {
            $ids[] = (int) $doctor->clinic_id;
        }

        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }

        return Clinic::query()
            ->whereIn('id', $ids)
            ->where('id', '>', 0)
            ->whereNull('deleted_at')
            ->where('registration_status', 'active')
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    private function activeDoctorsForClinic(Clinic $clinic): Collection
    {
        $day = now()->toDateString();
        $linkedIds = DB::table('clinic_doctors')
            ->where('clinic_id', $clinic->getKey())
            ->where('status', 'active')
            ->where(fn ($query) => $query->whereNull('started_at')->orWhereDate('started_at', '<=', $day))
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhereDate('ended_at', '>=', $day))
            ->pluck('doctor_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $legacyIds = Doctor::query()
            ->where('clinic_id', $clinic->getKey())
            ->doesntHave('clinicLinks')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $ids = array_values(array_unique(array_merge($linkedIds, $legacyIds)));
        if ($ids === []) {
            return collect();
        }

        return Doctor::query()
            ->whereIn('id', $ids)
            ->orderBy('surname')
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    private function positiveInteger(mixed $value): ?int
    {
        if (!is_scalar($value) || !preg_match('/^[1-9][0-9]*$/', (string) $value)) {
            return null;
        }

        return (int) $value;
    }
}
