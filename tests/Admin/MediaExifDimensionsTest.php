<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Sunrice\Admin\Actions\Media\OptimizeImage;
use Sunrice\Admin\Actions\Media\ReplaceMedia;
use Sunrice\Admin\Actions\Media\RestoreOriginalImage;
use Sunrice\Admin\Actions\Media\UploadMedia;

use function Pest\Laravel\artisan;

beforeEach(function () {
    Storage::fake('public');
    config(['sunrice-admin.media.optimize.backup_disk' => 'sunrice-test-trash']);
});

function jpegWithOrientation(int $orientation, bool $littleEndian = true, bool $withXmp = false): UploadedFile
{
    $image = imagecreatetruecolor(820, 500);
    imagefilledrectangle($image, 0, 0, 409, 499, imagecolorallocate($image, 220, 55, 20));
    imagefilledrectangle($image, 410, 0, 819, 499, imagecolorallocate($image, 20, 55, 220));
    ob_start();
    imagejpeg($image);
    $original = (string) ob_get_clean();
    $tiff = $littleEndian
        ? 'II'.pack('vVvvvvvV', 42, 8, 1, 0x0112, 3, 1, 0, $orientation).pack('V', 0)
        : 'MM'.pack('nNnnnNnnN', 42, 8, 1, 0x0112, 3, 1, $orientation, 0, 0);
    $exif = "Exif\0\0".$tiff;
    $app1 = fn (string $segment): string => "\xFF\xE1".pack('n', strlen($segment) + 2).$segment;
    $xmp = $withXmp ? $app1("http://ns.adobe.com/xap/1.0/\0<xmp>fixture</xmp>") : '';
    $jpeg = substr($original, 0, 2).$xmp.$app1($exif).substr($original, 2);

    return UploadedFile::fake()->createWithContent('orientation.jpg', $jpeg);
}

it('stores the displayed JPEG dimensions without changing the original bytes', function (int $orientation, bool $littleEndian, array $expected) {
    $file = jpegWithOrientation($orientation, $littleEndian);
    $media = app(UploadMedia::class)->handle($file);

    expect([$media->width, $media->height])->toBe($expected)
        ->and(Storage::disk('public')->get($media->path))->toBe($file->getContent())
        ->and([$media->toData()['width'], $media->toData()['height']])->toBe($expected);
})->with([
    'little endian rotation 90' => [6, true, [500, 820]],
    'big endian rotation 270' => [8, false, [500, 820]],
    'little endian transpose' => [5, true, [500, 820]],
    'big endian transverse' => [7, false, [500, 820]],
    'rotation 180 keeps axes' => [3, true, [820, 500]],
    'unrecognized orientation keeps axes' => [9, false, [820, 500]],
]);

it('uses the displayed dimensions after replacing and restoring an optimized JPEG', function () {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('first.jpg', 900, 300));
    $rotated = jpegWithOrientation(6);
    app(ReplaceMedia::class)->handle($media, $rotated);
    expect([$media->width, $media->height])->toBe([500, 820]);

    app(OptimizeImage::class)->handle($media, 250, 250, 75);
    expect([$media->width, $media->height])->toBe([152, 250]);
    expect(app(RestoreOriginalImage::class)->handle($media))->toBeTrue()
        ->and([$media->width, $media->height])->toBe([500, 820])
        ->and(Storage::disk('public')->get($media->path))->toBe($rotated->getContent());
});

it('finds JPEG orientation when XMP is the first APP1 segment', function () {
    $file = jpegWithOrientation(6, withXmp: true);
    $media = app(UploadMedia::class)->handle($file);

    expect([$media->width, $media->height])->toBe([500, 820]);
});

it('creates a portrait derivative for a rotated JPEG with height-bound sizes', function () {
    config(['sunrice-admin.media.image_sizes' => ['portrait' => [null, 410]]]);
    $file = jpegWithOrientation(6, withXmp: true);
    $media = app(UploadMedia::class)->handle($file);
    $disk = Storage::disk('public');
    $derived = getimagesizefromstring($disk->get($media->sizes['portrait']));

    expect([$derived[0], $derived[1]])->toBe([250, 410])
        ->and($media->srcset())->toContain(' 250w')
        ->and($disk->get($media->path))->toBe($file->getContent());
});

it('mirrors the derivative pixels for JPEG orientation two', function () {
    config(['sunrice-admin.media.image_sizes' => ['small' => [200, null]]]);
    $file = jpegWithOrientation(2);
    $media = app(UploadMedia::class)->handle($file);
    $disk = Storage::disk('public');
    $variant = imagecreatefromstring($disk->get($media->sizes['small']));
    $left = imagecolorsforindex($variant, imagecolorat($variant, 10, 10));
    $right = imagecolorsforindex($variant, imagecolorat($variant, 190, 10));

    expect($left['blue'])->toBeGreaterThan($left['red'])
        ->and($right['red'])->toBeGreaterThan($right['blue'])
        ->and($disk->get($media->path))->toBe($file->getContent());
});

it('measures a legacy JPEG and its actual variants without modifying their bytes or URLs', function () {
    config(['sunrice-admin.media.image_sizes' => ['portrait' => [null, 410]]]);
    $media = app(UploadMedia::class)->handle(jpegWithOrientation(6));
    $disk = Storage::disk('public');
    $content = array_map($disk->get(...), $media->files());
    $originalUrl = $media->url();
    $sizeUrl = $media->url('portrait');
    $media->forceFill(['width' => 820, 'height' => 500, 'size_dimensions' => null])->save();
    config(['sunrice-admin.media.image_sizes' => ['portrait' => [null, 300]]]);
    expect($media->srcset())->toContain($sizeUrl.' 492w')
        ->and($media->url('portrait'))->toBe($sizeUrl);

    artisan('sunrice:media-sizes', ['--measure' => true, '--id' => [$media->id]])
        ->expectsOutputToContain('Image sizes measured for 1 image.')
        ->assertSuccessful();

    $media->refresh();
    expect([$media->width, $media->height])->toBe([500, 820])
        ->and($media->srcset())->toContain($sizeUrl.' 250w')->toContain($originalUrl.' 500w')
        ->and($media->toData()['sizes']['portrait'])->toBe(['url' => $sizeUrl, 'width' => 250, 'height' => 410])
        ->and(array_map($disk->get(...), $media->files()))->toBe($content);
});
