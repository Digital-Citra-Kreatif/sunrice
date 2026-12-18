<?php

declare(strict_types=1);

namespace Sunrice\Admin\Media;

use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;
use WeakMap;

/**
 * Keeps the files of media in the trash off the public disk: moving a
 * file to the trash moves its original and sizes to the private trash
 * disk (config `media.trash_disk`, `local`) under a separate directory for
 * each media record, and restoring moves them back. A move is
 * all or nothing: every file is copied first, and the originals are
 * deleted only once all copies are there; if anything fails, what was
 * done is undone where possible and MediaFilesNotMoved is thrown. A
 * verified recovery copy remains if the source cannot be recovered.
 *
 * Media::delete() and restore() call it; DeleteMedia forgets both places.
 *
 * @internal
 */
final class MediaTrash
{
    /**
     * @var WeakMap<Connection, array<int, array<string, array{recover: Closure(Media, Filesystem, array<string, string>): bool}|array{disk: Filesystem, files: array<string, string>}>>>|null
     */
    private static ?WeakMap $pendingMoves = null;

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
    public function hide(Media $media, bool $recoverOnRollback = false): int
    {
        try {
            VariantRecovery::recover($media);
            $source = $this->mediaDisk($media);
            $trash = Storage::disk(MediaConfig::trashDisk());
        } catch (Throwable $e) {
            throw $this->failed($media, $e);
        }

        return $this->move($media, $source, $trash, $this->paths($media), requiredSource: $media->path, recoverOnRollback: $recoverOnRollback);
    }

    /**
     * Moves its files from the trash back to their paths on its disk.
     *
     * @return int how many files were moved
     *
     * @throws MediaFilesNotMoved
     */
    public function reveal(Media $media, bool $recoverOnRollback = false): int
    {
        try {
            $trash = Storage::disk(MediaConfig::trashDisk());
            $destination = $this->mediaDisk($media);
            $paths = $this->paths($media, $trash);
        } catch (Throwable $e) {
            throw $this->failed($media, $e);
        }

        return $this->move($media, $trash, $destination, array_flip($paths), requiredSource: $paths[$media->path], restoring: true, recoverOnRollback: $recoverOnRollback);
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
    private function move(Media $media, Filesystem $from, Filesystem $to, array $pairs, string $requiredSource, bool $restoring = false, bool $recoverOnRollback = false): int
    {
        // Verify every copy before removing anything from the source disk.
        $copied = [];
        $created = [];
        $snapshots = [];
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
                $checksum = MediaFileWrite::checksum($from, $source);
                if ($to->exists($target)) {
                    if (MediaFileWrite::checksum($to, $target) !== $checksum) {
                        throw new MediaFilesNotMoved("The destination already contains different bytes at {$target}.");
                    }
                } else {
                    $created[$target] = ['source' => $source, 'checksum' => $checksum];
                    self::copy($from, $to, $source, $target, $checksum);
                }
                $copied[$source] = ['target' => $target, 'checksum' => $checksum];
                if ($restoring && $recoverOnRollback) {
                    // A later replacement in the same transaction can overwrite
                    // the live copy before the restore is rolled back.
                    $snapshot = MediaConfig::trashDirectory().'/restore-transactions/'.Str::uuid();
                    $snapshots[$source] = $snapshot;
                    self::copy($from, $from, $source, $snapshot, $checksum);
                }
            }
        } catch (Throwable $e) {
            $this->discardSnapshots($media, $from, $snapshots);
            foreach ($created as $target => ['source' => $source, 'checksum' => $checksum]) {
                MediaFileWrite::cleanUp(function () use ($restoring, $from, $to, $source, $target, $checksum, $copied): void {
                    if (! $restoring) {
                        MediaFileWrite::delete($to, $target);
                    } elseif (isset($copied[$source])) {
                        self::removeCopy($to, $target, $checksum);
                    } else {
                        self::removeIncompleteRestoreCopy($from, $to, $source, $target, $checksum);
                    }
                }, $media, $target);
            }
            if ($restoring) {
                // A verified duplicate may have survived an interrupted restore.
                foreach ($copied as ['target' => $target, 'checksum' => $checksum]) {
                    if (! isset($created[$target])) {
                        MediaFileWrite::cleanUp(fn () => self::removeCopy($to, $target, $checksum), $media, $target);
                    }
                }
            }
            throw $this->failed($media, $e);
        }

