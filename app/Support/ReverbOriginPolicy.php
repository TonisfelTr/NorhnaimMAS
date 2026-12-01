<?php

declare(strict_types=1);

namespace App\Support;

final class ReverbOriginPolicy
{
    public static function allowed(string $environment, string $appUrl, string $configured): array
    {
        $local = in_array($environment, ['local', 'testing'], true);
        if (trim($configured) === '') {
            if ($local) {
                return ['*']; // Existing development/phone test behavior only.
            }
            $configured = (string) parse_url($appUrl, PHP_URL_HOST);
        }
        $hosts = [];
        foreach (explode(',', $configured) as $entry) {
            $host = strtolower(trim($entry));
            if ($host === '*' && $local) {
                return ['*'];
            }
            if ($host !== '' && (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                || preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D', $host))) {
                $hosts[] = $host;
            }
        }
        // An empty list denies all origins. Never fall back to wildcard on deployment.
        return array_values(array_unique($hosts));
    }
}
