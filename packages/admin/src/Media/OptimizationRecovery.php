<?php

declare(strict_types=1);

namespace Sunrice\Admin\Media;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Connection;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use WeakMap;

/** @internal Durable evidence for an in-place optimized write under the media row lock. */
final class OptimizationRecovery
{
    /** @var WeakMap<Connection, array<string, self>>|null */
    private static ?WeakMap $pending = null;

    /** @var array<string, true> */
    private array $verifiedWrites = [];

    /** @var array<string, self> */
    private array $laterIntents = [];

    private function __construct(
        private readonly Filesystem $private,
        private readonly string $manifest,
        private readonly string $snapshot,
        private readonly string $manifestHash,
        private readonly string $sourceDisk,
        private readonly string $sourceBinding,
        private readonly string $sourcePath,
        private readonly int $version,
        private readonly string $originalHash,
        private readonly string $outputHash,
        private readonly int $outputWidth,
        private readonly int $outputHeight,
        private readonly int $outputSize,
    ) {}

    public static function start(Media $media, string $original, string $output): self
    {
        $private = Storage::disk(MediaConfig::trashDisk());
        $base = self::directory($media);
        $manifest = "{$base}/{$media->version}.json";
        $token = Str::uuid()->toString();
        $snapshot = "{$base}/{$token}.original";
        $originalHash = hash('sha256', $original);
        $outputHash = hash('sha256', $output);
        $dimensions = ImageDimensions::fromBytes($output);
        if ($dimensions === null) {
            throw new RuntimeException('Could not measure the optimized image.');
        }
        [$outputWidth, $outputHeight] = $dimensions;
        $outputSize = strlen($output);
        $binding = self::diskBinding(Storage::disk($media->disk), $media->disk);
        $json = json_encode([
            'token' => $token,
            'disk' => $media->disk,
            'binding' => $binding,
            'path' => $media->path,
            'version' => $media->version,
            'original' => $originalHash,
            'output' => $outputHash,
            'width' => $outputWidth,
            'height' => $outputHeight,
            'size' => $outputSize,
        ], JSON_THROW_ON_ERROR);
        $intent = new self($private, $manifest, $snapshot, hash('sha256', $json), $media->disk, $binding, $media->path, $media->version, $originalHash, $outputHash, $outputWidth, $outputHeight, $outputSize);

        if ($private->exists($manifest)) {
            throw new RuntimeException('The image already has a pending optimization recovery.');
        }

        // Publish the checksum-checked intent before creating its uniquely named
        // snapshot. A process killed during preparation has not changed the live file.
        try {
            if (! $private->put($manifest, $json) || MediaFileWrite::checksum($private, $manifest) !== $intent->manifestHash) {
                throw new RuntimeException('Could not verify the optimization recovery intent.');
            }
        } catch (Throwable $e) {
            MediaFileWrite::cleanUp(fn () => MediaFileWrite::delete($private, $manifest), $media, $manifest);
            throw $e;
        }

        try {
            if (! $private->put($snapshot, $original) || MediaFileWrite::checksum($private, $snapshot) !== $originalHash) {
                throw new RuntimeException('Could not verify the optimization recovery copy.');
            }
        } catch (Throwable $e) {
            MediaFileWrite::cleanUp($intent->discard(...), $media, $snapshot);
            throw $e;
        }

        return $intent;
    }

    public function track(Media $media, Filesystem $live): void
    {
        $media = clone $media;
        $connection = $media->getConnection();
        self::$pending ??= new WeakMap;
        $keys = self::$pending[$connection] ?? [];
        $directory = self::directory($media).'/';
        foreach ($keys as $manifest => $earlier) {
            if (str_starts_with($manifest, $directory) && $earlier->version < $this->version
                && $earlier->sourceDisk === $this->sourceDisk && $earlier->sourcePath === $this->sourcePath
                && $earlier->sourceBinding === $this->sourceBinding) {
                $earlier->laterIntents[$this->manifest] = $this;
            }
        }
        $keys[$this->manifest] = $this;
        self::$pending[$connection] = $keys;

        $connection->afterRollBack(function () use ($connection, $media, $live): void {
            $this->untrack($connection);
            MediaFileWrite::rollBackFiles($media, function (?Media $current) use ($live): void {
                if ($current === null) {
                    // This callback owns the aborted publication. A restart
                    // without this transaction cannot retire missing-row evidence.
                    if ($this->private->exists($this->snapshot)
                        && MediaFileWrite::checksum($this->private, $this->snapshot) !== $this->originalHash) {
                        throw new RuntimeException("The optimization snapshot at {$this->snapshot} changed before rollback.");
                    }
                    $this->discard();

                    return;
                }
                if ($current->trashed() && $current->version <= $this->version
                    && $current->disk === $this->sourceDisk && $current->path === $this->sourcePath) {
                    // MediaTrash owns the private archive and its rollback
                    // copy. Keep this intent only if our output remains live.
                    if (! $live->exists($this->sourcePath) || MediaFileWrite::checksum($live, $this->sourcePath) !== $this->outputHash) {
                        $this->discard();
                    }

                    return;
                }
                if ($current->version < $this->version) {
                    // The caller also rolled back an earlier image write. Its
                    // recovery may still need this intent to recognize the
                    // last live output, regardless of callback order.
                    if (! $live->exists($this->sourcePath) || MediaFileWrite::checksum($live, $this->sourcePath) !== $this->outputHash) {
                        $this->discard();
                    }
                } else {
                    $this->reconcile($current, $live, callerRollback: true);
                }
            }, $this->snapshot);
        });
    }

