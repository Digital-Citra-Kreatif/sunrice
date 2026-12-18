<?php

declare(strict_types=1);

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Sunrice\Admin\Actions\Media\TrashMedia;
use Sunrice\Admin\Actions\Media\UpdateMedia;
use Sunrice\Admin\Actions\Media\UploadMedia;
use Sunrice\Admin\Media\Media;

use function Pest\Laravel\artisan;

/*
 * Media::toData(): a plain array for scripts on a page, with the same URLs
 * templates use, and nothing a page shouldn't see.
 */

beforeEach(function () {
    Storage::fake('public');
});

it('changes variant cache keys on regeneration without changing their stored paths or the original URL', function () {
    config(['sunrice-admin.media.image_sizes' => ['medium' => [800, null]]]);
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 1200, 800));
    $disk = Storage::disk('public');
    $original = $media->url();
    $first = $media->url('medium');
    $path = $media->sizes['medium'];
    $before = $disk->get($path);
    expect($media->srcset())->toContain($first.' 800w');

    config(['sunrice-admin.media.image_sizes' => ['medium' => [450, null]]]);
    artisan('sunrice:media-sizes', ['--id' => [$media->id]])->assertSuccessful();

    $media->refresh();
    expect($media->sizes['medium'])->toBe($path)
        ->and($disk->get($path))->not->toBe($before)
        ->and($media->url())->toBe($original)
        ->and($media->url('missing'))->toBe($original)
        ->and($media->url('medium'))->not->toBe($first)
        ->and($media->thumbnail())->toBe($media->url('medium'))
        ->and($media->toData()['sizes']['medium']['url'])->toBe($media->url('medium'))
        ->and($media->srcset())->toContain($media->url('medium').' 450w');
});

it('keeps generated WebP descriptors accurate after the config changes, without reading storage', function () {
    $image = imagecreatetruecolor(820, 500);
    ob_start();
    imagewebp($image);
    $upload = UploadedFile::fake()->createWithContent('photo.webp', (string) ob_get_clean());
    config(['sunrice-admin.media.image_sizes' => ['medium' => [null, 410], 'large' => [360, null]]]);
    $media = app(UploadMedia::class)->handle($upload);
    $disk = Storage::disk('public');
    expect(getimagesizefromstring($disk->get($media->sizes['medium']))[0])->toBe(672)
        ->and(getimagesizefromstring($disk->get($media->sizes['large']))[0])->toBe(360);
    $medium = $media->url('medium');
    $large = $media->url('large');
    config(['sunrice-admin.media.image_sizes' => ['medium' => [null, 260], 'large' => [300, null]]]);
    $metadataOnly = Mockery::mock(FilesystemAdapter::class, [$disk->getDriver(), $disk->getAdapter(), $disk->getConfig()])->makePartial();
    $metadataOnly->shouldNotReceive('get', 'readStream', 'exists');
    Storage::set('public', $metadataOnly);

    expect($media->srcset())->toContain($medium.' 672w')->toContain($large.' 360w')
        ->and($media->toData()['sizes']['medium'])->toBe(['url' => $medium, 'width' => 672, 'height' => 410])
        ->and($media->thumbnail())->toBe($large);
});

