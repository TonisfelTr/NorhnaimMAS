<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

class AdminOrRoleOrPermissionMiddleware extends RoleOrPermissionMiddleware
{
    public function handle($request, Closure $next, $roleOrPermission, $guard = null)
    {
        $user = Auth::guard($guard)->user();

        if ($user && method_exists($user, 'hasRole') && $user->hasRole('admins')) {
            return $next($request);
        }

        // Preserve Spatie's original role-or-permission semantics.
        return parent::handle($request, $next, $roleOrPermission, $guard);
    }
}
