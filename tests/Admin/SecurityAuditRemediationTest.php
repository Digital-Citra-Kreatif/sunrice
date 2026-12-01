<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Sunrice\Admin\Actions\Media\UploadMedia;
use Sunrice\Admin\Media\SafeSvg;

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    config(['sunrice-admin.media.trash_disk' => 'local']);
});

it('CMS-005: blocks all SafeSvg denylist bypass classes via strict DOM allowlist while allowing clean SVGs', function () {
    $unsafe = [
        '<a href="data:application/xhtml+xml,%3Chtml/%3E"><rect width="1" height="1"/></a>',
        '<a href="data:application/xhtml+xml;base64,PGh0bWwvPg=="><rect width="1" height="1"/></a>',
        '<animate attributeName="href" values="x;data:image/svg+xml,foo"/>',
        '<x:meta xmlns:x="http://www.w3.org/1999/xhtml" http-equiv="refresh" content="0;url=https://example.invalid"/>',
        '<circle cx="5" cy="5" r="4"/><?php echo 1; ?>',
        '<circle cx="5" cy="5" r="4"/><?= 1 ?>',
        '<style>@\69mport url("https://example.invalid/a.css");</style>',
        '<style>rect{fill:url(https://example.invalid/a.svg#x)}</style>',
        '<rect style="fill:url(https://example.invalid/a.svg#x)" width="1" height="1"/>',
        '<use href="https://example.invalid/sprite.svg#icon"/>',
        '<use xlink:href="https://example.invalid/sprite.svg#icon"/>',
    ];

    foreach ($unsafe as $body) {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 10 10">'.$body.'</svg>';
        expect(SafeSvg::isSafe($svg))->toBeFalse($body);
    }

    expect(SafeSvg::isSafe('<?php echo 1; ?><svg xmlns="http://www.w3.org/2000/svg"/>'))->toBeFalse()
        ->and(SafeSvg::isSafe('<?xml version="1.0" encoding="UTF-8"?><?xml-stylesheet href="https://example.invalid/x.xsl"?><svg xmlns="http://www.w3.org/2000/svg"/>'))->toBeFalse()
        ->and(SafeSvg::isSafe('<svg xmlns="http://www.w3.org/2000/svg"><!-- <?php echo 1; ?> --><rect width="1" height="1"/></svg>'))->toBeFalse();

    $safe = '<?xml version="1.0" encoding="UTF-8"?>'
        .'<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 24 24">'
        .'<defs><linearGradient id="grad"><stop offset="0%" stop-color="#f80"/></linearGradient><circle id="dot" cx="12" cy="12" r="4"/></defs>'
        .'<style>.icon{fill:url(#grad);}</style>'
        .'<use xlink:href="#dot"/>'
        .'<a href="#top"><rect class="icon" width="10" height="10"/></a>'
        .'<a href="https://example.com"><path d="M0 0h10v10H0z"/></a>'
        .'</svg>';
    expect(SafeSvg::isSafe($safe))->toBeTrue();

    $phpSvg = UploadedFile::fake()->createWithContent('evil.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><text><?php echo 1; ?></text></svg>');
    expect(fn () => app(UploadMedia::class)->handle($phpSvg))->toThrow(ValidationException::class);

    $cleanUpload = UploadedFile::fake()->createWithContent('clean.svg', $safe);
    expect(app(UploadMedia::class)->handle($cleanUpload)->mime_type)->toBe('image/svg+xml');
});
