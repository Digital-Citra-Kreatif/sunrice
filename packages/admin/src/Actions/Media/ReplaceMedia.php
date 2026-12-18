<?php

declare(strict_types=1);

namespace Sunrice\Admin\Actions\Media;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Sunrice\Admin\Activity\ActivityLog;
use Sunrice\Admin\Events\MediaUpdated;
use Sunrice\Admin\Media\Jobs\GenerateImageSizes;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Media\MediaFileWrite;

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
            $id = $media->id;
            $media = MediaFileWrite::lock($media);
            if ($media === null || $media->trashed()) {
                throw (new ModelNotFoundException)->setModel(Media::class, [$id]);
            }
            $previous = clone $media;
            $oldExtension = pathinfo($previous->path, PATHINFO_EXTENSION);
            $extension = strtolower($file->getClientOriginalExtension());
            $path = $extension === strtolower($oldExtension)
                ? $previous->path
                : substr($previous->path, 0, $oldExtension === '' ? strlen($previous->path) : -(strlen($oldExtension) + 1)).'.'.$extension;
            $disk = Storage::disk($previous->disk);

            if ($path === $previous->path) {
                MediaFileWrite::preserve($previous, $disk, 'replacements', allowMissing: true);
                // A restore earlier in this transaction may roll back too. The
                // restore owns its private snapshot, and this write owns only
                // the replacement bytes it published to the live key.
                $connection->afterRollBack(fn () => MediaFileWrite::rollBackFiles($previous, function (?Media $current) use ($previous, $disk, $path, $checksum): void {
                    if ($current !== null && $current->trashed() && $current->disk === $previous->disk
                        && $current->path === $path && $current->version <= $previous->version
                        && $disk->exists($path) && MediaFileWrite::checksum($disk, $path) === $checksum) {
                        MediaFileWrite::delete($disk, $path);
                    }
                }, $path));

            } else {
                if ($disk->exists($path) || $media->newQuery()->withTrashed()->where('disk', $media->disk)->where('path', $path)->exists()) {
                    throw ValidationException::withMessages(['file' => __('The replacement path is already in use.')]);
                }
                $connection->afterRollBack(fn () => MediaFileWrite::rollBackFiles($previous, function () use ($previous, $disk, $path): void {
                    if (! $previous->newQuery()->withTrashed()->useWritePdo()->where('disk', $previous->disk)->where('path', $path)->exists()) {
                        MediaFileWrite::delete($disk, $path);
                    }
                }));
            }

            if ($disk->putFileAs(dirname($path), $file, basename($path)) === false || MediaFileWrite::checksum($disk, $path) !== $checksum) {
                throw ValidationException::withMessages(['file' => __('The replacement could not be stored.')]);
            }
            if ($path === $previous->path) {
                // An optimizer in this transaction must back up the replacement,
                // even though the old backup still needs to survive rollback.
                [$backupDisk, $backupPath] = OptimizeImage::backupLocation($previous);
                if ($backupDisk === $disk && ltrim($backupPath, '/') === ltrim($path, '/')) {
                    throw new RuntimeException('The optimization backup must have a different storage location from the media file.');
                }
                if (MediaFileWrite::preserve($previous, $backupDisk, 'replacement-backups', allowMissing: true, path: $backupPath)) {
                    MediaFileWrite::delete($backupDisk, $backupPath);
                }
            }
            if (! $media->forceFill([
                'path' => $path,
                'filename' => $file->getClientOriginalName() !== '' ? mb_substr($file->getClientOriginalName(), 0, 250) : $media->filename,
                'mime_type' => $mimeType,
                'size' => $file->getSize() ?: 0,
                'width' => $width,
                'height' => $height,
                'sizes' => [],
                'size_dimensions' => null,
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
            $current = MediaFileWrite::lock($media);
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
                MediaFileWrite::cleanUp(fn () => MediaFileWrite::delete($disk, $oldPath), $previous);
            }
            if ($previous->path !== $media->path) {
                MediaFileWrite::cleanUp(function () use ($previous): void {
                    [$backupDisk, $backupPath] = OptimizeImage::backupLocation($previous);
                    MediaFileWrite::delete($backupDisk, $backupPath);
                }, $previous);
            }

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
}