    /** Confirm a later in-process write without changing the durable crash intent. */
    public static function rememberVerifiedWrite(Media $media, Filesystem $disk, string $path, string $checksum): void
    {
        PendingMediaUpload::rememberWrite($media, $disk, $path, $checksum);
        $pending = self::$pending[$media->getConnection()] ?? [];
        if ($pending === []) {
            return;
        }
        $directory = self::directory($media).'/';
        foreach ($pending as $manifest => $intent) {
            if (str_starts_with($manifest, $directory) && $intent->version < $media->version
                && $intent->sourceDisk === $media->disk && $intent->sourcePath === $path
                && $intent->sourceBinding === self::diskBinding($disk, $media->disk)) {
                $intent->verifiedWrites[$checksum] = true;
            }
        }
    }

    public function finish(Media $media): void
    {
        $this->untrack($media->getConnection());
        MediaFileWrite::rollBackFiles($media, fn () => $this->discard(), $this->snapshot);
    }

    private function untrack(Connection $connection): void
    {
        if (self::$pending === null) {
            return;
        }
        $keys = self::$pending[$connection] ?? [];
        unset($keys[$this->manifest]);
        if ($keys === []) {
            unset(self::$pending[$connection]);
        } else {
            self::$pending[$connection] = $keys;
        }
    }

    /**
     * Recover a killed process's write before reading the file for another optimization.
     *
     * @return list<self> committed writes that may still need image sizes
     */
    public static function recoverPending(Media $media, Filesystem $live): array
    {
        $private = Storage::disk(MediaConfig::trashDisk());
        $directory = self::directory($media);
        $pending = self::$pending[$media->getConnection()] ?? [];
        $committed = [];
        $manifests = $private->files($directory);
        // Filesystem listings are lexical. A lower version must reconcile its
        // verified successors before the retry examines a later version.
        natsort($manifests);
        foreach ($manifests as $manifest) {
            if (! str_ends_with($manifest, '.json') || isset($pending[$manifest]) || ! $private->exists($manifest)) {
                continue;
            }

            $intent = self::read($private, $directory, $manifest);
            if ($intent->reconcile($media, $live)) {
                $committed[] = $intent;
            }
        }

        return $committed;
    }

    private static function diskBinding(Filesystem $disk, string $name): string
    {
        $configuration = $disk instanceof FilesystemAdapter ? $disk->getConfig() : config("filesystems.disks.{$name}");
        $fields = array_fill_keys(['driver', 'disk', 'root', 'prefix', 'bucket', 'region', 'endpoint', 'use_path_style_endpoint'], true);
        $binding = is_array($configuration) ? array_intersect_key($configuration, $fields) : [];
        ksort($binding);

        return hash('sha256', json_encode($binding, JSON_THROW_ON_ERROR));
    }

