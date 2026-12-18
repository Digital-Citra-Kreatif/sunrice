<?php

declare(strict_types=1);

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Sunrice\Admin\Actions\Media\ReplaceMedia;
use Sunrice\Admin\Media\Jobs\GenerateImageSizes;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Media\MediaFileWrite;
use Sunrice\Admin\Media\VariantRecovery;
use Sunrice\Tests\Admin\Fixtures\DeferredMediaTransactionCallbacks;

use function Pest\Laravel\artisan;

beforeEach(function () {
    Storage::fake('public');
});

function mediaWithoutImageBytes(): Media
{
    return Media::query()->create([
        'disk' => 'public', 'path' => 'media/photo.jpg', 'filename' => 'photo.jpg',
        'mime_type' => 'image/jpeg', 'width' => 600, 'height' => 400, 'size' => 100,
    ]);
}

it('upgrades and rolls back populated media without changing any stored file or path', function () {
    $name = 'media_revision_migration_fixture';
    config(["database.connections.{$name}" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
    $migrations = dirname(__DIR__, 2).'/packages/admin/database/migrations/';
    $initial = require $migrations.'2026_01_01_000003_create_sunrice_media_tables.php';
    $revisions = require $migrations.'2026_01_01_000012_add_sunrice_media_size_revision.php';
    $public = Storage::disk('public');
    $public->put('media/photo.webp', 'original bytes');
    $public->put('media/photo-medium.webp', 'variant bytes');

    try {
        DB::usingConnection($name, function () use ($initial, $revisions): void {
            Schema::clearResolvedInstance('db.schema');
            $initial->up();
            $row = [
                'disk' => 'public', 'path' => 'media/photo.webp', 'filename' => 'photo.webp', 'mime_type' => 'image/webp',
                'size' => 14, 'width' => 800, 'height' => 400, 'version' => 4,
                'sizes' => json_encode(['medium' => 'media/photo-medium.webp']),
                'deleted_at' => null,
            ];
            DB::table('sunrice_media')->insert([$row, array_replace($row, ['path' => 'media/deleted.webp', 'deleted_at' => now()])]);
            $before = DB::table('sunrice_media')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();

            $revisions->up();
            expect(Schema::hasColumn('sunrice_media', 'size_revision'))->toBeTrue()
                ->and(DB::table('sunrice_media')->whereNull('size_revision')->count())->toBe(2);
            DB::table('sunrice_media')->where('id', 1)->update(['size_revision' => '1f506de6-01cb-4508-9aee-78e35d0a7ecc']);

            $revisions->down();
            $after = DB::table('sunrice_media')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
            expect(Schema::hasColumn('sunrice_media', 'size_revision'))->toBeFalse()
                ->and($after)->toBe($before);

            $revisions->up();
            expect(DB::table('sunrice_media')->whereNull('size_revision')->count())->toBe(2);
        });
    } finally {
        Schema::clearResolvedInstance('db.schema');
        DB::purge($name);
    }

    expect($public->get('media/photo.webp'))->toBe('original bytes')
        ->and($public->get('media/photo-medium.webp'))->toBe('variant bytes');
});

it('retries a queued image size job once its storage source returns', function () {
    config(['queue.default' => 'database', 'queue.connections.database.connection' => null]);
    $media = mediaWithoutImageBytes();
    Queue::push(new GenerateImageSizes($media->id));

    artisan('queue:work', ['--once' => true, '--tries' => 3, '--backoff' => 0])->assertSuccessful();
    expect(DB::table('jobs')->count())->toBe(1)
        ->and((int) DB::table('jobs')->value('attempts'))->toBe(1)
        ->and($media->refresh()->sizes)->toBe([]);

    $file = UploadedFile::fake()->image('photo.jpg', 600, 400);
    Storage::disk('public')->put($media->path, $file->getContent());
    artisan('queue:work', ['--once' => true, '--tries' => 3, '--backoff' => 0])->assertSuccessful();
    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and($media->refresh()->sizes)->toHaveCount(3);
    Storage::disk('public')->assertExists($media->files());
});

it('reports an unreadable original as failed during manual regeneration', function () {
    $media = mediaWithoutImageBytes();

    artisan('sunrice:media-sizes', ['--id' => [$media->id]])
        ->expectsOutputToContain('The original image could not be read from storage.')
        ->expectsOutputToContain('Image sizes made for 0 images.')
        ->assertFailed();
});

it('fails a consistently unreadable queued source after three attempts', function () {
    config([
        'queue.default' => 'database',
        'queue.connections.database.connection' => null,
        'queue.failed.database' => config('database.default'),
    ]);
    $media = mediaWithoutImageBytes();
    Queue::push(new GenerateImageSizes($media->id));

    foreach ([1, 2] as $attempt) {
        artisan('queue:work', ['--once' => true, '--tries' => 0, '--backoff' => 0])->assertSuccessful();
        expect((int) DB::table('jobs')->value('attempts'))->toBe($attempt)
            ->and(DB::table('failed_jobs')->count())->toBe(0);
    }
    artisan('queue:work', ['--once' => true, '--tries' => 0, '--backoff' => 0])->assertSuccessful();
    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(1)
        ->and($media->refresh()->sizes)->toBe([]);
});

it('preserves the original when synchronous generation cannot read it', function () {
    config(['sunrice-admin.media.queue' => false]);
    $media = mediaWithoutImageBytes();
    $disk = Storage::disk('public');
    $original = UploadedFile::fake()->image('photo.jpg', 600, 400)->getContent();
    $disk->put($media->path, $original);
    $unreadable = Mockery::mock(FilesystemAdapter::class, [$disk->getDriver(), $disk->getAdapter(), $disk->getConfig()])->makePartial();
    $unreadable->shouldReceive('get')->once()->with($media->path)->andReturnNull();
    Storage::set('public', $unreadable);

    GenerateImageSizes::for($media);

    expect($disk->get($media->path))->toBe($original)
        ->and($disk->allFiles())->toBe([$media->path])
        ->and($media->refresh()->sizes)->toBe([]);
});

it('reports a failed variant write and rolls back both new and existing sizes before retry', function (bool $withPriorVariants, bool $reportsSuccess) {
    config(['sunrice-admin.media.queue' => false]);
    $media = mediaWithoutImageBytes();
    $disk = Storage::disk('public');
    $original = UploadedFile::fake()->image('photo.jpg', 600, 400)->getContent();
    $disk->put($media->path, $original);
    $job = new GenerateImageSizes($media->id);

    if ($withPriorVariants) {
        $job->handle();
    }
    $oldSizes = $media->refresh()->sizes;
    $oldBytes = array_map($disk->get(...), $oldSizes);
    config([
        'sunrice-admin.media.image_sizes' => [
            'thumbnail' => [120, 120, 'crop'],
            'medium' => [220, null],
        ],
    ]);
    $faulty = Mockery::mock(FilesystemAdapter::class, [$disk->getDriver(), $disk->getAdapter(), $disk->getConfig()])->makePartial();
    $faulty->shouldReceive('put')->once()->with('media/photo-medium.jpg', Mockery::type('string'))
        ->andReturnUsing(function (string $path, string $encoded) use ($disk, $reportsSuccess): bool {
            $disk->put($path, str_repeat('x', strlen($encoded)));

            return $reportsSuccess;
        });
    Storage::set('public', $faulty);

    artisan('sunrice:media-sizes', ['--id' => [$media->id]])
        ->expectsOutputToContain('The image sizes could not be saved.')
        ->expectsOutputToContain('Image sizes made for 0 images.')
        ->assertFailed();

    expect($media->refresh()->sizes)->toBe($oldSizes)
        ->and(array_map($disk->get(...), $oldSizes))->toBe($oldBytes)
        ->and($disk->get($media->path))->toBe($original)
        ->and($disk->allFiles())->toEqualCanonicalizing($media->files());
    if (! $withPriorVariants) {
        expect($media->url('thumbnail'))->toBe($media->url());
    }

    Storage::set('public', $disk);
    artisan('sunrice:media-sizes', ['--id' => [$media->id]])->assertSuccessful();
    $media->refresh();
    expect(array_keys($media->sizes))->toEqualCanonicalizing(['thumbnail', 'medium'])
        ->and(getimagesizefromstring($disk->get($media->sizes['thumbnail']))[0])->toBe(120)
        ->and(getimagesizefromstring($disk->get($media->sizes['medium']))[0])->toBe(220)
        ->and($disk->allFiles())->toEqualCanonicalizing($media->files());
})->with([
    'false on first generation' => [false, false],
    'wrong bytes on first generation' => [false, true],
    'false during regeneration' => [true, false],
    'wrong bytes during regeneration' => [true, true],
]);

it('does not count an undecodable image as completed', function () {
    $media = mediaWithoutImageBytes();
    Storage::disk('public')->put($media->path, 'invalid photo');

    artisan('sunrice:media-sizes', ['--id' => [$media->id]])
        ->expectsOutputToContain('Image sizes made for 0 images.')
        ->assertSuccessful();
    expect($media->refresh()->sizes)->toBe([]);
});

function queuedWebpFile(int $width, int $height, int $red): UploadedFile
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, imagecolorallocate($image, $red, 100, 180));
    ob_start();
    imagewebp($image);

    return UploadedFile::fake()->createWithContent('photo.webp', (string) ob_get_clean());
}

