<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Topic;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Embedded media blocks are reserved tokens; their position is independent of line endings:
 * [[nh-image:123]] or [[nh-carousel:123,456]].
 * Unsaved editor files temporarily use new-UUID in place of media IDs.
 * IDs are scoped to the current post, never resolved as global media objects.
 */
final class BlogInlineMedia
{
    public const BLOCK_PATTERN = '~\[\[nh-(image|carousel):([^\]\r\n]{1,420})\]\]~';

    /** @return array<int, array{kind:string, keys:list<string>}> */
    public static function blocks(string $content): array
    {
        preg_match_all(self::BLOCK_PATTERN, $content, $matches, PREG_SET_ORDER);
        $blocks = [];
        foreach ($matches as $match) {
            $keys = array_map('trim', explode(',', $match[2]));
            $blocks[] = ['kind' => $match[1], 'keys' => $keys];
        }
        return $blocks;
    }

    /**
     * Validate every embedded reference before creating or modifying a post.
     * @return array<string, \Illuminate\Http\UploadedFile>
     */
    public static function validate(Request $request, string $content, ?Topic $topic): array
    {
        $files = $request->file('inline_media', []);
        $files = is_array($files) ? $files : [];
        $blocks = self::blocks($content);
        if (count($blocks) > 40) {
            self::invalid('В статье можно использовать не более 40 блоков изображений.');
        }
        $contentWithoutBlocks = preg_replace(self::BLOCK_PATTERN, '', $content);
        if (preg_match('/\[\[nh-(?:image|carousel):/i', (string) $contentWithoutBlocks)) {
            self::invalid('Некорректная или неполная вставка изображения или карусели. Удалите повреждённый маркер и вставьте блок заново.');
        }
        $allowedIds = $topic
            ? $topic->getMedia('blog_inline')->pluck('id')->map(fn ($id) => (string) $id)->all()
            : [];
        $referencedFiles = [];
        $totalKeys = [];
        foreach ($blocks as $block) {
            $keys = $block['keys'];
            if ($block['kind'] === 'image' && count($keys) !== 1) {
                self::invalid('В блоке фотографии должно быть одно изображение.');
            }
            if ($block['kind'] === 'carousel' && (count($keys) < 2 || count($keys) > 10)) {
                self::invalid('Карусель должна содержать от 2 до 10 изображений.');
            }
            if (count($keys) !== count(array_unique($keys))) {
                self::invalid('Не добавляйте одну фотографию дважды в одну карусель.');
            }
            foreach ($keys as $key) {
                if (preg_match('/^new-([a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})$/', $key, $matches)) {
                    $uploadKey = strtolower($matches[1]);
                    if (!array_key_exists($uploadKey, $files)) {
                        self::invalid('Некоторые новые изображения не прикреплены. Выберите их заново.');
                    }
                    $referencedFiles[$uploadKey] = $files[$uploadKey];
                } elseif (preg_match('/^[1-9][0-9]{0,17}$/', $key)) {
                    if (!in_array($key, $allowedIds, true)) {
                        self::invalid('Изображение не принадлежит этой публикации.');
                    }
                } else {
                    self::invalid('Некорректная ссылка на изображение.');
                }
                $totalKeys[$key] = true;
            }
        }
        if (count($totalKeys) > 20) {
            self::invalid('В статье можно использовать не более 20 разных изображений.');
        }
        foreach (array_keys($files) as $key) {
            if (!array_key_exists((string) $key, $referencedFiles)) {
                self::invalid('Есть изображения, которые не вставлены в текст. Удалите их или вставьте в статью.');
            }
        }
        return $referencedFiles;
    }

    /**
     * Spatie stores binary files; the Markdown contains only numeric media IDs.
     * Orphan images are removed on edit, keeping files and text in sync.
     * @param array<string, \Illuminate\Http\UploadedFile> $files
     */
    public static function synchronize(Topic $topic, string $content, array $files, BlogMediaJournal $journal): string // nh-blog-security-v4
    {
        $created = [];
        foreach ($files as $uuid => $file) {
            $created['new-'.$uuid] = $journal->upload($topic, $file, 'blog_inline');
        }
        $resolved = preg_replace_callback(self::BLOCK_PATTERN, static function (array $match) use ($created): string {
            $keys = array_map('trim', explode(',', $match[2]));
            $ids = array_map(static fn (string $key): string =>
                isset($created[$key]) ? (string) $created[$key]->id : $key, $keys);
            return '[[nh-'.$match[1].':'.implode(',', $ids).']]';
        }, $content);
        $resolved = (string) $resolved;
        $topic->update(['content' => $resolved]);

        $used = [];
        foreach (self::blocks($resolved) as $block) {
            foreach ($block['keys'] as $id) $used[(int) $id] = true;
        }
        $topic->load('media');
        foreach ($topic->getMedia('blog_inline') as $media) {
            if (!isset($used[(int) $media->id])) $journal->queueDelete($media);
        }
        return $resolved;
    }

