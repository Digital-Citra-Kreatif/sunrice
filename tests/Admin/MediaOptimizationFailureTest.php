<?php

declare(strict_types=1);

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Sunrice\Admin\Actions\Media\OptimizeImage;
use Sunrice\Admin\Actions\Media\ReplaceMedia;
use Sunrice\Admin\Actions\Media\RestoreOriginalImage;
use Sunrice\Admin\Actions\Media\UploadMedia;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Media\MediaImage;
use Sunrice\Admin\Media\OptimizationRecovery;

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    config(['sunrice-admin.media.disk' => 'public', 'sunrice-admin.media.queue' => false]);
});

it('keeps live bytes and variants when writing the first backup fails verification', function (bool $reportsSuccess) {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 600, 400));
    $disk = Storage::disk('public');
    $files = array_map($disk->get(...), $media->files());
    $local = Storage::disk('local');
    $partial = Mockery::mock(FilesystemAdapter::class, [$local->getDriver(), $local->getAdapter(), $local->getConfig()])->makePartial();
    $partial->shouldReceive('put')->once()->andReturnUsing(function (string $path) use ($local, $reportsSuccess): bool {
        $local->put($path, 'incomplete backup');

        return $reportsSuccess;
    });
    Storage::set('local', $partial);

    expect(fn () => app(OptimizeImage::class)->handle($media, 200, 200, 70))
        ->toThrow(RuntimeException::class, 'The original image backup could not be verified.');
    expect($media->fresh()->getAttributes())->toBe($media->getAttributes())
        ->and(array_map($disk->get(...), $media->files()))->toBe($files)
        ->and($local->allFiles())->toBe([]);
})->with(['false write' => false, 'incomplete write' => true]);

it('does not overwrite an existing unreadable backup or optimize past it', function () {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 600, 400));
    [$backupDisk, $backupPath] = OptimizeImage::backupLocation($media);
    $backupDisk->put($backupPath, 'unreadable backup');
    $disk = Storage::disk('public');
    $original = $disk->get($media->path);

    expect(fn () => app(OptimizeImage::class)->handle($media, 200, 200, 70))
        ->toThrow(RuntimeException::class, 'The existing original backup could not be read as an image.');
    expect($media->fresh()->getAttributes())->toBe($media->getAttributes())
        ->and($disk->get($media->path))->toBe($original)
        ->and($backupDisk->get($backupPath))->toBe('unreadable backup');
});

it('recovers the live file when optimization writes incomplete bytes', function (bool $withBackup) {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 600, 400));
    $disk = Storage::disk('public');
    $files = array_map($disk->get(...), $media->files());
    $partial = Mockery::mock(FilesystemAdapter::class, [$disk->getDriver(), $disk->getAdapter(), $disk->getConfig()])->makePartial();
    $partial->shouldReceive('put')->once()->andReturnUsing(function (string $path) use ($disk, $withBackup): bool {
        $disk->put($path, 'incomplete optimization');

        return $withBackup;
    });
    Storage::set('public', $partial);

    expect(fn () => app(OptimizeImage::class)->handle($media, 200, 200, 70, backup: $withBackup))
        ->toThrow(RuntimeException::class, 'The optimized image could not be verified.');
    [$backupDisk, $backupPath] = OptimizeImage::backupLocation($media);
    expect($media->fresh()->getAttributes())->toBe($media->getAttributes())
        ->and(array_map($disk->get(...), $media->files()))->toBe($files)
        ->and($backupDisk->get($backupPath))->toBe($withBackup ? $files[0] : null)
        ->and(Storage::disk('sunrice-test-trash')->allFiles())->toBe([]);
})->with(['no original backup' => false, 'with original backup' => true]);

