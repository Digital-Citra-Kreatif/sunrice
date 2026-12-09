<?php

declare(strict_types=1);

namespace Sunrice\Admin\Support;

/**
 * File paths compared as text, without touching the disk: "is this folder
 * inside public/?" must say the same on Windows, where PHP hands out paths
 * with mixed separators (`C:\proj\public\vendor/shop`), as on Linux.
 *
 * On Windows `\` is a separator and names are case-insensitive; on Linux
 * neither is true, so a Linux path comes out as it went in (only duplicate
 * slashes, `.` and `..` are resolved, and a trailing slash dropped).
 */
final class Paths
{
    private static ?bool $windows = null;

    /** Pretends to be Windows (true), Linux (false) or the real OS (null): for tests. @internal */
    public static function assumeWindows(?bool $windows): void
    {
        self::$windows = $windows;
    }

    public static function windows(): bool
    {
        return self::$windows ?? PHP_OS_FAMILY === 'Windows';
    }

    /**
     * The path with one separator (`/`), no duplicate slashes, no `.` or
     * `..` segments (a `..` at the root is dropped; one at the start of a
     * relative path is kept), no trailing slash, the drive letter and the
     * case as they were. The path doesn't have to exist.
     */
    public static function normalize(string $path): string
    {
        $windows = self::windows();
        if ($windows) {
            $path = str_replace('\\', '/', $path);
        }
        $prefix = '';
        if ($windows && preg_match('#^//[^/]#', $path) === 1) {
            $prefix = '//'; // a network share (\\server\share)
            $path = substr($path, 2);
        } elseif ($windows && preg_match('#^([A-Za-z]:)(/|$)#', $path, $drive) === 1) {
            $prefix = $drive[1].'/';
            $path = substr($path, 2);
        } elseif (str_starts_with($path, '/')) {
            $prefix = '/';
        }
        $absolute = $prefix !== '';

        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part !== '..') {
                $parts[] = $part;
            } elseif ($parts !== [] && end($parts) !== '..') {
                array_pop($parts);
            } elseif (! $absolute) {
                $parts[] = '..';
            }
        }

        $joined = $prefix.implode('/', $parts);

        return $joined === '' ? '.' : ($prefix !== '' && $parts === [] ? rtrim($prefix, '/').'/' : $joined);
    }

    /** Whether the path is the folder or inside it ("public-old/x" isn't inside "public"). */
    public static function inside(string $path, string $folder): bool
    {
        return self::under($path, $folder) !== null;
    }

    /** The path from the folder (no leading slash; '' for the folder itself), or null when it isn't inside it. */
    public static function under(string $path, string $folder): ?string
    {
        $path = self::normalize($path);
        $folder = self::normalize($folder);
        $key = self::windows() ? 'strtolower' : fn (string $value): string => $value;
        $base = rtrim($folder, '/').'/';

        if ($key($path.'/') === $key($base)) {
            return '';
        }

        return str_starts_with($key($path), $key($base)) ? substr($path, strlen($base)) : null;
    }
}