    private static function read(Filesystem $private, string $directory, string $manifest): self
    {
        $raw = $private->get($manifest);
        $data = $raw === null ? null : json_decode($raw, true);
        if ($raw === null || ! is_array($data)
            || ! is_string($data['token'] ?? null) || ! Str::isUuid($data['token'])
            || ! is_string($data['disk'] ?? null) || ! is_string($data['path'] ?? null)
            || ! is_string($data['binding'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $data['binding']) !== 1
            || ! is_int($data['version'] ?? null) || $data['version'] < 1
            || $manifest !== "{$directory}/{$data['version']}.json"
            || ! is_string($data['original'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $data['original']) !== 1
            || ! is_string($data['output'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $data['output']) !== 1
            || ! is_int($data['width'] ?? null) || $data['width'] < 1 || ! is_int($data['height'] ?? null) || $data['height'] < 1
            || ! is_int($data['size'] ?? null) || $data['size'] < 1) {
            throw new RuntimeException("Could not verify the optimization recovery intent at {$manifest}.");
        }

        return new self($private, $manifest, "{$directory}/{$data['token']}.original", hash('sha256', $raw),
            $data['disk'], $data['binding'], $data['path'], $data['version'], $data['original'], $data['output'], $data['width'], $data['height'], $data['size']);
    }

    private function reconcile(?Media $current, Filesystem $live, bool $callerRollback = false): bool
    {
        if (! $this->stillOwnsManifest() || $current === null || $current->trashed()) {
            return false;
        }
        if ($current->disk === $this->sourceDisk && self::diskBinding($live, $this->sourceDisk) !== $this->sourceBinding) {
            throw new RuntimeException("The storage binding changed while optimization recovery was pending at {$this->manifest}.");
        }
        if ($current->version > $this->version) {
            if ($current->version === $this->version + 1 && $current->disk === $this->sourceDisk && $current->path === $this->sourcePath
                && $live->exists($this->sourcePath) && MediaFileWrite::checksum($live, $this->sourcePath) === $this->outputHash) {
                if ($current->width !== $this->outputWidth || $current->height !== $this->outputHeight || $current->size !== $this->outputSize) {
                    throw new RuntimeException("The committed image metadata does not match the optimization intent at {$this->manifest}.");
                }

                return true;
            }
            // The row already committed this write or another writer superseded it.
            $this->discard();

            return false;
        }
        if ($current->version !== $this->version || $current->disk !== $this->sourceDisk || $current->path !== $this->sourcePath) {
            throw new RuntimeException("The media binding changed while optimization recovery was pending at {$this->manifest}.");
        }

        $liveHash = $live->exists($this->sourcePath) ? MediaFileWrite::checksum($live, $this->sourcePath) : null;
        $chain = $this->successors($current);
        if ($liveHash !== $this->originalHash) {
            $laterWrite = $callerRollback && $liveHash !== null && isset($this->verifiedWrites[$liveHash]);
            if ($liveHash !== null && $liveHash !== $this->outputHash && ! $laterWrite
                && ! array_any($chain, fn (self $intent): bool => $intent->outputHash === $liveHash)) {
                throw new RuntimeException("The live image does not match either verified optimization state at {$this->manifest}.");
            }
            $this->restoreOriginal($live);
        }
        $this->discard();
        foreach ($chain as $intent) {
            $intent->discard();
        }
        if ($callerRollback) {
            // Replacement and restore can advance the row without creating
            // an optimization manifest. Retire verified later intents from
            // our own transaction even when the durable chain has a gap.
            foreach ($this->laterIntents as $intent) {
                $intent->discard();
            }
        }

        return false;
    }

    /** @return list<self> */
    private function successors(Media $media): array
    {
        $directory = self::directory($media);
        $previous = $this;
        $chain = [];
        for ($version = $this->version + 1; $this->private->exists("{$directory}/{$version}.json"); $version++) {
            $next = self::read($this->private, $directory, "{$directory}/{$version}.json");
            if ($next->sourceDisk !== $this->sourceDisk || $next->sourcePath !== $this->sourcePath
                || $next->sourceBinding !== $this->sourceBinding || $next->originalHash !== $previous->outputHash) {
                break;
            }
            $chain[] = $next;
            $previous = $next;
        }

        return $chain;
    }

    public function restoreOriginal(Filesystem $live): void
    {
        if (MediaFileWrite::checksum($this->private, $this->snapshot) !== $this->originalHash) {
            throw new RuntimeException("Could not recover the original image from {$this->snapshot}.");
        }
        $stream = $this->private->readStream($this->snapshot);
        if (! is_resource($stream)) {
            throw new RuntimeException("Could not read optimization recovery copy {$this->snapshot}.");
        }
        try {
            if (! $live->writeStream($this->sourcePath, $stream) || MediaFileWrite::checksum($live, $this->sourcePath) !== $this->originalHash) {
                throw new RuntimeException("Could not recover the original image from {$this->snapshot}.");
            }
        } finally {
            fclose($stream);
        }
    }

    private function discard(): void
    {
        if ($this->stillOwnsManifest()) {
            MediaFileWrite::delete($this->private, $this->snapshot);
            MediaFileWrite::delete($this->private, $this->manifest);
        }
    }

    private function stillOwnsManifest(): bool
    {
        return $this->private->exists($this->manifest) && MediaFileWrite::checksum($this->private, $this->manifest) === $this->manifestHash;
    }

    private static function directory(Media $media): string
    {
        return MediaConfig::trashDirectory().'/optimization-intents/'.$media->id;
    }
}
