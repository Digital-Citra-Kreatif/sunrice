<?php

declare(strict_types=1);

namespace Sunrice\Admin\Media;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use WeakMap;

/** @internal */
final class MediaFileWrite
{
    /** @var WeakMap<Connection, array<string, array<string, PreservedMediaBackup>>>|null */
    private static ?WeakMap $pendingBackups = null;

    /** @return bool whether there was a file to preserve */
    public static function preserve(Media $media, Filesystem $disk, string $directory, bool $allowMissing = false, ?string $path = null, bool $matchSizeRevision = false, bool $restoreTrashedBackup = false): bool
    {
        $media = clone $media;
        $path ??= $media->path;
        if ($allowMissing && ! $disk->exists($path)) {
            $media->getConnection()->afterRollBack(fn () => self::rollBackFiles($media, function (?Media $current) use ($media, $disk, $path, $matchSizeRevision): void {
                if (self::ownsVersion($current, $media, $matchSizeRevision)) {
                    self::delete($disk, $path);
                }
            }));

            return false;
        }

        $recoveryDisk = Storage::disk(MediaConfig::trashDisk());
        $recoveryPath = MediaConfig::trashDirectory().'/'.$directory.'/'.Str::uuid();
        $mediaChecksum = self::checksum($disk, $path);
        try {
            self::copy($disk, $path, $recoveryDisk, $recoveryPath, $mediaChecksum);
        } catch (Throwable $e) {
            self::cleanUp(fn () => self::delete($recoveryDisk, $recoveryPath), $media);
            throw $e;
        }

        $connection = $media->getConnection();
        $key = self::backupKey($media, $disk, $path);
        $backup = $restoreTrashedBackup ? new PreservedMediaBackup($media->version, $mediaChecksum) : null;
        if ($backup !== null) {
            self::$pendingBackups ??= new WeakMap;
            $pending = self::$pendingBackups[$connection] ?? [];
            $pending[$key][$recoveryPath] = $backup;
            self::$pendingBackups[$connection] = $pending;
        }
        $connection->afterRollBack(function () use ($connection, $key, $media, $disk, $path, $recoveryDisk, $recoveryPath, $mediaChecksum, $backup, $matchSizeRevision): void {
            if ($backup !== null) {
                self::forgetBackupRecovery($connection, $key, $recoveryPath);
            }
            self::rollBackFiles($media, function (?Media $current) use ($media, $disk, $path, $recoveryDisk, $recoveryPath, $mediaChecksum, $backup, $matchSizeRevision): void {
                // If the caller replaced this row twice, restore the copy
                // that belongs to the version the database rolled back to.
                if (self::ownsVersion($current, $media, $matchSizeRevision)) {
                    self::copy($recoveryDisk, $recoveryPath, $disk, $path, $mediaChecksum);
                } elseif ($backup !== null && self::ownsVersion($current, $media, trashed: true)) {
                    // This is the first-original backup, at a key separate
                    // from the live file the restore transaction rolled back.
                    $actual = $disk->exists($path) ? self::checksum($disk, $path) : null;
                    if ($actual !== $mediaChecksum) {
                        if ($actual !== null && ! isset($backup->writes[$actual])) {
                            throw new RuntimeException("The original backup at {$path} changed before recovery.");
                        }
                        self::copy($recoveryDisk, $recoveryPath, $disk, $path, $mediaChecksum);
                    }
                }
                self::delete($recoveryDisk, $recoveryPath);
            }, $recoveryPath);
        });
        $connection->afterCommit(function () use ($connection, $key, $media, $recoveryDisk, $recoveryPath, $backup): void {
            if ($backup !== null) {
                self::forgetBackupRecovery($connection, $key, $recoveryPath);
            }
            self::cleanUp(fn () => self::delete($recoveryDisk, $recoveryPath), $media, $recoveryPath);
        });

        return true;
    }

    private static function backupKey(Media $media, Filesystem $disk, string $path): string
    {
        return $media->id.':'.spl_object_id($disk).':'.ltrim($path, '/');
    }

