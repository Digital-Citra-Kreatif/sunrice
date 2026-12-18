<?php

declare(strict_types=1);

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Sunrice\Admin\Actions\Media\DeleteMedia;
use Sunrice\Admin\Actions\Media\OptimizeImage;
use Sunrice\Admin\Actions\Media\ReplaceMedia;
use Sunrice\Admin\Actions\Media\RestoreOriginalImage;
use Sunrice\Admin\Actions\Media\TrashMedia;
use Sunrice\Admin\Actions\Media\UploadMedia;
use Sunrice\Admin\Media\Jobs\GenerateImageSizes;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Media\MediaConfig;
use Sunrice\Admin\Media\MediaFilesNotMoved;
use Sunrice\Admin\Media\MediaUsages;
use Sunrice\Admin\Panel;
use Sunrice\Tests\Admin\Fixtures\DeferredMediaTransactionCallbacks;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    config(['sunrice-admin.media.trash_disk' => 'local']); // the default (tests/Pest.php fakes another)
    usePanel();
});

/** An uploaded image with its sizes (thumbnail, medium, large). */
function trashable(string $name = 'report.jpg'): Media
{
    return app(UploadMedia::class)->handle(UploadedFile::fake()->image($name, 2000, 1200));
}

/** @return list<string> where its files are kept in the trash */
function inTrash(Media $media): array
{
    return array_map(fn (string $path) => "sunrice-media-trash-records/{$media->id}/{$path}", $media->files());
}

it('takes a trashed file and all its sizes offline, and restores every one to its path', function () {
    $media = trashable();
    $files = $media->files();
    expect($files)->toHaveCount(4);
    $contents = array_map(fn (string $path) => Storage::disk('public')->get($path), $files);

    app(TrashMedia::class)->handle($media);
    Storage::disk('public')->assertMissing($files);
    Storage::disk('local')->assertExists(inTrash($media));

    app(TrashMedia::class)->restore(Media::onlyTrashed()->findOrFail($media->id));
    Storage::disk('public')->assertExists($files);
    expect(array_map(fn (string $path) => Storage::disk('public')->get($path), $files))->toBe($contents)
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and($media->fresh()?->url('medium'))->toBe($media->url('medium')); // the same links
});

it('rolls file moves back when a caller rolls back a trash or restore', function (string $direction) {
    $media = trashable();
    $files = $media->files();
    $public = Storage::disk('public');
    $private = Storage::disk('local');
    $contents = array_map($public->get(...), $files);
    $trashPaths = inTrash($media);
    if ($direction === 'legacy restore') {
        $trashPaths = array_map(fn (string $path): string => "sunrice-media-trash/{$path}", $files);
        foreach ($trashPaths as $index => $trashPath) {
            $private->put($trashPath, $contents[$index]);
        }
        $public->delete($files);
        $media->forceFill(['deleted_at' => now()])->save();
    } elseif ($direction === 'restore') {
        $media->delete();
    }

    DB::beginTransaction();
    if ($direction === 'trash') {
        $media->delete();
        $public->assertMissing($files);
        $private->assertExists($trashPaths);
    } else {
        $media->restore();
        $private->assertMissing($trashPaths);
        expect(array_map($public->get(...), $files))->toBe($contents);
    }
    DB::rollBack();

    expect($media->fresh()->trashed())->toBe($direction !== 'trash');
    if ($direction === 'trash') {
        expect(array_map($public->get(...), $files))->toBe($contents);
        $private->assertMissing($trashPaths);
    } else {
        $public->assertMissing($files);
        expect(array_map($private->get(...), $trashPaths))->toBe($contents);
        expect($media->restore())->toBeTrue()
            ->and($media->fresh()->trashed())->toBeFalse()
            ->and(array_map($public->get(...), $files))->toBe($contents);
    }
})->with(['trash', 'restore', 'legacy restore']);

it('keeps every file offline when model restore is vetoed', function () {
    $media = trashable();
    $media->delete();
    $private = Storage::disk('local');
    $trashPaths = inTrash($media);
    $contents = array_map($private->get(...), $trashPaths);
    Media::restoring(fn (): false => false);

    expect($media->restore())->toBeFalse()
        ->and($media->fresh()->trashed())->toBeTrue()
        ->and(array_map($private->get(...), $trashPaths))->toBe($contents);
    Storage::disk('public')->assertMissing($media->files());
});

it('reverses two trash moves and a restore when the enclosing transaction rolls back', function () {
    $media = trashable();
    $public = Storage::disk('public');
    $private = Storage::disk('local');
    $contents = array_map($public->get(...), $media->files());

    DB::beginTransaction();
    expect($media->delete())->toBeTrue()
        ->and($media->restore())->toBeTrue()
        ->and($media->delete())->toBeTrue();
    DB::rollBack();

    expect($media->fresh()->trashed())->toBeFalse()
        ->and(array_map($public->get(...), $media->files()))->toBe($contents)
        ->and($private->allFiles())->toBe([]);
});

it('keeps the newer replacement when trash rollback cleanup is delayed', function () {
    $media = trashable();
    $public = Storage::disk('public');
    $callbacks = DeferredMediaTransactionCallbacks::install();

    DB::beginTransaction();
    expect($media->delete())->toBeTrue();
    DB::rollBack();
    $public->assertMissing($media->files());
    expect($media->fresh()->trashed())->toBeFalse();

    $callbacks->defer = false;
    $file = UploadedFile::fake()->image('new.jpg', 420, 400);
    app(ReplaceMedia::class)->handle($media->fresh(), $file);
    $media->refresh();
    $replacement = array_map($public->get(...), $media->files());

    $callbacks->flush();

    expect($media->fresh()->version)->toBe(2)
        ->and($public->get($media->path))->toBe($file->getContent())
        ->and(array_map($public->get(...), $media->files()))->toBe($replacement);
});

it('unwinds replacing then trashing media in one caller rollback', function (string $extension) {
    $media = trashable();
    $public = Storage::disk('public');
    $private = Storage::disk('local');
    $files = $media->files();
    $contents = array_map($public->get(...), $files);

    DB::beginTransaction();
    app(ReplaceMedia::class)->handle($media, UploadedFile::fake()->image("second.{$extension}", 410, 420));
    $media->refresh()->delete();
    DB::rollBack();

    expect($media->fresh()->trashed())->toBeFalse()
        ->and(array_map($public->get(...), $files))->toBe($contents)
        ->and($public->allFiles())->toEqualCanonicalizing($files)
        ->and($private->allFiles())->toBe([]);
})->with(['jpg', 'png']);

