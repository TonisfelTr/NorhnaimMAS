<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\DevelopmentAuthAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class DevelopmentAccountsAuthenticationMiddleware
{
    public const array DEVELOPMENT_ACCOUNTS = DevelopmentAuthAccess::DEVELOPMENT_ACCOUNTS;

    public function handle(Request $request, Closure $next): Response
    {
        if (DevelopmentAuthAccess::localDebug()) {
            return $next($request);
        }

        $user = $request->user();
        $message = 'Неправильный логин или пароль.';

        if ($user instanceof User && !DevelopmentAuthAccess::allowsAccount($user->email)) {
            if ($request->hasSession()) {
                $guard = Auth::guard('web');
                if ((string) $guard->id() === (string) $user->getAuthIdentifier()) {
                    $guard->logout();
                    $request->session()->invalidate();
                    $request->session()->regenerateToken();
                }
            }

            if ($request->expectsJson() || $request->is('api/*', 'livewire/*') || !$request->hasSession()) {
                $response = $request->expectsJson()
                    ? response()->json(['message' => $message], 403)
                    : response($message, 403);
                return $response->header('Cache-Control', 'no-store');
            }

            return redirect()->route('main.index')
                ->withErrors(['email' => $message])
                ->with('open_modal', 'authorization-block')
                ->with('auth_mode', 'login');
        }

        // Do not apply the login-only restriction to registration/password-reset forms.
        if ($request->routeIs('laboratory.login.submit')
            && !DevelopmentAuthAccess::allowsAccount($request->input('email'))) {
            throw ValidationException::withMessages(['email' => $message]);
        }

        if ($request->routeIs('actions.login')
            && !DevelopmentAuthAccess::allowsAccount($request->input('email'))) {
            if ($request->expectsJson()) {
                throw ValidationException::withMessages(['email' => $message]);
            }
            return redirect()->back()
                ->withInput($request->only('email', 'remember_me'))
                ->withErrors(['email' => $message])
                ->with('open_modal', 'authorization-block')
                ->with('auth_mode', 'login');
        }

        return $next($request);
    }
}
