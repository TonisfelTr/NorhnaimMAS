<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Baseline for dynamic responses; preserve route-specific stronger policies. */
final class ApplicationSecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        return self::protect($request, $next($request));
    }

    public static function protect(Request $request, Response $response): Response
    {
        $headers = $response->headers;
        foreach ([
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'same-origin',
        ] as $name => $value) {
            if (!$headers->has($name)) {
                $headers->set($name, $value);
            }
        }
        // Do not impose a script-src, connect-src or form-action policy until
        // Livewire, Filament, payment redirects and WebRTC have been browser-tested.
        if (!$headers->has('Content-Security-Policy')
            && str_contains(strtolower((string) $headers->get('Content-Type')), 'text/html')) {
            $ancestors = strtoupper((string) $headers->get('X-Frame-Options')) === 'DENY' ? "'none'" : "'self'";
            $headers->set('Content-Security-Policy', "object-src 'none'; base-uri 'self'; frame-ancestors " . $ancestors);
        }
        // Session-backed HTML and API responses may contain personal data, CSRF
        // tokens or authenticated content. Do not allow shared/browser caches.
        if ($request->hasSession() || !$request->isMethodSafe()
            || $request->is('admin', 'admin/*', 'livewire/*', 'telemedicine/*', 'internal/*')) {
            $headers->set('Cache-Control', 'private, no-store, max-age=0');
        }
        if ($request->is('telemedicine/*', 'internal/telemedicine/*')) {
            $headers->set('Referrer-Policy', 'no-referrer');
        }
        if ($request->isSecure() && !app()->environment('local', 'testing')
            && !$headers->has('Strict-Transport-Security')) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000');
        }
        return $response;
    }
}
