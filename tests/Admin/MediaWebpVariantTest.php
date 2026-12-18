<?php

declare(strict_types=1);

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Interfaces\ImageInterface;
use Sunrice\Admin\Actions\Media\ReplaceMedia;
use Sunrice\Admin\Actions\Media\UploadMedia;
use Sunrice\Admin\Media\Jobs\GenerateImageSizes;
use Sunrice\Admin\Media\MediaFileWrite;
use Sunrice\Admin\Media\MediaSizeWriteFailed;
use Sunrice\Admin\Media\VariantRecovery;
use Sunrice\Admin\Media\WebpVariant;

beforeEach(function () {
    Storage::fake('public');
});

it('keeps existing formats and URLs and makes WebP copies only when enabled', function () {
    $file = UploadedFile::fake()->image('photo.jpg', 900, 600);
    $media = app(UploadMedia::class)->handle($file);
    $disk = Storage::disk('public');
    $nativePaths = $media->files();
    $nativeCandidates = $media->sizes;
    $originalUrl = $media->url();
    $original = $disk->get($media->path);
    expect($media->webpSrcset())->toBe('')->and($media->webp_sizes)->toBe([]);

    config(['sunrice-admin.media.webp.enabled' => true]);
    (new GenerateImageSizes($media->id))->handle();
    $media->refresh();
    expect($media->sizes)->toBe($nativeCandidates)
        ->and($media->url())->toBe($originalUrl)
        ->and($disk->get($media->path))->toBe($original)
        ->and($media->webpSrcset())->toContain('800w')->toContain('900w')->not->toContain('thumbnail')
        ->and($media->webpSrcset('thumbnail'))->toContain('300w')
        ->and($media->webp_sizes)->toHaveKeys(['medium', 'large', 'thumbnail']);
    $webp = array_column($media->webp_sizes, 'path');
    $disk->assertExists([...$nativePaths, ...$webp]);
    foreach ($media->webp_sizes as $name => $variant) {
        $image = getimagesizefromstring($disk->get($variant['path']));
        expect([$image[0], $image[1], $image['mime']])->toBe([$variant['width'], $variant['height'], 'image/webp']);
    }

    $media->delete();
    $disk->assertMissing([...$nativePaths, ...$webp]);
    expect($media->restore())->toBeTrue();
    $disk->assertExists([...$nativePaths, ...$webp]);
    app(ReplaceMedia::class)->handle($media, UploadedFile::fake()->image('replacement.png', 400, 300));
    $disk->assertMissing([...$nativePaths, ...$webp]);
    expect($media->webpSrcset())->not->toBe('');
});

it('encodes the displayed width of a rotated JPEG as WebP', function () {
    config([
        'sunrice-admin.media.webp.enabled' => true,
        'sunrice-admin.media.image_sizes' => ['portrait' => [null, 410]],
    ]);
    $jpeg = UploadedFile::fake()->image('rotated.jpg', 820, 500)->getContent();
    $exif = "Exif\0\0MM".pack('nNnnnNnnN', 42, 8, 1, 0x0112, 3, 1, 6, 0, 0);
    $bytes = substr($jpeg, 0, 2)."\xff\xe1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->createWithContent('rotated.jpg', $bytes));
    $variant = $media->webp_sizes['portrait'];
    $disk = Storage::disk('public');
    expect([$media->width, $media->height])->toBe([500, 820])
        ->and($disk->get($media->path))->toBe($bytes)
        ->and(array_slice(getimagesizefromstring($disk->get($variant['path'])), 0, 2))->toBe([250, 410])
        ->and($media->webpSrcset())->toContain('250w');
});

it('retains transparency and applies the configured encoding quality', function () {
    $gd = imagecreatetruecolor(420, 280);
    imagealphablending($gd, false);
    imagesavealpha($gd, true);
    imagefill($gd, 0, 0, imagecolorallocatealpha($gd, 0, 0, 0, 127));
    for ($x = 50; $x < 400; $x += 2) {
        for ($y = 50; $y < 250; $y += 2) {
            imagesetpixel($gd, $x, $y, imagecolorallocate($gd, ($x * 13) % 256, ($y * 19) % 256, ($x * $y) % 256));
        }
    }
    ob_start();
    imagepng($gd);
    $original = (string) ob_get_clean();
    config(['sunrice-admin.media.webp.enabled' => true, 'sunrice-admin.media.webp.quality' => 25]);
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->createWithContent('alpha.png', $original));
    $disk = Storage::disk('public');
    $path = $media->webp_sizes['medium']['path'];
    $low = $disk->get($path);
    $decoded = imagecreatefromstring($low);
    expect((imagecolorat($decoded, 0, 0) >> 24) & 127)->toBe(127)
        ->and($disk->get($media->path))->toBe($original);

    config(['sunrice-admin.media.webp.quality' => 95]);
    (new GenerateImageSizes($media->id))->handle();
    $high = $disk->get($path);
    expect($high)->not->toBe($low)->and(strlen($high))->toBeGreaterThan(strlen($low));
});

