<?php

declare(strict_types=1);

namespace Sunrice\Admin\Media\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Sunrice\Admin\Events\MediaSizesPublished;
use Sunrice\Admin\Media\ImageDimensions;
use Sunrice\Admin\Media\ImageSizePublication;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Media\MediaConfig;
use Sunrice\Admin\Media\MediaFileWrite;
use Sunrice\Admin\Media\MediaImage;
use Sunrice\Admin\Media\MediaSizeWriteFailed;
use Sunrice\Admin\Media\MediaSourceUnavailable;
use Sunrice\Admin\Media\VariantOverwriteRecovery;
use Sunrice\Admin\Media\VariantRecovery;
use Sunrice\Admin\Media\WebpVariant;
use Throwable;
use WeakMap;

/**
 * Makes an image's sizes (config `sunrice-admin.media.image_sizes`),
 * decoding the original once, as {path}-{size}.{ext} next to it, and
 * deletes sizes that are no longer configured. Storage failures are
 * retried on the queue. An encoding failure leaves the original available.
 * Media in the trash gets none: its files are off the public disk.
 *
 * @internal
 */
final class GenerateImageSizes implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** @var WeakMap<Connection, array<string, ImageSizePublication>>|null */
    private static ?WeakMap $newPaths = null;

    public function __construct(public readonly int $mediaId) {}

    /** Now, or on the queue when `sunrice-admin.media.queue` is on. */
    public static function for(Media $media): void
    {
        if (! $media->isResizable()) {
            return;
        }
        if (MediaConfig::queue()) {
            // Once the upload commits: a worker would not find a file whose transaction is still open.
            self::dispatch($media->id)->afterCommit();
        } else {
            try {
                self::dispatchSync($media->id);
            } catch (MediaSourceUnavailable|MediaSizeWriteFailed $e) {
                // The original has already been saved by the caller.
                Log::warning($e->getMessage(), ['media' => $media->id, 'disk' => $media->disk, 'error' => $e->getPrevious()?->getMessage()]);
            }
        }
    }

    public function handle(): bool
    {
        $media = Media::withTrashed()->find($this->mediaId);
        if ($media === null) {
            return false;
        }
        try {
            $media->getConnection()->transaction(function () use ($media): void {
                $current = MediaFileWrite::lock($media);
                if ($current !== null) {
                    VariantRecovery::recover($current);
                }
            });
        } catch (Throwable $e) {
            throw new MediaSizeWriteFailed('Interrupted image size writes could not be recovered.', previous: $e);
        }
        if ($media->trashed() || ! $media->isResizable()) {
            return false;
        }
        if ($media->width !== null && $media->height !== null && $media->width * $media->height > MediaConfig::maxPixels()) {
            Log::info('Sunrice: no sizes for a very large image', ['media' => $media->id]);

            return false;
        }

        try {
            $disk = Storage::disk($media->disk);
            $original = $disk->get($media->path);
        } catch (Throwable $e) {
            throw new MediaSourceUnavailable('The original image could not be read from storage.', previous: $e);
        }
        if ($original === null) {
            throw new MediaSourceUnavailable('The original image could not be read from storage.');
        }

        $extension = strtolower(pathinfo($media->path, PATHINFO_EXTENSION)) ?: 'jpg';
        $base = substr($media->path, 0, -(strlen($extension) + 1));

        try {
            $source = MediaImage::read($original);
        } catch (Throwable $e) {
            Log::warning('Sunrice: can\'t make image sizes', ['media' => $media->id, 'error' => $e->getMessage()]);

            return false;
        }

        $webpQuality = MediaConfig::webpQuality();
        if ($webpQuality !== null) {
            try {
                if (! WebpVariant::eligible($original, $source)) {
                    $webpQuality = null;
                }
            } catch (Throwable $e) {
                $webpQuality = null;
                Log::warning('Sunrice: could not inspect optional WebP source', ['media' => $media->id, 'error' => $e->getMessage()]);
            }
        }
        $variants = [];
        $webpVariants = [];
        foreach (MediaConfig::imageSizes() as $name => $size) {
            try {
                $image = clone $source;
                if ($size['crop'] && $size['width'] !== null && $size['height'] !== null) {
                    $image->coverDown($size['width'], $size['height']);
                } else {
                    $image->scaleDown($size['width'], $size['height']);
                }
                $path = "{$base}-{$name}.{$extension}";
                $variants[$name] = ['path' => $path, 'crop' => $size['crop'], 'bytes' => (string) $image->encodeByExtension($extension)];
            } catch (Throwable $e) {
                Log::warning('Sunrice: can\'t make an image size', ['media' => $media->id, 'size' => $name, 'error' => $e->getMessage()]);

                return false;
            }
            if ($webpQuality !== null) {
                try {
                    $webp = (string) $image->toWebp($webpQuality);
                    if (! str_starts_with($webp, 'RIFF') || substr($webp, 8, 4) !== 'WEBP'
                        || ImageDimensions::fromBytes($webp) !== [$image->width(), $image->height()]) {
                        throw new RuntimeException('The WebP encoder returned invalid image dimensions.');
                    }
                    $webpVariants[$name] = ['path' => "{$base}-sunrice-webp-{$media->id}-{$extension}-{$name}.webp", 'bytes' => $webp];
                } catch (Throwable $e) {
                    $webpQuality = null;
                    $webpVariants = [];
                    Log::warning('Sunrice: could not encode optional WebP size', ['media' => $media->id, 'size' => $name, 'error' => $e->getMessage()]);
                }
            }
        }

        foreach ($variants as $name => $variant) {
            if (isset($webpVariants[$name])) {
                $variants[$name] = [...$variant, 'webp' => $webpVariants[$name]];
            }
        }

        try {
            return $this->publish($media, $disk, hash('sha256', $original), $variants);
        } catch (Throwable $e) {
            throw new MediaSizeWriteFailed('The image sizes could not be saved.', previous: $e);
        }
    }

    /** @param array<string, array{path: string, crop: bool, bytes: string, webp?: array{path: string, bytes: string}}> $variants */
    private function publish(Media $media, Filesystem $disk, string $sourceHash, array $variants): bool
    {
        return $media->getConnection()->transaction(function () use ($media, $disk, $sourceHash, $variants): bool {
            $current = MediaFileWrite::lock($media);
            if ($current === null || $current->trashed() || $current->version !== $media->version
                || $current->disk !== $media->disk || $current->path !== $media->path
                || $current->size_revision !== $media->size_revision
                || MediaFileWrite::checksum($disk, $current->path) !== $sourceHash) {
                return false;
            }

            // Another worker may have stopped while this job was decoding.
            VariantRecovery::recover($current);

            $writes = array_values($variants);
            foreach ($variants as $variant) {
                if (isset($variant['webp'])) {
                    $writes[] = $variant['webp'];
                }
            }
            $intent = VariantRecovery::prepare($current, $disk, $writes);
            if ($intent !== null) {
                VariantRecovery::track($current, $intent);
            }
            $overwrite = null;
            try {
                $revision = Str::uuid()->toString();
                $stalePaths = array_values(array_diff($current->files(), array_column($writes, 'path'), [$current->path]));
                $overwrite = VariantOverwriteRecovery::prepare($current, $disk, $revision, $writes, $stalePaths, $intent['files'] ?? []);
                if ($overwrite !== null) {
                    VariantOverwriteRecovery::track($current, $overwrite['key']);
                }
                $snapshots = $overwrite['snapshots'] ?? [];
                $sizes = [];
                $dimensions = [];
                $webpSizes = [];
                foreach ($variants as $name => $variant) {
                    ['path' => $path, 'crop' => $crop, 'bytes' => $bytes] = $variant;
                    $this->writeVariant($current, $disk, $path, $bytes, $snapshots[$path] ?? null);
                    $sizes[$name] = $path;
                    $measured = ImageDimensions::fromBytes($bytes);
                    if ($measured !== null) {
                        $dimensions[$name] = ['path' => $path, 'width' => $measured[0], 'height' => $measured[1], 'crop' => $crop];
                        if (isset($variant['webp'])) {
                            $webpPath = $variant['webp']['path'];
                            $this->writeVariant($current, $disk, $webpPath, $variant['webp']['bytes'], $snapshots[$webpPath] ?? null);
                            $webpSizes[$name] = [...$dimensions[$name], 'path' => $variant['webp']['path']];
                        }
                    }
                }
                // A path may still be used by another size or by the original.
                foreach ($stalePaths as $stale) {
                    if ($disk->exists($stale)) {
                        MediaFileWrite::preserve($current, $disk, 'variants', path: $stale, matchSizeRevision: true, snapshot: $snapshots[$stale] ?? null);
                        MediaFileWrite::delete($disk, $stale);
                        if ($disk->exists($stale)) {
                            throw new RuntimeException("Could not remove image size {$stale}.");
                        }
                    }
                }
                if (! $current->forceFill(['sizes' => $sizes, 'size_revision' => $revision, 'size_dimensions' => $dimensions, 'webp_sizes' => $webpSizes])->saveQuietly()) {
                    throw new RuntimeException('Could not save the image size metadata.');
                }
            } finally {
                if ($overwrite !== null) {
                    VariantOverwriteRecovery::settle($current, $overwrite['key']);
                }
                if ($intent !== null) {
                    VariantRecovery::settle($current, $intent);
                }
            }

            if ($sizes !== [] || $current->wasChanged('sizes')) {
                $current->getConnection()->afterCommit(fn () => MediaSizesPublished::dispatch($current));
            }

            return $sizes !== [];
        });
    }

    /** @param array{path: string, checksum: string}|null $snapshot */
    private function writeVariant(Media $media, Filesystem $disk, string $path, string $bytes, ?array $snapshot): void
    {
        $existing = $disk->exists($path);
        $connection = $media->getConnection();
        $key = $media->id.':'.spl_object_id($disk).':'.$path;
        $publication = self::$newPaths[$connection][$key] ?? null;
        if ($existing) {
            MediaFileWrite::preserve($media, $disk, 'variants', path: $path, matchSizeRevision: true, snapshot: $snapshot);
        } elseif ($publication === null) {
            $publication = $this->trackNewPath($media, $disk, $path, $key);
        }

        $writtenHash = null;
        try {
            $saved = $disk->put($path, $bytes);
        } finally {
            // A write can throw or return false after leaving bytes behind.
            if ($publication !== null && $disk->exists($path)) {
                $writtenHash = MediaFileWrite::checksum($disk, $path);
                $publication->checksums[$writtenHash] = true;
            }
        }
        $checksum = hash('sha256', $bytes);
        if (! $saved || ($publication === null ? MediaFileWrite::checksum($disk, $path) : $writtenHash) !== $checksum) {
            throw new RuntimeException("Could not verify image size {$path}.");
        }
        MediaFileWrite::removeOnTrashRollback($media, $disk, $path, $checksum);
    }

    private function trackNewPath(Media $media, Filesystem $disk, string $path, string $key): ImageSizePublication
    {
        $media = clone $media;
        $connection = $media->getConnection();
        $publication = new ImageSizePublication;
        self::$newPaths ??= new WeakMap;
        $paths = self::$newPaths[$connection] ?? [];
        $paths[$key] = $publication;
        self::$newPaths[$connection] = $paths;

        $connection->afterCommit(fn () => self::forgetPublication($connection, $key, $publication));
        $connection->afterRollBack(function () use ($connection, $key, $media, $disk, $path, $publication): void {
            self::forgetPublication($connection, $key, $publication);
            MediaFileWrite::rollBackFiles($media, function (?Media $current) use ($media, $disk, $path, $publication): void {
                // A later generation in this same transaction may have written
                // different bytes to this new key. Verify that it is still one
                // of those owned writes and the restored row has no claim on it.
                if ($current !== null && $current->disk === $media->disk && $current->path === $media->path
                    && $current->version <= $media->version && ! in_array($path, $current->files(), true)
                    && $disk->exists($path) && isset($publication->checksums[MediaFileWrite::checksum($disk, $path)])) {
                    MediaFileWrite::delete($disk, $path);
                }
            }, $path);
        });

        return $publication;
    }

    private static function forgetPublication(Connection $connection, string $key, ImageSizePublication $publication): void
    {
        if (self::$newPaths === null || (self::$newPaths[$connection][$key] ?? null) !== $publication) {
            return;
        }
        $paths = self::$newPaths[$connection];
        unset($paths[$key]);
        if ($paths === []) {
            unset(self::$newPaths[$connection]);
        } else {
            self::$newPaths[$connection] = $paths;
        }
    }
}