    public static function render(Topic $topic): string
    {
        $content = (string) $topic->getRawOriginal('content');
        if (!str_contains($content, '[[nh-')) {
            return BlogContent::render($content);
        }
        $byId = $topic->getMedia('blog_inline')->keyBy('id');
        preg_match_all(self::BLOCK_PATTERN, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $output = '';
        $cursor = 0;
        foreach (array_slice($matches, 0, 40) as $match) {
            $offset = $match[0][1];
            $output .= BlogContent::render(substr($content, $cursor, $offset - $cursor));
            $kind = $match[1][0];
            $keys = array_map('trim', explode(',', $match[2][0]));
            $keys = array_filter($keys, static fn (string $key): bool => (bool) preg_match('/^[1-9][0-9]{0,17}$/', $key));
            $ids = array_map('intval', array_slice(array_values($keys), 0, $kind === 'image' ? 1 : 10));
            $slides = [];
            foreach ($ids as $id) {
                $media = $byId->get($id);
                if ($media instanceof Media) $slides[] = $media;
            }
            $output .= $kind === 'image'
                ? self::renderImage($slides[0] ?? null)
                : self::renderCarousel($slides);
            $cursor = $offset + strlen($match[0][0]);
        }
        $output .= BlogContent::render(substr($content, $cursor));
        return $output;
    }

    private static function renderImage(?Media $image): string
    {
        if (!$image) return '<p class="nh-blog-inline-missing">Изображение недоступно.</p>';
        return '<figure class="nh-blog-inline-image"><img src="'.e($image->getUrl()).'" alt="Иллюстрация к статье" loading="lazy" decoding="async"></figure>';
    }

    /** @param list<Media> $slides */
    private static function renderCarousel(array $slides): string
    {
        if ($slides === []) return '<p class="nh-blog-inline-missing">Фотографии недоступны.</p>';
        if (count($slides) === 1) return self::renderImage($slides[0]);
        $total = count($slides);
        $html = '<section class="nh-blog-gallery nh-blog-inline-carousel" data-nh-blog-gallery aria-label="Карусель фотографий в статье" tabindex="0">';
        $html .= '<div class="nh-blog-gallery__head"><h2>Галерея</h2><span class="nh-blog-gallery__counter" data-gallery-counter>1 / '.$total.'</span></div>';
        $html .= '<div class="nh-blog-gallery__stage" data-gallery-stage>';
        foreach ($slides as $index => $media) {
            $html .= '<figure class="nh-blog-gallery__slide" data-gallery-slide><img src="'.e($media->getUrl()).'" alt="Фото '.($index+1).' из '.$total.'" loading="lazy" decoding="async"><figcaption>Фото '.($index+1).' из '.$total.'</figcaption></figure>';
        }
        $html .= '<button type="button" class="nh-blog-gallery__arrow nh-blog-gallery__arrow--prev" data-gallery-prev aria-label="Предыдущее фото"><i class="bi bi-chevron-left" aria-hidden="true"></i></button>';
        $html .= '<button type="button" class="nh-blog-gallery__arrow nh-blog-gallery__arrow--next" data-gallery-next aria-label="Следующее фото"><i class="bi bi-chevron-right" aria-hidden="true"></i></button></div>';
        $html .= '<div class="nh-blog-gallery__thumbs" aria-label="Выбор фотографии">';
        foreach ($slides as $index => $media) {
            $html .= '<button type="button" class="nh-blog-gallery__thumb" data-gallery-thumb aria-label="Показать фото '.($index+1).'"><img src="'.e($media->getUrl()).'" alt="" loading="lazy"></button>';
        }
        return $html.'</div></section>';
    }

    private static function invalid(string $message): never
    {
        throw ValidationException::withMessages(['content' => $message]);
    }
}
