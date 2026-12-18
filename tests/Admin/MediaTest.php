<?php

declare(strict_types=1);

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Sunrice\Admin\Actions\Media\DeleteMedia;
use Sunrice\Admin\Actions\Media\OptimizeImage;
use Sunrice\Admin\Actions\Media\ReplaceMedia;
use Sunrice\Admin\Actions\Media\UploadMedia;
use Sunrice\Admin\Activity\Activity;
use Sunrice\Admin\Media\FileContent;
use Sunrice\Admin\Media\Jobs\GenerateImageSizes;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Media\MediaConfig;
use Sunrice\Admin\Media\SafeSvg;
use Sunrice\Tests\Admin\Fixtures\DeferredMediaTransactionCallbacks;

use function Pest\Laravel\artisan;

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    config(['sunrice-admin.media.trash_disk' => 'local']); // the default (tests/Pest.php fakes another)
});

function upload(UploadedFile $file, array $attributes = []): Media
{
    return app(UploadMedia::class)->handle($file, $attributes);
}

/** The validation message for an upload that is refused. */
function refused(UploadedFile $file): string
{
    try {
        upload($file);
    } catch (ValidationException $e) {
        return $e->errors()['file'][0];
    }

    throw new RuntimeException('The upload was accepted.');
}

/** An upload whose type is read from its content (fake uploads go by the name). */
function realUpload(string $name, string $content): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'upload');
    file_put_contents($path, $content);

    return new UploadedFile($path, $name, null, null, true);
}

function svg(string $body): UploadedFile
{
    return UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 10 10">'.$body.'</svg>');
}

it('stores an upload under a new name, with its dimensions and image sizes', function () {
    $media = upload(UploadedFile::fake()->image('Summer Photo.jpg', 1200, 800), ['uploaded_by' => '7']);

    expect($media->path)->toMatch('#^media/\d{4}/\d{2}/[a-z0-9]{10}-summer-photo\.jpg$#')
        ->and($media->filename)->toBe('Summer Photo.jpg')
        ->and($media->title)->toBe('Summer Photo')
        ->and($media->mime_type)->toBe('image/jpeg')
        ->and([$media->width, $media->height])->toBe([1200, 800])
        ->and($media->uploaded_by)->toBe('7')
        ->and(array_keys($media->sizes))->toEqualCanonicalizing(['thumbnail', 'medium', 'large']);
    Storage::disk('public')->assertExists($media->files());

    [$width, $height] = getimagesizefromstring(Storage::disk('public')->get($media->sizes['thumbnail']));
    expect([$width, $height])->toBe([300, 300]);
    [$width] = getimagesizefromstring(Storage::disk('public')->get($media->sizes['medium']));
    expect($width)->toBe(800);
    // Never larger than the original.
    [$width] = getimagesizefromstring(Storage::disk('public')->get($media->sizes['large']));
    expect($width)->toBe(1200);

    expect($media->url())->toEndWith($media->path.'?v=1')
        ->and($media->url('thumbnail'))->toEndWith($media->sizes['thumbnail'].'?v=1&size_revision='.$media->size_revision)
        ->and($media->url('nope'))->toEndWith($media->path.'?v=1');
});

it('keeps thumbnail crops proportional without upscaling the original', function (int $width, int $height, int $edge) {
    $media = upload(UploadedFile::fake()->image('crop.jpg', $width, $height));
    $thumbnail = Storage::disk('public')->get($media->sizes['thumbnail']);

    expect(array_slice(getimagesizefromstring($thumbnail), 0, 2))->toBe([$edge, $edge])
        ->and($media->toData()['sizes']['thumbnail'])->toBe(['url' => $media->url('thumbnail'), 'width' => $edge, 'height' => $edge])
        ->and($media->srcset('thumbnail'))->toContain($media->url('thumbnail').' '.$edge.'w')
        ->and($media->width)->toBe($width)
        ->and($media->height)->toBe($height);
})->with([[138, 82, 82], [400, 200, 200], [600, 400, 300]]);

