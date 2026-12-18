<?php

declare(strict_types=1);

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Sunrice\Admin\Actions\Media\DeleteMedia;
use Sunrice\Admin\Actions\Media\OptimizeImage;
use Sunrice\Admin\Actions\Media\ReplaceMedia;
use Sunrice\Admin\Actions\Media\RestoreOriginalImage;
use Sunrice\Admin\Actions\Media\UploadMedia;
use Sunrice\Admin\Actions\Settings\SaveSettings;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Media\MediaUsage;
use Sunrice\Admin\Media\MediaUsages;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Settings\BrandingSettings;
use Sunrice\Tests\Admin\Fixtures\DeferredMediaTransactionCallbacks;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;
use function Pest\Laravel\delete;
use function Pest\Laravel\getJson;
use function Pest\Laravel\post;

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    usePanel();
});

function usedFile(string $name = 'photo.jpg', int $width = 400, int $height = 300): Media
{
    return app(UploadMedia::class)->handle(UploadedFile::fake()->image($name, $width, $height));
}

it('keeps where files are used, per item and language', function () {
    [$a, $b] = [usedFile(), usedFile('b.jpg')];
    $usages = app(MediaUsages::class);

    $usages->sync('shop.product', '7', [$a->id, $b->id, $a->id, 999], 'Product: Kettle', '/admin/products/7/edit');
    $usages->sync('shop.product', '8', [$a->id], 'Product: Pan');
    expect($usages->of($a))->toBe([
        ['type' => 'shop.product', 'label' => 'Product: Kettle', 'url' => '/admin/products/7/edit'],
        ['type' => 'shop.product', 'label' => 'Product: Pan', 'url' => null],
    ]);

    // A new save replaces what the item used.
    $usages->sync('shop.product', '7', [$b->id], 'Product: Kettle');
    expect(count($usages->of($a)))->toBe(1)->and(count($usages->of($b)))->toBe(1);

    $usages->sync('shop.product', '8', [$b->id], 'Produk: Panci', null, 'id');
    $usages->forget('shop.product', '8', 'id');
    expect(count($usages->of($b)))->toBe(1);
    $usages->forget('shop.product', '8');
    expect(MediaUsage::query()->where('item_id', '8')->count())->toBe(0);
});

it('asks before deleting a file in use, and shows where', function () {
    $file = usedFile();
    app(MediaUsages::class)->sync('shop.product', '7', [$file->id], 'Product: Kettle');
    $file->delete();

    expect(fn () => app(DeleteMedia::class)->handle($file))->toThrow(ValidationException::class, 'photo.jpg is used by Product: Kettle');

    actingAs(adminUser(Panel::ACCESS, 'sunrice.media.view', 'sunrice.media.delete'));
    getJson("/admin/media/{$file->id}/usages")->assertJson(['usages' => [['label' => 'Product: Kettle']]]);
    delete("/admin/media/{$file->id}/force")->assertSessionHasErrors('media');
    post('/admin/media/bulk', ['action' => 'delete', 'ids' => [$file->id]])->assertSessionHas('success', '0 files permanently deleted. 1 in use was kept: open it to see where, and delete it from there.');
    expect(Media::withTrashed()->find($file->id))->not->toBeNull();

    delete("/admin/media/{$file->id}/force", ['force' => true])->assertSessionHasNoErrors();
    expect(Media::withTrashed()->find($file->id))->toBeNull()->and(MediaUsage::query()->count())->toBe(0);
});

it('records the branding logo, browser icon and sign-in image as used, so they aren\'t deleted by mistake', function () {
    [$logo, $icon, $image] = [usedFile('logo.png'), usedFile('icon.png'), usedFile('login.jpg')];

    app(SaveSettings::class)->handle(app(BrandingSettings::class), ['logo' => $logo->id, 'favicon' => $icon->id, 'loginImage' => $image->id]);
    $used = ['type' => 'sunrice.settings', 'label' => 'Settings: Branding', 'url' => route('sunrice.admin.settings.edit', 'branding')];
    expect(app(MediaUsages::class)->of($logo))->toBe([$used])
        ->and(app(MediaUsages::class)->of($icon))->toBe([$used])
        ->and(app(MediaUsages::class)->of($image))->toBe([$used]);
    expect(fn () => app(DeleteMedia::class)->handle($logo))->toThrow(ValidationException::class);

    // Through the Settings page too; a cleared picker frees the file.
    actingAs(adminUser(Panel::ACCESS, 'sunrice.settings.branding'));
    $this->put(route('sunrice.admin.settings.update', 'branding'), [...app(BrandingSettings::class)->toArray(), 'name' => 'Acme', 'logo' => null])->assertSessionHasNoErrors();
    expect(app(MediaUsages::class)->of($logo->refresh()))->toBe([])
        ->and(app(MediaUsages::class)->of($icon))->toBe([$used]);
});

