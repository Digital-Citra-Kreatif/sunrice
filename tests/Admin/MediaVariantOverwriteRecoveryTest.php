<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Media\MediaFileWrite;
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
