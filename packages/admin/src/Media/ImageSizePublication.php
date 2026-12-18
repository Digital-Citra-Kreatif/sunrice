<?php

declare(strict_types=1);

namespace Sunrice\Admin\Media;

/** @internal Outputs written to a new variant key before its transaction settles. */
final class ImageSizePublication
{
    /** @var array<string, true> */
    public array $checksums = [];
}
