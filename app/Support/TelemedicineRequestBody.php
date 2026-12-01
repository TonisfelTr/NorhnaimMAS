<?php

declare(strict_types=1);

namespace App\Support;

/** Internal bridge requests carry small signed JSON objects, not arbitrary bodies. */
final class TelemedicineRequestBody
{
    public const MAX_BYTES = 16384;

    /** Call before signature verification. This is an application-level limit. */
    public static function rejectionStatus(string $body, bool $isJson): ?int
    {
        if (strlen($body) > self::MAX_BYTES) return 413;
        if (!$isJson) return 415;
        return null;
    }

    /** Decode only the exact bytes that passed signature verification. */
    public static function decode(string $body): ?array
    {
        if (!str_starts_with(ltrim($body, " \r\n\t"), '{')) return null;
        try {
            $decoded = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        return is_array($decoded) ? $decoded : null;
    }
}
