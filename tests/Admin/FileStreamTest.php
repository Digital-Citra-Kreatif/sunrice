<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Sunrice\Admin\Support\FileStream;
use Symfony\Component\HttpFoundation\StreamedResponse;

function streamed(StreamedResponse $response): string
{
    ob_start();
    $response->sendContent();

    return (string) ob_get_clean();
}

it('streams a file from a disk byte for byte, with the download headers', function () {
    Storage::fake('local');
    $bytes = random_bytes(200 * 1024);
    Storage::disk('local')->put('docs/report.bin', $bytes);

    $response = FileStream::download(Storage::disk('local'), 'docs/report.bin', 'Q3 report.pdf', ['X-Content-Type-Options' => 'nosniff']);

    expect(streamed($response))->toBe($bytes)
        ->and($response->headers->get('Content-Length'))->toBe((string) strlen($bytes))
        ->and($response->headers->get('Content-Disposition'))->toBe('attachment; filename="Q3 report.pdf"')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Type'))->not->toBeEmpty();
});

it('shows a file inline with its type, and keeps the caller\'s headers', function () {
    Storage::fake('local');
    Storage::disk('local')->put('a.txt', 'hello');

    $response = FileStream::response(Storage::disk('local'), 'a.txt', headers: ['Content-Type' => 'text/plain; charset=UTF-8']);

    expect(streamed($response))->toBe('hello')
        ->and($response->headers->get('Content-Type'))->toBe('text/plain; charset=UTF-8')
        ->and($response->headers->get('Content-Disposition'))->toBe('inline; filename=a.txt');
});

it('gives a safe ASCII fallback name and never a path in the name', function () {
    Storage::fake('local');
    Storage::disk('local')->put('x', 'x');

    expect(FileStream::download(Storage::disk('local'), 'x', '../../etc/ünï.pdf')->headers->get('Content-Disposition'))
        ->toBe("attachment; filename=.._.._etc_uni.pdf; filename*=utf-8''.._.._etc_%C3%BCn%C3%AF.pdf")
        ->and(FileStream::download(Storage::disk('local'), 'x', '日本.pdf')->headers->get('Content-Disposition'))
        ->toStartWith('attachment; filename=');
});
