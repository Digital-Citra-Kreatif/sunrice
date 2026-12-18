<?php

declare(strict_types=1);

namespace Sunrice\Admin\Media;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * @internal
 *
 * @phpstan-type Plan array{key: string, snapshots: array<string, array{path: string, checksum: string}>}
 * @phpstan-type Write array{path: string, before: string, after: string|null}
 * @phpstan-type Manifest array{disk: string, binding: string, source: string, version: int, revision: string|null, next: string, writes: list<Write>, introduced: array<string, string>}
 */
final class VariantOverwriteRecovery
{
    /** @var WeakMap<Connection, array<string, true>>|null */
    private static ?WeakMap $active = null;

    /**
     * @param  array<array{path: string, bytes: string}>  $variants
     * @param  list<string>  $stale
     * @param  array<string, string>  $introduced
     * @return Plan|null
     */
    public static function prepare(Media $media, Filesystem $disk, string $next, array $variants, array $stale, array $introduced = []): ?array
    {
        $intended = array_fill_keys($stale, null);
        $published = $media->files();
        foreach ($variants as ['path' => $path, 'bytes' => $bytes]) {
            if (in_array($path, $published, true) && $path !== $media->path) {
                $intended[$path] = hash('sha256', $bytes);
            }
        }
        $writes = [];
        foreach ($intended as $path => $after) {
            if ($disk->exists($path)) {
                $writes[] = ['path' => $path, 'before' => MediaFileWrite::checksum($disk, $path), 'after' => $after];
            }
        }
        // An otherwise empty generation can link a pending stale removal to
        // a later reintroduction. Keep that revision link until the caller settles.
        if ($writes === [] && ! self::hasActive($media)) {
            return null;
        }

        $key = self::directory($media).'/'.Str::uuid().'.json';
        $json = json_encode([
            'disk' => $media->disk, 'binding' => VariantRecovery::binding($disk, $media->disk),
            'source' => $media->path, 'version' => $media->version,
            'revision' => $media->size_revision, 'next' => $next, 'writes' => $writes, 'introduced' => $introduced,
        ], JSON_THROW_ON_ERROR);
        $private = Storage::disk(MediaConfig::trashDisk());
        try {
            if (! $private->put($key, $json) || MediaFileWrite::checksum($private, $key) !== hash('sha256', $json)) {
                throw new RuntimeException("Could not verify the image size overwrite intent at {$key}.");
            }
        } catch (Throwable $exception) {
            MediaFileWrite::cleanUp(fn () => MediaFileWrite::delete($private, $key), $media, $key);
            throw $exception;
        }

        $snapshots = [];
        foreach ($writes as $write) {
            $snapshots[$write['path']] = ['path' => self::snapshot($key, $write['path']), 'checksum' => $write['before']];
        }

        return ['key' => $key, 'snapshots' => $snapshots];
    }

    public static function track(Media $media, string $key): void
    {
        $connection = $media->getConnection();
        self::$active ??= new WeakMap;
        self::$active[$connection] = (self::$active[$connection] ?? []) + [$key => true];
    }

    public static function settle(Media $media, string $key): void
    {
        $media = clone $media;
        $connection = $media->getConnection();
        $reconcile = function () use ($connection, $key, $media): void {
            if (self::$active !== null) {
                $keys = self::$active[$connection] ?? [];
                unset($keys[$key]);
                if ($keys === []) {
                    unset(self::$active[$connection]);
                } else {
                    self::$active[$connection] = $keys;
                }
            }
            MediaFileWrite::rollBackFiles($media, function (?Media $current) use ($key): void {
                if ($current !== null) {
                    self::recover($current);
                } else {
                    $private = Storage::disk(MediaConfig::trashDisk());
                    if ($private->exists($key)) {
                        self::discard($private, $key, self::read($private, $key));
                    }
                }
            }, $key);
        };
        $connection->afterCommit($reconcile);
        $connection->afterRollBack($reconcile);
    }

    public static function recover(Media $media): void
    {
        if (self::hasActive($media)) {
            return;
        }

        $private = Storage::disk(MediaConfig::trashDisk());
        $manifests = [];
        foreach ($private->files(self::directory($media)) as $key) {
            if (str_ends_with($key, '.json')) {
                $manifests[$key] = self::read($private, $key);
            }
        }
        if ($manifests === []) {
            return;
        }

        $matching = array_filter($manifests, fn (array $intent): bool => $intent['disk'] === $media->disk
            && $intent['source'] === $media->path && $intent['version'] === $media->version && ! $media->trashed());
        foreach ($matching as $key => $intent) {
            if ($intent['revision'] === $media->size_revision) {
                self::restore($media, $private, $key, $intent, $matching);
            }
        }

        foreach ($manifests as $key => $intent) {
            self::discard($private, $key, $intent);
        }
    }

    private static function hasActive(Media $media): bool
    {
        $directory = self::directory($media).'/';
        foreach (self::$active[$media->getConnection()] ?? [] as $key => $_) {
            if (str_starts_with($key, $directory)) {
                return true;
            }
        }

        return false;
    }

    /** @param Manifest $intent */
    private static function discard(Filesystem $private, string $key, array $intent): void
    {
        foreach ($intent['writes'] as $write) {
            $snapshot = self::snapshot($key, $write['path']);
            if ($private->exists($snapshot)) {
                if (MediaFileWrite::checksum($private, $snapshot) !== $write['before']) {
                    throw new RuntimeException("The image size snapshot at {$snapshot} changed before cleanup.");
                }
                MediaFileWrite::delete($private, $snapshot);
            }
        }
        MediaFileWrite::delete($private, $key);
    }