        // A failed delete may already have removed the object.
        $attempted = [];
        try {
            foreach (array_keys($copied) as $source) {
                $attempted[$source] = true;
                if (! $from->delete($source) || $from->exists($source)) {
                    throw new MediaFilesNotMoved("Couldn't delete {$source}.");
                }
            }
        } catch (Throwable $e) {
            foreach ($copied as $source => ['target' => $target, 'checksum' => $checksum]) {
                $removeCopy = $restoring || isset($created[$target]);
                if (! isset($attempted[$source])) {
                    // The verified source was never touched.
                    if (isset($snapshots[$source])) {
                        $this->discardSnapshots($media, $from, [$snapshots[$source]]);
                    }
                    if ($removeCopy) {
                        MediaFileWrite::cleanUp(fn () => self::removeCopy($to, $target, $checksum), $media, $target);
                    }

                    continue;
                }
                $snapshot = $snapshots[$source] ?? null;
                MediaFileWrite::cleanUp(
                    fn () => $this->undoCopy($media, $from, $to, $source, $target, $checksum, $removeCopy, $restoring, $snapshot),
                    $media,
                    $snapshot ?? $target,
                );
            }
            throw $this->failed($media, $e);
        }

        if ($recoverOnRollback) {
            $this->recoverOnRollback($media, $from, $to, $copied, $created, $snapshots, $restoring);
        }