it('keeps populated legacy rows responsive across the upgrade and opt-in repair', function () {
    $connection = 'media_dimensions_upgrade_fixture';
    config(["database.connections.{$connection}" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
    $migrations = dirname(__DIR__, 2).'/packages/admin/database/migrations/';
    $initial = require $migrations.'2026_01_01_000003_create_sunrice_media_tables.php';
    $revision = require $migrations.'2026_01_01_000012_add_sunrice_media_size_revision.php';
    $dimensions = require $migrations.'2026_01_01_000013_record_sunrice_image_size_dimensions.php';
    $disk = Storage::disk('public');
    $variants = ['medium' => 'media/legacy-medium.jpg', 'large' => 'media/legacy-large.jpg'];
    $files = ['media/legacy.jpg', ...array_values($variants)];
    foreach ([[2400, 1200], [800, 400], [1600, 800]] as $index => [$width, $height]) {
        $disk->put($files[$index], UploadedFile::fake()->image('photo.jpg', $width, $height)->getContent());
    }
    $bytes = array_map($disk->get(...), $files);

    try {
        DB::usingConnection($connection, function () use ($initial, $revision, $dimensions, $variants, $disk, $files, $bytes): void {
            Schema::clearResolvedInstance('db.schema');
            $initial->up();
            $revision->up();
            $id = DB::table('sunrice_media')->insertGetId([
                'disk' => 'public', 'path' => $files[0], 'filename' => 'legacy.jpg', 'mime_type' => 'image/jpeg',
                'width' => 2400, 'height' => 1200, 'size' => strlen($bytes[0]), 'sizes' => json_encode($variants),
            ]);

            $dimensions->up();
            $media = Media::query()->findOrFail($id);
            $medium = $media->url('medium');
            $expected = $medium.' 800w, '.$media->url('large').' 1600w, '.$media->url().' 2400w';
            $urlOnly = Mockery::mock(FilesystemAdapter::class, [$disk->getDriver(), $disk->getAdapter(), $disk->getConfig()])->makePartial();
            $urlOnly->shouldNotReceive('get', 'readStream', 'exists');
            Storage::set('public', $urlOnly);
            expect($media->size_dimensions)->toBeNull()
                ->and($media->srcset())->toBe($expected)
                ->and($media->toData()['sizes']['medium'])->toBe(['url' => $medium, 'width' => 800, 'height' => 400]);

            Storage::set('public', $disk);
            artisan('sunrice:media-sizes', ['--measure' => true, '--id' => [$id]])->assertSuccessful();
            expect($media->refresh()->size_dimensions['medium']['width'])->toBe(800)
                ->and($media->srcset())->toBe($expected)
                ->and($media->toData()['sizes']['medium'])->toBe(['url' => $medium, 'width' => 800, 'height' => 400])
                ->and(array_map($disk->get(...), $media->files()))->toBe($bytes);

            $dimensions->down();
            expect(Schema::hasColumn('sunrice_media', 'size_dimensions'))->toBeFalse()
                ->and(Media::query()->findOrFail($id)->srcset())->toBe($expected);
        });
    } finally {
        Schema::clearResolvedInstance('db.schema');
        DB::purge($connection);
    }
});

it('remeasures a matching crop without classifying it as a fit', function () {
    config(['sunrice-admin.media.image_sizes' => ['square' => [300, 300, 'crop']]]);
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('square.jpg', 700, 700));
    expect($media->size_dimensions['square']['crop'])->toBeTrue();
    config(['sunrice-admin.media.image_sizes' => ['square' => [300, 300, 'fit']]]);

    artisan('sunrice:media-sizes', ['--measure' => true, '--id' => [$media->id]])->assertSuccessful();
    expect($media->refresh()->size_dimensions['square']['crop'])->toBeTrue()
        ->and($media->srcset())->not->toContain($media->url('square'))
        ->and($media->srcset('square'))->toContain($media->url('square').' 300w');
});

it('reports a missing file during measurement without publishing partial measurements', function () {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('test.jpg', 700, 400));
    $media->forceFill(['size_dimensions' => null])->save();
    Storage::disk('public')->delete($media->sizes['thumbnail']);

    artisan('sunrice:media-sizes', ['--measure' => true, '--id' => [$media->id]])
        ->expectsOutputToContain('Could not measure the stored image')
        ->expectsOutputToContain('Image sizes measured for 0 images.')
        ->assertFailed();

    expect($media->fresh()->size_dimensions)->toBeNull()
        ->and($media->fresh()->srcset())->not->toContain('-thumbnail');
});

it('gives an image\'s data: its URLs, text, dimensions, sizes and srcset', function () {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('wide.jpg', 2400, 1200), ['title' => 'The shop', 'alt' => 'The shop front']);
    app(UpdateMedia::class)->handle($media, ['caption' => 'Open daily']);

    expect($media->toData())->toBe([
        'id' => $media->id,
        'url' => $media->url(),
        'alt' => 'The shop front',
        'title' => 'The shop',
        'caption' => 'Open daily',
        'mime' => 'image/jpeg',
        'type' => 'image',
        'width' => 2400,
        'height' => 1200,
        'sizes' => [
            'thumbnail' => ['url' => $media->url('thumbnail'), 'width' => 300, 'height' => 300],
            'medium' => ['url' => $media->url('medium'), 'width' => 800, 'height' => 400],
            'large' => ['url' => $media->url('large'), 'width' => 1600, 'height' => 800],
        ],
        'srcset' => $media->srcset(),
    ])->and($media->toData()['srcset'])->toContain($media->url('medium').' 800w')
        // Nothing of where it's kept or who uploaded it.
        ->and($media->toData())->not->toHaveKeys(['disk', 'path', 'uploaded_by', 'translations']);
});

