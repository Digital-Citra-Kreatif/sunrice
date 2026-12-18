<?php

declare(strict_types=1);

namespace Sunrice\Admin\Actions\Media;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Sunrice\Admin\Media\Jobs\GenerateImageSizes;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Media\MediaConfig;
use Sunrice\Admin\Media\MediaFileWrite;
use Sunrice\Admin\Media\MediaImage;
use Sunrice\Admin\Media\OptimizationRecovery;
use Sunrice\Admin\Media\PendingMediaUpload;
use Throwable;

/**
 * Shrinks an oversized image and compresses it again, in place: the file
 * keeps its path (links keep working), the version goes up and the sizes
 * are made again. The first original is kept as a backup
 * (RestoreOriginalImage puts it back). GIFs (animations) and SVGs are
 * left alone, and an image that already fits is only written when it gets
 * smaller.
 *
 * @api
 */
final class OptimizeImage
{
    private const SUPPORTED = ['jpg', 'jpeg', 'png', 'webp', 'avif'];

    private const LOSSY = ['jpg', 'jpeg', 'webp', 'avif'];

    /**
     * @return array{status: 'optimized'|'skipped', reason: string|null, before: int, after: int, width: int|null, height: int|null}
     */
    public function handle(Media $media, int $maxWidth, int $maxHeight, int $quality, bool $backup = true, bool $dryRun = false): array
    {
        $extension = strtolower(pathinfo($media->path, PATHINFO_EXTENSION));
        $result = ['status' => 'skipped', 'reason' => null, 'before' => $media->size, 'after' => $media->size, 'width' => $media->width, 'height' => $media->height];

        if (! $media->isImage() || ! in_array($extension, self::SUPPORTED, true)) {
            return ['reason' => 'not a JPEG, PNG, WebP or AVIF image'] + $result;
        }
        $disk = Storage::disk($media->disk);
        $connection = $media->getConnection();
        $original = $dryRun ? $disk->get($media->path) : $connection->transaction(function () use ($connection, $media, $disk): string|null|false {
            $current = MediaFileWrite::lock($media);
            if ($current === null || $current->trashed() || $current->version !== $media->version
                || $current->disk !== $media->disk || $current->path !== $media->path) {
                return false;
            }
            foreach (OptimizationRecovery::recoverPending($current, $disk) as $committed) {
                $connection->afterCommit(fn () => self::finishSizes($current, $committed));
            }

            return $disk->get($current->path);
        });
        if ($original === false) {
            return ['reason' => 'the image changed during optimization'] + $result;
        }
        if ($original === null) {
            if ($disk->exists($media->path)) {
                throw new RuntimeException('The image could not be read.');
            }

            return ['reason' => 'the file is missing'] + $result;
        }
        if ($media->width !== null && $media->height !== null && $media->width * $media->height > MediaConfig::maxPixels()) {
            return ['reason' => 'too large to decode safely'] + $result;
        }

        $image = MediaImage::read($original);
        $resize = $image->width() > $maxWidth || $image->height() > $maxHeight;
        if ($resize) {
            $image->scaleDown($maxWidth, $maxHeight);
        }
        $encoded = in_array($extension, self::LOSSY, true)
            ? (string) $image->encodeByExtension($extension, quality: max(1, min(100, $quality)))
            : (string) $image->encodeByExtension($extension);

        $result['before'] = strlen($original);
        if (! $resize && strlen($encoded) >= strlen($original)) {
            return ['reason' => 'already as small as it gets'] + $result;
        }
        $result = ['status' => 'optimized', 'reason' => null, 'before' => strlen($original), 'after' => strlen($encoded), 'width' => $image->width(), 'height' => $image->height()];
        unset($image);
        if ($dryRun) {
            return $result;
        }

        $saved = $connection->transaction(function () use ($connection, $media, $backup, $original, $disk, $encoded, $result): bool {
            // Restore uses this lock to check ownership and delete the old backup.
            $current = MediaFileWrite::lock($media);
            if ($current === null || $current->trashed() || $current->version !== $media->version
                || $current->disk !== $media->disk || $current->path !== $media->path) {
                return false;
            }

            $checksum = hash('sha256', $original);
            if (MediaFileWrite::checksum($disk, $current->path) !== $checksum) {
                return false;
            }
            if ($backup) {
                self::backUpOriginal($current, $disk, $original, $checksum);
            }
            $outputHash = hash('sha256', $encoded);
            $intent = OptimizationRecovery::start($current, $original, $encoded);
            MediaFileWrite::removeOnTrashRollback($current, $disk, $current->path, $outputHash);
            $intent->track($current, $disk);
            try {
                if (! $disk->put($current->path, $encoded) || MediaFileWrite::checksum($disk, $current->path) !== $outputHash) {
                    throw new RuntimeException('The optimized image could not be verified.');
                }
            } catch (Throwable $e) {
                // Restore a known failed write while this transaction still owns the row.
                MediaFileWrite::cleanUp(fn () => $intent->restoreOriginal($disk), $current);
                throw $e;
            }
            OptimizationRecovery::rememberVerifiedWrite($current, $disk, $current->path, $outputHash);
            if (! $current->forceFill(['size' => $result['after'], 'width' => $result['width'], 'height' => $result['height'], 'version' => $current->version + 1])->save()) {
                throw new RuntimeException('The optimized image metadata could not be saved.');
            }

            $connection->afterCommit(fn () => self::finishSizes($current, $intent));

            return true;
        });
        if (! $saved) {
            return ['status' => 'skipped', 'reason' => 'the image changed during optimization', 'before' => strlen($original), 'after' => strlen($original), 'width' => $media->width, 'height' => $media->height];
        }
        $media->refresh();

        return $result;
    }

