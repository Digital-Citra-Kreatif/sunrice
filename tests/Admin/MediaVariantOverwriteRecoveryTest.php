<?php

declare(strict_types=1);

use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Sunrice\Admin\Actions\Media\UploadMedia;
use Sunrice\Admin\Media\Jobs\GenerateImageSizes;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Media\MediaFileWrite;
use Sunrice\Admin\Media\MediaSizeWriteFailed;
use Sunrice\Admin\Media\VariantOverwriteRecovery;
use Sunrice\Admin\Media\VariantRecovery;

it('recovers interrupted overwrites and stale removals while preserving newer or unknown bytes', function (string $state) {
    $disk = Storage::fake('public');
    $private = Storage::disk('sunrice-test-trash');
    $thumbnail = 'media/photo-thumbnail.jpg';
    $medium = 'media/photo-medium.jpg';
    $firstRevision = Str::uuid()->toString();
    $secondRevision = Str::uuid()->toString();
    $media = Media::query()->create([
        'disk' => 'public', 'path' => 'media/photo.jpg', 'filename' => 'photo.jpg',
        'mime_type' => 'image/jpeg', 'width' => 600, 'height' => 400, 'size' => 100,
        'sizes' => ['thumbnail' => $thumbnail, 'medium' => $medium],
        'size_dimensions' => ['thumbnail' => ['path' => $thumbnail, 'width' => 300, 'height' => 300, 'crop' => true]],
    ]);
    $disk->put($media->path, 'original');
    $disk->put($thumbnail, 'published thumbnail');
    $disk->put($medium, 'published medium');

    $first = VariantOverwriteRecovery::prepare($media, $disk, $firstRevision, [
        ['path' => $thumbnail, 'crop' => true, 'bytes' => 'first thumbnail'],
    ], [$medium]);
    expect($first)->not->toBeNull();
    foreach ($first['snapshots'] as $path => $snapshot) {
        MediaFileWrite::copy($disk, $path, $private, $snapshot['path'], $snapshot['checksum']);
    }
    $disk->put($thumbnail, 'first thumbnail');
    $disk->delete($medium);

    $next = (clone $media)->forceFill(['size_revision' => $firstRevision, 'sizes' => ['thumbnail' => $thumbnail]]);
    $second = VariantOverwriteRecovery::prepare($next, $disk, $secondRevision, [
        ['path' => $thumbnail, 'crop' => true, 'bytes' => 'second thumbnail'],
    ], []);
    expect($second)->not->toBeNull();
    $snapshot = $second['snapshots'][$thumbnail];
    MediaFileWrite::copy($disk, $thumbnail, $private, $snapshot['path'], $snapshot['checksum']);
    $disk->put($thumbnail, 'second thumbnail');

    if ($state === 'committed') {
        $media->forceFill(['size_revision' => $secondRevision, 'sizes' => ['thumbnail' => $thumbnail]])->saveQuietly();
    } elseif ($state === 'newer') {
        $media->forceFill(['version' => $media->version + 1])->saveQuietly();
        $disk->put($thumbnail, 'newer thumbnail');
    } elseif ($state === 'claimed elsewhere') {
        config(['filesystems.disks.same_root' => $disk->getConfig()]);
        Media::query()->create([
            'disk' => 'same_root', 'path' => $thumbnail, 'filename' => 'photo-thumbnail.jpg',
            'mime_type' => 'image/jpeg', 'size' => 100,
        ]);
    } elseif ($state === 'unknown') {
        $disk->put($thumbnail, 'unrelated thumbnail');
    }

    $recover = fn () => DB::transaction(fn () => VariantRecovery::recover(MediaFileWrite::lock($media)));
    if ($state === 'claimed elsewhere') {
        expect($recover)->toThrow(RuntimeException::class, 'Another media record claims')
            ->and($disk->get($thumbnail))->toBe('second thumbnail')
            ->and($private->allFiles())->toHaveCount(5);

        return;
    }
    if ($state === 'unknown') {
        expect($recover)->toThrow(RuntimeException::class, 'no longer matches')
            ->and($disk->get($thumbnail))->toBe('unrelated thumbnail')
            ->and($private->allFiles())->toHaveCount(5);

        return;
    }

    $recover();
    $recover();
    expect($disk->get($media->path))->toBe('original')
        ->and($private->allFiles())->toBe([]);
    if ($state === 'uncommitted') {
        expect($disk->get($thumbnail))->toBe('published thumbnail')
            ->and($disk->get($medium))->toBe('published medium')
            ->and($media->refresh()->size_dimensions['thumbnail']['width'])->toBe(300);
    } else {
        $disk->assertMissing($medium);
        expect($disk->get($thumbnail))->toBe($state === 'newer' ? 'newer thumbnail' : 'second thumbnail');
    }
})->with(['uncommitted', 'committed', 'newer', 'unknown', 'claimed elsewhere']);

