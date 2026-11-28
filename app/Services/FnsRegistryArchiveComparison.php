<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use InvalidArgumentException;
use ZipArchive;

/** Bounded, server-provisioned archive comparison. Does not authenticate the source or query FNS. */
final class FnsRegistryArchiveComparison
{
    private const MAX_ARCHIVE = 32 * 1024 * 1024;
    private const MAX_XML = 2 * 1024 * 1024;
    private const MAX_TOTAL = 64 * 1024 * 1024;
    private const MAX_FILES = 100;

    public function compare(string $path, string $inn, string $ogrn, string $kind, string $today): array
    {
        $prefix = match ($kind) {
            'legal_entity' => 'EGRUL',
            'individual_entrepreneur' => 'EGRIP',
            default => throw new InvalidArgumentException('Неизвестный тип заявителя.'),
        };
        if (!class_exists(ZipArchive::class) || !class_exists(\DOMDocument::class)) {
            throw new InvalidArgumentException('Необходимы расширения PHP ZIP и DOM.');
        }
        // Copy to an anonymous temporary file. Compare and hash exactly the same bytes.
        // Deployment must publish completed archives atomically in a private read-only directory.
        $input = @fopen($path, 'rb');
        if ($input === false) throw new InvalidArgumentException('Серверный архив недоступен.');
        $tmp = tmpfile();
        if ($tmp === false) {
            fclose($input);
            throw new InvalidArgumentException('Не удалось открыть временное хранилище.');
        }
        $zip = new ZipArchive();
        $opened = false;
        try {
            $stat = fstat($input);
            if (!$stat || ($stat['mode'] & 0170000) !== 0100000 || $stat['size'] < 1 || $stat['size'] > self::MAX_ARCHIVE) {
                throw new InvalidArgumentException('Допустим обычный ZIP-файл размером до 32 МБ.');
            }
            $copied = stream_copy_to_stream($input, $tmp, self::MAX_ARCHIVE + 1);
            if ($copied !== $stat['size'] || $copied > self::MAX_ARCHIVE || !fflush($tmp)) {
                throw new InvalidArgumentException('Архив изменился при чтении или превышает ограничение.');
            }
            $tempPath = stream_get_meta_data($tmp)['uri'];
            $digest = hash_file('sha256', $tempPath);
            if ($digest === false || $zip->open($tempPath, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
                throw new InvalidArgumentException('Не удалось прочитать ZIP-архив.');
            }
            $opened = true;
            if ($zip->numFiles < 1 || $zip->numFiles > self::MAX_FILES) {
                throw new InvalidArgumentException('Допустимо от 1 до 100 XML-файлов в архиве.');
            }
            $names = []; $total = 0; $results = [];
            // Validate every member; no extraction to disk, no recursive archives, no partial successes.
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                if (!$entry || !preg_match('/\A'.$prefix.'_(?:FULL_)?\d{4}-\d{2}-\d{2}_\d+\.xml\z/D', $entry['name'])
                    || isset($names[$entry['name']]) || $entry['size'] < 1 || $entry['size'] > self::MAX_XML
                    || ($entry['encryption_method'] ?? 0) !== 0) {
                    throw new InvalidArgumentException('В архиве допустимы только уникальные XML ФНС до 2 МБ без шифрования и вложенных путей.');
                }
                $names[$entry['name']] = true;
                $total += $entry['size'];
                if ($total > self::MAX_TOTAL) throw new InvalidArgumentException('Распакованные данные превышают 64 МБ.');
                $opsys = 0; $attributes = 0;
                if (!$zip->getExternalAttributesIndex($i, $opsys, $attributes)) {
                    throw new InvalidArgumentException('Не удалось проверить тип элемента ZIP.');
                }
                if ($opsys === ZipArchive::OPSYS_UNIX && !in_array(($attributes >> 16) & 0170000, [0, 0100000], true)) {
                    throw new InvalidArgumentException('Ссылки и специальные файлы в ZIP запрещены.');
                }
                $xml = $zip->getFromIndex($i, self::MAX_XML + 1);
                if ($xml === false || strlen($xml) !== $entry['size']) {
                    throw new InvalidArgumentException('Не удалось прочитать XML внутри ZIP.');
                }
                $results[] = app(FnsRegistryXmlComparison::class)->compare($xml,$inn,$ogrn,$kind,$today);
                unset($xml);
            }
            return self::summarize($results,$digest,$today);
        } finally {
            if ($opened) $zip->close();
            fclose($input);
            fclose($tmp);
        }
    }

    /** Select the most recent record within this single archive; never infer global registry absence. */
    public static function summarize(array $results, string $digest, string $today): array
    {
        if ($results === []) throw new InvalidArgumentException('Пустой архив.');
        $latestExport = max(array_column($results,'export_date'));
        $out = ['status'=>'not_in_archive','export_date'=>$latestExport,'record_date'=>null,'document_hash'=>$digest];
        foreach ($results as $r) {
            if ($r['status'] === 'ambiguous') {
                $out['status'] = 'ambiguous';
                $out['export_date'] = $r['export_date'];
                return $out;
            }
        }
        $records = array_values(array_filter($results,static fn(array $r): bool => $r['record_date'] !== null));
        if ($records === []) {
            if ($latestExport < (new DateTimeImmutable($today))->modify('-30 days')->format('Y-m-d')) $out['status'] = 'stale';
            return $out;
        }
        // Same-date conflicting evidence is ambiguous, even if one file was exported later.
        $latestDate = max(array_column($records,'record_date'));
        $newest = array_values(array_filter($records,static fn(array $r): bool => $r['record_date'] === $latestDate));
        usort($newest,static fn(array $a,array $b): int => strcmp($b['export_date'],$a['export_date']));
        $out['record_date'] = $latestDate;
        $out['export_date'] = $newest[0]['export_date'];
        $out['status'] = count(array_unique(array_column($newest,'status'))) > 1 ? 'ambiguous' : $newest[0]['status'];
        return $out;
    }
}
