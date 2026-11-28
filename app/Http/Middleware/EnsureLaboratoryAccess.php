<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureLaboratoryAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user, 403);
        // Publicly registered accounts must use their scoped workspace, not a legacy clinic-wide role.
        abort_if(\App\Models\RegistrationRequest::query()->where('user_id',$user->id)->exists(),403);

        if ($user->hasRole('admins')) {
            return $next($request);
        }

        abort_unless(
            $user->hasRole('laborant') && $user->laboratory_clinic_id,
            403
        );

        return $next($request);
    }
}