it('retries failed WebP writes with no invalid published sizes and stops when attempts are exhausted', function (string $mode) {
    config([
        'queue.default' => 'database',
        'queue.connections.database.connection' => null,
        'queue.failed.database' => config('database.default'),
    ]);
    $media = mediaWithoutImageBytes();
    $media->forceFill(['path' => 'media/photo.webp', 'filename' => 'photo.webp', 'mime_type' => 'image/webp'])->save();
    $disk = Storage::disk('public');
    $original = queuedWebpFile(600, 400, 90)->getContent();
    $disk->put($media->path, $original);
    Queue::push(new GenerateImageSizes($media->id));
    $broken = Mockery::mock(FilesystemAdapter::class, [$disk->getDriver(), $disk->getAdapter(), $disk->getConfig()])->makePartial();
    $fault = $broken->shouldReceive('put')->with('media/photo-medium.webp', Mockery::type('string'))
        ->andReturnUsing(function (string $path, string $bytes) use ($disk, $mode): false {
            $disk->put($path, substr($bytes, 0, 20));
            if ($mode === 'throws') {
                throw new RuntimeException('Injected WebP storage exception.');
            }

            return false;
        });
    $fault->times($mode === 'exhausts' ? 3 : 1);
    Storage::set('public', $broken);
    $run = fn () => artisan('queue:work', ['--once' => true, '--tries' => 0, '--backoff' => 0])->assertSuccessful();
    $run();

    expect((int) DB::table('jobs')->value('attempts'))->toBe(1)
        ->and($media->refresh()->sizes)->toBe([])
        ->and($media->url('medium'))->toBe($media->url())
        ->and($disk->allFiles())->toBe([$media->path])
        ->and($disk->get($media->path))->toBe($original);

    if ($mode === 'exhausts') {
        $run();
        expect((int) DB::table('jobs')->value('attempts'))->toBe(2);
        $run();
        expect(DB::table('failed_jobs')->count())->toBe(1)
            ->and(DB::table('jobs')->count())->toBe(0)
            ->and($media->refresh()->sizes)->toBe([])
            ->and($disk->allFiles())->toBe([$media->path]);
    } else {
        Storage::set('public', $disk);
        if ($mode === 'replacement') {
            $replacement = queuedWebpFile(720, 480, 190);
            $original = $replacement->getContent();
            app(ReplaceMedia::class)->handle($media, $replacement);
        } elseif ($mode === 'trash') {
            $media->delete();
        }
        $run();
        if ($mode === 'replacement') {
            $run(); // The replacement also schedules its own generation.
        }
        expect(DB::table('jobs')->count())->toBe(0)
            ->and(DB::table('failed_jobs')->count())->toBe(0);
        if ($mode === 'trash') {
            expect($media->fresh()->trashed())->toBeTrue()
                ->and($media->fresh()->sizes)->toBe([])
                ->and($disk->allFiles())->toBe([]);
        } else {
            expect($media->refresh()->sizes)->toHaveCount(3)
                ->and($disk->allFiles())->toEqualCanonicalizing($media->files())
                ->and($disk->get($media->path))->toBe($original)
                ->and(getimagesizefromstring($disk->get($media->sizes['medium']))[0])->toBe($mode === 'replacement' ? 720 : 600);
        }
    }
})->with(['false', 'throws', 'exhausts', 'replacement', 'trash']);