it('records settings media on every save', function () {
    $logo = usedFile('logo.png');
    // Stored before usages were recorded (or saved since without a change).
    app(BrandingSettings::class)->fill(['logo' => $logo->id])->save();
    expect(app(MediaUsages::class)->of($logo))->toBe([]);

    // Saved again, unchanged: recorded.
    app(SaveSettings::class)->handle(app(BrandingSettings::class), app(BrandingSettings::class)->toArray());
    expect(app(MediaUsages::class)->of($logo))->toBe([['type' => 'sunrice.settings', 'label' => 'Settings: Branding', 'url' => route('sunrice.admin.settings.edit', 'branding')]]);
});

it('shrinks big images in place, keeps the original and puts it back', function () {
    $file = usedFile('big.jpg', 3000, 2000);
    $before = $file->size;
    $path = $file->path;

    $result = app(OptimizeImage::class)->handle($file, 1200, 1200, 70);
    $file->refresh();
    expect($result['status'])->toBe('optimized')
        ->and([$file->width, $file->height])->toBe([1200, 800])
        ->and($file->path)->toBe($path)
        ->and($file->version)->toBe(2)
        ->and(Storage::disk('local')->exists('sunrice-originals/'.$path))->toBeTrue();

    // A second run doesn't touch the kept original.
    app(OptimizeImage::class)->handle($file, 600, 600, 70);
    expect(app(RestoreOriginalImage::class)->handle($file->refresh()))->toBeTrue();
    expect([$file->width, $file->height, $file->size])->toBe([3000, 2000, $before])
        ->and(Storage::disk('local')->exists('sunrice-originals/'.$path))->toBeFalse();
});

it('keeps the original backup when writing a restore fails verification', function (bool $reportsSuccess) {
    $media = usedFile('photo.jpg', 600, 400);
    app(OptimizeImage::class)->handle($media, 250, 250, 70);
    $media->refresh();
    [$backupDisk, $backupPath] = OptimizeImage::backupLocation($media);
    $original = $backupDisk->get($backupPath);
    $disk = Storage::disk('public');
    $optimized = $disk->get($media->path);
    $failingDisk = Mockery::mock(FilesystemAdapter::class, [$disk->getDriver(), $disk->getAdapter(), $disk->getConfig()])->makePartial();
    $failingDisk->shouldReceive('put')->once()->andReturnUsing(function () use ($disk, $media, $reportsSuccess): bool {
        $disk->put($media->path, 'incomplete restore');

        return $reportsSuccess;
    });
    Storage::set('public', $failingDisk);

    expect(fn () => app(RestoreOriginalImage::class)->handle($media))
        ->toThrow(RuntimeException::class, 'The restored image could not be verified.');
    expect($media->fresh()->getAttributes())->toBe($media->getAttributes())
        ->and($backupDisk->get($backupPath))->toBe($original)
        ->and($disk->get($media->path))->toBe($optimized);

    Storage::set('public', $disk);
    expect(app(RestoreOriginalImage::class)->handle($media))->toBeTrue()
        ->and($disk->get($media->path))->toBe($original)
        ->and($backupDisk->exists($backupPath))->toBeFalse()
        ->and($media->width)->toBe(600);
})->with(['false write' => false, 'incomplete write' => true]);

it('keeps an unreadable backup and leaves the optimized image untouched', function () {
    $media = usedFile('photo.jpg', 600, 400);
    app(OptimizeImage::class)->handle($media, 250, 250, 70);
    $media->refresh();
    [$backupDisk, $backupPath] = OptimizeImage::backupLocation($media);
    $backupDisk->put($backupPath, 'unreadable image');
    $disk = Storage::disk('public');
    $optimized = $disk->get($media->path);

    expect(fn () => app(RestoreOriginalImage::class)->handle($media))
        ->toThrow(RuntimeException::class, 'The original image backup could not be read.');
    expect($media->fresh()->getAttributes())->toBe($media->getAttributes())
        ->and($disk->get($media->path))->toBe($optimized)
        ->and($backupDisk->get($backupPath))->toBe('unreadable image');
});

