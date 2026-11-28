<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;

/** Run account/session restrictions before Filament checks canAccessPanel(). */
final class AuthenticateAdminPanel extends Authenticate
{
    public function handle($request, Closure $next, ...$guards)
    {
        // The admin panel uses the web session guard. Select the panel guard
        // before resolving the request user, just as Filament does itself.
        $this->auth->shouldUse(Filament::getAuthGuard());

        // Laravel prioritizes Authenticate ahead of ordinary route middleware.
        // Keep these checks inside the prioritized authentication middleware,
        // so forbidden accounts are logged out before Filament can abort(403).
        return app(DevelopmentAccountsAuthenticationMiddleware::class)->handle(
            $request,
            fn ($request) => app(EnsureAccountNotBanned::class)->handle(
                $request,
                fn ($request) => parent::handle($request, $next, ...$guards),
            ),
        );
    }
}