it('recovers an overwrite interrupted while a second job was decoding the original', function () {
    config([
        'sunrice-admin.media.queue' => false,
        'sunrice-admin.media.image_sizes' => ['thumbnail' => [300, 300, 'crop']],
    ]);
    $disk = Storage::fake('public');
    $private = Storage::disk('sunrice-test-trash');
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 800, 600));
    $thumbnail = $media->sizes['thumbnail'];
    $published = MediaFileWrite::checksum($disk, $thumbnail);
    $publishedRevision = $media->size_revision;
    $interrupted = UploadedFile::fake()->image('first.jpg', 110, 110)->getContent();
    $beforeSecondWrite = null;

    $fixture = Mockery::mock(FilesystemAdapter::class, [$disk->getDriver(), $disk->getAdapter(), $disk->getConfig()])->makePartial();
    $fixture->shouldReceive('get')->with($media->path)->once()->andReturnUsing(function () use ($media, $disk, $private, $thumbnail, $interrupted) {
        // Job A acquires the lock after job B's first recovery pass. Its files
        // survive process loss, but its new DB revision never becomes visible.
        DB::transaction(function () use ($media, $disk, $private, $thumbnail, $interrupted): void {
            $current = MediaFileWrite::lock($media);
            $plan = VariantOverwriteRecovery::prepare($current, $disk, Str::uuid()->toString(), [
                'thumbnail' => ['path' => $thumbnail, 'bytes' => $interrupted],
            ], []);
            $snapshot = $plan['snapshots'][$thumbnail];
            MediaFileWrite::copy($disk, $thumbnail, $private, $snapshot['path'], $snapshot['checksum']);
            $disk->put($thumbnail, $interrupted);
        });

        return $disk->get($media->path);
    });
    $fixture->shouldReceive('put')->with($thumbnail, Mockery::type('string'))->once()->andReturnUsing(function () use ($disk, $thumbnail, &$beforeSecondWrite): bool {
        $beforeSecondWrite = MediaFileWrite::checksum($disk, $thumbnail);

        return false;
    });
    Storage::set('public', $fixture);
    config(['sunrice-admin.media.image_sizes' => ['thumbnail' => [170, 170, 'crop']]]);

    $job = new GenerateImageSizes($media->id);
    expect($job->handle(...))->toThrow(MediaSizeWriteFailed::class)
        ->and($beforeSecondWrite)->toBe($published)
        ->and(MediaFileWrite::checksum($disk, $thumbnail))->toBe($published)
        ->and($media->refresh()->size_revision)->toBe($publishedRevision)
        ->and($private->allFiles())->toBe([]);

    Storage::set('public', $disk);
    expect($job->handle())->toBeTrue()
        ->and($media->refresh()->size_dimensions['thumbnail']['width'])->toBe(170)
        ->and($private->allFiles())->toBe([]);
});