it('gives the alt text and caption in a language', function () {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('shop.jpg', 10, 10), ['alt' => 'The shop front']);
    $media->forceFill(['translations' => ['id' => ['alt' => 'Bagian depan toko']]])->save(); // as UpdateMedia keeps them, for the content's languages

    expect($media->toData('id')['alt'])->toBe('Bagian depan toko')
        ->and($media->toData('en')['alt'])->toBe('The shop front');
    app()->setLocale('id');
    expect($media->fresh()?->toData()['alt'])->toBe('Bagian depan toko');
});

it('gives files other than images no dimensions, sizes or srcset', function () {
    $pdf = app(UploadMedia::class)->handle(UploadedFile::fake()->create('report.pdf', 10, 'application/pdf'), ['title' => '']);
    $data = $pdf->toData();

    expect($data['type'])->toBe('document')
        ->and($data['mime'])->toBe('application/pdf')
        ->and($data['url'])->toBe($pdf->url())
        ->and($data['width'])->toBeNull()->and($data['height'])->toBeNull()
        ->and($data['sizes'])->toBe([])->and($data['srcset'])->toBe('');
});

it('gives media in the trash no URL and no sizes: its files are offline', function () {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('gone.jpg', 1200, 800), ['alt' => 'Gone']);
    app(TrashMedia::class)->handle($media);
    $data = $media->fresh()?->toData() ?? [];

    expect($data['url'])->toBeNull()
        ->and($data['sizes'])->toBe([])
        ->and($data['srcset'])->toBe('')
        ->and($data['alt'])->toBe('Gone');
});

it('uses measured sizes and ignores measurements for an earlier variant path', function () {
    $media = Media::query()->create([
        'disk' => 'public', 'path' => 'media/a.jpg', 'filename' => 'a.jpg', 'mime_type' => 'image/jpeg', 'size' => 10, 'width' => 2400, 'height' => 1600,
        'alt' => 'A', 'translations' => ['id' => ['alt' => 'Sebuah']], 'sizes' => ['large' => 'media/a-large.jpg', 'thumbnail' => 'media/a-thumbnail.jpg', 'medium' => 'media/a-medium.jpg'],
        'size_dimensions' => [
            'medium' => ['path' => 'media/a-medium.jpg', 'width' => 800, 'height' => 533, 'crop' => false],
            'large' => ['path' => 'media/a-large.jpg', 'width' => 1600, 'height' => 1067, 'crop' => false],
            'thumbnail' => ['path' => 'media/a-thumbnail.jpg', 'width' => 300, 'height' => 300, 'crop' => true],
        ],
    ]);
    $url = fn (string $path, int $version = 1) => Storage::disk('public')->url($path).'?v='.$version;

    expect(json_encode($media->toData('id')))->toBe(json_encode([
        'id' => $media->id, 'url' => $url('media/a.jpg'), 'alt' => 'Sebuah', 'title' => null, 'caption' => null, 'mime' => 'image/jpeg', 'type' => 'image', 'width' => 2400, 'height' => 1600,
        'sizes' => [
            'thumbnail' => ['url' => $url('media/a-thumbnail.jpg'), 'width' => 300, 'height' => 300],
            'medium' => ['url' => $url('media/a-medium.jpg'), 'width' => 800, 'height' => 533],
            'large' => ['url' => $url('media/a-large.jpg'), 'width' => 1600, 'height' => 1067],
        ],
        'srcset' => $url('media/a-medium.jpg').' 800w, '.$url('media/a-large.jpg').' 1600w, '.$url('media/a.jpg').' 2400w',
    ]));

    config(['sunrice-admin.media.image_sizes' => ['medium' => [1200, null, 'fit']]]);
    expect($media->toData('id')['sizes']['medium']['width'])->toBe(800)
        ->and($media->srcset())->toContain(' 800w')->not->toContain(' 1200w');

    $media->forceFill(['sizes' => ['medium' => 'media/b-medium.jpg'], 'translations' => ['id' => ['alt' => 'Lain']], 'version' => 2]);
    expect($media->toData('id'))->toMatchArray([
        'alt' => 'Lain',
        'sizes' => ['medium' => ['url' => $url('media/b-medium.jpg', 2), 'width' => null, 'height' => null]],
        'srcset' => $url('media/a.jpg', 2).' 2400w',
    ])->and($media->thumbnail())->toBe($url('media/b-medium.jpg', 2));

    $media->forceFill(['size_dimensions' => null]);
    expect($media->toData('id'))->toMatchArray([
        'sizes' => ['medium' => ['url' => $url('media/b-medium.jpg', 2), 'width' => 1200, 'height' => 800]],
        'srcset' => $url('media/b-medium.jpg', 2).' 1200w, '.$url('media/a.jpg', 2).' 2400w',
    ]);
});
