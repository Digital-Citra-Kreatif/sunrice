<?php

declare(strict_types=1);

namespace Sunrice\Admin\Media;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * @internal Keeps exact ownership evidence for new public variants until publication commits.
 *
 * @phpstan-type Intent array{key: string, checksum: string, disk: string, binding: string, files: array<string, string>}
 */
final class VariantRecovery
{
    /** @var WeakMap<Connection, array<string, Intent>>|null */
    private static ?WeakMap $pending = null;

    /**
     * @param  array<array{path: string, bytes: string}>  $variants
     * @return Intent|null
     */
    public static function prepare(Media $media, Filesystem $disk, array $variants): ?array
    {
        $directory = self::directory($media);
        $binding = self::binding($disk, $media->disk);
        $known = [];
        foreach (self::$pending[$media->getConnection()] ?? [] as $intent) {
            if (str_starts_with($intent['key'], $directory.'/') && $intent['disk'] === $media->disk && $intent['binding'] === $binding) {
                foreach ($intent['files'] as $path => $checksum) {
                    $known[$path][$checksum] = true;
                }
            }
        }
        $claimed = $media->files();
        $files = [];
        foreach ($variants as ['path' => $path, 'bytes' => $bytes]) {
            if (isset($known[$path])) {
                if ($disk->exists($path) && ! isset($known[$path][MediaFileWrite::checksum($disk, $path)])) {
                    throw new RuntimeException("The pending image size at {$path} changed before regeneration.");
                }
                $files[$path] = hash('sha256', $bytes);
            } elseif (! in_array($path, $claimed, true) && ! $disk->exists($path)) {
                $files[$path] = hash('sha256', $bytes);
            }
        }
        if ($files === []) {
            return null;
        }
        $key = $directory.'/'.Str::uuid().'.json';
        $json = json_encode([
            'disk' => $media->disk, 'binding' => $binding,
            'source' => $media->path, 'files' => $files,
        ], JSON_THROW_ON_ERROR);
        $checksum = hash('sha256', $json);
        $recovery = Storage::disk(MediaConfig::trashDisk());
        try {
            if (! $recovery->put($key, $json) || MediaFileWrite::checksum($recovery, $key) !== $checksum) {
                throw new RuntimeException("Could not verify the unpublished image size intent at {$key}.");
            }
        } catch (Throwable $e) {
            MediaFileWrite::cleanUp(fn () => MediaFileWrite::delete($recovery, $key), $media, $key);
            throw $e;
        }

        return ['key' => $key, 'checksum' => $checksum, 'disk' => $media->disk, 'binding' => $binding, 'files' => $files];
    }

    /** @param Intent $intent */
    public static function track(Media $media, array $intent): void
    {
        $connection = $media->getConnection();
        self::$pending ??= new WeakMap;
        $keys = self::$pending[$connection] ?? [];
        $keys[$intent['key']] = $intent;
        self::$pending[$connection] = $keys;
    }

    /** @param Intent $intent */
    public static function settle(Media $media, array $intent): void
    {
        $media = clone $media;
        $connection = $media->getConnection();
        $connection->afterCommit(function () use ($connection, $media, $intent): void {
            self::untrack($connection, $intent['key']);
            MediaFileWrite::cleanUp(function () use ($intent): void {
                $recovery = Storage::disk(MediaConfig::trashDisk());
                if ($recovery->exists($intent['key']) && MediaFileWrite::checksum($recovery, $intent['key']) === $intent['checksum']) {
                    MediaFileWrite::delete($recovery, $intent['key']);
                }
            }, $media, $intent['key']);
        });
        $connection->afterRollBack(function () use ($connection, $media, $intent): void {
            self::untrack($connection, $intent['key']);
            MediaFileWrite::rollBackFiles($media, function (?Media $current): void {
                if ($current !== null) {
                    self::recover($current);
                }
            }, $intent['key']);
        });
    }

    private static function untrack(Connection $connection, string $key): void
    {
        if (self::$pending === null) {
            return;
        }
        $keys = self::$pending[$connection] ?? [];
        unset($keys[$key]);
        if ($keys === []) {
            unset(self::$pending[$connection]);
        } else {
            self::$pending[$connection] = $keys;
        }
    }