    private static function finishSizes(Media $media, OptimizationRecovery $intent): void
    {
        $latest = $media->fresh();
        if ($latest !== null && ! $latest->trashed() && $latest->version === $media->version
            && $latest->disk === $media->disk && $latest->path === $media->path) {
            GenerateImageSizes::for($latest);
        }
        $intent->finish($media);
    }

    private static function backUpOriginal(Media $media, Filesystem $source, string $original, string $checksum): void
    {
        [$disk, $path] = self::backupLocation($media);
        if ($disk === $source && ltrim($path, '/') === ltrim($media->path, '/')) {
            throw new RuntimeException('The optimization backup must have a different storage location from the media file.');
        }
        // The first backup may predate the current optimized image.
        if ($disk->exists($path)) {
            $backup = $disk->get($path);
            if ($backup === null || @getimagesizefromstring($backup) === false) {
                throw new RuntimeException('The existing original backup could not be read as an image.');
            }

            return;
        }
        MediaFileWrite::removeOnTrashRollback($media, $disk, $path, $checksum, newBackup: true);
        try {
            if (! $disk->put($path, $original) || MediaFileWrite::checksum($disk, $path) !== $checksum) {
                throw new RuntimeException('The original image backup could not be verified.');
            }
            PendingMediaUpload::rememberBackup($media, $source, $disk, $path, $checksum);
        } catch (Throwable $e) {
            MediaFileWrite::cleanUp(fn () => MediaFileWrite::delete($disk, $path), $media, $path);
            throw $e;
        }
    }

    /**
     * Where a file's original is kept: [disk, path].
     *
     * @return array{0: Filesystem, 1: string}
     */
    public static function backupLocation(Media $media): array
    {
        $disk = config('sunrice-admin.media.optimize.backup_disk');
        $directory = config('sunrice-admin.media.optimize.backup_directory');
        $directory = trim(is_string($directory) ? $directory : 'sunrice-originals', '/');

        return [Storage::disk(is_string($disk) && $disk !== '' ? $disk : $media->disk), $directory.'/'.ltrim($media->path, '/')];
    }

    /** Deletes a file's backup (it was replaced or deleted). */
    public static function forgetBackup(Media $media): void
    {
        [$disk, $path] = self::backupLocation($media);
        $disk->delete($path);
    }
}
