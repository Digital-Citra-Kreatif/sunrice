<?php

declare(strict_types=1);

namespace Sunrice\Admin\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sends a file from a storage disk to the browser without fpassthru().
 *
 * Laravel's Storage::download() and response() stream with fpassthru(), which
 * restricted hosting (RunCloud's default PHP-FPM, much shared hosting) lists in
 * disable_functions, so those downloads fail there. This copies the disk's
 * readStream() into php://output with stream_copy_to_stream() instead, so a large
 * file is never held in memory. Callers check access and that the file exists
 * first. The headers match Laravel's (Content-Type, Content-Length,
 * Content-Disposition with an ASCII fallback name) plus the caller's own.
 *
 * @api
 */
final class FileStream
{
    /**
     * The file shown in the browser where it can be (Content-Disposition: inline).
     *
     * @param  array<string, string>  $headers  Sent as given; Content-Type, Content-Length and
     *                                          Content-Disposition are filled in when missing.
     * @param  'inline'|'attachment'  $disposition
     */
    public static function response(Filesystem $disk, string $path, ?string $name = null, array $headers = [], string $disposition = 'inline'): StreamedResponse
    {
        $headers['Content-Type'] ??= (($disk instanceof FilesystemAdapter ? $disk->mimeType($path) : false) ?: 'application/octet-stream');
        $headers['Content-Length'] ??= (string) $disk->size($path);
        if (! array_key_exists('Content-Disposition', $headers)) {
            $filename = str_replace(['/', '\\'], '_', $name ?? basename($path));
            $fallback = str_replace('%', '', Str::ascii($filename));
            $headers['Content-Disposition'] = HeaderUtils::makeDisposition($disposition, $filename, $fallback !== '' ? $fallback : str_repeat('_', max(1, mb_strlen($filename))));
        }

        $response = new StreamedResponse(static function () use ($disk, $path): void {
            $in = $disk->readStream($path);
            if (! is_resource($in)) {
                return;
            }
            $out = fopen('php://output', 'wb');
            try {
                if (is_resource($out)) {
                    stream_copy_to_stream($in, $out);
                }
            } finally {
                fclose($in);
                if (is_resource($out)) {
                    fclose($out);
                }
            }
        });
        $response->headers->replace($headers);

        return $response;
    }

    /**
     * The file as a download (Content-Disposition: attachment).
     *
     * @param  array<string, string>  $headers
     */
    public static function download(Filesystem $disk, string $path, ?string $name = null, array $headers = []): StreamedResponse
    {
        return self::response($disk, $path, $name, $headers, 'attachment');
    }
}
