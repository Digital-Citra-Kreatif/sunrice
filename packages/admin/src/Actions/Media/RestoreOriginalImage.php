<?php

declare(strict_types=1);

namespace Sunrice\Admin\Actions\Media;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Sunrice\Admin\Media\Jobs\GenerateImageSizes;
use Sunrice\Admin\Media\Media;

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
            $media = $media->newQuery()->lockForUpdate()->findOrFail($media->id);
            [$backupDisk, $backupPath] = OptimizeImage::backupLocation($media);
            if (! $backupDisk->exists($backupPath)) {
                return false;
            }
            $original = $backupDisk->get($backupPath);
            $info = $original === null ? false : @getimagesizefromstring($original);
            if ($original === null || $info === false) {
                throw new RuntimeException('The original image backup could not be read.');
            }

            $disk = Storage::disk($media->disk);
            if (! $disk->put($media->path, $original) || $disk->get($media->path) !== $original) {
                throw new RuntimeException('The restored image could not be verified.');
            }
            if (! $media->forceFill([
                'size' => strlen($original),
                'width' => $info[0],
                'height' => $info[1],
                'version' => $media->version + 1,
            ])->save()) {
                throw new RuntimeException('The restored image could not be saved.');
            }

            $connection->afterCommit(function () use ($media, $backupDisk, $backupPath): void {
                $current = $media->fresh();
                if ($current === null || $current->trashed() || $current->version !== $media->version
                    || $current->disk !== $media->disk || $current->path !== $media->path) {
                    return;
                }
                GenerateImageSizes::for($current);
                if (! $backupDisk->delete($backupPath)) {
                    Log::warning('Sunrice could not remove a restored image backup', ['media' => $media->id, 'path' => $backupPath]);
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