it('recovers the prior live bytes after a failed save or caller rollback', function (bool $rejectSave) {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 600, 400));
    app(OptimizeImage::class)->handle($media, 450, 450, 80);
    $before = $media->refresh()->getAttributes();
    $disk = Storage::disk('public');
    $files = array_map($disk->get(...), $media->files());
    $thumbnail = $disk->get($media->sizes['thumbnail']);
    [$backupDisk, $backupPath] = OptimizeImage::backupLocation($media);
    $backup = $backupDisk->get($backupPath);

    if ($rejectSave) {
        Media::updated(fn () => throw new RuntimeException('Cannot save optimized metadata.'));
        expect(fn () => app(OptimizeImage::class)->handle($media, 200, 200, 70))
            ->toThrow(RuntimeException::class, 'Cannot save optimized metadata.');
    } else {
        DB::beginTransaction();
        expect(app(OptimizeImage::class)->handle($media, 200, 200, 70)['status'])->toBe('optimized')
            ->and($disk->get($media->path))->not->toBe($files[0])
            ->and($disk->get($media->sizes['thumbnail']))->toBe($thumbnail);
        DB::rollBack();
    }

    expect($media->refresh()->getAttributes())->toBe($before)
        ->and(array_map($disk->get(...), $media->files()))->toBe($files)
        ->and($backupDisk->get($backupPath))->toBe($backup)
        ->and(Storage::disk('sunrice-test-trash')->allFiles())->toBe([]);
})->with(['failed save' => true, 'caller rollback' => false]);

it('backs up the replacement and keeps its variants when both actions share a transaction', function () {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('old.jpg', 600, 400));
    $optimizer = app(OptimizeImage::class);
    $optimizer->handle($media, 450, 450, 80);
    [$backupDisk, $backupPath] = OptimizeImage::backupLocation($media);
    $oldBackup = $backupDisk->get($backupPath);
    $replacement = UploadedFile::fake()->image('new.jpg', 800, 500);
    $replacementBytes = file_get_contents($replacement->getPathname());
    expect($replacementBytes)->not->toBe($oldBackup);

    DB::transaction(function () use ($media, $replacement, $optimizer): void {
        app(ReplaceMedia::class)->handle($media, $replacement);
        expect($optimizer->handle($media, 300, 300, 75)['status'])->toBe('optimized');
    });

    $media->refresh();
    expect($backupDisk->get($backupPath))->toBe($replacementBytes)
        ->and($media->version)->toBe(4)
        ->and($media->width)->toBe(300)
        ->and($media->sizes)->toHaveCount(3);
    Storage::disk('public')->assertExists($media->files());
});

it('restores the prior optimization backup state when a replacement and optimization roll back', function (bool $hadBackup) {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('old.jpg', 600, 400));
    $optimizer = app(OptimizeImage::class);
    if ($hadBackup) {
        $optimizer->handle($media, 450, 450, 80);
    }
    [$backupDisk, $backupPath] = OptimizeImage::backupLocation($media);
    $oldBackup = $backupDisk->get($backupPath);
    $disk = Storage::disk('public');
    $files = array_map($disk->get(...), $media->files());
    $attributes = $media->getAttributes();
    $replacement = UploadedFile::fake()->image('new.jpg', 800, 500);

    DB::beginTransaction();
    app(ReplaceMedia::class)->handle($media, $replacement);
    $optimizer->handle($media, 300, 300, 75);
    expect($backupDisk->get($backupPath))->toBe(file_get_contents($replacement->getPathname()));
    DB::rollBack();

    expect($backupDisk->get($backupPath))->toBe($oldBackup)
        ->and($media->refresh()->getAttributes())->toBe($attributes)
        ->and(array_map($disk->get(...), $media->files()))->toBe($files)
        ->and(Storage::disk('sunrice-test-trash')->allFiles())->toBe([]);
})->with(['prior backup' => true, 'no prior backup' => false]);

it('recovers a verified interrupted optimization without a permanent backup and repeats safely', function () {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('webp-src.jpg', 800, 600));
    $public = Storage::disk('public');
    $private = Storage::disk('sunrice-test-trash');
    $original = $public->get($media->path);
    $output = MediaImage::read($original)->scaleDown(300, 300)->toJpeg(80)->toString();
    OptimizationRecovery::start($media, $original, $output);
    $public->put($media->path, $output);
    $private->put('sunrice-media-trash/optimizations/older-unlinked-copy', 'unrelated recovery evidence');
    expect($media->fresh()->width)->toBe(800);

    $optimize = app(OptimizeImage::class);
    expect($optimize->handle($media, 300, 300, 80, backup: false)['status'])->toBe('optimized');
    expect([$media->width, $media->height, $media->size, $media->version])->toBe([300, 225, strlen($output), 2])
        ->and($public->get($media->path))->toBe($output)
        ->and($private->allFiles())->toBe(['sunrice-media-trash/optimizations/older-unlinked-copy']);
    [$backupDisk, $backupPath] = $optimize->backupLocation($media);
    $backupDisk->assertMissing($backupPath);
    expect($optimize->handle($media, 300, 300, 80, backup: false)['status'])->toBe('skipped')
        ->and($media->fresh()->width)->toBe(300)
        ->and($private->allFiles())->toBe(['sunrice-media-trash/optimizations/older-unlinked-copy']);
});