it('restores live bytes on rollback if the caller bumped the version before trash', function () {
    $media = trashable();
    $public = Storage::disk('public');
    $private = Storage::disk('local');
    $contents = array_map($public->get(...), $media->files());

    DB::beginTransaction();
    $media->increment('version');
    $media->delete();
    DB::rollBack();

    expect($media->fresh()->version)->toBe(1)
        ->and($media->fresh()->trashed())->toBeFalse()
        ->and(array_map($public->get(...), $media->files()))->toBe($contents)
        ->and($private->allFiles())->toBe([]);
});

it('moves the original back on rollback after variant metadata changes in the same transaction', function () {
    $media = trashable();
    $public = Storage::disk('public');
    $private = Storage::disk('local');
    $files = $media->files();
    $expected = array_map($public->get(...), $files);

    DB::beginTransaction();
    $media->forceFill(['sizes' => []])->save();
    $media->delete();
    DB::rollBack();

    expect($media->fresh()->files())->toEqualCanonicalizing($files)
        ->and(array_map($public->get(...), $files))->toBe($expected)
        ->and($private->allFiles())->toBe([]);
});

it('unwinds restoring then replacing media in one caller rollback', function (string $extension) {
    $media = trashable();
    $public = Storage::disk('public');
    $private = Storage::disk('local');
    $paths = inTrash($media);
    $media->delete();
    $contents = array_map($private->get(...), $paths);

    DB::beginTransaction();
    expect($media->restore())->toBeTrue();
    app(ReplaceMedia::class)->handle($media, UploadedFile::fake()->image("new.{$extension}", 420, 410));
    DB::rollBack();

    expect($media->fresh()->trashed())->toBeTrue()
        ->and(array_map($private->get(...), $paths))->toBe($contents)
        ->and($private->allFiles())->toEqualCanonicalizing($paths)
        ->and($public->allFiles())->toBe([]);
})->with(['jpg', 'png']);

it('recovers the exact prior private bytes after restore, replacement and re-trash roll back', function (bool $changedPrivateKey) {
    $media = trashable();
    $public = Storage::disk('public');
    $private = Storage::disk('local');
    $files = $media->files();
    $paths = inTrash($media);
    $media->delete();
    $before = array_map($private->get(...), $paths);
    $unrelatedKey = 'sunrice-media-trash-records/99/unrelated.jpg';
    $private->put($unrelatedKey, 'another media record');

    DB::beginTransaction();
    expect($media->restore())->toBeTrue();
    app(ReplaceMedia::class)->handle($media, UploadedFile::fake()->image('new.jpg', 420, 410));
    expect($media->refresh()->delete())->toBeTrue();
    if ($changedPrivateKey) {
        $private->put($paths[0], 'unrelated object at the former trash key');
    }
    DB::rollBack();

    expect($media->fresh()->trashed())->toBeTrue()
        ->and($public->allFiles())->toBe([])
        ->and($private->get($unrelatedKey))->toBe('another media record');
    if ($changedPrivateKey) {
        $snapshots = $private->allFiles('sunrice-media-trash/restore-transactions');
        expect($private->get($paths[0]))->toBe('unrelated object at the former trash key')
            ->and($snapshots)->toHaveCount(1)
            ->and($private->get($snapshots[0]))->toBe($before[0]);
    } else {
        expect(array_map($private->get(...), $paths))->toBe($before)
            ->and($private->allFiles())->toEqualCanonicalizing([...$paths, $unrelatedKey])
            ->and($media->fresh()->restore())->toBeTrue()
            ->and(array_map($public->get(...), $files))->toBe($before)
            ->and($private->allFiles())->toBe([$unrelatedKey]);
    }
})->with(['owned re-trash copy' => false, 'unrelated replacement at its private key' => true]);

it('unwinds image writes when a restored listener throws', function (string $action, bool $changeLive) {
    config(['sunrice-admin.media.optimize.backup_disk' => 'public']);
    $media = trashable();
    $public = Storage::disk('public');
    $private = Storage::disk('local');
    [$backupDisk, $backupPath] = OptimizeImage::backupLocation($media);
    if ($action === 'restore original') {
        app(OptimizeImage::class)->handle($media, 700, 700, 75);
    }
    $backup = $backupDisk->get($backupPath);
    $files = $media->files();
    $expected = array_map($public->get(...), $files);
    $trashedVersion = $media->version;
    $media->delete();

    Media::restored(function (Media $restored) use ($action, $changeLive, $public): never {
        if ($action === 'optimize') {
            expect(app(OptimizeImage::class)->handle($restored, 320, 320, 75)['status'])->toBe('optimized');
        } else {
            expect(app(RestoreOriginalImage::class)->handle($restored))->toBeTrue();
        }
        if ($changeLive) {
            $public->put($restored->path, 'unrelated new live object');
        }

        throw new RuntimeException('The restored listener rejected the transaction.');
    });

    expect(fn () => $media->restore())->toThrow(RuntimeException::class, 'The restored listener rejected the transaction.')
        ->and($media->fresh()->trashed())->toBeTrue()
        ->and($media->fresh()->version)->toBe($trashedVersion)
        ->and(array_map($private->get(...), inTrash($media)))->toBe($expected)
        ->and($private->allFiles())->toEqualCanonicalizing(inTrash($media))
        ->and($backupDisk->get($backupPath))->toBe($backup);
    if ($changeLive) {
        expect($public->get($media->path))->toBe('unrelated new live object');
        $public->assertMissing(array_values($media->sizes));
    } else {
        $public->assertMissing($files);
    }
})->with([
    'optimization with a new backup' => ['optimize', false],
    'restoring an existing original backup' => ['restore original', false],
    'an unrelated live object following optimization' => ['optimize', true],
    'an unrelated live object following backup restore' => ['restore original', true],
]);