    /**
     * @param  Manifest  $intent
     * @param  array<string, Manifest>  $matching
     */
    private static function restore(Media $media, Filesystem $private, string $key, array $intent, array $matching): void
    {
        $disk = Storage::disk($intent['disk']);
        VariantRecovery::verifyBinding($disk, $intent['disk'], $intent['binding'], $key);

        // Follow only generations whose input revision was an earlier output.
        $reachable = [$intent['next'] => true];
        do {
            $count = count($reachable);
            foreach ($matching as $candidate) {
                if ($candidate['binding'] === $intent['binding'] && ($candidate['revision'] === $intent['revision'] || isset($reachable[$candidate['revision'] ?? '']))) {
                    $reachable[$candidate['next']] = true;
                }
            }
        } while (count($reachable) !== $count);

        $published = $media->files();
        $otherClaims = null;
        foreach ($intent['writes'] as $write) {
            $path = $write['path'];
            if ($path === $media->path || ! in_array($path, $published, true)) {
                throw new RuntimeException("The image size at {$path} is no longer owned by the interrupted overwrite.");
            }

            $actual = $disk->exists($path) ? MediaFileWrite::checksum($disk, $path) : null;
            if ($actual === $write['before']) {
                continue;
            }

            $known = $actual === $write['after'];
            foreach ($matching as $candidate) {
                if ($candidate['binding'] === $intent['binding'] && isset($reachable[$candidate['next']])) {
                    if ($actual !== null && ($candidate['introduced'][$path] ?? null) === $actual) {
                        $known = true;
                    }
                    foreach ($candidate['writes'] as $later) {
                        $known = $known || ($later['path'] === $path && $later['after'] === $actual);
                    }
                }
            }
            $snapshot = self::snapshot($key, $path);
            if (! $known || ! $private->exists($snapshot) || MediaFileWrite::checksum($private, $snapshot) !== $write['before']) {
                throw new RuntimeException("The image size at {$path} no longer matches the overwrite intent at {$key}.");
            }
            $otherClaims ??= self::otherClaims($media, $disk);
            if (isset($otherClaims[$path])) {
                throw new RuntimeException("Another media record claims the interrupted image size at {$path}.");
            }
            MediaFileWrite::copy($private, $snapshot, $disk, $path, $write['before']);
        }
    }

    /** @return array<string, true> */
    private static function otherClaims(Media $media, Filesystem $disk): array
    {
        $paths = [];
        foreach (VariantRecovery::claims($media, $disk, $media->disk)->whereKeyNot($media->id)->cursor() as $owner) {
            foreach ($owner->files() as $path) {
                $paths[$path] = true;
            }
        }

        return $paths;
    }

    /** @return Manifest */
    private static function read(Filesystem $private, string $key): array
    {
        $raw = $private->get($key);
        $intent = $raw === null ? null : json_decode($raw, true);
        if (! is_array($intent) || ! is_string($intent['disk'] ?? null) || trim($intent['disk']) === '' || $intent['disk'] === '0'
            || ! is_string($intent['binding'] ?? null) || ! is_string($intent['source'] ?? null) || ! is_int($intent['version'] ?? null)
            || ! array_key_exists('revision', $intent) || ($intent['revision'] !== null && ! is_string($intent['revision']))
            || ! is_string($intent['next'] ?? null) || ! is_array($intent['writes'] ?? null) || ! array_is_list($intent['writes'])) {
            throw new RuntimeException("Could not verify the image size overwrite intent at {$key}.");
        }
        $writes = [];
        foreach ($intent['writes'] as $write) {
            if (! is_array($write) || ! is_string($write['path'] ?? null)
                || ! is_string($write['before'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $write['before']) !== 1
                || ! array_key_exists('after', $write) || ($write['after'] !== null
                    && (! is_string($write['after']) || preg_match('/^[a-f0-9]{64}$/D', $write['after']) !== 1))) {
                throw new RuntimeException("Could not verify an image size overwrite entry at {$key}.");
            }
            $writes[] = ['path' => $write['path'], 'before' => $write['before'], 'after' => $write['after']];
        }

        $introduced = [];
        $entries = array_key_exists('introduced', $intent) ? $intent['introduced'] : [];
        if (! is_array($entries)) {
            throw new RuntimeException("Could not verify the introduced image sizes at {$key}.");
        }
        foreach ($entries as $path => $checksum) {
            if (! is_string($path) || ! is_string($checksum) || preg_match('/^[a-f0-9]{64}$/D', $checksum) !== 1) {
                throw new RuntimeException("Could not verify an introduced image size at {$key}.");
            }
            $introduced[$path] = $checksum;
        }

        return [
            'disk' => $intent['disk'],
            'binding' => $intent['binding'],
            'source' => $intent['source'],
            'version' => $intent['version'],
            'revision' => $intent['revision'],
            'next' => $intent['next'],
            'writes' => $writes,
            'introduced' => $introduced,
        ];
    }

    private static function directory(Media $media): string
    {
        return MediaConfig::trashDirectory().'/variant-overwrites/'.$media->id;
    }

    private static function snapshot(string $key, string $path): string
    {
        return substr($key, 0, -5).'/'.hash('sha256', $path);
    }
}
