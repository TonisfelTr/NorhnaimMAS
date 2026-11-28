<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class DenyPlatformAdminReceptionAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('doctors/reception', 'doctors/reception/*',
                'registration/registrar', 'registration/registrar/*')
            || $request->routeIs('doctors.reception.*', 'registration.registrar.*')) {
            $user = $request->user();
            abort_if($user instanceof User && $user->hasRole('admins'), 403,
                'Администраторам платформы недоступны регистратуры клиник.');
        }

        return $next($request);
    }
}
