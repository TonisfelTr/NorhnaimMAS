<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;

/** Compares an operator-supplied FNS integration XML, not its authenticity. */
final class FnsRegistryXmlComparison
{
    public function compare(string $xml, string $inn, string $ogrn, string $kind, string $today): array
    {
        $types = [
            'legal_entity' => ['EGRUL', 'СвЮЛ', 'ИНН', 'ОГРН', 10, 13],
            'individual_entrepreneur' => ['EGRIP', 'СвИП', 'ИННФЛ', 'ОГРНИП', 12, 15],
        ];
        if (!isset($types[$kind])) throw new InvalidArgumentException('Неизвестный тип заявителя.');
        [$rootName, $nodeName, $innAttr, $ogrnAttr, $innLength, $ogrnLength] = $types[$kind];
        if (strlen($inn) !== $innLength || strlen($ogrn) !== $ogrnLength
            || !PublicRegistrationService::validInn($inn) || !PublicRegistrationService::validOgrn($ogrn)) {
            throw new InvalidArgumentException('В заявке отсутствуют корректные ИНН и ОГРН/ОГРНИП.');
        }
        if ($xml === '' || strlen($xml) > 2097152 || str_contains($xml, "\0")
            || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw new InvalidArgumentException('Недопустимый XML: размер до 2 МБ, без DTD и сущностей.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = new DOMDocument();
            $doc->resolveExternals = false;
            $doc->substituteEntities = false;
            $doc->validateOnParse = false;
            if (!$doc->loadXML($xml, LIBXML_NONET) || $doc->doctype !== null) {
                throw new InvalidArgumentException('Не удалось разобрать XML ФНС.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $root = $doc->documentElement;
        if (!$root || $root->tagName !== $rootName || !in_array($root->namespaceURI, [null, ''], true)) {
            throw new InvalidArgumentException('Ожидается интеграционный XML '.$rootName.' ФНС.');
        }
        $export = $root->getAttribute('ДатаВыг');
        if (!$this->validDate($export) || !$this->validDate($today) || $export > $today) {
            throw new InvalidArgumentException('Некорректная дата формирования XML.');
        }
        $cutoff = (new DateTimeImmutable($today))->modify('-30 days')->format('Y-m-d');
        $result = ['status'=>'not_in_file', 'export_date'=>$export, 'record_date'=>null,
            'document_hash'=>hash('sha256', $xml)];
        $matches = [];
        foreach ($root->childNodes as $node) {
            if (!$node instanceof DOMElement) continue;
            if ($node->tagName !== $nodeName || !in_array($node->namespaceURI, [null, ''], true)) {
                throw new InvalidArgumentException('Неизвестный элемент интеграционного XML ФНС.');
            }
            $rowInn = $node->getAttribute($innAttr);
            $rowOgrn = $node->getAttribute($ogrnAttr);
            if ($rowInn !== $inn && $rowOgrn !== $ogrn) continue;
            $matches[] = [$rowInn, $rowOgrn, $node->getAttribute('ДатаВып')];
            if (count($matches) > 1) break;
        }
        if (count($matches) > 1) {
            $result['status'] = 'ambiguous';
            return $result;
        }
        if ($matches === []) {
            if ($export < $cutoff) $result['status'] = 'stale';
            return $result;
        }
        [$rowInn, $rowOgrn, $recordDate] = $matches[0];
        if (!$this->validDate($recordDate) || $recordDate > $export) {
            throw new InvalidArgumentException('Некорректная дата сведений о заявителе.');
        }
        $result['record_date'] = $recordDate;
        if ($export < $cutoff || $recordDate < $cutoff) {
            $result['status'] = 'stale';
        } elseif ($rowInn !== $inn || $rowOgrn !== $ogrn) {
            $result['status'] = 'mismatch';
        } else {
            $result['status'] = 'matched_identifiers';
        }
        return $result;
    }

    private function validDate(string $date): bool
    {
        return preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $date, $parts) === 1
            && checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]);
    }
}