it('refuses files that could run code, whatever they are called', function () {
    expect(refused(UploadedFile::fake()->createWithContent('shell.php', '<?php echo 1;')))->toContain('.php files can\'t be uploaded')
        ->and(refused(UploadedFile::fake()->createWithContent('page.html', '<html></html>')))->toContain('.html files')
        ->and(refused(realUpload('notes.txt', '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>')))->toContain('a web page or a script')
        ->and(refused(UploadedFile::fake()->createWithContent('noext', 'x')))->toContain('Files without an extension');

    config(['sunrice-admin.media.allowed_extensions' => ['jpg', 'php']]);
    expect(refused(UploadedFile::fake()->createWithContent('shell.php', '<?php echo 1;')))->toContain('Allowed: jpg.');

    expect(Media::query()->count())->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('refuses a file named as an image that isn\'t one, and images with PHP code in them', function () {
    expect(refused(realUpload('qa-test-fake.jpg', 'just some text')))->toContain('This isn\'t a valid image')->toContain('.jpg');

    $jpeg = UploadedFile::fake()->image('a.jpg', 10, 10)->getContent();
    expect(refused(realUpload('polyglot.jpg', $jpeg.'<?PHP system($_GET["c"]); ?>')))->toBe('This image contains PHP code, so it can\'t be uploaded.')
        ->and(Activity::query()->where('action', 'upload blocked')->latest('id')->first()?->properties['note'])->toContain('PHP code');

    expect(upload(realUpload('real.jpg', $jpeg))->width)->toBe(10);
});

it('refuses images with PHP\'s short echo tag in them, but not those bytes in image data (NEW-security-3)', function () {
    $jpeg = UploadedFile::fake()->image('a.jpg', 10, 10)->getContent();
    expect(refused(realUpload('echo.jpg', $jpeg.'<?= `id` ?>')))->toBe('This image contains PHP code, so it can\'t be uploaded.')
        ->and(refused(realUpload('echo.png', UploadedFile::fake()->image('a.png', 10, 10)->getContent()."<?=\nsystem(\$_GET['c']);")))->toBe('This image contains PHP code, so it can\'t be uploaded.');

    // "<?=" among binary bytes isn't code; nor is XMP's processing instruction.
    expect(upload(realUpload('bytes.jpg', $jpeg."<?=\x00\xff\xd9"))->width)->toBe(10)
        ->and(upload(realUpload('xmp.jpg', $jpeg.'<?xpacket begin="" id="W5M0MpCehiHzreSzNTczkc9d"?>'))->width)->toBe(10);
});

it('finds PHP code that runs across the chunks a file is read in', function () {
    $jpeg = UploadedFile::fake()->image('a.jpg', 10, 10)->getContent();
    $padding = str_repeat("\x00", 1048576 - strlen($jpeg) - 5);
    expect(FileContent::containsPhp(realUpload('big.jpg', $jpeg.$padding.'<?= `id` ?>')))->toBeTrue()
        ->and(FileContent::containsPhp(realUpload('big.jpg', $jpeg.$padding."<?= `id`\x00")))->toBeFalse()
        ->and(FileContent::containsPhp(realUpload('big.jpg', $jpeg.$padding.'xx<?p'.'hp echo 1;')))->toBeTrue();
});

it('finds PHP code with any bytes in its comments or strings, and not in a noisy photo\'s data (NEW2-security-1)', function () {
    $jpeg = UploadedFile::fake()->image('a.jpg', 10, 10)->getContent();
    foreach ([
        "<?= `id` /* \xc3\xa9 */ ?>",
        "<?=/*\x00\xff*/`id`?>",
        "<?= '\xff' . `id` ?>",
        "<?= \"?>\x01\" . `id` ?>",
        "<?=\n\$\xe9 = 'id'; echo `\$\xe9`;",
    ] as $code) {
        expect(FileContent::containsPhp(realUpload('poly.jpg', $jpeg.$code)))->toBeTrue();
    }
    expect(refused(realUpload('poly.jpg', $jpeg."<?= `id` /* \xc3\xa9 */ ?>")))->toBe('This image contains PHP code, so it can\'t be uploaded.');

    // A real, noisy photo whose compressed data happens to hold "<?=" and,
    // further on, a closing tag: the bytes between aren't PHP.
    // Which seed gives such a photo depends on the JPEG library, so look for one.
    $photo = '';
    $close = false;
    for ($seed = 1; $seed <= 200 && $close === false; $seed++) {
        $image = imagecreatetruecolor(400, 400);
        mt_srand($seed);
        for ($x = 0; $x < 400; $x++) {
            for ($y = 0; $y < 400; $y++) {
                imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
        ob_start();
        imagejpeg($image, null, 95);
        $photo = (string) ob_get_clean();
        $close = strpos($photo, '?>', 4000);
    }
    expect($close)->toBeInt();
    $photo = substr_replace($photo, '<?=', (int) $close - 1500, 3);
    expect(FileContent::containsPhp(realUpload('noisy.jpg', $photo)))->toBeFalse()
        ->and(upload(realUpload('noisy.jpg', $photo))->width)->toBe(400);

    // Nor do many random runs after the tag that reach a closing tag.
    mt_srand(7);
    $found = 0;
    for ($i = 0; $i < 300; $i++) {
        $noise = '';
        for ($j = 0; $j < 2000; $j++) {
            $noise .= chr(mt_rand(0, 255));
        }
        $found += FileContent::containsPhp(realUpload('n.jpg', $jpeg.'<?='.$noise.'?>')) ? 1 : 0;
    }
    expect($found)->toBe(0);
});

it('refuses SVGs with scripts and keeps clean ones as they are', function () {
    foreach ([
        '<script>alert(1)</script>',
        '<rect onload="alert(1)"/>',
        '<a xlink:href="java&#x09;script:alert(1)"><rect/></a>',
        '<foreignObject><div/></foreignObject>',
        '<animate attributeName="href" values="javascript:alert(1)"/>',
        '<style>@import url(https://evil.test/x.css);</style>',
    ] as $body) {
        expect(SafeSvg::isSafe('<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">'.$body.'</svg>'))->toBeFalse();
    }
    expect(SafeSvg::isSafe('<!DOCTYPE svg [<!ENTITY x "y">]><svg xmlns="http://www.w3.org/2000/svg"/>'))->toBeFalse()
        ->and(SafeSvg::isSafe('<html><script/></html>'))->toBeFalse()
        ->and(refused(svg('<script>alert(1)</script>')))->toContain('scripts or links');

    $media = upload(svg('<circle cx="5" cy="5" r="4" fill="#f80"/><a href="#x"><rect width="1" height="1"/></a>'));
    expect($media->mime_type)->toBe('image/svg+xml')
        ->and($media->sizes)->toBe([])
        ->and([$media->width, $media->height])->toBe([10, 10]); // from its viewBox
});

it('refuses files over the size limit', function () {
    config(['sunrice-admin.media.max_upload_kb' => 10]);

    expect(refused(UploadedFile::fake()->create('big.pdf', 11, 'application/pdf')))->toBe('The file is larger than the 10 KB limit.');
});

it('replaces a file in place, bumping the version and remaking its sizes', function () {
    $media = upload(UploadedFile::fake()->image('photo.jpg', 1000, 1000));
    $path = $media->path;

    $media = app(ReplaceMedia::class)->handle($media, UploadedFile::fake()->image('new.jpg', 500, 400));
    expect($media->path)->toBe($path)
        ->and($media->version)->toBe(2)
        ->and([$media->width, $media->height])->toBe([500, 400])
        ->and($media->url())->toEndWith('?v=2');
    Storage::disk('public')->assertExists($media->files());

    $media = app(ReplaceMedia::class)->handle($media, UploadedFile::fake()->image('new.png', 50, 50));
    expect($media->path)->toBe(substr($path, 0, -3).'png')
        ->and($media->mime_type)->toBe('image/png');
    Storage::disk('public')->assertMissing($path);
    expect(Storage::disk('public')->allFiles())->toEqualCanonicalizing($media->files());
});

it('keeps the original, sizes and backup when the new path is blocked', function () {
    $media = upload(UploadedFile::fake()->image('photo.jpg', 600, 400));
    $disk = Storage::disk('public');
    $original = $disk->get($media->path);
    [$backupDisk, $backupPath] = OptimizeImage::backupLocation($media);
    $backupDisk->put($backupPath, 'original backup');
    $disk->makeDirectory(substr($media->path, 0, -3).'png');

    expect(fn () => app(ReplaceMedia::class)->handle($media, UploadedFile::fake()->image('new.png', 50, 50)))
        ->toThrow(ValidationException::class);

    expect($media->fresh()->getAttributes())->toBe($media->getAttributes())
        ->and($disk->get($media->path))->toBe($original)
        ->and($backupDisk->get($backupPath))->toBe('original backup');
    $disk->assertExists($media->files());
});

it('repairs a missing object at the same path and restores its absence on rollback', function () {
    $media = upload(UploadedFile::fake()->image('photo.jpg', 600, 400));
    $path = $media->path;
    $disk = Storage::disk('public');
    $disk->delete($path);
    $file = UploadedFile::fake()->image('new.jpg', 50, 50);
    $replacement = file_get_contents($file->getPathname());

    DB::beginTransaction();
    app(ReplaceMedia::class)->handle($media, $file);
    expect($media->path)->toBe($path)
        ->and($disk->get($path))->toBe($replacement);
    DB::rollBack();

    expect($media->fresh()->version)->toBe(1)
        ->and($disk->exists($path))->toBeFalse();

    app(ReplaceMedia::class)->handle($media, $file);
    expect($media->path)->toBe($path)
        ->and($media->version)->toBe(2)
        ->and($disk->get($path))->toBe($replacement);
    $disk->assertExists($media->files());
});

it('does not repair over an unreadable object that still exists', function () {
    $media = upload(UploadedFile::fake()->image('photo.jpg', 600, 400));
    $disk = Storage::disk('public');
    $original = $disk->get($media->path);
    $unreadableDisk = Mockery::mock(FilesystemAdapter::class, [$disk->getDriver(), $disk->getAdapter(), $disk->getConfig()])->makePartial();
    $unreadableDisk->shouldReceive('readStream')->once()->with($media->path)->andReturnNull();
    $unreadableDisk->shouldNotReceive('putFileAs');
    Storage::set('public', $unreadableDisk);

    expect(fn () => app(ReplaceMedia::class)->handle($media, UploadedFile::fake()->image('new.jpg', 50, 50)))
        ->toThrow(RuntimeException::class, 'Could not read media file');
    expect($media->fresh()->version)->toBe(1)
        ->and($disk->get($media->path))->toBe($original);
});

it('recovers the original bytes after a partial same-path write', function (string $failure) {
    $media = upload(UploadedFile::fake()->image('photo.jpg', 600, 400));
    $disk = Storage::disk('public');
    $original = $disk->get($media->path);
    [$backupDisk, $backupPath] = OptimizeImage::backupLocation($media);
    $backupDisk->put($backupPath, 'original backup');

    $failingDisk = Mockery::mock(FilesystemAdapter::class, [$disk->getDriver(), $disk->getAdapter(), $disk->getConfig()])->makePartial();
    $failingDisk->shouldReceive('putFileAs')->once()->andReturnUsing(function () use ($disk, $media, $failure): string|false {
        $disk->put($media->path, 'partial upload');
        if ($failure === 'throws') {
            throw new RuntimeException('The adapter failed during upload.');
        }

        return $failure === 'reports success' ? $media->path : false;
    });
    Storage::set('public', $failingDisk);

    expect(fn () => app(ReplaceMedia::class)->handle($media, UploadedFile::fake()->image('new.jpg', 50, 50)))
        ->toThrow($failure === 'throws' ? RuntimeException::class : ValidationException::class);

    expect($media->fresh()->getAttributes())->toBe($media->getAttributes())
        ->and($disk->get($media->path))->toBe($original)
        ->and($backupDisk->get($backupPath))->toBe('original backup')
        ->and(Storage::disk('local')->allFiles('sunrice-media-trash/replacements'))->toBe([]);
    $disk->assertExists($media->files());
})->with(['returns false', 'throws', 'reports success']);

it('keeps the verified private copy when the original path remains unwritable', function () {
    $media = upload(UploadedFile::fake()->image('photo.jpg', 600, 400));
    $disk = Storage::disk('public');
    $original = $disk->get($media->path);
    $failingDisk = Mockery::mock(FilesystemAdapter::class, [$disk->getDriver(), $disk->getAdapter(), $disk->getConfig()])->makePartial();
    $failingDisk->shouldReceive('putFileAs')->once()->andReturnUsing(function () use ($disk, $media): false {
        $disk->put($media->path, 'partial upload');

        return false;
    });
    $failingDisk->shouldReceive('writeStream')->once()->andReturnFalse();
    Storage::set('public', $failingDisk);
    Log::spy();

    expect(fn () => app(ReplaceMedia::class)->handle($media, UploadedFile::fake()->image('new.jpg', 50, 50)))
        ->toThrow(ValidationException::class);

    $recoveryDisk = Storage::disk('local');
    $paths = $recoveryDisk->allFiles('sunrice-media-trash/replacements');
    expect($paths)->toHaveCount(1)
        ->and($recoveryDisk->get($paths[0]))->toBe($original)
        ->and($media->fresh()->getAttributes())->toBe($media->getAttributes());
    Log::shouldHaveReceived('error')->with('Sunrice could not clean up a media file write', Mockery::on(
        fn (array $context): bool => $context['recovery_path'] === $paths[0] && $context['path'] === $media->path,
    ))->once();
});

it('cleans a new extension after a database save fails', function () {
    $media = upload(UploadedFile::fake()->image('photo.jpg', 600, 400));
    Media::updated(fn () => throw new RuntimeException('Database write rejected.'));

    expect(fn () => app(ReplaceMedia::class)->handle($media, UploadedFile::fake()->image('new.png', 50, 50)))
        ->toThrow(RuntimeException::class, 'Database write rejected.');

    expect($media->fresh()->getAttributes())->toBe($media->getAttributes())
        ->and(Storage::disk('public')->allFiles())->toEqualCanonicalizing($media->files());
});

it('undoes two replacements when their caller rolls back', function (string $lastExtension) {
    $media = upload(UploadedFile::fake()->image('photo.jpg', 600, 400));
    $disk = Storage::disk('public');
    $original = $disk->get($media->path);
    $attributes = $media->getAttributes();

    DB::beginTransaction();
    app(ReplaceMedia::class)->handle($media, UploadedFile::fake()->image('new.jpg', 50, 50));
    app(ReplaceMedia::class)->handle($media, UploadedFile::fake()->image("new.{$lastExtension}", 60, 60));
    expect($media->version)->toBe(3);
    DB::rollBack();

    expect($media->fresh()->getAttributes())->toBe($attributes)
        ->and($disk->get($attributes['path']))->toBe($original)
        ->and($disk->allFiles())->toEqualCanonicalizing($media->fresh()->files())
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with(['jpg', 'png']);

it('keeps the newer variants and backup when an older replacement finishes cleanup later', function (string $extension) {
    $media = upload(UploadedFile::fake()->image('photo.jpg', 600, 400));
    $previousFiles = $media->files();
    $callbacks = DeferredMediaTransactionCallbacks::install();
    $replace = app(ReplaceMedia::class);
    $replace->handle($media, UploadedFile::fake()->image("first.{$extension}", 500, 400));

    $callbacks->defer = false;
    $replace->handle($media, UploadedFile::fake()->image("second.{$extension}", 800, 600));
    app(OptimizeImage::class)->handle($media, 400, 400, 80);
    $media->refresh();
    $disk = Storage::disk('public');
    [$backupDisk, $backupPath] = OptimizeImage::backupLocation($media);
    $backup = $backupDisk->get($backupPath);
    expect($backup)->not->toBeNull();
    $files = array_map($disk->get(...), $media->files());

    $callbacks->flush();

    expect(array_map($disk->get(...), $media->files()))->toBe($files)
        ->and($backupDisk->get($backupPath))->toBe($backup)
        ->and($disk->allFiles())->toEqualCanonicalizing($media->files());
    if ($extension === 'png') {
        $disk->assertMissing($previousFiles);
    }
})->with(['jpg', 'png']);

it('does not remove a later replacement during delayed rollback of a partial write', function (string $extension) {
    $media = upload(UploadedFile::fake()->image('photo.jpg', 600, 400));
    $callbacks = DeferredMediaTransactionCallbacks::install();
    $disk = Storage::disk('public');
    $failingDisk = Mockery::mock(FilesystemAdapter::class, [$disk->getDriver(), $disk->getAdapter(), $disk->getConfig()])->makePartial();
    $failingDisk->shouldReceive('putFileAs')->once()->andReturnUsing(function (string $directory, UploadedFile $file, string $name) use ($disk): false {
        $disk->put("{$directory}/{$name}", 'partial upload');

        return false;
    });
    Storage::set('public', $failingDisk);

    expect(fn () => app(ReplaceMedia::class)->handle($media, UploadedFile::fake()->image("first.{$extension}", 50, 50)))
        ->toThrow(ValidationException::class);
    Storage::set('public', $disk);
    if ($extension === 'png') {
        $disk->delete(substr($media->path, 0, -3).'png');
    }
    $callbacks->defer = false;
    app(ReplaceMedia::class)->handle($media, UploadedFile::fake()->image("second.{$extension}", 70, 70));
    $replacement = $disk->get($media->path);

    $callbacks->flush();

    expect($media->fresh()->version)->toBe(2)
        ->and($disk->get($media->path))->toBe($replacement)
        ->and($disk->allFiles())->toEqualCanonicalizing($media->files());
})->with(['jpg', 'png']);

it('trashes, and permanently deletes with its files', function () {
    $media = upload(UploadedFile::fake()->image('photo.jpg', 600, 600));
    $files = $media->files();

    $media->delete();
    expect(Media::query()->count())->toBe(0)->and(Media::withTrashed()->count())->toBe(1);
    // Offline in the trash: on the private disk, not the public one (tests/Admin/MediaTrashTest).
    Storage::disk('public')->assertMissing($files);
    Storage::disk('local')->assertExists(array_map(fn (string $path) => "sunrice-media-trash-records/{$media->id}/{$path}", $files));

    app(DeleteMedia::class)->handle($media);
    expect(Media::withTrashed()->count())->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe([])
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('makes sizes on the queue when asked, and again from the console', function () {
    Queue::fake();
    config(['sunrice-admin.media.queue' => true]);
    $media = upload(UploadedFile::fake()->image('photo.jpg', 900, 600));

    expect($media->sizes)->toBe([]);
    Queue::assertPushed(GenerateImageSizes::class, fn (GenerateImageSizes $job) => $job->mediaId === $media->id);

    config(['sunrice-admin.media.image_sizes' => ['square' => [100, 100, 'crop']]]);
    artisan('sunrice:media-sizes')->expectsOutputToContain('Image sizes made for 1 image.')->assertSuccessful();
    expect(array_keys($media->fresh()->sizes))->toBe(['square']);

    // Sizes that are no longer configured are deleted.
    config(['sunrice-admin.media.image_sizes' => ['wide' => [400, null, 'fit']]]);
    artisan('sunrice:media-sizes', ['--id' => [$media->id]])->assertSuccessful();
    expect(array_keys($media->fresh()->sizes))->toBe(['wide']);
    expect(Storage::disk('public')->allFiles())->toEqualCanonicalizing($media->fresh()->files());
});

it('makes sizes on the queue by default, unless jobs would run in the request anyway', function () {
    expect(config('sunrice-admin.media.queue'))->toBeNull()->and(config('queue.default'))->toBe('sync')->and(MediaConfig::queue())->toBeFalse();
    $now = upload(UploadedFile::fake()->image('now.jpg', 900, 600));
    expect(array_keys($now->sizes))->toEqualCanonicalizing(['thumbnail', 'medium', 'large']); // MySQL's JSON keeps keys in an order of its own

    config(['queue.default' => 'redis']);
    expect(MediaConfig::queue())->toBeTrue();
    Queue::fake();
    $later = upload(UploadedFile::fake()->image('later.jpg', 900, 600));
    expect($later->sizes)->toBe([])->and($later->url('thumbnail'))->toBe($later->url()); // the original, until the job ran
    Queue::assertPushed(GenerateImageSizes::class, fn (GenerateImageSizes $job) => $job->mediaId === $later->id);

    config(['sunrice-admin.media.queue' => false]);
    expect(MediaConfig::queue())->toBeFalse();
    config(['sunrice-admin.media.queue' => null, 'queue.connections.redis.driver' => 'null']);
    expect(MediaConfig::queue())->toBeFalse();
});

it('keeps only the original of images that are too large', function () {
    config(['sunrice-admin.media.max_pixels' => 1000]);
    expect(upload(UploadedFile::fake()->image('big.png', 100, 100))->sizes)->toBe([]);
});

it('gives a thumbnail and a srcset from the sizes an image has', function () {
    $media = upload(UploadedFile::fake()->image('wide.jpg', 2400, 1200));
    expect($media->sizes)->toHaveKeys(['thumbnail', 'medium', 'large'])
        ->and($media->thumbnail())->toBe($media->url('thumbnail'))
        ->and($media->srcset())->toBe($media->url('medium').' 800w, '.$media->url('large').' 1600w, '.$media->url().' 2400w')
        ->and($media->srcset('thumbnail', 'medium'))->toBe($media->url('thumbnail').' 300w, '.$media->url('medium').' 800w, '.$media->url().' 2400w');

    // A small image: sizes as wide as the original are left out.
    $small = upload(UploadedFile::fake()->image('small.jpg', 640, 480));
    expect($small->srcset())->toBe($small->url().' 640w');

    // Without a thumbnail size, the smallest size; without sizes, the original.
    $small->forceFill(['sizes' => ['large' => $small->sizes['large'], 'medium' => $small->sizes['medium']]]);
    config(['sunrice-admin.media.image_sizes' => ['medium' => [400, null, 'fit'], 'large' => [1600, null, 'fit']]]);
    expect($small->thumbnail())->toBe($small->url('medium'));
    $small->forceFill(['sizes' => []]);
    expect($small->thumbnail())->toBe($small->url())
        ->and(upload(UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'))->srcset())->toBe('');
});

it('queues the sizes of a file uploaded in a transaction once it commits, so a worker finds the file', function () {
    config(['sunrice-admin.media.queue' => true, 'queue.default' => 'database', 'queue.connections.database.connection' => null]);
    $levels = [];
    Event::listen(JobQueued::class, function () use (&$levels): void {
        $levels[] = DB::transactionLevel();
    });
    $base = DB::transactionLevel();

    DB::transaction(function () use (&$levels): void {
        upload(UploadedFile::fake()->image('photo.jpg', 900, 600));
        expect($levels)->toBe([]);
    });

    expect($levels)->toBe([$base])->and(DB::table('jobs')->count())->toBe(1);
});