    /** Reconcile interrupted writes only while holding this record's row lock. */
    public static function recover(Media $media): void
    {
        VariantOverwriteRecovery::recover($media);

        $private = Storage::disk(MediaConfig::trashDisk());
        $pending = self::$pending[$media->getConnection()] ?? [];
        $groups = [];
        foreach ($private->files(self::directory($media)) as $key) {
            if (isset($pending[$key]) || ! str_ends_with($key, '.json')) {
                continue;
            }
            $raw = $private->get($key);
            $manifest = $raw === null ? null : json_decode($raw, true);
            if (! is_array($manifest) || ! is_string($manifest['disk'] ?? null) || trim($manifest['disk']) === ''
                || $manifest['disk'] === '0' || ! is_string($manifest['binding'] ?? null)
                || ! is_string($manifest['source'] ?? null) || ! is_array($manifest['files'] ?? null)) {
                throw new RuntimeException("Could not verify the unpublished image size intent at {$key}.");
            }
            $disk = Storage::disk($manifest['disk']);
            self::verifyBinding($disk, $manifest['disk'], $manifest['binding'], $key);
            $ext = strtolower(pathinfo($manifest['source'], PATHINFO_EXTENSION)) ?: 'jpg';
            $base = substr($manifest['source'], 0, -(strlen($ext) + 1)).'-';
            $name = $manifest['disk'];
            $groups[$name]['disk'] = $disk;
            $groups[$name]['keys'][] = $key;
            $groups[$name]['files'] ??= [];
            foreach ($manifest['files'] as $path => $checksum) {
                if (! is_string($path) || ! str_starts_with($path, $base) || dirname($path) !== dirname($manifest['source'])
                    || ! self::matchesVariant($path, $base, $ext, $media->id)
                    || ! is_string($checksum) || preg_match('/^[a-f0-9]{64}$/D', $checksum) !== 1) {
                    throw new RuntimeException("Could not verify an unpublished image size entry at {$key}.");
                }
                $groups[$name]['files'][$path][$checksum] = true;
            }
        }
        // A transaction can leave several valid write plans for the same key.
        // Compare the surviving file to all verified plans before deleting it.
        foreach ($groups as $name => $group) {
            self::removeUnclaimed($media, $group['disk'], (string) $name, $group['files'], $group['keys'][0]);
            foreach ($group['keys'] as $key) {
                MediaFileWrite::delete($private, $key);
            }
        }
    }

    public static function verifyBinding(Filesystem $disk, string $name, string $binding, string $key): void
    {
        $config = self::configuration($disk, $name);
        if (is_array($config) && ($disk instanceof LocalFilesystemAdapter || ($config['driver'] ?? null) === 'local') && is_string($config['root'] ?? null)
            && (! is_dir($config['root']) || ! is_readable($config['root']))) {
            throw new RuntimeException("The storage root is unavailable for the image size intent at {$key}.");
        }
        if ($binding !== self::binding($disk, $name)) {
            throw new RuntimeException("The storage binding changed for the image size intent at {$key}.");
        }
    }

    private static function matchesVariant(string $path, string $base, string $extension, int $id): bool
    {
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === $extension) {
            return true;
        }

        $prefix = preg_quote($base."sunrice-webp-{$id}-{$extension}-", '~');

        return preg_match('~^'.$prefix.'[a-z0-9]+(?:[-_][a-z0-9]+)*\.webp$~D', $path) === 1;
    }

    public static function binding(Filesystem $disk, string $name): string
    {
        return self::fingerprint(self::configuration($disk, $name));
    }

    private static function configuration(Filesystem $disk, string $name): mixed
    {
        return $disk instanceof FilesystemAdapter ? $disk->getConfig() : config("filesystems.disks.{$name}");
    }

    private static function fingerprint(mixed $configuration): string
    {
        $fields = array_fill_keys(['driver', 'disk', 'root', 'prefix', 'bucket', 'region', 'endpoint', 'use_path_style_endpoint'], true);
        $binding = is_array($configuration) ? array_intersect_key($configuration, $fields) : [];
        if (($binding['driver'] ?? null) === 'local' && is_string($binding['root'] ?? null)) {
            $binding['root'] = realpath($binding['root']) ?: $binding['root'];
        }
        ksort($binding);

        return hash('sha256', json_encode($binding, JSON_THROW_ON_ERROR));
    }

    /** @param array<string, array<string, true>> $files */
    private static function removeUnclaimed(Media $media, Filesystem $disk, string $name, array $files, string $key): void
    {
        $files = array_filter($files, fn (string $path): bool => $disk->exists($path), ARRAY_FILTER_USE_KEY);
        if ($files === []) {
            return;
        }

        $query = self::claims($media, $disk, $name);
        foreach ($query->cursor() as $owner) {
            $files = array_diff_key($files, array_flip($owner->files()));
            if ($files === []) {
                return;
            }
        }
        foreach ($files as $path => $checksums) {
            if (! $disk->exists($path)) {
                continue;
            }
            if (! isset($checksums[MediaFileWrite::checksum($disk, $path)])) {
                throw new RuntimeException("The unpublished size at {$path} no longer matches the intent at {$key}.");
            }
            MediaFileWrite::delete($disk, $path);
            if ($disk->exists($path)) {
                throw new RuntimeException("Could not remove the unpublished size at {$path}.");
            }
        }
    }

    /** @return Builder<Media> */
    public static function claims(Media $media, Filesystem $disk, string $name): Builder
    {
        // Distinct aliases can share a root or bucket.
        $binding = self::binding($disk, $name);
        $aliases = [$name];
        $configured = config('filesystems.disks');
        foreach (is_array($configured) ? $configured : [] as $alias => $description) {
            if (is_string($alias) && $alias !== $name && self::fingerprint($description) === $binding) {
                $aliases[] = $alias;
            }
        }

        return $media->newQuery()->withTrashed()->useWritePdo()->whereIn('disk', $aliases)->select(['id', 'path', 'sizes', 'webp_sizes']);
    }

    private static function directory(Media $media): string
    {
        return MediaConfig::trashDirectory().'/variant-intents/'.$media->id;
    }
}
