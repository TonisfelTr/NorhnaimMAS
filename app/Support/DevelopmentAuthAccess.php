<?php

declare(strict_types=1);

namespace App\Support;

final class DevelopmentAuthAccess
{
    public const array DEVELOPMENT_ACCOUNTS = [
        'admin@admin.ru',
        'doctor@doctor.ru',
        'patient@patient.ru',
    ];

    public static function localDebug(): bool
    {
        return app()->environment('local', 'testing')
            && config('app.debug') === true;
    }

    public static function duskEnabled(): bool
    {
        return self::localDebug() && config('development_auth.dusk_enabled') === true;
    }

    public static function isDevelopmentEmail(mixed $email): bool
    {
        return is_string($email)
            && in_array(mb_strtolower(trim($email)), self::DEVELOPMENT_ACCOUNTS, true);
    }

    public static function allowsAccount(mixed $email): bool
    {
        return !self::isDevelopmentEmail($email) || self::localDebug();
    }
}
