<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminpanelMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $panel = Filament::getPanel('admin');
        $user = $request->user($panel->getAuthGuard());

        if (!$user instanceof User || !$user->canAccessPanel($panel)) {
            abort(403, 'У вас нет доступа в админ-панель.');
        }

        return $next($request);
    }
}
