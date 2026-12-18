<?php

declare(strict_types=1);

namespace Sunrice\Admin\Media;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Connection;
use WeakMap;

/** @internal Verified writes belonging to a file uploaded by the current caller transaction. */
final class PendingMediaUpload
{
    /** @var WeakMap<Connection, array<string, self>>|null */
    private static ?WeakMap $pending = null;

    /** @var array<string, true> */
    private array $checksums;

    /** @var array<string, array{disk: Filesystem, path: string, checksums: array<string, true>}> */
    private array $backups = [];

    public bool $verified = false;

    private function __construct(string $checksum)
    {
        $this->checksums = [$checksum => true];
    }

    public static function track(Connection $connection, Filesystem $disk, string $path, string $checksum): self
    {
        self::$pending ??= new WeakMap;
        $key = self::key($disk, $path);
        $pending = self::$pending[$connection] ?? [];
        $upload = new self($checksum);
        $pending[$key] = $upload;
        self::$pending[$connection] = $pending;

        $connection->afterCommit(fn () => $upload->settled($connection, $disk, $path));

        return $upload;
    }

    public static function rememberWrite(Media $media, Filesystem $disk, string $path, string $checksum): void
    {
        $upload = self::$pending[$media->getConnection()][self::key($disk, $path)] ?? null;
        if ($upload !== null) {
            $upload->checksums[$checksum] = true;
        }
    }

    public static function rememberBackup(Media $media, Filesystem $source, Filesystem $backup, string $path, string $checksum): void
    {
        $upload = self::$pending[$media->getConnection()][self::key($source, $media->path)] ?? null;
        if ($upload !== null) {
            $key = self::key($backup, $path);
            $upload->backups[$key] ??= ['disk' => $backup, 'path' => $path, 'checksums' => []];
            $upload->backups[$key]['checksums'][$checksum] = true;
        }
    }

    public function owns(Filesystem $disk, string $path): bool
    {
        return ! $this->verified || ($disk->exists($path) && isset($this->checksums[MediaFileWrite::checksum($disk, $path)]));
    }

    public function removeBackups(Media $media, string $sourcePath): void
    {
        if ($this->backups === [] || $media->newQuery()->withTrashed()->useWritePdo()->where('path', $sourcePath)->exists()) {
            return;
        }

        foreach ($this->backups as ['disk' => $disk, 'path' => $path, 'checksums' => $checksums]) {
            MediaFileWrite::cleanUp(function () use ($disk, $path, $checksums): void {
                if ($disk->exists($path) && isset($checksums[MediaFileWrite::checksum($disk, $path)])) {
                    MediaFileWrite::delete($disk, $path);
                }
            }, $media, $path);
        }
    }

    public function settled(Connection $connection, Filesystem $disk, string $path): void
    {
        $pending = self::$pending[$connection] ?? [];
        $key = self::key($disk, $path);
        if (($pending[$key] ?? null) !== $this || self::$pending === null) {
            return;
        }

        unset($pending[$key]);
        if ($pending === []) {
            unset(self::$pending[$connection]);
        } else {
            self::$pending[$connection] = $pending;
        }
    }

    private static function key(Filesystem $disk, string $path): string
    {
        return spl_object_id($disk).':'.$path;
    }
}
