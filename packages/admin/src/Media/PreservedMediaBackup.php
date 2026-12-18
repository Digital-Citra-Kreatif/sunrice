<?php

declare(strict_types=1);

namespace Sunrice\Admin\Media;

/** @internal Checksums of pending writes to an original backup's storage key. */
final class PreservedMediaBackup
{
    /** @var array<string, true> */
    public array $writes = [];

    public function __construct(public readonly int $version, public readonly string $checksum, public readonly bool $created = false) {}
}
