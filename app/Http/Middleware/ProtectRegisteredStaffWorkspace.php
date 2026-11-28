<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class ProtectRegisteredStaffWorkspace
{
    public function handle(Request $request, Closure $next): Response
    {
        return self::secure($next($request));
    }

    private static function secure(Response $response): Response
    {
        $response->headers->set('Cache-Control','private, no-store, max-age=0');
        $response->headers->set('Referrer-Policy','no-referrer');
        $response->headers->set('X-Robots-Tag','noindex, nofollow');
        $response->headers->set('X-Frame-Options','DENY');
        $response->headers->set('X-Content-Type-Options','nosniff');
        return $response;
    }

    public static function renderException(Throwable $error, Request $request): ?Response
    {
        $lab = $request->is('registration/laboratory','registration/laboratory/*');
        if (!$lab && !$request->is('registration/registrar','registration/registrar/*')) return null;
        if ($error instanceof ValidationException) {
            // Return fixed fields/messages, never raw submitted values or an arbitrary
            // results.* key. Do not copy lab results into old session input.
            $errors = [];
            $fields = $lab ? ['q','status','action','results'] : ['clinic_id','date','q','patient_id','doctor_id','appointment_datetime'];
            foreach (array_keys($error->errors()) as $key) {
                $field = explode('.',(string)$key,2)[0];
                if (in_array($field,$fields,true)) $errors[$field] = ['Проверьте значение и актуальность сведений.'];
            }
            if ($errors === []) $errors[$lab?'results':'appointment_datetime'] = ['Проверьте сведения формы.'];
            if ($request->expectsJson()) return self::secure(response()->json(['message'=>'Проверьте сведения формы.','errors'=>$errors],422));
            $route = $lab ? 'registration.laboratory.index' : 'registration.registrar.index';
            $parameters = [];
            $research = $request->route('research');
            if ($lab && is_scalar($research) && preg_match('/\A[0-9]{1,18}\z/',(string)$research)) {
                $route = 'registration.laboratory.edit';
                $parameters['research'] = $research;
            }
            return self::secure(redirect()->route($route,$parameters)->withErrors($errors));
        }
        $status = match(true) {
            $error instanceof AuthenticationException => 401,
            $error instanceof ModelNotFoundException => 404,
            $error instanceof HttpExceptionInterface => $error->getStatusCode(),
            default => 500,
        };
        if ($status < 400 || $status > 599) $status = 500;
        $message = match($status) {
            401 => 'Необходимо войти в систему.',
            403 => 'Доступ запрещён.',
            404 => 'Запись недоступна.',
            409 => 'Состояние записи изменилось. Обновите страницу.',
            419 => 'Сессия истекла. Откройте раздел заново.',
            422 => 'Проверьте сведения формы.',
            429 => 'Слишком много запросов. Повторите позднее.',
            default => 'Раздел временно недоступен.',
        };
        $response = $request->expectsJson() ? response()->json(['message'=>$message],$status)
            : response($message,$status)->header('Content-Type','text/plain; charset=UTF-8');
        if ($error instanceof HttpExceptionInterface) {
            foreach ($error->getHeaders() as $name=>$value) {
                if (!is_scalar($value)) continue;
                if ($status===429 && strtolower($name)==='retry-after' && ctype_digit((string)$value)) $response->headers->set('Retry-After',(string)$value);
                if ($status===405 && strtolower($name)==='allow' && preg_match('/\A[A-Z, ]+\z/',(string)$value)) $response->headers->set('Allow',(string)$value);
            }
        }
        return self::secure($response);
    }
}