it('preserves the uploaded original and falls back to its URL when a synchronous size write fails', function () {
    config(['sunrice-admin.media.queue' => false]);
    $media = mediaWithoutImageBytes();
    $disk = Storage::disk('public');
    $original = UploadedFile::fake()->image('photo.jpg', 600, 400)->getContent();
    $disk->put($media->path, $original);
    $broken = Mockery::mock(FilesystemAdapter::class, [$disk->getDriver(), $disk->getAdapter(), $disk->getConfig()])->makePartial();
    $broken->shouldReceive('put')->once()->with('media/photo-medium.jpg', Mockery::type('string'))->andReturnFalse();
    Storage::set('public', $broken);

    GenerateImageSizes::for($media);

    expect($media->refresh()->sizes)->toBe([])
        ->and($media->url('medium'))->toBe($media->url())
        ->and($disk->allFiles())->toBe([$media->path])
        ->and($disk->get($media->path))->toBe($original);
});

it('recovers the original size generation after two regenerations roll back together', function () {
    $media = mediaWithoutImageBytes();
    $disk = Storage::disk('public');
    $disk->put($media->path, UploadedFile::fake()->image('photo.jpg', 600, 400)->getContent());
    $job = new GenerateImageSizes($media->id);
    $job->handle();
    $originalRevision = $media->refresh()->size_revision;
    $originalSizes = $media->sizes;
    $originalBytes = array_map($disk->get(...), $originalSizes);

    DB::beginTransaction();
    foreach ([130, 160] as $width) {
        $sizes = ['thumbnail' => [$width, $width, 'crop'], 'new-in-both-generations' => [$width, null]];
        if ($width === 160) {
            $sizes['second-generation-only'] = [180, null];
        }
        config(['sunrice-admin.media.image_sizes' => $sizes]);
        $job->handle();
    }
    DB::rollBack();

    expect($media->refresh()->size_revision)->toBe($originalRevision)
        ->and($media->sizes)->toBe($originalSizes)
        ->and(array_map($disk->get(...), $originalSizes))->toBe($originalBytes)
        ->and($disk->allFiles())->toEqualCanonicalizing($media->files());
});

