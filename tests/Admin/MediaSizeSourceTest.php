<?php

declare(strict_types=1);

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Sunrice\Admin\Media\Jobs\GenerateImageSizes;
use Sunrice\Admin\Media\Media;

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
