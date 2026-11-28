<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Controllers\Doctors\HospitalImpersonationController;
use App\Models\Clinic;
use App\Services\ClinicAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class HospitalRoomContextMiddleware
{
    public const HOSPITAL_ATTRIBUTE = 'nh_managed_hospital';

    public function handle(Request $request, Closure $next): Response
    {
        $clinicAccess = app(ClinicAccessService::class);
        $actor = $request->user();
        $session = $request->session()->get(HospitalImpersonationController::SESSION_KEY);

        abort_unless($actor && is_array($session), 403);

        $actorId = (int) ($session['actor_user_id'] ?? 0);
        $originId = (int) ($session['origin_clinic_id'] ?? 0);
        $membershipClinicId = (int) ($session['membership_clinic_id'] ?? $originId);
        $targetId = (int) ($session['hospital_id'] ?? 0);
        $routeId = (int) $request->route('hospital');
        $startedAt = (int) ($session['started_at'] ?? 0);

        abort_unless(
            $actorId > 0
                && $actorId === (int) $actor->id
                && $originId > 0
                && $membershipClinicId > 0
                && $targetId > 0
                && $routeId === $targetId
                && $startedAt > 0
                && time() >= $startedAt
                && time() - $startedAt <= HospitalImpersonationController::MAX_MINUTES * 60,
            403
        );

        $origin = Clinic::query()
            ->whereKey($originId)
            ->whereNull('deleted_at')
            ->firstOrFail();

        $hospital = Clinic::query()
            ->whereKey($routeId)
            ->where('clinic_type', Clinic::TYPE_INPATIENT)
            ->whereNotNull('parent_clinic_id')
            ->whereNull('deleted_at')
            ->firstOrFail();

        abort_unless(
            $clinicAccess->isAncestorOrSelf($originId, $hospital->id)
                && $clinicAccess->canManageClinicFrom(
                    $actor,
                    $hospital->id,
                    $membershipClinicId
                ),
            403
        );

        $name = (string) $request->route()?->getName();
        $methods = [
            'doctors.hospital-impersonation.rooms.index' => 'GET',
            'doctors.hospital-impersonation.rooms.data' => 'GET',
            'doctors.hospital-impersonation.rooms.store' => 'POST',
            'doctors.hospital-impersonation.rooms.update' => 'POST',
            'doctors.hospital-impersonation.rooms.delete' => 'POST',
            'doctors.hospital-impersonation.rooms.layout' => 'POST',
        ];

        abort_unless(isset($methods[$name]) && $request->isMethod($methods[$name]), 403);

        $request->attributes->set(self::HOSPITAL_ATTRIBUTE, $hospital);

        return $next($request);
    }
}