it('preserves unrelated bytes that occupied a new size key before delayed rollback cleanup', function () {
    $media = mediaWithoutImageBytes();
    $disk = Storage::disk('public');
    $disk->put($media->path, UploadedFile::fake()->image('photo.jpg', 600, 400)->getContent());
    $callbacks = DeferredMediaTransactionCallbacks::install();
    $job = new GenerateImageSizes($media->id);
    DB::beginTransaction();
    config(['sunrice-admin.media.image_sizes' => ['new' => [130, null]]]);
    $job->handle();
    $target = $media->refresh()->sizes['new'];
    DB::rollBack();
    $disk->put($target, 'unrelated bytes');

    $callbacks->flush();

    expect($media->fresh()->sizes)->toBe([])
        ->and($disk->get($target))->toBe('unrelated bytes');
});

it('leaves the newer size generation intact when an earlier rollback runs late', function () {
    $media = mediaWithoutImageBytes();
    $disk = Storage::disk('public');
    $disk->put($media->path, UploadedFile::fake()->image('photo.jpg', 600, 400)->getContent());
    $job = new GenerateImageSizes($media->id);
    $job->handle();
    $callbacks = DeferredMediaTransactionCallbacks::install();

    DB::beginTransaction();
    config(['sunrice-admin.media.image_sizes' => ['thumbnail' => [130, 130, 'crop']]]);
    $job->handle();
    DB::rollBack();

    $callbacks->defer = false;
    config(['sunrice-admin.media.image_sizes' => ['thumbnail' => [160, 160, 'crop']]]);
    $job->handle();
    $current = $media->refresh();
    $latest = $disk->get($current->sizes['thumbnail']);

    $callbacks->flush();

    expect($disk->get($current->sizes['thumbnail']))->toBe($latest)
        ->and($disk->allFiles())->toEqualCanonicalizing($current->files());
});

