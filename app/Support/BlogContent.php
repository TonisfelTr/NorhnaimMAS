<?php

declare(strict_types=1);

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Illuminate\Support\Str;

/**
 * Sanitize BOTH Markdown output and legacy Filament HTML before using {!! !!}.
 * Blog authors cannot embed arbitrary HTML/images; images use Spatie placeholders.
 */
final class BlogContent
{
    private const SAFE_ELEMENTS = [
        'p', 'br', 'hr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'strong', 'b', 'em', 'i',
        'u', 'del', 's', 'ul', 'ol', 'li', 'blockquote', 'pre', 'code', 'a',
    ];

    private const DROP_WITH_CONTENT = [
        'script', 'style', 'svg', 'math', 'iframe', 'object', 'embed',
        'form', 'input', 'textarea', 'button', 'select', 'option', 'video',
        'audio', 'picture', 'img', 'source', 'canvas', 'meta', 'link',
        'template', 'noscript', 'base', 'frame', 'frameset',
    ];

    public static function render(?string $content): string
    {
        $content = trim($content ?? '');
        if ($content === '') {
            return '';
        }

        // Preserve old Filament posts while removing all unsafe attributes/tags.
        $legacy = (bool) preg_match('/<\s*\/?(?:p|div|h[1-6]|ul|ol|li|br|strong|em|blockquote|a|pre)\b/i', $content);
        $html = $legacy ? $content : Str::markdown($content, [
            // Keep the editor's <u> formatting; the reconstructed allowlist
            // below strips every unsafe element and attribute before output.
            'html_input' => 'allow',
            'allow_unsafe_links' => false,
        ]);

        return self::sanitizeFragment($html);
    }

    private static function sanitizeFragment(string $html): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $document->loadHTML(
                '<?xml encoding="UTF-8"><div id="nh-blog-safety-root">'.$html.'</div>',
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$loaded) {
            return '<p>'.e(strip_tags($html)).'</p>';
        }
        $root = $document->getElementById('nh-blog-safety-root');
        if (!$root) {
            return '<p>'.e(strip_tags($html)).'</p>';
        }
        $result = '';
        foreach ($root->childNodes as $child) {
            $result .= self::safeNode($child);
        }
        return $result;
    }

    private static function safeNode(DOMNode $node): string
    {
        if ($node instanceof DOMText) {
            return e($node->nodeValue);
        }
        if (!$node instanceof DOMElement) {
            return '';
        }
        $tag = strtolower($node->tagName);
        if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
            return '';
        }
        $children = '';
        foreach ($node->childNodes as $child) {
            $children .= self::safeNode($child);
        }
        if ($tag === 'hr' || $tag === 'br') {
            return '<'.$tag.'>';
        }
        if ($tag === 'a') {
            $href = self::safeHref($node->getAttribute('href'));
            return $href === null
                ? $children
                : '<a href="'.e($href).'" rel="nofollow noopener noreferrer">'.$children.'</a>';
        }
        if (in_array($tag, self::SAFE_ELEMENTS, true)) {
            return '<'.$tag.'>'.$children.'</'.$tag.'>';
        }
        // Unknown/formatting tags are not emitted; their harmless text is kept.
        return $children;
    }

    private static function safeHref(string $value): ?string
    {
        $url = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return null;
        }
        if (str_starts_with($url, '#') || preg_match('~^/(?!/)~', $url)) {
            return $url;
        }
        if (!preg_match('~^https?://~i', $url)) {
            return null;
        }
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) && $host !== '' ? $url : null;
    }
}
