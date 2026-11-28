<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\OrganizationSiteRegistration;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureOrganizationSitePortalEnabled
{
    public function handle(Request $request,Closure $next): Response
    {
        abort_unless(OrganizationSiteRegistration::enabled(),404);
        $allowed=in_array($request->route()?->getName(),['registration.sites.index','registration.sites.review'],true)?['page']:[];
        abort_if(array_diff(array_keys($request->query->all()),$allowed)!==[],422);
        return EnsurePatientRepresentativePortalEnabled::secure($next($request));
    }
}
