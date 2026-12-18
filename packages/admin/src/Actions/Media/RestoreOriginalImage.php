<?php

declare(strict_types=1);

namespace Sunrice\Admin\Actions\Media;

use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Sunrice\Admin\Media\ImageDimensions;
use Sunrice\Admin\Media\Jobs\GenerateImageSizes;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Media\MediaFileWrite;
use Sunrice\Admin\Media\OptimizationRecovery;

/**
 * Puts back the original OptimizeImage kept, and deletes the backup
 * after the restore commits.
 *
 * @api
 */
final class RestoreOriginalImage
{
    /** @return bool whether there was an original to put back */
    public function handle(Media $media): bool
    {
        $connection = $media->getConnection();
        $restored = $connection->transaction(function () use ($media, $connection): bool {
            $media = MediaFileWrite::lock($media);
            if ($media === null || $media->trashed()) {
                return false;
            }
            [$backupDisk, $backupPath] = OptimizeImage::backupLocation($media);
            if (! $backupDisk->exists($backupPath)) {
                return false;
            }
            $original = $backupDisk->get($backupPath);
            $dimensions = $original === null ? null : ImageDimensions::fromBytes($original);
            if ($original === null || $dimensions === null) {
                throw new RuntimeException('The original image backup could not be read.');
            }

            $disk = Storage::disk($media->disk);
            $checksum = hash('sha256', $original);
            MediaFileWrite::preserve($media, $disk, 'restores', allowMissing: true);
            MediaFileWrite::removeOnTrashRollback($media, $disk, $media->path, $checksum);
            if (! $disk->put($media->path, $original) || MediaFileWrite::checksum($disk, $media->path) !== $checksum) {
                throw new RuntimeException('The restored image could not be verified.');
            }
            OptimizationRecovery::rememberVerifiedWrite($media, $disk, $media->path, $checksum);
            if (! $media->forceFill([
                'size' => strlen($original),
                'width' => $dimensions[0],
                'height' => $dimensions[1],
                'version' => $media->version + 1,
            ])->save()) {
                throw new RuntimeException('The restored image could not be saved.');
            }

            $connection->afterCommit(function () use ($connection, $media, $backupDisk, $backupPath, $checksum): void {
                $current = $connection->transaction(function () use ($media, $backupDisk, $backupPath, $checksum): ?Media {
                    $current = MediaFileWrite::lock($media);
                    if ($current === null || $current->trashed() || $current->version !== $media->version
                        || $current->disk !== $media->disk || $current->path !== $media->path) {
                        return null;
                    }
                    MediaFileWrite::cleanUp(function () use ($backupDisk, $backupPath, $checksum): void {
                        $backup = $backupDisk->get($backupPath);
                        if ($backup !== null && hash('sha256', $backup) === $checksum) {
                            MediaFileWrite::delete($backupDisk, $backupPath);
                        }
                    }, $media, $backupPath);

                    return $current;
                });
                if ($current !== null) {
                    GenerateImageSizes::for($current);
                }
            });

            return true;
        });

        if ($restored) {
            $media->refresh();
        }

        return $restored;
    }
}
