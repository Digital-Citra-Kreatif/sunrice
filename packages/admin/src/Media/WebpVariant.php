<?php

declare(strict_types=1);

namespace Sunrice\Admin\Media;

use Intervention\Image\Interfaces\ImageInterface;

/** @internal Supported still-image sources for optional WebP delivery. */
final class WebpVariant
{
    public static function supports(string $bytes, ImageInterface $image): bool
    {
        return ! $image->isAnimated() && $image->driver()->supports('webp')
            && (str_starts_with($bytes, "\xff\xd8\xff") || self::isStillPng($bytes));
    }

    private static function isStillPng(string $bytes): bool
    {
        if (! str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return false;
        }

        // APNG signals animation before the first IDAT. Some drivers decode
        // only the first frame, so checking decoded frame count is insufficient.
        $length = strlen($bytes);
        for ($offset = 8; $offset + 12 <= $length;) {
            $chunkLength = unpack('N', $bytes, $offset);
            if ($chunkLength === false || ! is_int($chunkLength[1]) || $chunkLength[1] > $length - $offset - 12) {
                return false;
            }
            $type = substr($bytes, $offset + 4, 4);
            if ($type === 'acTL' || $type === 'IEND') {
                return false;
            }
            if ($type === 'IDAT') {
                return true;
            }
            $offset += 12 + $chunkLength[1];
        }

        return false;
    }
}
