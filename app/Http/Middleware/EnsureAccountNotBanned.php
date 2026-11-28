<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Banned;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class EnsureAccountNotBanned
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user instanceof User || !Banned::isActiveFor($user->getKey())) {
            return $next($request);
        }

        // Only invalidate the affected session. A future login must pass the same ban check.
        if ($request->hasSession()) {
            $guard = Auth::guard('web');
            if ((string) $guard->id() === (string) $user->getKey()) {
                $guard->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
        }

        $message = 'Ваш аккаунт заблокирован.';
        $response = $request->expectsJson()
            ? response()->json(['message' => $message], 403)
            : response($message, 403);

        return $response->header('Cache-Control', 'no-store');
    }
}
