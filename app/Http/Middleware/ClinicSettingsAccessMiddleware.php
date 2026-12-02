<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Clinic;
use App\Models\User;
use App\Services\ClinicAccessService;
use App\Services\ClinicSettingsEntry;
use App\Services\DoctorPricelistAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ClinicSettingsAccessMiddleware
{
    public static function allows(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        if ($user->hasRole('admins')) {
            return true;
        }

        $clinicAccess = app(ClinicAccessService::class);
        $doctorClinicId = (int) ($user->doctor?->clinic_id ?? 0);

        // Legacy doctor settings are scoped to the clinic in the doctor's profile.
        // If there is no doctor profile, the middleware only confirms that the
        // user has at least one clinic_admin membership; the target controller
        // must still authorize the exact clinic before reading or changing data.
        return $doctorClinicId > 0
            ? $clinicAccess->canManageClinic($user, $doctorClinicId)
            : $clinicAccess->hasAnyClinicAdminAccess($user);
    }

    /**
     * Kept for legacy callers. Platform-wide access comes from admins role,
     * never from a matching email address alone.
     */
    public static function isDedicatedAdmin(?User $user): bool
    {
        return $user !== null
            && strcasecmp(trim((string) $user->getRawOriginal('email')), 'admin@admin.ru') === 0
            && $user->hasRole('admins');
    }

    public static function isDedicatedDebugTester(?User $user): bool
    {
        return config('app.debug') === true && self::isDedicatedAdmin($user);
    }

    public static function isDebugTester(?User $user): bool
    {
        return self::allows($user);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $routeAction = $request->route()?->getActionName();
        $pricelistActions = [
            \App\Http\Controllers\Doctors\DoctorPricelistController::class . '@index',
            \App\Http\Controllers\Doctors\DoctorPricelistController::class . '@save',
            \App\Http\Controllers\Doctors\DoctorPricelistController::class . '@updateMode',
        ];
        if (in_array($routeAction, $pricelistActions, true)
            || $request->routeIs(...DoctorPricelistAccess::ROUTES)) {
            // DoctorPricelistController calls DoctorPricelistAccess on every action.
            // This exact-route pass-through is necessary for registered private
            // doctors and does not grant access to any other doctor-panel route.
            return $next($request);
        }

        if ($request->routeIs(...ClinicSettingsEntry::ROUTES)) {
            $clinicId = app(ClinicSettingsEntry::class)->clinicId($request->user());
            abort_unless($clinicId !== null, 403);

            foreach ([$request->query(), $request->all()] as $input) {
                if (array_key_exists('clinic_id', $input)) {
                    $value = $input['clinic_id'];
                    abort_unless(
                        (is_string($value) || is_int($value)) && (string) $value === (string) $clinicId,
                        403
                    );
                }
            }

            $clinic = Clinic::findOrFail($clinicId);
            $editsEmployees = $request->routeIs('doctors.settings.employees.update')
                || ($request->routeIs('doctors.settings.index.update') && $request->array('employees') !== []);
            if ($editsEmployees) {
                abort_unless(ClinicSettingsEntry::canManageEmployees($request->user()->doctor, $clinic), 403);
            }

            $request->attributes->set('clinic_settings_id', $clinicId);
            $request->attributes->set(ClinicSettingsEntry::REQUEST_CLINIC, $clinic);

            return $next($request);
        }

        abort_unless(self::allows($request->user()), 403);

        return $next($request);
    }
}
