<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\PatientRepresentativeVerification as Verification;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Sensitive verification portals. Never return exception messages or debug data. */
final class EnsurePatientRepresentativePortalEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('patient_representatives.verification_enabled') === true
            && config('patient_identity_review.enabled') === true, 404);
        abort_unless(Verification::schemaReady(), 503);
        $allowed = match ($request->route()?->getName()) {
            'patients.representatives.index' => ['q', 'requests_page', 'accounts_page'],
            'registration.representatives.index' => ['clinic_id'],
            default => [],
        };
        abort_if(array_diff(array_keys($request->query->all()), $allowed) !== [], 422);

        return self::secure($next($request));
    }

    /**
     * The routing pipeline can render a controller exception before handle() resumes.
     * Register this with Laravel's exception renderer, not just a middleware catch.
     * Use the path as well as the route boundary so early auth/CSRF/404 errors are covered.
     * Returning null leaves all other sections' exception handling unchanged.
     */
    public static function renderException(Throwable $error, Request $request): ?Response
    {
        if (!$request->is(
            'patient/representatives', 'patient/representatives/*',
            'registration/representatives', 'registration/representatives/*',
            'patient/identity-review', 'patient/identity-review/*',
            'registration/identity-review', 'registration/identity-review/*',
            'registration/memberships', 'registration/memberships/*',
            'registration/sites', 'registration/sites/*'
        )) {
            return null;
        }

        $status = match (true) {
            $error instanceof AuthenticationException => 401,
            $error instanceof ValidationException => 422,
            $error instanceof ModelNotFoundException => 404,
            $error instanceof HttpExceptionInterface => $error->getStatusCode(),
            $error instanceof HttpResponseException => $error->getResponse()->getStatusCode(),
            default => 500,
        };
        if ($status < 400 || $status > 599) {
            $status = 500;
        }

        $response = self::error($status);
        // Only allow known protocol headers, never a Location, debug header or arbitrary body.
        if ($error instanceof HttpExceptionInterface) {
            foreach ($error->getHeaders() as $name => $value) {
                if (!is_string($value) && !is_int($value)) {
                    continue;
                }
                if ($status === 429 && strtolower($name) === 'retry-after'
                    && ctype_digit((string) $value)) {
                    $response->headers->set('Retry-After', (string) $value);
                }
                if ($status === 405 && strtolower($name) === 'allow'
                    && preg_match('/^[A-Z, ]+$/D', (string) $value)) {
                    $response->headers->set('Allow', (string) $value);
                }
            }
        }

        return self::secure($response);
    }

    public static function secure(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
        return $response;
    }

    private static function error(int $status): Response
    {
        $message = match ($status) {
            401 => 'Войдите в систему через главную страницу и повторите действие.',
            403 => 'Доступ запрещён.',
            404 => 'Раздел или заявка недоступны. Проверьте клинику, номер заявки и код.',
            405 => 'Метод запроса недоступен.',
            409 => 'Состояние изменилось или связь уже подтверждена. Начните проверку заново.',
            419 => 'Сессия истекла. Откройте раздел заново.',
            422 => 'Проверьте реквизиты и подтверждения. Введите данные заново.',
            429 => 'Слишком много запросов. Повторите попытку позднее.',
            default => 'Раздел временно недоступен.',
        };
        return response($message, $status)->header('Content-Type', 'text/plain; charset=UTF-8');
    }
}
