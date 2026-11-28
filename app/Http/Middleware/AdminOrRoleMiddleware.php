<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Middleware\RoleMiddleware;

class AdminOrRoleMiddleware extends RoleMiddleware
{
    public function handle($request, Closure $next, $role, $guard = null)
    {
        $user = Auth::guard($guard)->user();

        if ($user && method_exists($user, 'hasRole') && $user->hasRole('admins')) {
            return $next($request);
        }

        // Preserve Spatie's original guard, Passport and exception behavior.
        return parent::handle($request, $next, $role, $guard);
    }
}