it('preserves measured dimensions, size revision and bytes across combined rollback', function (string $operation) {
    $media = mediaWithoutImageBytes();
    $disk = Storage::disk('public');
    $disk->put($media->path, UploadedFile::fake()->image('photo.jpg', 600, 400)->getContent());
    $job = new GenerateImageSizes($media->id);
    $job->handle();
    $media->refresh();
    $prior = [$media->sizes, $media->size_revision, $media->size_dimensions];
    $paths = $media->files();
    $before = array_map(fn (string $path) => hash('sha256', $disk->get($path)), $paths);
    expect($prior[1])->not->toBeNull()->and($prior[2]['thumbnail']['width'])->toBe(300);

    DB::beginTransaction();
    try {
        if ($operation === 'regenerate') {
            config(['sunrice-admin.media.image_sizes' => ['thumbnail' => [150, 150, 'crop'], 'different' => [200, null]]]);
            expect($job->handle())->toBeTrue()
                ->and($media->refresh()->size_dimensions['thumbnail']['width'])->toBe(150)
                ->and($media->size_revision)->not->toBe($prior[1]);
        } else {
            app(ReplaceMedia::class)->handle($media, UploadedFile::fake()->image('replacement.'.$operation, 480, 320));
            expect($media->refresh()->size_dimensions)->toBeNull()->and($media->sizes)->toBe([]);
        }
        expect($media->delete())->toBeTrue()->and($media->restore())->toBeTrue();
    } finally {
        DB::rollBack();
    }

    $media->refresh();
    expect([$media->sizes, $media->size_revision, $media->size_dimensions])->toBe($prior)
        ->and($media->trashed())->toBeFalse()
        ->and(array_map(fn (string $path) => hash('sha256', $disk->get($path)), $paths))->toBe($before)
        ->and($disk->allFiles())->toEqualCanonicalizing($paths)
        ->and(Storage::disk('sunrice-test-trash')->allFiles())->toBe([]);
})->with(['regenerate', 'jpg', 'png']);

it('cleans a verified crashed generation before replacing its source extension', function () {
    $media = mediaWithoutImageBytes();
    $public = Storage::disk('public');
    $public->put($media->path, UploadedFile::fake()->image('photo.jpg', 600, 400)->getContent());
    $variant = UploadedFile::fake()->image('thumbnail.jpg', 200, 200)->getContent();
    $key = 'media/photo-thumbnail.jpg';
    $unrelated = 'media/photo-unrelated.jpg';
    $public->put($unrelated, $variant);
    expect(VariantRecovery::prepare($media, $public, [['path' => $key, 'bytes' => $variant]]))->not->toBeNull();
    $public->put($key, $variant);

    app(ReplaceMedia::class)->handle($media, UploadedFile::fake()->image('replacement.png', 300, 320));

    $public->assertMissing($key);
    expect($public->get($unrelated))->toBe($variant)
        ->and(Storage::disk('sunrice-test-trash')->allFiles())->toBe([]);
    $public->assertExists($media->refresh()->files());
});

