<?php

declare(strict_types=1);

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Sunrice\Admin\Actions\Media\UploadMedia;
use Sunrice\Admin\Events\MediaUploaded;
use Sunrice\Admin\Media\Jobs\GenerateImageSizes;
use Sunrice\Admin\Media\Media;

beforeEach(function () {
    Storage::fake('public');
    config(['sunrice-admin.media.disk' => 'public', 'sunrice-admin.media.queue' => false]);
});

it('rejects an upload when storage leaves incomplete bytes', function (string $failure) {
    Event::fake([MediaUploaded::class]);
    $disk = Storage::disk('public');
    $partial = Mockery::mock(FilesystemAdapter::class, [$disk->getDriver(), $disk->getAdapter(), $disk->getConfig()])->makePartial();
    $partial->shouldReceive('putFileAs')->once()->andReturnUsing(function (string $directory, UploadedFile $file, string $name) use ($disk, $failure): string|false {
        $path = "{$directory}/{$name}";
        $disk->put($path, 'incomplete upload');
        if ($failure === 'throws') {
            throw new RuntimeException('The storage adapter failed during upload.');
        }

        return $failure === 'reports success' ? $path : false;
    });
    Storage::set('public', $partial);

    expect(fn () => app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 600, 400)))
        ->toThrow($failure === 'throws' ? RuntimeException::class : ValidationException::class);
    expect(Media::query()->count())->toBe(0)
        ->and($disk->allFiles())->toBe([]);
    Event::assertNotDispatched(MediaUploaded::class);
})->with(['returns false', 'throws', 'reports success']);

it('removes a verified upload after its database save fails', function () {
    Media::created(fn () => throw new RuntimeException('Cannot save uploaded metadata.'));

    expect(fn () => app(UploadMedia::class)->handle(UploadedFile::fake()->image('photo.jpg', 600, 400)))
        ->toThrow(RuntimeException::class, 'Cannot save uploaded metadata.');
    expect(Media::query()->count())->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('removes an upload if its caller rolls back before generating sizes', function () {
    Event::fake([MediaUploaded::class]);
    $disk = Storage::disk('public');

    DB::beginTransaction();
    $file = UploadedFile::fake()->image('photo.jpg', 600, 400);
    $media = app(UploadMedia::class)->handle($file);
    expect($disk->allFiles())->toBe([$media->path])
        ->and($disk->get($media->path))->toBe(file_get_contents($file->getPathname()))
        ->and($media->sizes)->toBe([]);
    DB::rollBack();

    expect(Media::query()->count())->toBe(0)
        ->and($disk->allFiles())->toBe([]);
    Event::assertNotDispatched(MediaUploaded::class);
});

it('publishes the upload event and starts variants after the outermost caller commits', function (bool $queued) {
    config(['sunrice-admin.media.queue' => $queued]);
    if ($queued) {
        Queue::fake();
    }
    $events = [];
    Event::listen(MediaUploaded::class, function (MediaUploaded $event) use (&$events): void {
        $events[] = [$event->media->id, count($event->media->sizes)];
    });
    $disk = Storage::disk('public');

    $media = DB::transaction(function () use (&$events, $disk, $queued): Media {
        $media = DB::transaction(fn (): Media => app(UploadMedia::class)->handle(
            UploadedFile::fake()->image('photo.jpg', 600, 400),
        ));
        expect($events)->toBe([])
            ->and($disk->allFiles())->toBe([$media->path]);
        if ($queued) {
            Queue::assertNotPushed(GenerateImageSizes::class);
        }

        return $media;
    });

    expect($events)->toBe([[$media->id, $queued ? 0 : 3]]);
    if ($queued) {
        Queue::assertPushed(GenerateImageSizes::class, fn (GenerateImageSizes $job): bool => $job->mediaId === $media->id);
        expect($disk->allFiles())->toBe([$media->path]);
    } else {
        $disk->assertExists($media->refresh()->files());
        expect($disk->allFiles())->toEqualCanonicalizing($media->files());
    }
})->with(['sync sizes' => false, 'queued sizes' => true]);