it('finishes image sizes after interruption between the database commit and callbacks', function () {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 800, 600));
    $public = Storage::disk('public');
    $private = Storage::disk('sunrice-test-trash');
    $original = $public->get($media->path);
    $output = MediaImage::read($original)->scaleDown(380, 380)->toJpeg(80)->toString();
    OptimizationRecovery::start($media, $original, $output);
    $public->put($media->path, $output);
    $media->forceFill(['version' => 2, 'width' => 380, 'height' => 285, 'size' => strlen($output)])->save();
    expect(getimagesizefromstring($public->get($media->sizes['medium']))[0])->toBe(800);

    expect(app(OptimizeImage::class)->handle($media, 380, 380, 80, backup: false)['status'])->toBe('skipped')
        ->and($public->get($media->path))->toBe($output)
        ->and(getimagesizefromstring($public->get($media->refresh()->sizes['medium']))[0])->toBe(380)
        ->and($media->version)->toBe(2)
        ->and($private->allFiles())->toBe([]);
});

it('preserves a newer or unrecognized live object during optimization recovery', function (bool $committedReplacement) {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 800, 600));
    $public = Storage::disk('public');
    $private = Storage::disk('sunrice-test-trash');
    $original = $public->get($media->path);
    $output = MediaImage::read($original)->scaleDown(300, 300)->toJpeg(80)->toString();
    OptimizationRecovery::start($media, $original, $output);

    $replacement = UploadedFile::fake()->image('new.jpg', 460, 360);
    if ($committedReplacement) {
        app(ReplaceMedia::class)->handle($media, $replacement);
        config(['sunrice-admin.media.max_pixels' => 1]);
        expect(app(OptimizeImage::class)->handle($media, 200, 200, 80)['reason'])->toBe('too large to decode safely')
            ->and($private->allFiles())->toBe([]);
    } else {
        $public->put($media->path, $replacement->getContent());
        expect(fn () => app(OptimizeImage::class)->handle($media, 200, 200, 80))->toThrow(RuntimeException::class, 'The live image does not match either verified optimization state')
            ->and($private->allFiles())->toHaveCount(2);
    }

    expect($public->get($media->path))->toBe($replacement->getContent());
})->with(['committed newer replacement' => true, 'unrecognized live bytes' => false]);

it('requires matching committed metadata before completing an interrupted optimization', function () {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 800, 600));
    $live = Storage::disk('public');
    $private = Storage::disk('sunrice-test-trash');
    $original = $live->get($media->path);
    $output = MediaImage::read($original)->scaleDown(300, 300)->toJpeg(80)->toString();
    OptimizationRecovery::start($media, $original, $output);
    $live->put($media->path, $output);
    $media->forceFill(['version' => 2])->save();

    expect(fn () => app(OptimizeImage::class)->handle($media, 300, 300, 80))->toThrow(RuntimeException::class, 'The committed image metadata does not match')
        ->and($media->fresh()->width)->toBe(800)
        ->and($live->get($media->path))->toBe($output)
        ->and($private->allFiles())->toHaveCount(2);
});

it('keeps an interrupted optimization untouched after the disk alias is rebound', function () {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 800, 600));
    $old = Storage::disk('public');
    $private = Storage::disk('sunrice-test-trash');
    $original = $old->get($media->path);
    $output = MediaImage::read($original)->scaleDown(300, 300)->toJpeg(80)->toString();
    OptimizationRecovery::start($media, $original, $output);
    $old->put($media->path, $output);

    $new = Storage::fake('rebound');
    $new->put($media->path, $output);
    Storage::set('public', $new);

    expect(fn () => app(OptimizeImage::class)->handle($media, 500, 500, 80))->toThrow(RuntimeException::class, 'The storage binding changed')
        ->and($media->fresh()->version)->toBe(1)
        ->and($new->get($media->path))->toBe($output)
        ->and($old->get($media->path))->toBe($output)
        ->and($private->allFiles())->toHaveCount(2);
});

