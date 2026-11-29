<?php

declare(strict_types=1);

namespace App\Services;

final class DirectoryWorkplaceMap
{
    private const ZOOM = 17;

    public function url(string $address, mixed $latitude = null, mixed $longitude = null): ?string
    {
        $address = trim($address);
        $lat = is_numeric($latitude) ? (float) $latitude : null;
        $lon = is_numeric($longitude) ? (float) $longitude : null;

        if ($lat !== null && $lon !== null && is_finite($lat) && is_finite($lon)
            && abs($lat) <= 90 && abs($lon) <= 180 && ($lat != 0.0 || $lon != 0.0)) {
            $point = self::decimal($lon) . ',' . self::decimal($lat);
            $params = [
                'll' => $point,
                'z' => self::ZOOM,
                'whatshere' => ['point' => $point, 'zoom' => self::ZOOM],
            ];
        } elseif ($address !== '') {
            $params = ['mode' => 'search', 'text' => $address, 'z' => self::ZOOM];
        } else {
            return null;
        }

        return 'https://yandex.ru/map-widget/v1/?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    public static function qualifiedAddress(string $street, string $city): string
    {
        $street = trim($street);
        $city = trim($city);
        if ($street === '' || $city === '') {
            return $street;
        }

        $cityWord = preg_quote($city, '~');
        if (preg_match('~(?:^|[,;])\s*' . $cityWord . '(?![\p{L}\p{N}-])~iu', $street)
            || preg_match('~(?<![\p{L}\p{N}])(?:г(?:ород)?|пгт|рп|пос[её]лок|пос|село|деревня|дер|станица|п|с)[.\s]+\p{L}~iu', $street)) {
            return $street;
        }

        // Bare city names occur both before “ул. Лесная” and before “Лесная улица”.
        $parts = preg_split('/\s*[,;]\s*/u', $street, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $streetKind = '~(?<!\p{L})(?:ул(?:ица)?|просп(?:ект)?|пр-т|пер(?:еулок)?|бульвар|площадь|шоссе|проезд|наб(?:ережная)?)(?!\p{L})~iu';
        for ($i = 1; $i < count($parts); $i++) {
            $before = $parts[$i - 1];
            if (preg_match($streetKind, $parts[$i])
                && preg_match('~^\p{L}[\p{L}\s-]*$~u', $before)
                && !preg_match('~(?:^|\s)(?:область|обл|край|район|р-н|респ(?:ублика)?|округ|Россия)$~iu', $before)
                && !preg_match($streetKind, $before)) {
                return $street;
            }
        }

        return $city . ', ' . $street;
    }

    public static function sameAddress(string $left, string $right): bool
    {
        $left = self::addressKey($left);

        return $left !== '' && $left === self::addressKey($right);
    }

    private static function decimal(float $number): string
    {
        return rtrim(rtrim(number_format($number, 8, '.', ''), '0'), '.');
    }

    private static function addressKey(string $address): string
    {
        $text = str_replace('ё', 'е', mb_strtolower($address, 'UTF-8'));
        $words = preg_split('/[\s,.]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $abbreviations = [
            'область' => 'обл', 'город' => 'г', 'улица' => 'ул', 'переулок' => 'пер',
            'проспект' => 'пр-кт', 'площадь' => 'пл', 'дом' => 'д',
            'корпус' => 'корп', 'строение' => 'стр',
        ];

        return implode(' ', array_map(static fn (string $word): string => $abbreviations[$word] ?? $word, $words));
    }
}