        return count($copied);
    }

    /**
     * @param  array<string, array{target: string, checksum: string}>  $copied
     * @param  array<string, array{source: string, checksum: string}>  $created
     * @param  array<string, string>  $snapshots
     */
    private function recoverOnRollback(Media $media, Filesystem $from, Filesystem $to, array $copied, array $created, array $snapshots, bool $restoring): void
    {
        $media = clone $media;
        $connection = $media->getConnection();
        self::$pendingMoves ??= new WeakMap;
        $pending = self::$pendingMoves[$connection] ?? [];
        $earlierRestores = [];
        $temporary = [];
        foreach ($pending[$media->id] ?? [] as $move) {
            if (isset($move['recover'])) {
                $earlierRestores[] = $move['recover'];
            } elseif ($restoring && $move['disk'] === $from) {
                $temporary = array_replace($temporary, $move['files']);
            }
        }
        // A restore can need the bytes a subsequent re-trash replaces, and
        // a later restore can reuse keys an earlier trash created.
        $firstSource = array_key_first($snapshots);
        $token = $firstSource === null ? null : $snapshots[$firstSource];
        if ($token !== null) {
            $pending[$media->id][$token] = ['recover' => fn (Media $current, Filesystem $trash, array $written): bool => $this->recoverReTrash($media, $current, $from, $trash, $copied, $snapshots, $written)];
        } elseif (! $restoring && $created !== []) {
            $token = Str::uuid()->toString();
            $pending[$media->id][$token] = [
                'disk' => $to,
                'files' => array_map(fn (array $entry): string => $entry['checksum'], $created),
            ];
        }
        self::$pendingMoves[$connection] = $pending;

        $connection->afterCommit(function () use ($connection, $media, $from, $snapshots, $token): void {
            self::clearPendingMove($connection, $media->id, $token);
            $this->discardSnapshots($media, $from, $snapshots);
        });
        $connection->afterRollBack(function () use ($connection, $media, $from, $to, $copied, $created, $snapshots, $restoring, $earlierRestores, $temporary, $token): void {
            self::clearPendingMove($connection, $media->id, $token);
            MediaFileWrite::rollBackFiles($media, function (?Media $current) use ($media, $from, $to, $copied, $created, $snapshots, $restoring, $earlierRestores, $temporary): void {
                if (! $restoring && $current?->trashed()) {
                    foreach ($earlierRestores as $recover) {
                        if ($recover($current, $to, array_map(fn (array $entry): string => $entry['checksum'], $created))) {
                            return;
                        }
                    }
                }
                if ($current === null || $current->version > $media->version || $current->disk !== $media->disk
                    || $current->getRawOriginal($current->getDeletedAtColumn()) !== $media->getRawOriginal($media->getDeletedAtColumn())) {
                    $this->discardDuplicateSnapshots($media, $from, $to, $copied, $snapshots, $current, $temporary);

                    return;
                }
                $sameOriginal = $current->path === $media->path && $current->size === $media->size
                    && $current->mime_type === $media->mime_type && $current->width === $media->width && $current->height === $media->height;
                $sameFiles = $sameOriginal && $current->files() === $media->files();
                $sameOriginalVersion = $sameOriginal && $current->version === $media->version;

                foreach ($copied as $source => ['target' => $target, 'checksum' => $checksum]) {
                    if ($restoring && $sameFiles) {
                        $snapshot = $snapshots[$source];
                        MediaFileWrite::cleanUp(fn () => $this->undoCopy($media, $from, $to, $source, $target, $checksum, true, true, $snapshot), $media, $snapshot);
                    } elseif (! $restoring && ($sameFiles || ($sameOriginalVersion && $source === $current->path))) {
                        MediaFileWrite::cleanUp(fn () => $this->undoCopy($media, $from, $to, $source, $target, $checksum, isset($created[$target]), false), $media, $target);
                    } elseif (! $restoring && ($current->version < $media->version || $sameOriginalVersion) && isset($created[$target])) {
                        // An earlier replacement or image-size update rolled
                        // back before this callback. Drop only superseded copies.
                        MediaFileWrite::cleanUp(function () use ($current, $from, $to, $source, $target, $checksum): void {
                            if (! in_array($source, $current->files(), true) || $from->exists($source)) {
                                self::removeCopy($to, $target, $checksum);
                            }
                        }, $media, $target);
                    }
                }
                if ($restoring && ! $sameFiles) {
                    $this->discardDuplicateSnapshots($media, $from, $to, $copied, $snapshots);
                }
            });
        });
    }

    private static function clearPendingMove(Connection $connection, int $id, ?string $token): void
    {
        $moves = self::$pendingMoves;
        if ($token === null || $moves === null) {
            return;
        }

        $pending = $moves[$connection] ?? [];
        unset($pending[$id][$token]);
        if (($pending[$id] ?? []) === []) {
            unset($pending[$id]);
        }
        if ($pending === []) {
            unset($moves[$connection]);
        } else {
            $moves[$connection] = $pending;
        }
    }

    /**
     * @param  array<string, array{target: string, checksum: string}>  $copied
     * @param  array<string, string>  $snapshots
     * @param  array<array-key, mixed>  $written
     */
    private function recoverReTrash(Media $original, Media $current, Filesystem $private, Filesystem $trash, array $copied, array $snapshots, array $written): bool
    {
        if ($private !== $trash || $current->version !== $original->version || $current->disk !== $original->disk
            || $current->files() !== $original->files()
            || $current->getRawOriginal($current->getDeletedAtColumn()) !== $original->getRawOriginal($original->getDeletedAtColumn())) {
            return false;
        }

        foreach ($written as $key => $checksum) {
            if (! is_string($key) || ! is_string($checksum)) {
                continue;
            }
            $snapshot = $snapshots[$key] ?? null;
            MediaFileWrite::cleanUp(function () use ($trash, $copied, $key, $snapshot, $checksum): void {
                if ($snapshot === null) {
                    self::removeCopy($trash, $key, $checksum);

                    return;
                }
                $expected = $copied[$key]['checksum'];
                $actual = $trash->exists($key) ? MediaFileWrite::checksum($trash, $key) : null;
                if ($actual !== $expected) {
                    if ($actual !== null && $actual !== $checksum) {
                        throw new MediaFilesNotMoved("The trash copy at {$key} changed before rollback.");
                    }
                    if (MediaFileWrite::checksum($trash, $snapshot) !== $expected) {
                        throw new MediaFilesNotMoved("Couldn't verify the recovery copy at {$snapshot}.");
                    }
                    self::copy($trash, $trash, $snapshot, $key, $expected);
                }
                if ($trash->exists($snapshot)) {
                    MediaFileWrite::delete($trash, $snapshot);
                }
            }, $current, $snapshot ?? $key);
        }

        return true;
    }

    /** @param array<array-key, string> $snapshots */
    private function discardSnapshots(Media $media, Filesystem $disk, array $snapshots): void
    {
        foreach ($snapshots as $snapshot) {
            MediaFileWrite::cleanUp(fn () => MediaFileWrite::delete($disk, $snapshot), $media, $snapshot);
        }
    }

    /**
     * @param  array<string, array{target: string, checksum: string}>  $copied
     * @param  array<string, string>  $snapshots
     * @param  array<string, string>  $temporary
     */
    private function discardDuplicateSnapshots(Media $media, Filesystem $from, Filesystem $to, array $copied, array $snapshots, ?Media $current = null, array $temporary = []): void
    {
        foreach ($snapshots as $source => $snapshot) {
            ['target' => $target, 'checksum' => $checksum] = $copied[$source];
            MediaFileWrite::cleanUp(function () use ($media, $current, $temporary, $from, $to, $source, $target, $snapshot, $checksum): void {
                // A caller can trash and restore an unpublished replacement or
                // size generation. Its restore snapshot is temporary too.
                if ($current !== null && ! $current->trashed() && $current->disk === $media->disk
                    && ($temporary[$source] ?? null) === $checksum
                    && ($current->version < $media->version || ($current->version === $media->version
                        && $target !== $current->path && $current->size_revision !== $media->size_revision))
                    && (! in_array($target, $current->files(), true) || $to->exists($target))) {
                    MediaFileWrite::delete($from, $snapshot);

                    return;
                }
                if (($from->exists($source) && MediaFileWrite::checksum($from, $source) === $checksum)
                    || ($to->exists($target) && MediaFileWrite::checksum($to, $target) === $checksum)) {
                    MediaFileWrite::delete($from, $snapshot);
                }
            }, $media, $snapshot);
        }
    }

    private function undoCopy(Media $media, Filesystem $from, Filesystem $to, string $source, string $target, string $checksum, bool $removeCopy, bool $restoring, ?string $snapshot = null): void
    {
        try {
            if (! $from->exists($source)) {
                $recoveryDisk = $snapshot === null ? $to : $from;
                $recoveryKey = $snapshot ?? $target;
                if (MediaFileWrite::checksum($recoveryDisk, $recoveryKey) !== $checksum) {
                    throw new MediaFilesNotMoved("Couldn't verify the recovery copy at {$recoveryKey}.");
                }
                self::copy($recoveryDisk, $from, $recoveryKey, $source, $checksum);
            }
            if (MediaFileWrite::checksum($from, $source) !== $checksum) {
                throw new MediaFilesNotMoved("Couldn't verify the recovered file at {$source}.");
            }
        } catch (Throwable $e) {
            if (! $restoring) {
                throw $e;
            }

            try {
                $this->recoverPrivately($media, $from, $to, $source, $target, $checksum);
            } catch (Throwable $privateFailure) {
                if ($snapshot === null || MediaFileWrite::checksum($from, $snapshot) !== $checksum) {
                    throw $privateFailure;
                }
                Log::warning('Sunrice kept a verified private snapshot after a failed media restore', [
                    'media' => $media->id,
                    'trash_path' => $source,
                    'recovery_path' => $snapshot,
                ]);
                $snapshot = null; // This is the remaining verified private copy.
            }
        }

        if ($snapshot !== null) {
            $this->discardSnapshots($media, $from, [$snapshot]);
        }

        if ($removeCopy) {
            self::removeCopy($to, $target, $checksum);
        }
    }

    private static function removeCopy(Filesystem $disk, string $path, string $checksum): void
    {
        if (! $disk->exists($path)) {
            return;
        }
        if (MediaFileWrite::checksum($disk, $path) !== $checksum) {
            throw new MediaFilesNotMoved("The recovery copy at {$path} changed before cleanup.");
        }
        MediaFileWrite::delete($disk, $path);
        if ($disk->exists($path)) {
            throw new MediaFilesNotMoved("Couldn't remove the recovery copy at {$path}.");
        }
    }

    private static function removeIncompleteRestoreCopy(Filesystem $private, Filesystem $live, string $source, string $target, string $checksum): void
    {
        if (! $live->exists($target)) {
            return;
        }
        $actual = MediaFileWrite::checksum($live, $target);
        if ($actual !== $checksum) {
            // The attempted write may have left only a prefix of the verified
            // private source. Compare both hashes before removing that prefix.
            $stream = $private->readStream($source);
            if (! is_resource($stream)) {
                throw new MediaFilesNotMoved("Couldn't read {$source} for restore cleanup.");
            }
            try {
                $length = $live->size($target);
                $hash = hash_init('sha256');
                $prefixLength = hash_update_stream($hash, $stream, $length);
                $prefix = hash_final(hash_copy($hash));
                hash_update_stream($hash, $stream);
                if ($prefixLength !== $length || $prefix !== $actual || hash_final($hash) !== $checksum) {
                    throw new MediaFilesNotMoved("The incomplete restore copy at {$target} changed before cleanup.");
                }
            } finally {
                fclose($stream);
            }
        }

        self::removeCopy($live, $target, $actual);
    }

    private function recoverPrivately(Media $media, Filesystem $private, Filesystem $live, string $trashPath, string $livePath, string $checksum): void
    {
        try {
            // The write may have reported failure after saving the correct bytes.
            if (MediaFileWrite::checksum($private, $trashPath) === $checksum) {
                return;
            }
        } catch (Throwable) {
            // Try another key on the private disk.
        }
        $recovery = MediaConfig::trashDirectory().'-recovery/'.$media->id.'/'.Str::uuid();
        try {
            self::copy($live, $private, $livePath, $recovery, $checksum);
        } catch (Throwable $e) {
            try {
                $actual = $private->exists($recovery) ? MediaFileWrite::checksum($private, $recovery) : null;
            } catch (Throwable $verificationError) {
                Log::error('Sunrice could not verify a private media recovery write', [
                    'media' => $media->id,
                    'recovery_path' => $recovery,
                    'error' => $verificationError->getMessage(),
                ]);
                throw $e;
            }
            if ($actual !== $checksum) {
                if ($actual !== null) {
                    MediaFileWrite::cleanUp(fn () => self::removeCopy($private, $recovery, $actual), $media, $recovery);
                }
                throw $e;
            }
        }

        Log::warning('Sunrice moved a restored media file back to a private recovery key', [
            'media' => $media->id,
            'trash_path' => $trashPath,
            'recovery_path' => $recovery,
        ]);
    }

    private static function copy(Filesystem $from, Filesystem $to, string $source, string $target, string $checksum): void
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
        if (! $written || MediaFileWrite::checksum($to, $target) !== $checksum) {
            throw new MediaFilesNotMoved("Couldn't write {$target}.");
        }
    }

    private function failed(Media $media, Throwable $e): MediaFilesNotMoved
    {
        Log::error('Sunrice: a media file couldn\'t be moved to or from the trash', ['media' => $media->id, 'error' => $e->getMessage()]);

        return $e instanceof MediaFilesNotMoved ? $e : new MediaFilesNotMoved($e->getMessage(), previous: $e);
    }
}
