<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Topic;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * The original upload must NEVER be moved into the public media directory.
 * Decode and rewrite it first, stripping metadata and non-image/polyglot payloads.
 */
final class BlogSafeImageUpload
{
    private const MAX_BYTES = 5 * 1024 * 1024;
    private const MAX_DIMENSION = 6000;
    private const MAX_PIXELS = 16000000;

    public static function store(Topic $topic, UploadedFile $file, string $collection, BlogMediaJournal $journal): Media
    {
        $field = match ($collection) {
            'blog_inline' => 'inline_media',
            'blog_gallery' => 'gallery',
            default => 'cover',
        };
        $source = $file->getRealPath();
        if (!$file->isValid() || !$source || !is_file($source) ||
            filesize($source) < 1 || filesize($source) > self::MAX_BYTES) {
            self::reject($field);
        }
        $info = @getimagesize($source);
        if (!is_array($info) || !isset($info[0], $info[1], $info[2])) {
            self::reject($field);
        }
        $width = (int) $info[0];
        $height = (int) $info[1];
        $type = (int) $info[2];
        $mimes = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];
        $extensions = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
        $actualMime = (new \finfo(FILEINFO_MIME_TYPE))->file($source);
        if (!isset($mimes[$type]) || $actualMime !== $mimes[$type] ||
            $width < 1 || $height < 1 ||
            $width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION ||
            ($width * $height) > self::MAX_PIXELS) {
            self::reject($field);
        }

        $clean = tempnam(sys_get_temp_dir(), 'nh-blog-img-');
        if ($clean === false) {
            throw new \RuntimeException('Невозможно создать временный файл для обработки фотографии.');
        }
        @chmod($clean, 0600);
        try {
            if (!self::rewrite($source, $clean, $type, $field)) {
                self::reject($field);
            }
            clearstatcache(true, $clean);
            if (!is_file($clean) || filesize($clean) < 1 || filesize($clean) > self::MAX_BYTES ||
                (new \finfo(FILEINFO_MIME_TYPE))->file($clean) !== $mimes[$type]) {
                self::reject($field);
            }
            $filename = (string) Str::uuid().'.'.$extensions[$type];
            try {
                $media = $topic->addMedia($clean)
                    ->usingName('Изображение публикации')
                    ->usingFileName($filename)
                    ->toMediaCollection($collection, 'public');
                $journal->track($media);
                return $media;
            } catch (\Throwable $error) {
                // If Spatie saved a row before throwing, capture it while this
                // transaction can still see it. Do not mask the original error.
                try {
                    $partial = $topic->media()->where('file_name', $filename)->first();
                    if ($partial instanceof Media) $journal->track($partial);
                } catch (\Throwable $lookupError) {
                    \Illuminate\Support\Facades\Log::warning('Blog partial media lookup failed', [
                        'topic_id' => $topic->id, 'filename' => $filename,
                    ]);
                }
                throw $error;
            }
        } finally {
            @unlink($clean);
        }
    }

    private static function rewrite(string $source, string $clean, int $type, string $field): bool
    {
        // GD removes EXIF, ICC, comments and any trailing active payload.
        if (extension_loaded('gd')) {
            $image = match ($type) {
                IMAGETYPE_JPEG => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($source) : false,
                IMAGETYPE_PNG => function_exists('imagecreatefrompng') ? @imagecreatefrompng($source) : false,
                IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($source) : false,
                default => false,
            };
            if (!$image instanceof \GdImage) {
                return false;
            }
            try {
                if ($type === IMAGETYPE_JPEG) {
                    $image = self::orientJpeg($image, $source);
                }
                if (in_array($type, [IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
                    if (!imageistruecolor($image)) imagepalettetotruecolor($image);
                    imagealphablending($image, false);
                    imagesavealpha($image, true);
                }
                return match ($type) {
                    IMAGETYPE_JPEG => @imagejpeg($image, $clean, 85),
                    IMAGETYPE_PNG => @imagepng($image, $clean, 6),
                    IMAGETYPE_WEBP => function_exists('imagewebp') ? @imagewebp($image, $clean, 85) : false,
                    default => false,
                };
            } finally {
                imagedestroy($image);
            }
        }
        if (class_exists(\Imagick::class)) {
            $image = new \Imagick();
            try {
                // Only the first frame; animated files cannot execute animation on the site.
                $image->readImage($source.'[0]');
                if (method_exists($image, 'autoOrient')) {
                    $image->autoOrient();
                }
                $image->stripImage();
                $image->setImageFormat(match ($type) {
                    IMAGETYPE_JPEG => 'jpeg',
                    IMAGETYPE_PNG => 'png',
                    IMAGETYPE_WEBP => 'webp',
                });
                if ($type !== IMAGETYPE_PNG) $image->setImageCompressionQuality(85);
                return $image->writeImage($clean);
            } catch (\ImagickException $error) {
                return false;
            } finally {
                $image->clear();
                $image->destroy();
            }
        }
        throw ValidationException::withMessages([
            $field => 'На сервере недоступна безопасная обработка изображений (GD или Imagick).',
        ]);
    }

    private static function orientJpeg(\GdImage $image, string $source): \GdImage
    {
        if (!function_exists('exif_read_data')) return $image;
        $exif = @exif_read_data($source, 'IFD0');
        $orientation = (int) ($exif['Orientation'] ?? 1);
        if (in_array($orientation, [2, 5, 7], true)) imageflip($image, IMG_FLIP_HORIZONTAL);
        if ($orientation === 4) imageflip($image, IMG_FLIP_VERTICAL);
        $angle = match ($orientation) {
            3 => 180, 5, 8 => 90, 6, 7 => -90, default => 0,
        };
        if ($angle === 0) return $image;
        $rotated = imagerotate($image, $angle, 0);
        if (!$rotated instanceof \GdImage) return $image;
        imagedestroy($image);
        return $rotated;
    }

    private static function reject(string $field): never
    {
        throw ValidationException::withMessages([
            $field => 'Файл не является допустимым изображением или превышает ограничения (5 МБ, 6000 px, 16 Мп).',
        ]);
    }
}
