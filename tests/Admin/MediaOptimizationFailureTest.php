<?php

declare(strict_types=1);

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Sunrice\Admin\Actions\Media\OptimizeImage;
use Sunrice\Admin\Actions\Media\ReplaceMedia;
use Sunrice\Admin\Actions\Media\UploadMedia;
use Sunrice\Admin\Media\Media;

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
