<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The global sensitive-route exception renderer handles errors from the routing pipeline. */
final class EnsurePatientIdentityReviewPortalEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('patient_identity_review.enabled') === true, 404);
        $allowed = match ($request->route()?->getName()) {
            'patients.identity-review.index' => ['q'],
            'registration.identity-review.index' => ['clinic_id', 'target'],
            default => [],
        };
        abort_if(array_diff(array_keys($request->query->all()), $allowed) !== [], 422);
        return EnsurePatientRepresentativePortalEnabled::secure($next($request));
    }
}
