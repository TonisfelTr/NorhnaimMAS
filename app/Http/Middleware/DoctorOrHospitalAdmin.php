<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\TelemedicineJournalAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DoctorOrHospitalAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user, 403);

        if ($user->hasRole('admins')) {
            return $next($request);
        }

        // This exception is only for the medical-card route. The controller
        // still checks the specific patient and clinic through TelemedicineJournalAccess.
        if (
            $request->routeIs('doctors.patients.medical_card')
            && app(TelemedicineJournalAccess::class)->hasAdministrativeClinic($user)
        ) {
            return $next($request);
        }

        $isNurseRole = $user->hasRole('nurses') || $user->hasRole('nurse');
        $hasNurseProfile = method_exists($user, 'nurse')
            && (int) ($user->nurse?->clinic_id ?? 0) > 0;

        if (
            $request->routeIs('doctors.patients.medical_card')
            && $isNurseRole
            && $hasNurseProfile
        ) {
            return $next($request);
        }

        abort_unless($user->hasRole('doctors'), 403);

        return app(DoctorHardLockMiddleware::class)->handle($request, $next);
    }
}