it('recovers a verified optimization interruption with a missing original on the same disk', function () {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 800, 600));
    $disk = Storage::disk('public');
    $original = $disk->get($media->path);
    $output = MediaImage::read($original)->scaleDown(300, 300)->toJpeg(80)->toString();
    OptimizationRecovery::start($media, $original, $output);
    $disk->delete($media->path);

    expect(app(OptimizeImage::class)->handle($media, 300, 300, 80, backup: false)['status'])->toBe('optimized')
        ->and($media->fresh()->width)->toBe(300)
        ->and($disk->get($media->path))->toBe($output)
        ->and(Storage::disk('sunrice-test-trash')->allFiles())->toBe([]);
});

it('recovers the initial bytes after two optimizations roll back in the same caller', function () {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 800, 600));
    $public = Storage::disk('public');
    $private = Storage::disk('sunrice-test-trash');
    $original = $public->get($media->path);
    $originalSizes = array_map($public->get(...), $media->sizes);

    $action = app(OptimizeImage::class);
    DB::beginTransaction();
    expect($action->handle($media, 600, 600, 75, backup: false)['status'])->toBe('optimized')
        ->and($action->handle($media, 300, 300, 75, backup: false)['status'])->toBe('optimized');
    DB::rollBack();

    expect($media->refresh()->version)->toBe(1)
        ->and($public->get($media->path))->toBe($original)
        ->and(array_map($public->get(...), $media->sizes))->toBe($originalSizes)
        ->and($private->allFiles())->toBe([]);
});

it('recovers interrupted optimization intents in numeric version order', function () {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 800, 600));
    $media->forceFill(['version' => 9])->save();
    $live = Storage::disk('public');
    $private = Storage::disk('sunrice-test-trash');
    $original = $live->get($media->path);
    $first = MediaImage::read($original)->scaleDown(550, 550)->toJpeg(80)->toString();
    $second = MediaImage::read($first)->scaleDown(300, 300)->toJpeg(80)->toString();
    OptimizationRecovery::start($media, $original, $first);
    $advanced = (clone $media)->forceFill(['version' => 10]);
    OptimizationRecovery::start($advanced, $first, $second);
    $live->put($media->path, $second);

    $directory = 'sunrice-media-trash/optimization-intents/'.$media->id;
    expect(array_values(array_filter($private->files($directory), fn (string $path): bool => str_ends_with($path, '.json'))))
        ->toBe([$directory.'/10.json', $directory.'/9.json']);
    expect(app(OptimizeImage::class)->handle($media, 300, 300, 80, backup: false)['status'])->toBe('optimized')
        ->and($media->refresh()->version)->toBe(10)
        ->and($media->width)->toBe(300)
        ->and(getimagesizefromstring($live->get($media->path))[0])->toBe(300)
        ->and($private->allFiles())->toBe([]);
});

it('recovers earlier bytes when a verified same-transaction write follows optimization', function (string $action) {
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 800, 600));
    $optimizer = app(OptimizeImage::class);
    $optimizer->handle($media, 620, 620, 80);
    $disk = Storage::disk('public');
    $private = Storage::disk('sunrice-test-trash');
    $state = $media->getAttributes();
    $files = $media->files();
    $prior = array_map($disk->get(...), $files);
    [$backupDisk, $backupPath] = $optimizer->backupLocation($media);
    $backup = $backupDisk->get($backupPath);

    DB::beginTransaction();
    try {
        expect($optimizer->handle($media, 400, 400, 75)['status'])->toBe('optimized');
        if ($action === 'restore first original') {
            expect(app(RestoreOriginalImage::class)->handle($media))->toBeTrue();
        } else {
            app(ReplaceMedia::class)->handle($media, UploadedFile::fake()->image('replacement.jpg', 560, 420));
            if (in_array($action, ['replace and optimize again', 'unrelated after optimizing again'], true)) {
                expect($optimizer->handle($media, 320, 320, 75)['status'])->toBe('optimized');
            }
        }
        expect($disk->get($media->path))->not->toBe($prior[0]);
        if (str_starts_with($action, 'unrelated')) {
            $disk->put($media->path, 'changed outside the media actions');
        }
    } finally {
        DB::rollBack();
    }

    expect($media->refresh()->getAttributes())->toBe($state)
        ->and($backupDisk->get($backupPath))->toBe($backup);
    if (str_starts_with($action, 'unrelated')) {
        expect($disk->get($media->path))->toBe('changed outside the media actions')
            ->and($private->allFiles('sunrice-media-trash/optimization-intents'))->not->toBe([]);
    } else {
        expect(array_map($disk->get(...), $files))->toBe($prior)
            ->and($private->allFiles())->toBe([]);
    }
})->with(['replace same path', 'restore first original', 'replace and optimize again', 'unrelated bytes', 'unrelated after optimizing again']);