it('takes regenerated variants offline when a restore rolls back', function (string $scenario) {
    config(['sunrice-admin.media.queue' => false]);
    $media = trashable();
    $public = Storage::disk('public');
    $private = Storage::disk('local');
    $files = $media->files();
    $before = array_map($public->get(...), $files);
    $state = [$media->sizes, $media->size_revision, $media->size_dimensions];
    $thumbnail = $media->sizes['thumbnail'];
    $oldThumbnail = $public->get($thumbnail);
    $media->delete();
    $archived = inTrash($media);

    DB::beginTransaction();
    try {
        expect($media->restore())->toBeTrue();
        config(['sunrice-admin.media.image_sizes' => ['thumbnail' => [150, 150, 'crop'], 'medium' => [600, null], 'large' => [1300, null]]]);
        GenerateImageSizes::for($media);
        expect($media->refresh()->size_dimensions['thumbnail']['width'])->toBe(150)
            ->and($media->sizes['thumbnail'])->toBe($thumbnail)
            ->and($public->get($thumbnail))->not->toBe($oldThumbnail);
        if ($scenario === 'two generations') {
            config(['sunrice-admin.media.image_sizes' => ['thumbnail' => [88, 88, 'crop'], 'extra' => [500, null]]]);
            GenerateImageSizes::for($media);
            expect($media->refresh()->size_dimensions['thumbnail']['width'])->toBe(88);
        } elseif ($scenario === 'unrelated public bytes') {
            $public->put($thumbnail, 'changed independently after regeneration');
        }
    } finally {
        DB::rollBack();
    }

    $media->refresh();
    expect($media->trashed())->toBeTrue()
        ->and([$media->sizes, $media->size_revision, $media->size_dimensions])->toBe($state)
        ->and(array_map($private->get(...), $archived))->toBe($before);
    if ($scenario === 'unrelated public bytes') {
        expect($public->allFiles())->toBe([$thumbnail])
            ->and($public->get($thumbnail))->toBe('changed independently after regeneration');
        expect(fn () => $media->restore())->toThrow(MediaFilesNotMoved::class);
        $public->delete($thumbnail);
    } else {
        expect($public->allFiles())->toBe([]);
    }
    expect($media->restore())->toBeTrue()
        ->and(array_map($public->get(...), $files))->toBe($before)
        ->and($private->allFiles())->toBe([]);
})->with(['one generation', 'two generations', 'unrelated public bytes']);

it('retains the first original backup when a restored listener replaces its optimized image', function (bool $unrelatedBackup) {
    config(['sunrice-admin.media.optimize.backup_disk' => 'local']);
    $media = trashable();
    $public = Storage::disk('public');
    $private = Storage::disk('local');
    $unoptimized = $public->get($media->path);
    app(OptimizeImage::class)->handle($media, 800, 800, 75);
    $optimized = $public->get($media->path);
    [$backupDisk, $backupPath] = OptimizeImage::backupLocation($media);
    expect($backupDisk->get($backupPath))->toBe($unoptimized);
    $media->delete();
    $reject = true;
    Media::restored(function (Media $restored) use (&$reject, $backupDisk, $backupPath, $unrelatedBackup): void {
        if ($reject) {
            app(ReplaceMedia::class)->handle($restored, UploadedFile::fake()->image('replacement.jpg', 360, 240));
            if ($unrelatedBackup) {
                $backupDisk->put($backupPath, 'a different object at the backup key');
            }
            throw new RuntimeException('The restored listener failed after replacement.');
        }
    });

    expect(fn () => $media->restore())->toThrow(RuntimeException::class, 'The restored listener failed after replacement.')
        ->and($media->fresh()->trashed())->toBeTrue()
        ->and($private->get(inTrash($media)[0]))->toBe($optimized);
    $public->assertMissing($media->files());
    if ($unrelatedBackup) {
        expect($backupDisk->get($backupPath))->toBe('a different object at the backup key');
        $saved = $private->allFiles('sunrice-media-trash/replacement-backups');
        expect($saved)->toHaveCount(1)
            ->and($private->get($saved[0]))->toBe($unoptimized);
    } else {
        expect($backupDisk->get($backupPath))->toBe($unoptimized);
        $reject = false;
        expect($media->restore())->toBeTrue()
            ->and($public->get($media->path))->toBe($optimized)
            ->and(app(RestoreOriginalImage::class)->handle($media))->toBeTrue()
            ->and($public->get($media->path))->toBe($unoptimized);
        $backupDisk->assertMissing($backupPath);
    }
})->with(['original backup key missing' => false, 'unrelated bytes at the backup key' => true]);

it('settles replacement and optimizer backup writes together when the restored listener throws', function (string $mode) {
    config(['sunrice-admin.media.optimize.backup_disk' => 'local']);
    $media = trashable();
    $disk = Storage::disk('public');
    $private = Storage::disk('local');
    $original = $disk->get($media->path);
    $optimizer = app(OptimizeImage::class);
    $hasPriorBackup = $mode !== 'new backup then replace';
    if ($hasPriorBackup) {
        $optimizer->handle($media, 800, 800, 75);
    }
    $optimized = $disk->get($media->path);
    [$backupDisk, $backupPath] = $optimizer->backupLocation($media);
    $media->delete();
    $replacement = $mode === 'same backup bytes'
        ? UploadedFile::fake()->createWithContent('replacement.jpg', $original)
        : UploadedFile::fake()->image('replacement.jpg', 620, 560);
    $reject = true;
    Media::restored(function (Media $restored) use (&$reject, $mode, $replacement, $optimizer, $backupDisk, $backupPath): void {
        if ($reject) {
            if (str_ends_with($mode, 'then replace')) {
                expect($optimizer->handle($restored, 320, 320, 75)['status'])->toBe('optimized');
                app(ReplaceMedia::class)->handle($restored, $replacement);

                throw new RuntimeException('A listener rejected the combined write.');
            }
            app(ReplaceMedia::class)->handle($restored, $replacement);
            expect($optimizer->handle($restored, 320, 320, 75)['status'])->toBe('optimized')
                ->and($backupDisk->get($backupPath))->toBe($replacement->getContent());
            if ($mode === 'unrelated backup bytes') {
                $backupDisk->put($backupPath, 'unrelated backup replacement');
            }
            throw new RuntimeException('A listener rejected the combined write.');
        }
    });

    expect(fn () => $media->restore())->toThrow(RuntimeException::class, 'A listener rejected the combined write.')
        ->and($media->fresh()->trashed())->toBeTrue()
        ->and($private->get(inTrash($media)[0]))->toBe($optimized);
    $disk->assertMissing($media->files());
    if ($mode === 'unrelated backup bytes') {
        $saved = $private->allFiles('sunrice-media-trash/replacement-backups');
        expect($backupDisk->get($backupPath))->toBe('unrelated backup replacement')
            ->and($saved)->toHaveCount(1)
            ->and($private->get($saved[0]))->toBe($original);
    } elseif ($hasPriorBackup) {
        expect($backupDisk->get($backupPath))->toBe($original)
            ->and($private->allFiles('sunrice-media-trash/replacement-backups'))->toBe([]);
        $reject = false;
        expect($media->restore())->toBeTrue()
            ->and($disk->get($media->path))->toBe($optimized)
            ->and(app(RestoreOriginalImage::class)->handle($media))->toBeTrue()
            ->and($disk->get($media->path))->toBe($original);
    } else {
        expect($backupDisk->get($backupPath))->toBeNull()
            ->and($private->allFiles('sunrice-media-trash/replacement-backups'))->toBe([]);
        $reject = false;
        expect($media->restore())->toBeTrue()
            ->and($disk->get($media->path))->toBe($original)
            ->and(app(RestoreOriginalImage::class)->handle($media))->toBeFalse();
    }
})->with(['different backup bytes', 'same backup bytes', 'unrelated backup bytes', 'existing backup then replace', 'new backup then replace']);

