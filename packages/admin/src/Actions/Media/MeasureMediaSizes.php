<?php

declare(strict_types=1);

namespace Sunrice\Admin\Actions\Media;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Sunrice\Admin\Media\ImageDimensions;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Media\MediaFileWrite;
use Sunrice\Admin\Media\MediaSourceUnavailable;
use Throwable;

/** @internal Records actual stored dimensions without rebuilding or changing any file. */
final class MeasureMediaSizes
{
    public function handle(Media $media): bool
    {
        try {
            return $media->getConnection()->transaction(function () use ($media): bool {
                $current = MediaFileWrite::lock($media);
                if ($current === null || $current->trashed() || ! $current->isResizable()) {
                    return false;
                }
                if (trim($current->disk) === '' || $current->disk === '0') {
                    throw new RuntimeException('The media record has no usable disk name.');
                }
                $disk = Storage::disk($current->disk);
                [$width, $height] = self::measure($disk, $current->path);
                $sizes = [];
                $measurements = $current->size_dimensions;
                foreach ($current->sizes as $name => $path) {
                    [$sizeWidth, $sizeHeight] = self::measure($disk, $path);
                    // A historic size's crop setting is unknown. Only offer
                    // proportional candidates automatically, allowing pixel rounding.
                    $sameAspect = abs($sizeWidth - $width * $sizeHeight / $height) <= 1
                        || abs($sizeHeight - $height * $sizeWidth / $width) <= 1;
                    $known = $measurements[$name] ?? null;
                    $crop = $known !== null && $known['path'] === $path ? $known['crop'] : ! $sameAspect;
                    $sizes[$name] = ['path' => $path, 'width' => $sizeWidth, 'height' => $sizeHeight, 'crop' => $crop];
                }
                if (! $current->forceFill(['width' => $width, 'height' => $height, 'size_dimensions' => $sizes])->save()) {
                    throw new RuntimeException('The media measurements could not be saved.');
                }

                return true;
            });
        } catch (Throwable $e) {
            throw new MediaSourceUnavailable($e->getMessage(), previous: $e);
        }
    }

    /** @return array{int, int} */
    private static function measure(Filesystem $disk, string $path): array
    {
        $bytes = $disk->get($path);
        $dimensions = $bytes === null ? null : ImageDimensions::fromBytes($bytes);
        if ($dimensions === null || $dimensions[0] < 1 || $dimensions[1] < 1) {
            throw new RuntimeException("Could not measure the stored image {$path}.");
        }

        return $dimensions;
    }
}