it('recovers a published variant removed and reintroduced before the caller committed', function (bool $modified, bool $emptyGeneration) {
    $database = tempnam(sys_get_temp_dir(), 'sunrice-variant-reintroduction-');
    expect($database)->toBeString();
    $writer = 'variant_reintroduction_writer';
    $restart = 'variant_reintroduction_restart';
    $settings = ['driver' => 'sqlite', 'database' => $database, 'prefix' => '', 'foreign_key_constraints' => true];
    config(["database.connections.{$writer}" => $settings, "database.connections.{$restart}" => $settings]);

    $disk = Storage::fake('public');
    $private = Storage::disk('sunrice-test-trash');
    $thumbnail = 'media/photo-thumbnail.jpg';
    $revision = Str::uuid()->toString();
    $original = UploadedFile::fake()->image('photo.jpg', 800, 600);
    $published = UploadedFile::fake()->image('photo.jpg', 300, 300)->getContent();
    $dimensions = ['thumbnail' => ['path' => $thumbnail, 'width' => 300, 'height' => 300, 'crop' => true]];

    try {
        $media = DB::usingConnection($writer, function () use ($thumbnail, $revision, $dimensions, $original): Media {
            Schema::clearResolvedInstance('db.schema');
            $migrations = dirname(__DIR__, 2).'/packages/admin/database/migrations/';
            (require $migrations.'2026_01_01_000003_create_sunrice_media_tables.php')->up();
            (require $migrations.'2026_01_01_000012_add_sunrice_media_size_revision.php')->up();
            (require $migrations.'2026_01_01_000013_record_sunrice_image_size_dimensions.php')->up();
            (require $migrations.'2026_01_01_000014_record_sunrice_webp_sizes.php')->up();

            return Media::query()->create([
                'disk' => 'public', 'path' => 'media/photo.jpg', 'filename' => 'photo.jpg',
                'mime_type' => 'image/jpeg', 'width' => 800, 'height' => 600, 'size' => $original->getSize(),
                'sizes' => ['thumbnail' => $thumbnail], 'size_dimensions' => $dimensions, 'size_revision' => $revision,
            ]);
        });
        Schema::clearResolvedInstance('db.schema');
        $disk->put($media->path, $original->getContent());
        $disk->put($thumbnail, $published);

        DB::usingConnection($writer, function () use ($media, $disk, $thumbnail, $emptyGeneration): void {
            $connection = DB::connection();
            $connection->setTransactionManager(new DatabaseTransactionsManager);
            $connection->beginTransaction();

            try {
                $job = new GenerateImageSizes($media->id);
                config(['sunrice-admin.media.image_sizes' => []]);
                expect($job->handle())->toBeFalse();
                $disk->assertMissing($thumbnail);
                if ($emptyGeneration) {
                    expect($job->handle())->toBeFalse();
                }
                config(['sunrice-admin.media.image_sizes' => ['thumbnail' => [110, 110, 'crop']]]);
                expect($job->handle())->toBeTrue()
                    ->and($media->refresh()->size_dimensions['thumbnail']['width'])->toBe(110);
            } finally {
                // A dead worker loses the DB transaction and cannot run Laravel callbacks.
                $connection->getPdo()->rollBack();
            }
        });

        $media->setConnection($restart)->refresh();
        expect($media->size_revision)->toBe($revision)
            ->and($media->size_dimensions)->toBe($dimensions)
            ->and($disk->get($thumbnail))->not->toBe($published);

        $recover = fn () => DB::connection($restart)->transaction(fn () => VariantRecovery::recover(MediaFileWrite::lock($media)));
        if ($modified) {
            $disk->put($thumbnail, 'unowned bytes');
            $evidence = $private->allFiles();
            expect($recover)->toThrow(RuntimeException::class, 'no longer matches')
                ->and($disk->get($thumbnail))->toBe('unowned bytes')
                ->and($private->allFiles())->toBe($evidence);

            return;
        }

        $recover();
        $recover();
        expect($disk->get($thumbnail))->toBe($published)
            ->and($private->allFiles())->toBe([])
            ->and($media->refresh()->size_dimensions)->toBe($dimensions);
    } finally {
        Schema::clearResolvedInstance('db.schema');
        DB::purge($restart);
        DB::purge($writer);
        unlink($database);
    }
})->with([
    'reintroduced immediately' => [false, false],
    'reintroduced after an empty generation' => [false, true],
    'changed outside the job' => [true, false],
]);
