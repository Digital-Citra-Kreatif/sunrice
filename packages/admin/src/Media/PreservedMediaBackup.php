<?php

declare(strict_types=1);

namespace Sunrice\Admin\Media;

/** @internal Checksums of pending writes to an original backup's storage key. */
final class PreservedMediaBackup
{
    /** @var array<string, true> */
    public array $writes = [];

    public function __construct(
        public readonly int $version,
        public readonly string $checksum,
        public readonly bool $created = false,
        public readonly ?int $createdAfterVersion = null,
    ) {}

    public function belongedTo(int $version, bool $insideTransaction): bool
    {
        return $version <= $this->version && ($this->createdAfterVersion === null
            || ($insideTransaction && $version > $this->createdAfterVersion));
    }
}