it('keeps animated PNG and GIF originals without generating WebP copies', function (string $extension, string $fixture) {
    config(['sunrice-admin.media.webp.enabled' => true]);
    $bytes = base64_decode($fixture, true);
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->createWithContent('animated.'.$extension, $bytes));
    expect(Storage::disk('public')->get($media->path))->toBe($bytes)
        ->and($media->webpSrcset())->toBe('')
        ->and($media->webp_sizes ?? [])->toBe([]);
})->with([
    'animated PNG' => ['png', 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAYAAADED76LAAAACGFjVEwAAAACAAAAAPONk3AAAAAaZmNUTAAAAAAAAAAIAAAACAAAAAAAAAAAAGQD6AAAG0/pfwAAABZJREFUeJxj/KUh8p8BD2DCJzl8FAAASowCRUQaqqQAAAAaZmNUTAAAAAEAAAAIAAAACAAAAAAAAAAAAGQD6AAAgDwDqwAAABpmZEFUAAAAAnicY+SX+/CfAQ9gwic5fBQAAC8vAiwvUmleAAAAAElFTkSuQmCC'],
    'animated GIF' => ['gif', 'R0lGODlhCAAIAIEAAPooFAAAAAAAAAAAACH/C05FVFNDQVBFMi4wAwEAAAAh+QQACgAAACwAAAAACAAIAAAIDwABCBxIsKDBgwgTKkwYEAAh+QQBCgABACwAAAAACAAIAIEPHvAAAAAAAAAAAAAIDwABCBxIsKDBgwgTKkwYEAA7'],
]);

it('checks still images without depending on a driver capability method', function () {
    $image = Mockery::mock(ImageInterface::class);
    $image->shouldReceive('isAnimated')->once()->andReturnFalse();
    $image->shouldNotReceive('driver');

    expect(WebpVariant::eligible("\xff\xd8\xff", $image))->toBeTrue();
});

it('publishes native JPEG sizes even when optional WebP encoding is unavailable', function () {
    config([
        'sunrice-admin.media.webp.enabled' => true,
        'sunrice-admin.media.image_sizes' => ['medium' => [450, null]],
    ]);
    $file = UploadedFile::fake()->image('photo.jpg', 900, 600);
    $media = app(UploadMedia::class)->handle($file);
    $disk = Storage::disk('public');
    $size = getimagesizefromstring($disk->get($media->sizes['medium']));

    expect($disk->get($media->path))->toBe($file->getContent())
        ->and([$size[0], $size[1], $size['mime']])->toBe([450, 300, 'image/jpeg'])
        ->and($media->srcset())->toContain('450w');
    if (! extension_loaded('imagick') && ! function_exists('imagewebp')) {
        expect($media->webpSrcset())->toBe('')
            ->and($disk->allFiles())->toEqualCanonicalizing([$media->path, $media->sizes['medium']]);
    }
});

it('rolls back failed optional WebP writes and preserves the available fallback', function (bool $priorWebp, bool $throws) {
    config(['sunrice-admin.media.webp.enabled' => $priorWebp]);
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 900, 600));
    $disk = Storage::disk('public');
    $files = $media->files();
    $before = array_map($disk->get(...), $files);
    $revision = $media->size_revision;
    $published = $media->webpSrcset();
    config(['sunrice-admin.media.webp.enabled' => true]);
    $failure = Mockery::mock(FilesystemAdapter::class, [$disk->getDriver(), $disk->getAdapter(), $disk->getConfig()])->makePartial();
    $failure->shouldReceive('put')->andReturnUsing(function (string $path, string $bytes) use ($disk, $throws): bool {
        if (str_ends_with($path, '.webp')) {
            $disk->put($path, substr($bytes, 0, 23));
            if ($throws) {
                throw new RuntimeException('The optional WebP write failed.');
            }

            return false;
        }

        return $disk->put($path, $bytes);
    });
    Storage::set('public', $failure);

    expect(fn () => (new GenerateImageSizes($media->id))->handle())->toThrow(MediaSizeWriteFailed::class)
        ->and($media->refresh()->webpSrcset())->toBe($published)
        ->and($media->size_revision)->toBe($revision)
        ->and($disk->allFiles())->toEqualCanonicalizing($files)
        ->and(array_map($disk->get(...), $files))->toBe($before);

    Storage::set('public', $disk);
    expect((new GenerateImageSizes($media->id))->handle())->toBeTrue()
        ->and($media->refresh()->webpSrcset())->not->toBe('');
    $disk->assertExists($media->files());
})->with([
    'failed first WebP write' => [false, false],
    'exception while replacing a published WebP' => [true, true],
]);

it('recovers an unpublished WebP output without removing native sizes', function () {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 900, 600));
    $disk = Storage::disk('public');
    $native = $media->files();
    $path = substr($media->path, 0, -4)."-sunrice-webp-{$media->id}-jpg-medium.webp";
    $bytes = 'verified working bytes';
    VariantRecovery::prepare($media, $disk, [['path' => $path, 'bytes' => $bytes]]);
    $disk->put($path, $bytes);

    DB::transaction(fn () => VariantRecovery::recover(MediaFileWrite::lock($media)));

    $disk->assertMissing($path);
    $disk->assertExists($native);
    expect(Storage::disk('sunrice-test-trash')->allFiles())->toBe([]);
});