it('retains the parent optimization backup when an inner replacement rolls back', function (string $bytes, bool $commit) {
    config(['sunrice-admin.media.optimize.backup_disk' => 'local']);
    $media = trashable();
    $public = Storage::disk('public');
    $private = Storage::disk('local');
    $files = $media->files();
    $original = array_map($public->get(...), $files);
    $optimizer = app(OptimizeImage::class);
    [$backupDisk, $backupPath] = $optimizer->backupLocation($media);
    $media->delete();
    $trashFiles = inTrash($media);

    DB::beginTransaction();
    try {
        expect($media->restore())->toBeTrue()
            ->and($optimizer->handle($media, 800, 800, 75)['status'])->toBe('optimized')
            ->and($backupDisk->get($backupPath))->toBe($original[0]);
        $optimized = $public->get($media->path);
        $replacement = $bytes === 'same'
            ? UploadedFile::fake()->createWithContent('replacement.jpg', $original[0])
            : UploadedFile::fake()->image('replacement.jpg', 620, 560);
        expect(fn () => DB::transaction(function () use ($media, $replacement, $optimizer, $backupDisk, $backupPath, $bytes): void {
            app(ReplaceMedia::class)->handle($media, $replacement);
            expect($optimizer->handle($media, 320, 320, 75)['status'])->toBe('optimized')
                ->and($backupDisk->get($backupPath))->toBe($replacement->getContent());
            if ($bytes === 'unrelated') {
                $backupDisk->put($backupPath, 'unrelated backup');
            }

            throw new RuntimeException('The nested replacement failed.');
        }))->toThrow(RuntimeException::class, 'The nested replacement failed.');

        expect($public->get($media->path))->toBe($optimized)
            ->and($backupDisk->get($backupPath))->toBe($bytes === 'unrelated' ? 'unrelated backup' : $original[0]);
    } finally {
        $commit ? DB::commit() : DB::rollBack();
    }

    $media->refresh();
    $snapshots = $private->allFiles('sunrice-media-trash/replacement-backups');
    if ($bytes === 'unrelated') {
        expect($backupDisk->get($backupPath))->toBe('unrelated backup')
            ->and($snapshots)->toHaveCount(1)
            ->and($private->get($snapshots[0]))->toBe($original[0]);
    } else {
        expect($snapshots)->toBe([])
            ->and($backupDisk->get($backupPath))->toBe($commit ? $original[0] : null);
    }
    if ($commit) {
        expect($media->trashed())->toBeFalse()
            ->and($public->get($media->path))->toBe($optimized);
        if ($bytes !== 'unrelated') {
            expect(app(RestoreOriginalImage::class)->handle($media))->toBeTrue()
                ->and($public->get($media->path))->toBe($original[0]);
        }
    } else {
        expect($media->trashed())->toBeTrue()
            ->and(array_map($private->get(...), $trashFiles))->toBe($original);
        $public->assertMissing($files);
    }
})->with(['same', 'different', 'unrelated'])->with(['outer commit' => true, 'outer rollback' => false]);

it('preserves a first backup when an active replacement alone rolls back to a savepoint', function (bool $sameBytes) {
    config(['sunrice-admin.media.optimize.backup_disk' => 'local']);
    $media = trashable();
    $public = Storage::disk('public');
    $original = $public->get($media->path);
    $optimizer = app(OptimizeImage::class);
    [$backupDisk, $backupPath] = $optimizer->backupLocation($media);
    $replacement = $sameBytes
        ? UploadedFile::fake()->createWithContent('replacement.jpg', $original)
        : UploadedFile::fake()->image('replacement.jpg', 620, 560);

    DB::transaction(function () use ($optimizer, $media, $replacement, $backupDisk, $backupPath, $original): void {
        expect($optimizer->handle($media, 800, 800, 75)['status'])->toBe('optimized');
        expect(fn () => DB::transaction(function () use ($media, $replacement, $backupDisk, $backupPath): void {
            app(ReplaceMedia::class)->handle($media, $replacement);
            expect($backupDisk->exists($backupPath))->toBeFalse();

            throw new RuntimeException('The replacement failed.');
        }))->toThrow(RuntimeException::class, 'The replacement failed.');
        expect($backupDisk->get($backupPath))->toBe($original);
    });

    expect($backupDisk->get($backupPath))->toBe($original)
        ->and(app(RestoreOriginalImage::class)->handle($media->refresh()))->toBeTrue()
        ->and($public->get($media->path))->toBe($original);
})->with(['same bytes' => true, 'different bytes' => false]);

it('takes the restored object offline when outer rollback cannot write back to its trash key', function () {
    Log::spy();
    $media = trashable();
    $public = Storage::disk('public');
    $private = Storage::disk('local');
    $original = $public->get($media->path);
    $media->delete();
    $privateKey = inTrash($media)[0];
    $faulty = Mockery::mock(FilesystemAdapter::class, [$private->getDriver(), $private->getAdapter(), $private->getConfig()])->makePartial();
    $faulty->shouldReceive('writeStream')->once()->with($privateKey, Mockery::type('resource'))->andReturnFalse();
    $faulty->shouldReceive('writeStream')->once()->with(Mockery::on(
        fn (string $path): bool => str_starts_with($path, 'sunrice-media-trash-recovery/'),
    ), Mockery::type('resource'))->andReturnFalse();
    Storage::set('local', $faulty);

    DB::beginTransaction();
    expect($media->restore())->toBeTrue()
        ->and($public->get($media->path))->toBe($original);
    DB::rollBack();

    $public->assertMissing($media->files());
    $snapshots = $private->allFiles('sunrice-media-trash/restore-transactions');
    expect($media->fresh()->trashed())->toBeTrue()
        ->and($snapshots)->toHaveCount(1)
        ->and($private->get($snapshots[0]))->toBe($original);
    Log::shouldHaveReceived('warning')->with('Sunrice kept a verified private snapshot after a failed media restore', Mockery::on(
        fn (array $context): bool => $context['recovery_path'] === $snapshots[0],
    ))->once();

    Storage::set('local', $private);
    $private->put($privateKey, $private->get($snapshots[0]));
    expect($media->restore())->toBeTrue()
        ->and($public->get($media->path))->toBe($original);
    $private->delete($snapshots);
    expect($private->allFiles())->toBe([]);
});

