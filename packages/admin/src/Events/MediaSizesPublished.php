<?php

declare(strict_types=1);

namespace Sunrice\Admin\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Sunrice\Admin\Media\Media;

/**
 * An image size generation has been verified and committed.
 *
 * @api
 */
final class MediaSizesPublished
{
    use Dispatchable;

    public function __construct(public readonly Media $media) {}
}
