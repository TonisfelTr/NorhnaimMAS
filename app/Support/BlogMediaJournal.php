<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Topic;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * The controller owns the DB transaction. Old media rows are removed silently
 * INSIDE it; their files are removed only after it succeeds. New files are
 * tracked for best-effort compensation after an exception/rollback.
 */
final class BlogMediaJournal
{
    /** @var array<int, Media> */
    private array $added = [];
    /** @var array<int, Media> */
    private array $removed = [];
    private bool $finished = false;

    public function track(Media $media): void
    {
        $this->added[(int) $media->getKey()] = $media;
    }

    public function upload(Topic $topic, UploadedFile $file, string $collection): Media
    {
        return BlogSafeImageUpload::store($topic, $file, $collection, $this);
    }

    public function queueDelete(Media $media): void
    {
        $id = (int) $media->getKey();
        if (isset($this->removed[$id])) {
            return;
        }
        // Bypass Spatie's deleted observer, which otherwise deletes physical
        // files immediately. Save a snapshot with the original disk/path.
        $snapshot = clone $media;
        if (!$media->deleteQuietly()) {
            throw new \RuntimeException('Не удалось удалить запись медиа публикации.');
        }
        $this->removed[$id] = $snapshot;
    }

    public function replaceCover(Topic $topic, UploadedFile $file): void
    {
        // Remove the previous rows transactionally before singleFile() can
        // delete their files. Re-load to avoid stale cached media relations.
        $this->removeCover($topic);
        $topic->load('media');
        $this->upload($topic, $file, 'blog_cover');
    }

    public function removeCover(Topic $topic): void
    {
        foreach ($topic->getMedia('blog_cover') as $media) {
            $this->queueDelete($media);
        }
        $topic->load('media');
    }

    public function commit(): void
    {
        if ($this->finished) return;
        $this->finished = true;
        $this->removeFiles($this->removed, 'after_commit');
    }

    public function rollback(): void
    {
        if ($this->finished) return;
        $this->finished = true;
        // Rows have already been rolled back by Laravel. Do not call delete()
        // here: it could delete a row in a new transaction. Remove files only.
        $this->removeFiles(array_reverse($this->added, true), 'after_rollback');
    }

    /** @param array<int, Media> $items */
    private function removeFiles(array $items, string $phase): void
    {
        foreach ($items as $media) {
            try {
                app(Filesystem::class)->removeAllFiles($media);
            } catch (\Throwable $error) {
                // A failed storage cleanup must not undo an already committed DB
                // transaction. The orphan can be investigated from the log.
                Log::error('Blog media file cleanup failed', [
                    'phase' => $phase,
                    'media_id' => $media->getKey(),
                    'disk' => $media->disk,
                    'error' => $error->getMessage(),
                ]);
            }
        }
    }
}