it('rolls files back when a model listener fails after the row is soft deleted or restored', function (bool $restoring) {
    $media = trashable();
    $public = Storage::disk('public');
    $private = Storage::disk('local');
    $files = $media->files();
    $contents = array_map($public->get(...), $files);
    $reject = fn (): never => throw new RuntimeException('The media listener failed.');

    if ($restoring) {
        $media->delete();
        Media::restored($reject);
        expect(fn () => $media->restore())->toThrow(RuntimeException::class, 'The media listener failed.')
            ->and($media->fresh()->trashed())->toBeTrue()
            ->and(array_map($private->get(...), inTrash($media)))->toBe($contents);
        $public->assertMissing($files);
    } else {
        Media::softDeleted($reject);
        expect(fn () => $media->delete())->toThrow(RuntimeException::class, 'The media listener failed.')
            ->and($media->fresh()->trashed())->toBeFalse()
            ->and(array_map($public->get(...), $files))->toBe($contents);
        $private->assertMissing(inTrash($media));
    }
})->with(['trash' => false, 'restore' => true]);

it('keeps them on the private local disk by default, or the disk and folder configured', function () {
    $config = require dirname(__DIR__, 2).'/packages/admin/config/sunrice-admin.php';
    expect($config['media']['trash_disk'])->toBe('local')->and($config['media']['trash_directory'])->toBe('sunrice-media-trash');
    config(['sunrice-admin.media.trash_disk' => null, 'sunrice-admin.media.trash_directory' => null]);
    expect(MediaConfig::trashDisk())->toBe('local')->and(MediaConfig::trashDirectory())->toBe('sunrice-media-trash');

    Storage::fake('vault');
    config(['sunrice-admin.media.trash_disk' => 'vault', 'sunrice-admin.media.trash_directory' => 'bin/']);
    $media = trashable();

    $media->delete();
    Storage::disk('public')->assertMissing($media->files());
    Storage::disk('vault')->assertExists(array_map(fn (string $path) => "bin-records/{$media->id}/{$path}", $media->files()));
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('permanently deletes a trashed file from the private disk', function () {
    $media = trashable();
    app(TrashMedia::class)->handle($media);
    Storage::disk('local')->assertExists(inTrash($media));

    app(DeleteMedia::class)->handle(Media::onlyTrashed()->findOrFail($media->id));
    expect(Storage::disk('local')->allFiles())->toBe([])
        ->and(Storage::disk('public')->allFiles())->toBe([])
        ->and(Media::withTrashed()->count())->toBe(0);
});

it('keeps separate trash bytes for the same relative paths on two disks', function () {
    $media = trashable();
    $otherDisk = Storage::fake('other');
    $other = $media->replicate()->forceFill(['disk' => 'other']);
    $other->save();
    $public = Storage::disk('public');
    $firstContents = array_map($public->get(...), $media->files());
    $otherContents = [];
    foreach ($other->files() as $path) {
        $otherContents[] = "different bytes for {$path}";
        $otherDisk->put($path, "different bytes for {$path}");
    }

    $media->delete();
    $other->delete();
    $trash = Storage::disk('local');
    expect(array_map($trash->get(...), inTrash($media)))->toBe($firstContents)
        ->and(array_map($trash->get(...), inTrash($other)))->toBe($otherContents);

    $other->restore();
    $media->restore();
    expect(array_map($public->get(...), $media->files()))->toBe($firstContents)
        ->and(array_map($otherDisk->get(...), $other->files()))->toBe($otherContents)
        ->and($trash->allFiles())->toBe([]);
});

it('keeps an unambiguous legacy trash entry restorable and deletable', function (bool $delete) {
    $media = trashable();
    $files = $media->files();
    $public = Storage::disk('public');
    $contents = array_map($public->get(...), $files);
    $trash = Storage::disk('local');
    foreach ($files as $index => $path) {
        $trash->put("sunrice-media-trash/{$path}", $contents[$index]);
    }
    $public->delete($files);
    $media->forceFill(['deleted_at' => now()])->save();

    if ($delete) {
        app(DeleteMedia::class)->handle($media);
        expect($media->fresh())->toBeNull();
        $public->assertMissing($files);
    } else {
        expect($media->restore())->toBeTrue()
            ->and(array_map($public->get(...), $files))->toBe($contents);
    }
    expect($trash->allFiles())->toBe([]);
})->with(['restore' => false, 'permanent delete' => true]);

it('keeps ambiguous legacy bytes and metadata even if only variant keys overlap', function () {
    $media = trashable();
    $files = $media->files();
    $public = Storage::disk('public');
    $trash = Storage::disk('local');
    Storage::fake('other');
    $other = $media->replicate()->forceFill(['disk' => 'other', 'path' => 'other.jpg', 'sizes' => ['thumbnail' => $files[1]]]);
    $other->save();
    foreach ($files as $path) {
        $trash->put("sunrice-media-trash/{$path}", "legacy bytes for {$path}");
    }
    $public->delete($files);
    $media->forceFill(['deleted_at' => now()])->save();

    expect(fn () => $media->restore())->toThrow(MediaFilesNotMoved::class)
        ->and(fn () => app(DeleteMedia::class)->handle($media))->toThrow(ValidationException::class);
    expect($media->fresh()->trashed())->toBeTrue()
        ->and($other->fresh())->not->toBeNull();
    foreach ($files as $path) {
        expect($trash->get("sunrice-media-trash/{$path}"))->toBe("legacy bytes for {$path}");
    }
    $public->assertMissing($files);
});

it('preserves both layouts when partial record trash has a legacy original', function () {
    $media = trashable();
    $files = $media->files();
    $public = Storage::disk('public');
    $legacy = "sunrice-media-trash/{$media->path}";
    $scopedVariant = inTrash($media)[1];
    $trash = Storage::disk('local');
    $original = $public->get($media->path);
    $variant = $public->get($files[1]);
    $trash->put($legacy, $original);
    $trash->put($scopedVariant, $variant);
    $public->delete($files);
    $media->forceFill(['deleted_at' => now()])->save();

    expect(fn () => $media->restore())->toThrow(MediaFilesNotMoved::class)
        ->and(fn () => app(DeleteMedia::class)->handle($media))->toThrow(ValidationException::class)
        ->and($media->fresh()->trashed())->toBeTrue()
        ->and($trash->get($legacy))->toBe($original)
        ->and($trash->get($scopedVariant))->toBe($variant);
    $public->assertMissing($files);
});

it('does not restore variants alone when there is no original in the trash', function () {
    $media = trashable();
    $media->delete();
    $trash = Storage::disk('local');
    $trash->delete(inTrash($media)[0]);

    expect(fn () => $media->restore())->toThrow(MediaFilesNotMoved::class, 'The original is missing from the trash.')
        ->and($media->fresh()->trashed())->toBeTrue();
    $trash->assertExists(array_slice(inTrash($media), 1));
    Storage::disk('public')->assertMissing($media->files());
});

it('does not mark a file trashed when the disk has been rebound to an empty location', function () {
    $media = trashable();
    $oldDisk = Storage::disk('public');
    $original = $oldDisk->get($media->path);
    $rebound = Storage::fake('rebound');
    Storage::set('public', $rebound);

    expect(fn () => $media->delete())->toThrow(MediaFilesNotMoved::class, 'The original is missing from its media disk.')
        ->and($media->fresh()->trashed())->toBeFalse()
        ->and($oldDisk->get($media->path))->toBe($original)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('does not fall back to the app disk when a media record has no valid disk', function (string $name) {
    $media = trashable();
    $disk = Storage::disk('public');
    $original = $disk->get($media->path);
    config(['filesystems.default' => 'public']);
    Storage::set('0', Storage::fake('zero'));
    $media->forceFill(['disk' => $name])->save();

    expect(fn () => $media->delete())->toThrow(MediaFilesNotMoved::class)
        ->and($media->fresh()->trashed())->toBeFalse()
        ->and($disk->get($media->path))->toBe($original)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with(['blank name' => '', 'string zero' => '0', 'unknown name' => 'removed-disk']);

it('keeps a private trash copy offline when its original disk binding is invalid', function (string $name) {
    $media = trashable();
    $media->delete();
    $media->forceFill(['disk' => $name])->save();
    config(['filesystems.default' => 'public']);
    Storage::set('0', Storage::fake('zero'));

    expect(fn () => $media->restore())->toThrow(MediaFilesNotMoved::class, 'This media record has no storage disk.')
        ->and($media->fresh()->trashed())->toBeTrue();
    Storage::disk('public')->assertMissing($media->files());
    Storage::disk('local')->assertExists(inTrash($media));
})->with(['blank name' => '', 'string zero' => '0']);

it('rejects a string zero trash destination without exposing its files on the default disk', function () {
    $media = trashable();
    $public = Storage::disk('public');
    $original = $public->get($media->path);
    config(['filesystems.default' => 'public', 'sunrice-admin.media.trash_disk' => '0']);
    Storage::set('0', Storage::fake('zero'));

    expect(fn () => $media->delete())->toThrow(MediaFilesNotMoved::class)
        ->and($media->fresh()->trashed())->toBeFalse()
        ->and($public->get($media->path))->toBe($original);
    $public->assertMissing(inTrash($media));
});

it('uses the private local trash destination for a blank setting even when the app defaults to public', function () {
    $media = trashable();
    $public = Storage::disk('public');
    $local = Storage::disk('local');
    $original = $public->get($media->path);
    config(['filesystems.default' => 'public', 'sunrice-admin.media.trash_disk' => '']);

    expect($media->delete())->toBeTrue();
    $public->assertMissing([...$media->files(), ...inTrash($media)]);
    expect($local->get(inTrash($media)[0]))->toBe($original)
        ->and($media->restore())->toBeTrue()
        ->and($public->get($media->path))->toBe($original);
});

it('moves nothing and changes nothing when a file can\'t be moved', function () {
    $media = trashable();
    $files = $media->files();
    // The last size can't be copied: the trash disk already has a directory at its path.
    Storage::disk('local')->makeDirectory(inTrash($media)[3]);

    expect(fn () => app(TrashMedia::class)->handle($media))->toThrow(ValidationException::class, 'report.jpg couldn\'t be moved to the trash');
    Storage::disk('public')->assertExists($files);
    expect(Storage::disk('local')->allFiles())->toBe([])
        ->and(Media::query()->find($media->id))->not->toBeNull();

    // Restoring: the same, the other way.
    Storage::disk('local')->deleteDirectory(inTrash($media)[3]);
    $media = Media::query()->findOrFail($media->id);
    $media->delete();
    Storage::disk('public')->makeDirectory($files[3]);
    expect(fn () => Media::onlyTrashed()->findOrFail($media->id)->restore())->toThrow(MediaFilesNotMoved::class);
    Storage::disk('local')->assertExists(inTrash($media));
    expect(array_intersect(Storage::disk('public')->allFiles(), $files))->toBe([])
        ->and(Media::onlyTrashed()->find($media->id))->not->toBeNull();
});

it('trashes and restores from the page and in bulk, showing a placeholder in the trash', function () {
    $one = trashable('one.jpg');
    $two = trashable('two.jpg');
    actingAs(adminUser(Panel::ACCESS, 'sunrice.media.view', 'sunrice.media.delete'));

    delete("/admin/media/{$one->id}")->assertSessionHas('success', 'Moved to the trash.');
    Storage::disk('public')->assertMissing($one->files());
    get('/admin/media?status=trashed')->assertInertia(fn (Assert $page) => $page
        ->where('media.data.0.id', $one->id)->where('media.data.0.url', null)->where('media.data.0.thumbnail', null));

    post('/admin/media/bulk', ['action' => 'trash', 'ids' => [$two->id]]);
    Storage::disk('public')->assertMissing($two->files());
    post('/admin/media/bulk', ['action' => 'restore', 'ids' => [$one->id, $two->id]])->assertSessionHas('success', '2 files restored.');
    Storage::disk('public')->assertExists([...$one->files(), ...$two->files()]);
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('warns of broken links on permanently deleting only when the file is used', function () {
    $used = trashable('used.jpg');
    $unused = trashable('unused.jpg');
    app(MediaUsages::class)->sync('shop.product', '7', [$used->id], 'Product: Kettle');
    $used->delete();
    $unused->delete();
    actingAs(adminUser(Panel::ACCESS, 'sunrice.media.view', 'sunrice.media.delete'));

    get('/admin/media?status=trashed')->assertInertia(fn (Assert $page) => $page
        ->where('media.data.0.id', $unused->id)->where('media.data.0.deleteWarning', 'Nothing uses it. This can\'t be undone.')
        ->where('media.data.1.id', $used->id)->where('media.data.1.deleteWarning', 'Pages using it will show a broken link.'));

    config(['sunrice-admin.locale' => 'id']);
    get('/admin/media?status=trashed')->assertInertia(fn (Assert $page) => $page
        ->where('media.data.0.deleteWarning', 'Tidak ada yang menggunakannya. Tindakan ini tidak bisa dibatalkan.'));
});

it('doesn\'t put back on the public disk the sizes a queued job makes for a trashed file', function () {
    Queue::fake();
    config(['sunrice-admin.media.queue' => true]);
    $media = trashable();
    expect($media->sizes)->toBe([]);
    $media->delete();

    (new GenerateImageSizes($media->id))->handle();
    expect(Storage::disk('public')->allFiles())->toBe([])
        ->and(Media::withTrashed()->findOrFail($media->id)->sizes)->toBe([]);
});

it('retains a verified private recovery copy when undoing a failed trash move also fails', function (bool $deleteThrowsAfterRemoving, bool $writeBackFails) {
    Log::spy();
    $media = trashable();
    $public = Storage::disk('public');
    $trash = Storage::disk('local');
    $original = $public->get($media->path);
    $faulty = Mockery::mock(FilesystemAdapter::class, [$public->getDriver(), $public->getAdapter(), $public->getConfig()])->makePartial();
    if ($deleteThrowsAfterRemoving) {
        $faulty->shouldReceive('delete')->once()->with($media->path)->andReturnUsing(function (string $path) use ($public): never {
            $public->delete($path);

            throw new RuntimeException('The disk disconnected after removing the original.');
        });
    } else {
        $faulty->shouldReceive('delete')->once()->with($media->files()[1])->andReturnFalse();
    }
    if ($writeBackFails) {
        $faulty->shouldReceive('writeStream')->with($media->path, Mockery::type('resource'))->andReturnFalse();
    }
    Storage::set('public', $faulty);

    expect(fn () => $media->delete())->toThrow(MediaFilesNotMoved::class)
        ->and($media->fresh()->trashed())->toBeFalse();
    if ($writeBackFails) {
        $recoveryPath = inTrash($media)[0];
        expect($trash->get($recoveryPath))->toBe($original);
        $public->assertMissing($media->path);
        Log::shouldHaveReceived('error')->with('Sunrice could not clean up a media file write', Mockery::on(
            fn (array $context): bool => $context['recovery_path'] === $recoveryPath,
        ))->once();

        Storage::set('public', $public);
        $public->put($media->path, $original);
        expect($media->delete())->toBeTrue()
            ->and($trash->get($recoveryPath))->toBe($original);
        $public->assertMissing($media->files());
    } else {
        expect($public->get($media->path))->toBe($original)
            ->and($trash->allFiles())->toBe([]);
    }
})->with([
    'cannot write back after a later deletion fails' => [false, true],
    'deletion throws after removing the object' => [true, false],
    'deletion and writeback both fail' => [true, true],
]);

it('rejects a same-length corrupt trash copy before deleting any original bytes', function () {
    $media = trashable();
    $public = Storage::disk('public');
    $trash = Storage::disk('local');
    $target = inTrash($media)[0];
    $previous = array_map($public->get(...), $media->files());
    $faulty = Mockery::mock(FilesystemAdapter::class, [$trash->getDriver(), $trash->getAdapter(), $trash->getConfig()])->makePartial();
    $faulty->shouldReceive('writeStream')->once()->with($target, Mockery::type('resource'))
        ->andReturnUsing(fn (string $path, $stream): bool => $trash->put($path, str_repeat('x', strlen(stream_get_contents($stream)))));
    Storage::set('local', $faulty);

    expect(fn () => $media->delete())->toThrow(MediaFilesNotMoved::class)
        ->and($media->fresh()->trashed())->toBeFalse()
        ->and(array_map($public->get(...), $media->files()))->toBe($previous)
        ->and($trash->allFiles())->toBe([]);
});

it('keeps an earlier recovery copy when the source has different bytes at the same key', function () {
    $media = trashable();
    $public = Storage::disk('public');
    $trash = Storage::disk('local');
    $target = inTrash($media)[0];
    $original = $public->get($media->path);
    $trash->put($target, $original);
    $public->put($media->path, 'unrelated bytes');

    expect(fn () => $media->delete())->toThrow(MediaFilesNotMoved::class)
        ->and($media->fresh()->trashed())->toBeFalse()
        ->and($public->get($media->path))->toBe('unrelated bytes')
        ->and($trash->get($target))->toBe($original);
});

it('takes a failed restore back offline when the private original can be verified', function (bool $reportsSuccess) {
    $media = trashable();
    $public = Storage::disk('public');
    $trash = Storage::disk('local');
    $original = $public->get($media->path);
    $media->delete();
    $privateKey = inTrash($media)[0];
    $public->put($media->path, $original); // A verified copy from an interrupted earlier restore.
    $faulty = Mockery::mock(FilesystemAdapter::class, [$trash->getDriver(), $trash->getAdapter(), $trash->getConfig()])->makePartial();
    $faulty->shouldReceive('delete')->once()->with($privateKey)->andReturnUsing(function (string $path) use ($trash): never {
        $trash->delete($path);

        throw new RuntimeException('The private disk disconnected after deletion.');
    });
    $faulty->shouldReceive('writeStream')->once()->with($privateKey, Mockery::type('resource'))
        ->andReturnUsing(function (string $path, $stream) use ($trash, $reportsSuccess): bool {
            $trash->writeStream($path, $stream);

            return $reportsSuccess;
        });
    Storage::set('local', $faulty);

    expect(fn () => $media->restore())->toThrow(MediaFilesNotMoved::class)
        ->and($media->fresh()->trashed())->toBeTrue()
        ->and($trash->get($privateKey))->toBe($original);
    $public->assertMissing($media->files());
    expect($trash->allFiles('sunrice-media-trash-recovery'))->toBe([]);
})->with(['normal write response' => true, 'false response after verified bytes reach storage' => false]);

it('moves the recovery copy off the public disk if another private key can be verified', function (string $alternateWrite) {
    Log::spy();
    $media = trashable();
    $public = Storage::disk('public');
    $trash = Storage::disk('local');
    $original = $public->get($media->path);
    $media->delete();
    $privateKey = inTrash($media)[0];
    $faulty = Mockery::mock(FilesystemAdapter::class, [$trash->getDriver(), $trash->getAdapter(), $trash->getConfig()])->makePartial();
    $faulty->shouldReceive('delete')->once()->with($privateKey)->andReturnUsing(function (string $path) use ($trash): never {
        $trash->delete($path);

        throw new RuntimeException('The private disk disconnected after deletion.');
    });
    $faulty->shouldReceive('writeStream')->once()->with($privateKey, Mockery::type('resource'))->andReturnFalse();
    if ($alternateWrite !== 'success') {
        $faulty->shouldReceive('writeStream')->once()->with(Mockery::on(fn (string $path): bool => str_starts_with($path, 'sunrice-media-trash-recovery/')), Mockery::type('resource'))
            ->andReturnUsing(function (string $path, $stream) use ($trash, $public, $media, $alternateWrite): false {
                if ($alternateWrite === 'failed with changed target') {
                    $public->put($media->path, 'unrelated live bytes');
                } elseif ($alternateWrite !== 'failed') {
                    $trash->writeStream($path, $stream);
                }
                if ($alternateWrite === 'throws after writing') {
                    throw new RuntimeException('The adapter timed out after writing the complete recovery object.');
                }

                return false;
            });
    }
    Storage::set('local', $faulty);

    expect(fn () => $media->restore())->toThrow(MediaFilesNotMoved::class)
        ->and($media->fresh()->trashed())->toBeTrue();
    $trash->assertMissing($privateKey);
    if (! str_starts_with($alternateWrite, 'failed')) {
        $recovered = $trash->allFiles('sunrice-media-trash-recovery/'.$media->id);
        expect($recovered)->toHaveCount(1)
            ->and($trash->get($recovered[0]))->toBe($original);
        $public->assertMissing($media->files());
        Log::shouldHaveReceived('warning')->with('Sunrice moved a restored media file back to a private recovery key', Mockery::on(
            fn (array $context): bool => $context['recovery_path'] === $recovered[0],
        ))->once();

        Storage::set('local', $trash);
        $trash->put($privateKey, $trash->get($recovered[0]));
        expect($media->restore())->toBeTrue()
            ->and($public->get($media->path))->toBe($original);
    } else {
        $snapshots = $trash->allFiles('sunrice-media-trash/restore-transactions');
        expect($snapshots)->toHaveCount(1)
            ->and($trash->get($snapshots[0]))->toBe($original);
        Log::shouldHaveReceived('warning')->with('Sunrice kept a verified private snapshot after a failed media restore', Mockery::on(
            fn (array $context): bool => $context['recovery_path'] === $snapshots[0],
        ))->once();
        Storage::set('local', $trash);
        $trash->put($privateKey, $trash->get($snapshots[0]));
        if ($alternateWrite === 'failed with changed target') {
            expect($public->get($media->path))->toBe('unrelated live bytes')
                ->and(fn () => $media->restore())->toThrow(MediaFilesNotMoved::class)
                ->and($public->get($media->path))->toBe('unrelated live bytes')
                ->and($trash->get($privateKey))->toBe($original);
            $public->delete($media->path);
        } else {
            $public->assertMissing($media->files());
        }
        expect($media->restore())->toBeTrue()
            ->and($public->get($media->path))->toBe($original);
        $trash->delete($snapshots);
        expect($trash->allFiles())->toBe([]);
    }
})->with([
    'verified alternate' => 'success',
    'false acknowledgement of verified bytes' => 'false after writing',
    'thrown acknowledgement of verified bytes' => 'throws after writing',
    'both private compensation writes fail' => 'failed',
    'both private compensation writes fail after a live object changed' => 'failed with changed target',
]);

it('keeps a live object that changed while restore was recovering the original bytes', function () {
    $media = trashable();
    $public = Storage::disk('public');
    $trash = Storage::disk('local');
    $original = $public->get($media->path);
    $media->delete();
    $privateKey = inTrash($media)[0];
    $faulty = Mockery::mock(FilesystemAdapter::class, [$trash->getDriver(), $trash->getAdapter(), $trash->getConfig()])->makePartial();
    $faulty->shouldReceive('delete')->once()->with($privateKey)->andReturnUsing(function (string $path) use ($trash): never {
        $trash->delete($path);

        throw new RuntimeException('The private disk disconnected after deletion.');
    });
    $faulty->shouldReceive('writeStream')->once()->with($privateKey, Mockery::type('resource'))
        ->andReturnUsing(function (string $path, $stream) use ($trash, $public, $media): bool {
            $written = $trash->writeStream($path, $stream);
            $public->put($media->path, 'different live bytes');

            return $written;
        });
    Storage::set('local', $faulty);

    expect(fn () => $media->restore())->toThrow(MediaFilesNotMoved::class)
        ->and($media->fresh()->trashed())->toBeTrue()
        ->and($trash->get($privateKey))->toBe($original)
        ->and($public->get($media->path))->toBe('different live bytes');
});

it('removes an incomplete restore copy from an initially absent live key and allows retry', function (bool $reportsSuccess) {
    $media = trashable();
    $public = Storage::disk('public');
    $private = Storage::disk('local');
    $files = $media->files();
    $contents = array_map($public->get(...), $files);
    $media->delete();
    $public->assertMissing($files);
    $faulty = Mockery::mock(FilesystemAdapter::class, [$public->getDriver(), $public->getAdapter(), $public->getConfig()])->makePartial();
    $faulty->shouldReceive('writeStream')->once()->with($media->path, Mockery::type('resource'))
        ->andReturnUsing(function (string $path, $stream) use ($public, $reportsSuccess): bool {
            $public->put($path, fread($stream, 32));

            return $reportsSuccess;
        });
    Storage::set('public', $faulty);

    expect(fn () => $media->restore())->toThrow(MediaFilesNotMoved::class)
        ->and($media->fresh()->trashed())->toBeTrue()
        ->and(array_map($private->get(...), inTrash($media)))->toBe($contents);
    $public->assertMissing($files);

    Storage::set('public', $public);
    expect($media->restore())->toBeTrue()
        ->and(array_map($public->get(...), $files))->toBe($contents)
        ->and($private->allFiles())->toBe([]);
})->with(['false response' => false, 'successful response' => true]);