    private static function forgetBackupRecovery(Connection $connection, string $key, string $snapshot): void
    {
        if (self::$pendingBackups === null || ! isset(self::$pendingBackups[$connection])) {
            return;
        }
        $pending = self::$pendingBackups[$connection];
        unset($pending[$key][$snapshot]);
        if (($pending[$key] ?? []) === []) {
            unset($pending[$key]);
        }
        if ($pending === []) {
            unset(self::$pendingBackups[$connection]);
        } else {
            self::$pendingBackups[$connection] = $pending;
        }
    }

    private static function ownsVersion(?Media $current, Media $previous, bool $matchSizeRevision = false, bool $trashed = false): bool
    {
        return $current !== null && $current->version === $previous->version
            && $current->disk === $previous->disk && $current->path === $previous->path && $current->trashed() === $trashed
            && (! $matchSizeRevision || $current->size_revision === $previous->size_revision);
    }

    /**
     * A file write triggered by a restore must not stay live if that
     * restore rolls back. Match its exact output before removing it.
     */
    public static function removeOnTrashRollback(Media $media, Filesystem $disk, string $path, string $checksum): void
    {
        $media = clone $media;
        $connection = $media->getConnection();
        $earlier = self::$pendingBackups[$connection][self::backupKey($media, $disk, $path)] ?? [];
        foreach ($earlier as $backup) {
            $backup->writes[$checksum] = true;
        }
        $connection->afterRollBack(fn () => self::rollBackFiles($media, function (?Media $current) use ($media, $disk, $path, $checksum, $earlier): void {
            if ($current !== null && $current->trashed() && $current->disk === $media->disk
                && $current->path === $media->path && $current->version <= $media->version
                && $disk->exists($path) && self::checksum($disk, $path) === $checksum) {
                // An earlier callback may already have put back the original,
                // which can contain exactly the same bytes as this later write.
                foreach ($earlier as $backup) {
                    if ($backup->version === $current->version && $backup->checksum === $checksum) {
                        return;
                    }
                }
                self::delete($disk, $path);
                if ($disk->exists($path)) {
                    throw new RuntimeException("Could not remove rolled-back media file {$path}.");
                }
            }
        }, $path));
    }

    public static function lock(Media $media): ?Media
    {
        if ($media->getConnection()->getDriverName() === 'sqlite') {
            // SQLite ignores FOR UPDATE. A write statement takes its writer lock
            // even with a predicate that leaves every row untouched.
            $media->newQuery()->toBase()->whereRaw('1 = 0')->update(['version' => new Expression('version')]);
        }

        return $media->newQuery()->withTrashed()->lockForUpdate()->find($media->id);
    }

    /** @param callable(?Media): void $undo */
    public static function rollBackFiles(Media $media, callable $undo, ?string $recoveryPath = null): void
    {
        self::cleanUp(function () use ($media, $undo): void {
            $pdo = $media->getConnection()->getPdo();
            $startTransaction = ! $pdo->inTransaction();
            if ($startTransaction) {
                // Laravel is still unwinding its callback stack. A Laravel
                // commit here could run callbacks from the rolled-back transaction.
                $pdo->beginTransaction();
            }
            try {
                $undo(self::lock($media));
            } finally {
                if ($startTransaction) {
                    $pdo->rollBack();
                }
            }
        }, $media, $recoveryPath);
    }

    public static function checksum(Filesystem $disk, string $path): string
    {
        $stream = $disk->readStream($path);
        if (! is_resource($stream)) {
            throw new RuntimeException("Could not read media file {$path}.");
        }

        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }

    private static function copy(Filesystem $from, string $source, Filesystem $to, string $target, string $checksum): void
    {
        $stream = $from->readStream($source);
        if (! is_resource($stream)) {
            throw new RuntimeException("Could not read media file {$source}.");
        }

        try {
            if (! $to->writeStream($target, $stream) || self::checksum($to, $target) !== $checksum) {
                throw new RuntimeException("Could not verify media file {$target}.");
            }
        } finally {
            fclose($stream);
        }
    }

    public static function delete(Filesystem $disk, string $path): void
    {
        if (! $disk->delete($path)) {
            throw new RuntimeException("Could not delete media file {$path}.");
        }
    }

    public static function cleanUp(callable $operation, Media $media, ?string $recoveryPath = null): void
    {
        try {
            $operation();
        } catch (Throwable $e) {
            Log::error('Sunrice could not clean up a media file write', [
                'media' => $media->id,
                'disk' => $media->disk,
                'path' => $media->path,
                'recovery_path' => $recoveryPath,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
