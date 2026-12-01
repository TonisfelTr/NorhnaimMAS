<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/** File location defense in depth; callers must still authorize the document. */
final class PrivateMedicalDocumentPath
{
    public static function relative(string $path): string
    {
        abort_unless(str_starts_with($path, 'private/documents/')
            && !str_contains($path, "\\") && !preg_match('/[\x00-\x1f\x7f]/', $path), 404);
        foreach (explode('/', $path) as $segment) {
            abort_if($segment === '' || $segment === '.' || $segment === '..', 404);
        }
        return $path;
    }

    /** Verify a regular file, confined to this local disk, without symlink traversal. */
    public static function existing(string $path): string
    {
        $path = self::relative($path);
        abort_unless(config('filesystems.disks.local.driver') === 'local', 503);
        $disk = Storage::disk('local');
        $root = realpath($disk->path(''));
        $actual = realpath($disk->path($path));
        $public = realpath(public_path());
        $publicStorage = realpath(storage_path('app/public'));
        abort_unless($root !== false && $actual !== false
            && $actual === $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path)
            && is_file($actual) && is_readable($actual), 404);
        foreach ([$public, $publicStorage] as $dir) {
            abort_if($dir !== false && str_starts_with($actual, rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR), 404);
        }
        return $path;
    }

    public static function inlineMime(string $path): ?string
    {
        $path = self::existing($path);
        $mime = Storage::disk('local')->mimeType($path);
        $allowed = [
            'pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif',
        ];
        $expected = $allowed[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;
        return $expected !== null && $mime === $expected ? $expected : null;
    }
}