it('removes a verified crashed generation before moving its source into the trash', function () {
    $media = mediaWithoutImageBytes();
    $public = Storage::disk('public');
    $original = UploadedFile::fake()->image('photo.jpg', 600, 400)->getContent();
    $public->put($media->path, $original);
    $key = 'media/photo-thumbnail.jpg';
    $variant = UploadedFile::fake()->image('thumbnail.jpg', 200, 200)->getContent();
    VariantRecovery::prepare($media, $public, [['path' => $key, 'bytes' => $variant]]);
    $public->put($key, $variant);

    expect($media->delete())->toBeTrue();
    $public->assertMissing([$media->path, $key]);
    expect(Storage::disk('sunrice-test-trash')->allFiles())->toBe(['sunrice-media-trash-records/'.$media->id.'/'.$media->path]);

    expect($media->restore())->toBeTrue()->and($public->get($media->path))->toBe($original);
    $public->assertMissing($key);
});

it('keeps a reclaimed or modified variant during interrupted generation cleanup', function (bool $reclaimed) {
    $media = mediaWithoutImageBytes();
    $public = Storage::disk('public');
    $key = 'media/photo-thumbnail.jpg';
    VariantRecovery::prepare($media, $public, [['path' => $key, 'bytes' => 'planned bytes']]);
    $bytes = $reclaimed ? 'planned bytes' : 'unrelated live bytes';
    $public->put($key, $bytes);
    if ($reclaimed) {
        $media->forceFill(['sizes' => ['thumbnail' => $key]])->save();
    }

    $recover = fn () => DB::transaction(function () use ($media): void {
        VariantRecovery::recover(MediaFileWrite::lock($media));
    });
    if ($reclaimed) {
        $recover();
        expect(Storage::disk('sunrice-test-trash')->allFiles())->toBe([]);
    } else {
        expect($recover)->toThrow(RuntimeException::class, 'no longer matches the intent')
            ->and(Storage::disk('sunrice-test-trash')->allFiles())->toHaveCount(1);
    }

    expect($public->get($key))->toBe($bytes);
})->with(['same bytes now published by a newer generation' => true, 'different unrelated bytes' => false]);

it('keeps exact matching objects on a rebound alias until an interrupted intent is verified', function () {
    $media = mediaWithoutImageBytes();
    $old = Storage::disk('public');
    $key = 'media/photo-thumbnail.jpg';
    VariantRecovery::prepare($media, $old, [['path' => $key, 'bytes' => 'exact planned bytes']]);
    $old->put($key, 'exact planned bytes');

    $rebound = Storage::fake('rebound');
    $rebound->put($key, 'exact planned bytes');
    Storage::set('public', $rebound);

    expect(fn () => DB::transaction(fn () => VariantRecovery::recover(MediaFileWrite::lock($media))))
        ->toThrow(RuntimeException::class, 'The storage binding changed')
        ->and($old->get($key))->toBe('exact planned bytes')
        ->and($rebound->get($key))->toBe('exact planned bytes')
        ->and(Storage::disk('sunrice-test-trash')->allFiles())->toHaveCount(1);
});

it('protects a matching variant claimed through a second alias for the same root', function () {
    $media = mediaWithoutImageBytes();
    $disk = Storage::disk('public');
    config(['filesystems.disks.same_root' => $disk->getConfig()]);
    $key = 'media/photo-thumbnail.jpg';
    VariantRecovery::prepare($media, $disk, [['path' => $key, 'bytes' => 'exact planned bytes']]);
    $disk->put($key, 'exact planned bytes');
    Media::query()->create([
        'disk' => 'same_root', 'path' => $key, 'filename' => 'photo-thumbnail.jpg', 'mime_type' => 'image/jpeg', 'size' => 19,
    ]);

    DB::transaction(fn () => VariantRecovery::recover(MediaFileWrite::lock($media)));
    expect($disk->get($key))->toBe('exact planned bytes')
        ->and(Storage::disk('sunrice-test-trash')->allFiles())->toBe([]);
});

