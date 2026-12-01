<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prepend(\App\Http\Middleware\ApplicationSecurityHeaders::class);
        $middleware->redirectGuestsTo(fn () => '/');
        $middleware->web(append: [
            \App\Http\Middleware\HospitalImpersonationGuard::class,
            \App\Http\Middleware\DevelopmentAccountsAuthenticationMiddleware::class,
            \App\Http\Middleware\EnsureAccountNotBanned::class,
            \App\Http\Middleware\DenyPlatformAdminReceptionAccess::class,
            \App\Http\Middleware\RegistrationAccessMiddleware::class,
            \App\Http\Middleware\IssueRealtimeSubscriptionGrant::class
        ]);
        // Reject platform administrators before implicit route-model binding.
        $middleware->prependToPriorityList(
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\DenyPlatformAdminReceptionAccess::class
        );
        $middleware->api(append: [
            \App\Http\Middleware\DevelopmentAccountsAuthenticationMiddleware::class,
            \App\Http\Middleware\EnsureAccountNotBanned::class,
        ]);
        $middleware->alias([
            'ClinicSettingsAccessMiddleware' =>
                \App\Http\Middleware\ClinicSettingsAccessMiddleware::class,
            'role' => \App\Http\Middleware\AdminOrRoleMiddleware::class,
            'permission' => \App\Http\Middleware\AdminOrPermissionMiddleware::class,
            'role_or_permission' => \App\Http\Middleware\AdminOrRoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->respond(function (\Symfony\Component\HttpFoundation\Response $response) {
            return \App\Http\Middleware\ApplicationSecurityHeaders::protect(request(), $response);
        });
        // Sensitive representative forms must never fall back to Ignition or flash validation input.
        $exceptions->render(function (\Throwable $error, \Illuminate\Http\Request $request) {
            return \App\Http\Middleware\ProtectRegisteredStaffWorkspace::renderException($error,$request)
                ?? \App\Http\Middleware\EnsurePatientRepresentativePortalEnabled::renderException($error, $request);
        });
    })->create();
