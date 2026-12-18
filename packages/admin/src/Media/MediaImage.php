<?php

declare(strict_types=1);

namespace Sunrice\Admin\Media;

use Intervention\Image\Collection;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;

/** @internal */
final class MediaImage
{
    public static function read(string $bytes): ImageInterface
    {
        if (extension_loaded('imagick')) {
            return (new ImageManager(new ImagickDriver))->read($bytes);
        }

        $image = (new ImageManager(new GdDriver))->read($bytes);
        if ($image->exif('IFD0.Orientation') !== null) {
            // GD already applied the native EXIF orientation and normalized the tag.
            return $image;
        }

        $orientation = ImageDimensions::jpegOrientation($bytes);
        if ($orientation !== null && $orientation >= 2 && $orientation <= 8) {
            $image->setExif(new Collection(['IFD0' => ['Orientation' => $orientation]]))->orient();
        }

        return $image;
    }
}