it('cleans an optimized upload that disappears on caller rollback', function (bool $backup, bool $nested, bool $unrelated) {
    $live = Storage::disk('public');
    $private = Storage::disk('sunrice-test-trash');
    $unrelatedKey = 'sunrice-media-trash/optimization-intents/another-record';
    $private->put($unrelatedKey, 'unrelated evidence');
    $path = $backupPath = null;
    $mediaId = null;
    $attempt = function () use ($live, $private, $backup, $unrelated, &$path, &$backupPath, &$mediaId): void {
        $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 800, 600));
        $path = $media->path;
        $mediaId = $media->id;
        $optimizer = app(OptimizeImage::class);
        [$backupDisk, $backupPath] = $optimizer->backupLocation($media);
        expect($optimizer->handle($media, 300, 300, 75, backup: $backup)['status'])->toBe('optimized')
            ->and($private->allFiles('sunrice-media-trash/optimization-intents/'.$media->id))->toHaveCount(2)
            ->and($backupDisk->exists($backupPath))->toBe($backup);
        if ($unrelated) {
            $live->put($path, 'unrelated live content');
            $backupDisk->put($backupPath, 'unrelated backup content');
        }
        throw new RuntimeException('Reject the caller transaction.');
    };

    if ($nested) {
        DB::transaction(function () use ($attempt, &$mediaId): void {
            expect(fn () => DB::transaction($attempt))->toThrow(RuntimeException::class, 'Reject the caller transaction.')
                ->and(Media::withTrashed()->find($mediaId))->toBeNull();
        });
    } else {
        expect(fn () => DB::transaction($attempt))->toThrow(RuntimeException::class, 'Reject the caller transaction.');
    }

    expect(Media::withTrashed()->find($mediaId))->toBeNull()
        ->and($private->allFiles())->toBe([$unrelatedKey])
        ->and($private->get($unrelatedKey))->toBe('unrelated evidence')
        ->and($live->get($path))->toBe($unrelated ? 'unrelated live content' : null)
        ->and(Storage::disk('local')->get($backupPath))->toBe($unrelated ? 'unrelated backup content' : null);
})->with([
    'backup off' => [false, false, false],
    'backup on' => [true, false, false],
    'nested without backup' => [false, true, false],
    'nested with backup' => [true, true, false],
    'unrelated files' => [true, true, true],
]);

it('keeps ownership of a new upload backup after the optimization savepoint rolls back', function () {
    $live = Storage::disk('public');
    DB::beginTransaction();
    try {
        $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 800, 600));
        $path = $media->path;
        $hash = hash('sha256', $live->get($path));
        $optimizer = app(OptimizeImage::class);
        [$backupDisk, $backupPath] = $optimizer->backupLocation($media);
        expect(fn () => DB::transaction(function () use ($media, $optimizer): void {
            expect($optimizer->handle($media, 300, 300, 75)['status'])->toBe('optimized');
            throw new RuntimeException('The optimization savepoint rolled back.');
        }))->toThrow(RuntimeException::class, 'The optimization savepoint rolled back.')
            ->and($media->fresh()->width)->toBe(800)
            ->and(hash('sha256', $live->get($path)))->toBe($hash)
            ->and($backupDisk->exists($backupPath))->toBeTrue();
    } finally {
        DB::rollBack();
    }

    expect($media->fresh())->toBeNull()
        ->and($live->exists($path))->toBeFalse()
        ->and($backupDisk->exists($backupPath))->toBeFalse()
        ->and(Storage::disk('sunrice-test-trash')->allFiles())->toBe([]);
});

it('retains changed private optimization evidence when the caller rolls back a new upload', function () {
    $private = Storage::disk('sunrice-test-trash');
    DB::beginTransaction();
    try {
        $media = app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 800, 600));
        expect(app(OptimizeImage::class)->handle($media, 300, 300, 75, backup: false)['status'])->toBe('optimized');
        $keys = $private->allFiles('sunrice-media-trash/optimization-intents/'.$media->id);
        $snapshot = array_find($keys, fn (string $key): bool => str_ends_with($key, '.original'));
        $private->put($snapshot, 'unrelated snapshot bytes');
    } finally {
        DB::rollBack();
    }

    expect($media->fresh())->toBeNull()
        ->and($private->allFiles())->toBe($keys)
        ->and($private->get($snapshot))->toBe('unrelated snapshot bytes')
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});