it('keeps an interrupted variant intent while its local storage root is unavailable', function () {
    $media = mediaWithoutImageBytes();
    $disk = Storage::disk('public');
    $key = 'media/photo-thumbnail.jpg';
    VariantRecovery::prepare($media, $disk, [['path' => $key, 'bytes' => 'exact planned bytes']]);
    $disk->put($key, 'exact planned bytes');
    $root = $disk->path('');
    $offline = rtrim($root, DIRECTORY_SEPARATOR).'-offline';
    rename($root, $offline);

    try {
        expect(fn () => DB::transaction(fn () => VariantRecovery::recover(MediaFileWrite::lock($media))))
            ->toThrow(RuntimeException::class, 'The storage root is unavailable')
            ->and(Storage::disk('sunrice-test-trash')->allFiles())->toHaveCount(1);
    } finally {
        rename($offline, $root);
    }

    DB::transaction(fn () => VariantRecovery::recover(MediaFileWrite::lock($media)));
    $disk->assertMissing($key);
    expect(Storage::disk('sunrice-test-trash')->allFiles())->toBe([]);
});

it('recovers a later interrupted write to a path introduced in the same transaction', function (bool $changedOutside) {
    $database = tempnam(sys_get_temp_dir(), 'sunrice-variant-restart-');
    expect($database)->toBeString();
    $writer = 'variant_writer_fixture';
    $restart = 'variant_restart_fixture';
    $settings = ['driver' => 'sqlite', 'database' => $database, 'prefix' => '', 'foreign_key_constraints' => true];
    config(["database.connections.{$writer}" => $settings, "database.connections.{$restart}" => $settings]);

    try {
        $media = DB::usingConnection($writer, function (): Media {
            Schema::clearResolvedInstance('db.schema');
            $migrations = dirname(__DIR__, 2).'/packages/admin/database/migrations/';
            (require $migrations.'2026_01_01_000003_create_sunrice_media_tables.php')->up();
            (require $migrations.'2026_01_01_000012_add_sunrice_media_size_revision.php')->up();
            (require $migrations.'2026_01_01_000013_record_sunrice_image_size_dimensions.php')->up();

            return mediaWithoutImageBytes()->setConnection(DB::getDefaultConnection());
        });
        Schema::clearResolvedInstance('db.schema');

        $disk = Storage::disk('public');
        $private = Storage::disk('sunrice-test-trash');
        $key = 'media/photo-thumbnail.jpg';
        $first = VariantRecovery::prepare($media, $disk, [['path' => $key, 'bytes' => 'first generation']]);
        expect($first)->not->toBeNull();
        VariantRecovery::track($media, $first);
        $disk->put($key, 'first generation');

        $pending = (clone $media)->forceFill(['sizes' => ['thumbnail' => $key]]);
        $second = VariantRecovery::prepare($pending, $disk, [['path' => $key, 'bytes' => 'second generation']]);
        expect($second)->not->toBeNull();
        $disk->put($key, $changedOutside ? 'unrelated bytes' : 'second generation');

        // The new connection sees committed rows and manifests, with no in-memory registrations.
        $restartedMedia = (clone $media)->setConnection($restart);
        $recover = fn () => DB::connection($restart)->transaction(fn () => VariantRecovery::recover(MediaFileWrite::lock($restartedMedia)));
        if ($changedOutside) {
            expect($recover)->toThrow(RuntimeException::class, 'no longer matches')
                ->and($disk->get($key))->toBe('unrelated bytes')
                ->and($private->allFiles())->toHaveCount(2);
        } else {
            $recover();
            $disk->assertMissing($key);
            expect($private->allFiles())->toBe([]);
        }
    } finally {
        Schema::clearResolvedInstance('db.schema');
        DB::purge($restart);
        DB::purge($writer);
        unlink($database);
    }
})->with(['later owned bytes' => false, 'unrelated bytes' => true]);
