<?php

declare(strict_types=1);

namespace App\Billing;

use InvalidArgumentException;

/** RUB amounts are calculated in whole kopecks, never binary floating point. */
final class Money
{
    public const MAX_MINOR = 9999999999999999; // numeric(16, 2)
    public const TOPUP_MIN_MINOR = 10000;
    public const TOPUP_MAX_MINOR = 10000000;

    public static function minor(mixed $value): int
    {
        if ((!is_string($value) && !is_int($value))
            || !preg_match('/\A(-?)([0-9]{1,14})(?:\.([0-9]{1,2}))?\z/D', (string) $value, $m)) {
            throw new InvalidArgumentException('Invalid decimal monetary amount.');
        }
        $minor = (int) $m[2] * 100 + (int) str_pad($m[3] ?? '', 2, '0');
        return $m[1] === '-' ? -$minor : $minor;
    }

    public static function topup(mixed $value): int
    {
        if (!is_string($value) && !is_int($value)) {
            throw new InvalidArgumentException('Invalid top-up amount.');
        }
        $minor = self::minor(str_replace(',', '.', trim((string) $value)));
        if ($minor < self::TOPUP_MIN_MINOR || $minor > self::TOPUP_MAX_MINOR) {
            throw new InvalidArgumentException('Amount outside allowed limits.');
        }
        return $minor;
    }

    public static function decimal(int $minor): string
    {
        if ($minor > self::MAX_MINOR || $minor < -self::MAX_MINOR) {
            throw new InvalidArgumentException('Monetary amount outside supported precision.');
        }
        $abs = abs($minor);
        return ($minor < 0 ? '-' : '').intdiv($abs, 100).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function display(int $minor): string
    {
        [$rubles, $kopecks] = explode('.', self::decimal($minor));
        return preg_replace('/\B(?=(\d{3})+(?!\d))/', ' ', $rubles).','.$kopecks;
    }

    /** Keep the existing User::balance presentation contract (dot decimal separator). */
    public static function legacyDisplay(mixed $value): string
    {
        if (is_float($value)) { // Only for old data before its numeric migration, never ledger math.
            $value = number_format($value, 2, '.', '');
        }
        return str_replace(',', '.', self::display(self::minor($value ?? '0')));
    }
}
