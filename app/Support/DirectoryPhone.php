<?php

declare(strict_types=1);

namespace App\Support;

final class DirectoryPhone
{
    /** Recognized prefixes for compact numbers. Longer area codes take precedence. */
    public const AREA_CODES = [
        '38241', '38243', '38244', '38245', '38246', '38247', '38249',
        '38251', '38252', '38253', '38254', '38255', '38256', '38257', '38258', '38259',
        '3822', '3823', '383', '495', '499', '812', '800',
    ];

    /** @return array{number:string,href:?string}|null */
    public static function format(?string $value): ?array
    {
        $original = trim((string) $value);
        if ($original === '') {
            return null;
        }

        $text = $original;
        $extension = '';
        if (preg_match('/(?:;ext=|(?:доб(?:авочный)?\.?|доп\.?|вн\.?|ext(?:ension)?\.?|[xх#])\s*[:.]?\s*)([0-9]{1,10})\s*$/iu', $text, $match, PREG_OFFSET_CAPTURE)) {
            $text = rtrim(substr($text, 0, $match[0][1]));
            $extension = $match[1][0];
        }

        $digits = preg_replace('/[^0-9]/', '', $text);
        if (!preg_match('/^\+?[0-9\s().\p{Pd}]+$/uD', $text) || strlen($digits) < 3 || strlen($digits) > 15) {
            return ['number' => $original, 'href' => null];
        }

        $international = str_starts_with($text, '+');
        $national = (!$international && strlen($digits) === 10)
            || (strlen($digits) === 11 && ($digits[0] === '7' || (!$international && $digits[0] === '8')));
        if ($national) {
            $local = substr($digits, -10);
            $dial = '+7' . $local;
            $nationalText = strlen($digits) === 11 ? preg_replace('/^\+?[78][\s.\p{Pd}]*/u', '', $text) : $text;
            $code = self::areaCode($local, $nationalText);
            if ($code !== null) {
                $subscriber = substr($local, strlen($code));
                $headLength = strlen($subscriber) - 4;
                $separator = $headLength === 3 ? ' ' : '-';
                $text = '+7 (' . $code . ') ' . substr($subscriber, 0, $headLength)
                    . $separator . substr($subscriber, -4, 2) . '-' . substr($subscriber, -2);
            }
        } else {
            $dial = ($international ? '+' : '') . $digits;
        }

        return [
            'number' => $text . ($extension === '' ? '' : ' доб. ' . $extension),
            'href' => 'tel:' . $dial . ($extension === '' ? '' : ';ext=' . $extension),
        ];
    }

    private static function areaCode(string $national, string $written): ?string
    {
        if ($national[0] === '9') {
            return substr($national, 0, 3);
        }
        if (preg_match('/^(?:\(\s*([0-9]{3,5})\s*\)|([0-9]{3,5})[\s.\p{Pd}]+)/u', $written, $matches)) {
            return $matches[1] !== '' ? $matches[1] : $matches[2];
        }
        foreach (self::AREA_CODES as $code) {
            if (str_starts_with($national, $code)) {
                return $code;
            }
        }

        return null;
    }
}
