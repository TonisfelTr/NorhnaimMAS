<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Defense-in-depth for /blog; does not affect the rest of the clinical app. */
final class BlogSecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        // Keep compatible with the current inline scripts, Vite, Bootstrap and editor.
        // This is a partial CSP, NOT a strict script-src policy.
        $response->headers->set('Content-Security-Policy',
            "object-src 'none'; base-uri 'self'; frame-ancestors 'none'; form-action 'self'"
        );
        if ($request->routeIs('main.blog.create', 'main.blog.edit') || !$request->isMethodSafe()) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }
        return $response;
    }
}
