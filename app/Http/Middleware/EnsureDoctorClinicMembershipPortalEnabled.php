<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\DoctorClinicMembershipService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureDoctorClinicMembershipPortalEnabled
{
    public function handle(Request $request,Closure $next): Response
    {
        abort_unless(DoctorClinicMembershipService::enabled(),404);
        $allowed = match ($request->route()?->getName()) {
            'registration.memberships.index' => ['q','page'],
            'registration.memberships.review' => ['page','memberships_page'],
            default => [],
        };
        abort_if(array_diff(array_keys($request->query->all()),$allowed) !== [],422);
        return EnsurePatientRepresentativePortalEnabled::secure($next($request));
    }
}