it('restores a missing live object from the original backup', function () {
    $media = usedFile('photo.jpg', 600, 400);
    app(OptimizeImage::class)->handle($media, 250, 250, 70);
    [$backupDisk, $backupPath] = OptimizeImage::backupLocation($media);
    $original = $backupDisk->get($backupPath);
    $disk = Storage::disk('public');
    $disk->delete($media->path);

    expect(app(RestoreOriginalImage::class)->handle($media))->toBeTrue()
        ->and($disk->get($media->path))->toBe($original)
        ->and($media->width)->toBe(600)
        ->and($backupDisk->exists($backupPath))->toBeFalse();
});

it('does not treat an unreadable live object as a missing one', function () {
    $media = usedFile('photo.jpg', 600, 400);
    app(OptimizeImage::class)->handle($media, 250, 250, 70);
    [$backupDisk, $backupPath] = OptimizeImage::backupLocation($media);
    $original = $backupDisk->get($backupPath);
    $disk = Storage::disk('public');
    $optimized = $disk->get($media->path);
    $unreadableDisk = Mockery::mock(FilesystemAdapter::class, [$disk->getDriver(), $disk->getAdapter(), $disk->getConfig()])->makePartial();
    $unreadableDisk->shouldReceive('readStream')->once()->with($media->path)->andReturnNull();
    $unreadableDisk->shouldNotReceive('put');
    Storage::set('public', $unreadableDisk);

    expect(fn () => app(RestoreOriginalImage::class)->handle($media))->toThrow(RuntimeException::class, 'Could not read media file');
    expect($disk->get($media->path))->toBe($optimized)
        ->and($backupDisk->get($backupPath))->toBe($original);
});

it('removes a restored missing object on rollback unless a newer version owns the key', function (bool $newerVersion) {
    $media = usedFile('photo.jpg', 600, 400);
    $optimizer = app(OptimizeImage::class);
    $optimizer->handle($media, 250, 250, 70);
    [$backupDisk, $backupPath] = OptimizeImage::backupLocation($media);
    $original = $backupDisk->get($backupPath);
    $disk = Storage::disk('public');
    $disk->delete($media->path);
    $callbacks = $newerVersion ? DeferredMediaTransactionCallbacks::install() : null;

    DB::beginTransaction();
    expect(app(RestoreOriginalImage::class)->handle($media))->toBeTrue()
        ->and($disk->get($media->path))->toBe($original);
    DB::rollBack();

    if ($callbacks !== null) {
        $callbacks->defer = false;
        $optimizer->handle($media->refresh(), 150, 150, 70);
        $newer = $disk->get($media->path);
        $callbacks->flush();
        expect($media->fresh()->version)->toBe(3)
            ->and($disk->get($media->path))->toBe($newer);
    } else {
        expect($media->fresh()->version)->toBe(2)
            ->and($disk->exists($media->path))->toBeFalse();
    }
    expect($backupDisk->get($backupPath))->toBe($original);
})->with(['no newer version' => false, 'newer version' => true]);

it('keeps the original backup across a failed save or a caller rollback', function (bool $rejectSave) {
    $media = usedFile('photo.jpg', 600, 400);
    app(OptimizeImage::class)->handle($media, 250, 250, 70);
    $before = $media->refresh()->getAttributes();
    $disk = Storage::disk('public');
    $optimized = $disk->get($media->path);
    [$backupDisk, $backupPath] = OptimizeImage::backupLocation($media);
    $original = $backupDisk->get($backupPath);

    if ($rejectSave) {
        Media::updated(fn () => throw new RuntimeException('Cannot save restored metadata.'));
        expect(fn () => app(RestoreOriginalImage::class)->handle($media))
            ->toThrow(RuntimeException::class, 'Cannot save restored metadata.');
    } else {
        DB::beginTransaction();
        expect(app(RestoreOriginalImage::class)->handle($media))->toBeTrue()
            ->and($backupDisk->get($backupPath))->toBe($original);
        DB::rollBack();
    }

    expect($media->fresh()->getAttributes())->toBe($before)
        ->and($backupDisk->get($backupPath))->toBe($original)
        ->and($disk->get($media->path))->toBe($optimized);
})->with(['failed save' => true, 'caller rollback' => false]);

