<?php

declare(strict_types=1);

namespace Sunrice\Admin\Actions\Media;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Sunrice\Admin\Activity\ActivityLog;
use Sunrice\Admin\Events\MediaUpdated;
use Sunrice\Admin\Media\Jobs\GenerateImageSizes;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Media\MediaConfig;
use Throwable;

/**
 * Replaces a media file's content. The same kind of file keeps its path,
 * so links to it keep working; the version goes up so browsers fetch it
 * again, and the image sizes are made again.
 *
 * @api
 */
final class ReplaceMedia
{
    public function __construct(private ActivityLog $activity) {}

    /** @throws ValidationException */
    public function handle(Media $media, UploadedFile $file): Media
    {
        UploadMedia::validate($file);
        [$width, $height] = UploadMedia::dimensions($file);
        $mimeType = UploadMedia::mimeType($file);
        $checksum = hash_file('sha256', $file->getPathname());
        if ($checksum === false) {
            throw ValidationException::withMessages(['file' => __('The replacement file could not be read.')]);
        }

        $connection = $media->getConnection();
        $connection->transaction(function () use ($media, $file, $width, $height, $mimeType, $checksum, $connection): void {
            $media = $media->newQuery()->lockForUpdate()->findOrFail($media->id);
            $previous = clone $media;
            $oldExtension = pathinfo($previous->path, PATHINFO_EXTENSION);
            $extension = strtolower($file->getClientOriginalExtension());
            $path = $extension === strtolower($oldExtension)
                ? $previous->path
                : substr($previous->path, 0, $oldExtension === '' ? strlen($previous->path) : -(strlen($oldExtension) + 1)).'.'.$extension;
            $disk = Storage::disk($previous->disk);

            if ($path === $previous->path) {
                $recoveryDisk = Storage::disk(MediaConfig::trashDisk());
                $recoveryPath = MediaConfig::trashDirectory().'/replacements/'.Str::uuid();
                $previousChecksum = self::checksum($disk, $path);
                try {
                    self::copy($disk, $path, $recoveryDisk, $recoveryPath, $previousChecksum);
                } catch (Throwable $e) {
                    self::cleanUp(fn () => self::delete($recoveryDisk, $recoveryPath), $previous);
                    throw $e;
                }

                $connection->afterRollBack(function () use ($previous, $disk, $path, $recoveryDisk, $recoveryPath, $previousChecksum): void {
                    self::cleanUp(function () use ($previous, $disk, $path, $recoveryDisk, $recoveryPath, $previousChecksum): void {
                        // If the caller replaced this row twice, restore the copy
                        // that belongs to the version the database rolled back to.
                        $current = $previous->fresh();
                        if ($current?->version === $previous->version && $current->disk === $previous->disk
                            && $current->path === $path && ! $current->trashed()) {
                            self::copy($recoveryDisk, $recoveryPath, $disk, $path, $previousChecksum);
                        }
                        self::delete($recoveryDisk, $recoveryPath);
                    }, $previous, $recoveryPath);
                });
                $connection->afterCommit(fn () => self::cleanUp(fn () => self::delete($recoveryDisk, $recoveryPath), $previous, $recoveryPath));
            } else {
                if ($disk->exists($path) || $media->newQuery()->withTrashed()->where('disk', $media->disk)->where('path', $path)->exists()) {
                    throw ValidationException::withMessages(['file' => __('The replacement path is already in use.')]);
                }
                $connection->afterRollBack(fn () => self::cleanUp(function () use ($previous, $disk, $path): void {
                    if (! $previous->newQuery()->withTrashed()->where('disk', $previous->disk)->where('path', $path)->exists()) {
                        self::delete($disk, $path);
                    }
                }, $previous));
            }

            if ($disk->putFileAs(dirname($path), $file, basename($path)) === false || self::checksum($disk, $path) !== $checksum) {
                throw ValidationException::withMessages(['file' => __('The replacement could not be stored.')]);
            }
            if (! $media->forceFill([
                'path' => $path,
                'filename' => $file->getClientOriginalName() !== '' ? mb_substr($file->getClientOriginalName(), 0, 250) : $media->filename,
                'mime_type' => $mimeType,
                'size' => $file->getSize() ?: 0,
                'width' => $width,
                'height' => $height,
                'sizes' => [],
                'version' => $media->version + 1,
            ])->save()) {
                throw new RuntimeException('The media replacement could not be saved.');
            }

            $connection->afterCommit(fn () => $this->completeReplacement($media, $previous, $disk));

        });

        return $media->refresh();
    }

    private function completeReplacement(Media $media, Media $previous, Filesystem $disk): void
    {
        $current = $media->getConnection()->transaction(function () use ($media, $previous, $disk): ?Media {
            $current = $media->newQuery()->withTrashed()->lockForUpdate()->find($media->id);
            $isCurrent = $current !== null && $current->disk === $media->disk
                && $current->path === $media->path && $current->version === $media->version;
            if (! $isCurrent && $current?->disk === $previous->disk && $current->path === $previous->path) {
                // A newer version owns this path, including variants it may still generate.
                return null;
            }
            if (($current?->disk !== $previous->disk || $current->path !== $previous->path) && $previous->newQuery()->withTrashed()
                ->where('disk', $previous->disk)->where('path', $previous->path)->exists()) {
                return $isCurrent && ! $current->trashed() ? $current : null;
            }

            $keep = $current?->disk === $previous->disk ? $current->files() : [];
            foreach (array_diff($previous->files(), $keep) as $oldPath) {
                self::cleanUp(fn () => self::delete($disk, $oldPath), $previous);
            }
            self::cleanUp(function () use ($previous): void {
                [$backupDisk, $backupPath] = OptimizeImage::backupLocation($previous);
                self::delete($backupDisk, $backupPath);
            }, $previous);

            return $isCurrent && ! $current->trashed() ? $current : null;
        });
        if ($current === null) {
            return;
        }

        GenerateImageSizes::for($current);
        $this->activity->record('replaced', 'media', $current, $current->title ?? $current->filename);
        $current->refresh();
        MediaUpdated::dispatch($current, ['file']);
    }

    private static function checksum(Filesystem $disk, string $path): string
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

    private static function delete(Filesystem $disk, string $path): void
    {
        if (! $disk->delete($path)) {
            throw new RuntimeException("Could not delete media file {$path}.");
        }
    }

    private static function cleanUp(callable $operation, Media $media, ?string $recoveryPath = null): void
    {
        try {
            $operation();
        } catch (Throwable $e) {
            Log::error('Sunrice could not clean up a media replacement', [
                'media' => $media->id,
                'disk' => $media->disk,
                'path' => $media->path,
                'recovery_path' => $recoveryPath,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
