<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Middleware\PermissionMiddleware;

class AdminOrPermissionMiddleware extends PermissionMiddleware
{
    public function handle($request, Closure $next, $permission, $guard = null)
    {
        $user = Auth::guard($guard)->user();

        if ($user && method_exists($user, 'hasRole') && $user->hasRole('admins')) {
            return $next($request);
        }

        // Preserve Spatie's original canAny(), guard and exception behavior.
        return parent::handle($request, $next, $permission, $guard);
    }
}
