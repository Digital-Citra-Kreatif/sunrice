<?php

declare(strict_types=1);

namespace Sunrice\Admin\Media;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Keeps the files of media in the trash off the public disk: moving a
 * file to the trash moves its original and sizes to the private trash
 * disk (config `media.trash_disk`, `local`) under a separate directory for
 * each media record, and restoring moves them back. A move is
 * all or nothing: every file is copied first, and the originals are
 * deleted only once all copies are there; if anything fails, what was
 * done is undone and MediaFilesNotMoved is thrown.
 *
 * Media::delete() and restore() call it; DeleteMedia forgets both places.
 *
 * @internal
 */
final class MediaTrash
{
    /** Legacy trash location for a media path. */
    public static function path(string $path): string
    {
        return MediaConfig::trashDirectory().'/'.ltrim($path, '/');
    }

    /**
     * Moves its files off its disk into the trash's. The original must be
     * accessible on the record's disk.
     *
     * @return int how many files were moved
     *
     * @throws MediaFilesNotMoved
     */
    public function hide(Media $media): int
    {
        try {
            $source = $this->mediaDisk($media);
            $trash = Storage::disk(MediaConfig::trashDisk());
        } catch (Throwable $e) {
            throw $this->failed($media, $e);
        }

        return $this->move($media, $source, $trash, $this->paths($media), requiredSource: $media->path);
    }

    /**
     * Moves its files from the trash back to their paths on its disk.
     *
     * @return int how many files were moved
     *
     * @throws MediaFilesNotMoved
     */
    public function reveal(Media $media): int
    {
        try {
            $trash = Storage::disk(MediaConfig::trashDisk());
            $destination = $this->mediaDisk($media);
            $paths = $this->paths($media, $trash);
        } catch (Throwable $e) {
            throw $this->failed($media, $e);
        }

        return $this->move($media, $trash, $destination, array_flip($paths), requiredSource: $paths[$media->path]);
    }

    private function mediaDisk(Media $media): Filesystem
    {
        // Laravel resolves a falsy disk name to the application's default disk.
        if (trim($media->disk) === '' || $media->disk === '0') {
            throw new MediaFilesNotMoved('This media record has no storage disk.');
        }

        return Storage::disk($media->disk);
    }

    /** @return list<string> private keys that can be deleted with this record */
    public function filesForDeletion(Media $media): array
    {
        try {
            return array_values($this->paths($media, $media->trashed() ? Storage::disk(MediaConfig::trashDisk()) : null));
        } catch (Throwable $e) {
            throw $this->failed($media, $e);
        }
    }

    /** @param list<string>|null $paths keys checked before removing the row */
    public function forget(Media $media, ?array $paths = null): void
    {
        Storage::disk(MediaConfig::trashDisk())->delete($paths ?? $this->filesForDeletion($media));
    }

    /**
     * @return array<string, string> live path => private key
     */
    private function paths(Media $media, ?Filesystem $legacyDisk = null): array
    {
        $paths = [];
        $prefix = MediaConfig::trashDirectory().'-records/'.$media->id.'/';
        foreach ($media->files() as $path) {
            $paths[$path] = $prefix.ltrim($path, '/');
        }
        if ($legacyDisk === null || $legacyDisk->exists($paths[$media->path])) {
            return $paths;
        }

        $legacy = array_map(self::path(...), $media->files());
        if (! array_any($legacy, $legacyDisk->exists(...))) {
            return $paths;
        }
        if (array_any($paths, $legacyDisk->exists(...))) {
            throw new MediaFilesNotMoved('This media record has an incomplete trash directory and files at legacy paths.');
        }

        // Legacy keys never recorded a disk or media ID. Check both live and
        // trashed records, including historical variant paths.
        $this->assertLegacyOwnership($media);

        return array_combine(array_keys($paths), $legacy);
    }

    private function assertLegacyOwnership(Media $media): void
    {
        $files = array_map(self::legacyIdentity(...), $media->files());
        foreach (Media::withTrashed()->whereKeyNot($media->id)->select(['id', 'path', 'sizes'])->cursor() as $candidate) {
            if (array_intersect($files, array_map(self::legacyIdentity(...), $candidate->files())) !== []) {
                throw new MediaFilesNotMoved('More than one media record can own a legacy trash file.');
            }
        }
    }

    private static function legacyIdentity(string $path): string
    {
        return strtolower(ltrim($path, '/'));
    }

    /**
     * @param  array<string, string>  $pairs  from => to
     *
     * @throws MediaFilesNotMoved
     */
    private function move(Media $media, Filesystem $from, Filesystem $to, array $pairs, ?string $requiredSource = null): int
    {
        // Copy every file first: on a failure, delete the copies, and nothing changed.
        $copied = [];
        try {
            foreach ($pairs as $source => $target) {
                if (! $from->exists($source)) {
                    if ($source === $requiredSource) {
                        throw new MediaFilesNotMoved($source === $media->path
                            ? 'The original is missing from its media disk.'
                            : 'The original is missing from the trash.');
                    }

                    continue; // moved already (or missing)
                }
                self::copy($from, $to, $source, $target);
                $copied[$source] = $target;
            }
        } catch (Throwable $e) {
            self::quietly(fn () => $to->delete(array_values($copied)));
            throw $this->failed($media, $e);
        }

        // Then delete the originals: on a failure, put back those deleted.
        $deleted = [];
        try {
            foreach ($copied as $source => $target) {
                if (! $from->delete($source) && $from->exists($source)) {
                    throw new MediaFilesNotMoved("Couldn't delete {$source}.");
                }
                $deleted[$source] = $target;
            }
        } catch (Throwable $e) {
            foreach ($deleted as $source => $target) {
                self::quietly(fn () => self::copy($to, $from, $target, $source));
            }
            self::quietly(fn () => $to->delete(array_values($copied)));
            throw $this->failed($media, $e);
        }

        return count($copied);
    }

    private static function copy(Filesystem $from, Filesystem $to, string $source, string $target): void
    {
        $stream = $from->readStream($source);
        if (! is_resource($stream)) {
            throw new MediaFilesNotMoved("Couldn't read {$source}.");
        }
        try {
            $written = $to->writeStream($target, $stream);
        } finally {
            fclose($stream);
        }
        if (! $written || $to->size($target) !== $from->size($source)) {
            throw new MediaFilesNotMoved("Couldn't write {$target}.");
        }
    }

    private static function quietly(callable $undo): void
    {
        try {
            $undo();
        } catch (Throwable) {
            // Undoing as much as can be: the first error is the one reported.
        }
    }

    private function failed(Media $media, Throwable $e): MediaFilesNotMoved
    {
        Log::error('Sunrice: a media file couldn\'t be moved to or from the trash', ['media' => $media->id, 'error' => $e->getMessage()]);

        return $e instanceof MediaFilesNotMoved ? $e : new MediaFilesNotMoved($e->getMessage(), previous: $e);
    }
}
