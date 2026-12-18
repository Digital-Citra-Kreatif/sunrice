<?php

declare(strict_types=1);

namespace Sunrice\Admin\Media;

/** @internal */
final class ImageDimensions
{
    /** @return array{int, int}|null */
    public static function fromFile(string $path): ?array
    {
        $info = @getimagesize($path, $headers);
        if ($info === false) {
            return null;
        }
        $app1 = is_array($headers) ? ($headers['APP1'] ?? null) : null;
        if (is_string($app1) && ! str_starts_with($app1, "Exif\0\0")) {
            // getimagesize reports only the first APP1. An XMP block can precede EXIF.
            $prefix = @file_get_contents($path, length: 262144);
            $app1 = $prefix === false ? null : self::findExif($prefix);
        }

        return self::displayDimensions($info[0], $info[1], $app1);
    }

    /** @return array{int, int}|null */
    public static function fromBytes(string $bytes): ?array
    {
        $info = @getimagesizefromstring($bytes, $headers);
        if ($info === false) {
            return null;
        }

        return self::displayDimensions($info[0], $info[1], self::app1FromBytes($bytes, $headers));
    }

    public static function jpegOrientation(string $bytes): ?int
    {
        if (! str_starts_with($bytes, "\xff\xd8") || @getimagesizefromstring($bytes, $headers) === false) {
            return null;
        }

        return self::orientation(self::app1FromBytes($bytes, $headers));
    }

    private static function app1FromBytes(string $bytes, mixed $headers): mixed
    {
        $app1 = is_array($headers) ? ($headers['APP1'] ?? null) : null;
        if (is_string($app1) && ! str_starts_with($app1, "Exif\0\0")) {
            return self::findExif(substr($bytes, 0, 262144));
        }

        return $app1;
    }

    private static function findExif(string $jpeg): ?string
    {
        $length = strlen($jpeg);
        $offset = 2;
        while ($offset < $length - 3 && $jpeg[$offset] === "\xff") {
            $marker = ord($jpeg[$offset + 1]);
            if ($marker === 0xFF) {
                $offset++; // Padding between segments.

                continue;
            }
            if ($marker === 0x01) {
                $offset += 2; // A standalone marker with no length.

                continue;
            }
            if ($marker === 0xDA || $marker === 0xD9) {
                break; // Start of the encoded image or end of the file.
            }
            $size = (ord($jpeg[$offset + 2]) << 8) | ord($jpeg[$offset + 3]);
            if ($size < 2 || $size > $length - $offset - 2) {
                break;
            }
            if ($marker === 0xE1 && $size >= 8 && substr($jpeg, $offset + 4, 6) === "Exif\0\0") {
                return substr($jpeg, $offset + 4, $size - 2);
            }
            $offset += $size + 2;
        }

        return null;
    }

    /** @return array{int, int} */
    private static function displayDimensions(int $width, int $height, mixed $app1): array
    {
        return in_array(self::orientation($app1), [5, 6, 7, 8], true) ? [$height, $width] : [$width, $height];
    }

    private static function orientation(mixed $app1): ?int
    {
        if (! is_string($app1) || ! str_starts_with($app1, "Exif\0\0")) {
            return null;
        }

        // A JPEG's EXIF APP1 segment embeds a TIFF header and image directory.
        // Read its orientation tag without decoding pixels or requiring ext-exif.
        $tiff = substr($app1, 6);
        $order = substr($tiff, 0, 2);
        $length = strlen($tiff);
        if ($length < 8 || ($order !== 'II' && $order !== 'MM')) {
            return null;
        }
        $short = $order === 'II' ? 'v' : 'n';
        $long = $order === 'II' ? 'V' : 'N';
        $header = unpack("{$short}marker/{$long}offset", $tiff, 2);
        $offset = $header['offset'] ?? null;
        if (($header['marker'] ?? null) !== 42 || ! is_int($offset) || $offset < 8 || $offset > $length - 2) {
            return null;
        }

        $count = unpack("{$short}count", $tiff, $offset)['count'] ?? 0;
        if (! is_int($count) || $count > intdiv($length - $offset - 2, 12)) {
            return null;
        }
        for ($index = 0; $index < $count; $index++) {
            $entry = unpack("{$short}tag/{$short}type/{$long}count/{$short}value", $tiff, $offset + 2 + $index * 12);
            if (($entry['tag'] ?? null) === 0x0112 && ($entry['type'] ?? null) === 3 && ($entry['count'] ?? null) === 1) {
                return is_int($entry['value'] ?? null) ? $entry['value'] : null;
            }
        }

        return null;
    }
}
