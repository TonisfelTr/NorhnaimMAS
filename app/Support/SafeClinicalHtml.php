<?php

declare(strict_types=1);

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/** A display-only serializer: no attributes, remote resources, or executable markup. */
final class SafeClinicalHtml
{
    private const SAFE = [
        'p','div','br','hr','h1','h2','h3','h4','h5','h6','b','strong','i','em',
        'u','s','del','sub','sup','ol','ul','li','blockquote','pre','code',
        'table','caption','thead','tbody','tfoot','tr','th','td',
    ];
    private const DROP = [
        'script','style','iframe','frame','frameset','object','embed','template',
        'svg','math','noscript','head','meta','link','base','input','button','select',
        'textarea','audio','video','source','picture','canvas',
    ];

    public static function render(?string $html): string
    {
        $html = $html ?? '';
        if ($html === '') return '';
        // Plain text, oversized content and parser failures are always displayed as text.
        if (strlen($html) > 524288 || !class_exists(DOMDocument::class)
            || !preg_match('/<\s*\/?[a-z][a-z0-9:-]*(?:\s|\/?>)/i', $html)) {
            return self::plain($html);
        }
        $doc = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $doc->loadHTML(
                '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>'.$html.'</body></html>',
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT
            );
            $body = $doc->getElementsByTagName('body')->item(0);
            if (!$loaded || !$body) return self::plain($html);
            $out = '';
            $count = 0;
            foreach ($body->childNodes as $child) {
                $out .= self::node($child, 0, $count);
            }
            return $out;
        } catch (\Throwable) {
            // No silent truncation of clinical text. The original database value is never changed.
            return self::plain($html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function plain(string $value): string
    {
        return nl2br(self::escape($value), false);
    }

    private static function node(DOMNode $node, int $depth, int &$count): string
    {
        if (++$count > 30000 || $depth > 100) throw new \RuntimeException('Display tree limit');
        if ($node instanceof DOMText) return self::escape($node->nodeValue ?? '');
        if (!$node instanceof DOMElement) return '';
        $tag = strtolower($node->tagName);
        if (in_array($tag, self::DROP, true)) return '';
        if ($tag === 'img') {
            // No network requests or inline data URLs from stored clinical text.
            $alt = trim($node->getAttribute('alt'));
            return $alt === '' ? '' : self::escape($alt);
        }
        if ($tag === 'br' || $tag === 'hr') return '<'.$tag.'>';
        $children = '';
        foreach ($node->childNodes as $child) {
            $children .= self::node($child, $depth + 1, $count);
        }
        // Links are unwrapped, and all styles, event handlers and other attributes are discarded.
        return in_array($tag, self::SAFE, true) ? '<'.$tag.'>'.$children.'</'.$tag.'>' : $children;
    }
}