it('keeps both verified images available if restore compensation cannot write', function () {
    $media = usedFile('photo.jpg', 600, 400);
    app(OptimizeImage::class)->handle($media, 250, 250, 70);
    [$backupDisk, $backupPath] = OptimizeImage::backupLocation($media);
    $original = $backupDisk->get($backupPath);
    $disk = Storage::disk('public');
    $optimized = $disk->get($media->path);
    $failingDisk = Mockery::mock(FilesystemAdapter::class, [$disk->getDriver(), $disk->getAdapter(), $disk->getConfig()])->makePartial();
    $failingDisk->shouldReceive('put')->once()->andReturnUsing(function () use ($disk, $media): false {
        $disk->put($media->path, 'incomplete restore');

        return false;
    });
    $failingDisk->shouldReceive('writeStream')->once()->andReturnFalse();
    Storage::set('public', $failingDisk);
    Log::spy();

    expect(fn () => app(RestoreOriginalImage::class)->handle($media))
        ->toThrow(RuntimeException::class, 'The restored image could not be verified.');

    $recoveryDisk = Storage::disk('sunrice-test-trash');
    $paths = $recoveryDisk->allFiles('sunrice-media-trash/restores');
    expect($paths)->toHaveCount(1)
        ->and($recoveryDisk->get($paths[0]))->toBe($optimized)
        ->and($backupDisk->get($backupPath))->toBe($original);
    Log::shouldHaveReceived('error')->with('Sunrice could not clean up a media file write', Mockery::on(
        fn (array $context): bool => $context['recovery_path'] === $paths[0] && $context['path'] === $media->path,
    ))->once();
});

it('keeps the backup of a newer optimization when older restore cleanup runs', function () {
    $media = usedFile('photo.jpg', 600, 400);
    $optimizer = app(OptimizeImage::class);
    $optimizer->handle($media, 250, 250, 70);
    [$backupDisk, $backupPath] = OptimizeImage::backupLocation($media);
    $original = $backupDisk->get($backupPath);
    $callbacks = DeferredMediaTransactionCallbacks::install();

    expect(app(RestoreOriginalImage::class)->handle($media))->toBeTrue();
    $callbacks->defer = false;
    $optimizer->handle($media, 150, 150, 70);
    $disk = Storage::disk('public');
    $newer = $disk->get($media->path);

    $callbacks->flush();

    expect($media->fresh()->version)->toBe(4)
        ->and($disk->get($media->path))->toBe($newer)
        ->and($backupDisk->get($backupPath))->toBe($original);
});

it('does not overwrite a newer optimization during delayed restore rollback', function () {
    $media = usedFile('photo.jpg', 600, 400);
    $optimizer = app(OptimizeImage::class);
    $optimizer->handle($media, 250, 250, 70);
    $callbacks = DeferredMediaTransactionCallbacks::install();
    $rejectOnce = true;
    Media::updated(function () use (&$rejectOnce): void {
        if ($rejectOnce) {
            $rejectOnce = false;
            throw new RuntimeException('Cannot save restored metadata.');
        }
    });

    expect(fn () => app(RestoreOriginalImage::class)->handle($media))
        ->toThrow(RuntimeException::class, 'Cannot save restored metadata.');
    $callbacks->defer = false;
    $optimizer->handle($media, 150, 150, 70);
    $disk = Storage::disk('public');
    $newer = $disk->get($media->path);

    $callbacks->flush();

    expect($media->fresh()->version)->toBe(3)
        ->and($disk->get($media->path))->toBe($newer);
});

it('skips what it can\'t make smaller, and forgets the original when replaced', function () {
    $svg = app(UploadMedia::class)->handle(UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>'));
    expect(app(OptimizeImage::class)->handle($svg, 100, 100, 70)['status'])->toBe('skipped');

    $file = usedFile('big.jpg', 3000, 2000);
    app(OptimizeImage::class)->handle($file, 1200, 1200, 70);
    app(ReplaceMedia::class)->handle($file->refresh(), UploadedFile::fake()->image('new.jpg', 500, 500));
    expect(Storage::disk('local')->exists('sunrice-originals/'.$file->path))->toBeFalse();
});

it('optimizes from the console, with a dry run and restore', function () {
    $file = usedFile('big.jpg', 3000, 2000);

    artisan('sunrice:optimize-images --dry-run --max-width=1000')->expectsOutputToContain('Would optimize 1 image')->assertSuccessful();
    expect($file->refresh()->width)->toBe(3000);

    artisan('sunrice:optimize-images', ['--max-width' => 1000, '--max-height' => 1000, '--id' => [$file->id]])->expectsOutputToContain('Optimized 1 image')->assertSuccessful();
    expect($file->refresh()->width)->toBe(1000);

    artisan('sunrice:optimize-images --restore')->expectsOutputToContain('Put back 1 original.')->assertSuccessful();
    expect($file->refresh()->width)->toBe(3000);
    artisan('sunrice:optimize-images --quality=500')->assertFailed();
});
