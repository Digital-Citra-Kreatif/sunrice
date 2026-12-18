<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Sunrice\Admin\Actions\Media\UploadMedia;
use Sunrice\Admin\Actions\Settings\SaveSettings;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Settings\SiteSettings;
use Sunrice\Cms\Structure\StructureExporter;
use Sunrice\StarterKit\Actions\MakeStarter;
use Sunrice\StarterKit\StarterWriteFailed;

use function Pest\Laravel\artisan;

beforeEach(function () {
    usePanel(fn ($panel) => $panel->plugin(CmsPlugin::make()));
    Storage::fake('public');
    $this->root = sys_get_temp_dir().'/sunrice-starter-writes-'.uniqid();
});

afterEach(function () {
    (new Filesystem)->deleteDirectory($this->root);
});

it('fails safely on false or partial writes and can retry over the same destination', function (string $file, bool $reportsFullLength) {
    $logo = app(UploadMedia::class)->handle(UploadedFile::fake()->image('logo.png', 80, 60));
    app(SaveSettings::class)->handle(new SiteSettings, ['logo' => $logo->id]);
    $directory = "{$this->root}/starter";
    $files = new Filesystem;
    $files->ensureDirectoryExists($directory);
    $files->put("{$directory}/user-notes.txt", 'existing user data');

    $partial = Mockery::mock(Filesystem::class)->makePartial();
    $partial->shouldReceive('put')->andReturnUsing(function (string $path, string $data) use ($file, $files, $reportsFullLength): int|false {
        if (! str_ends_with($path, '/'.$file)) {
            return $files->put($path, $data);
        }
        $files->put($path, substr($data, 0, 5));

        return $reportsFullLength ? strlen($data) : false;
    });
    $action = new MakeStarter(app(StructureExporter::class), $partial);
    app()->instance(MakeStarter::class, $action);

    artisan('sunrice:make-starter', ['name' => 'retry', '--to' => $directory, '--force' => true])
        ->expectsOutputToContain("Couldn't verify the starter file")
        ->assertFailed();

    expect($files->get("{$directory}/user-notes.txt"))->toBe('existing user data')
        ->and($files->exists("{$directory}/starter.json"))->toBeFalse()
        ->and($files->directories($this->root, []))->toBe([$directory])
        ->and(glob("{$this->root}/.sunrice-starter-*", GLOB_ONLYDIR))->toBe([]);

    $starter = (new MakeStarter(app(StructureExporter::class), $files))->handle('retry', $directory, force: true);
    expect($starter->mediaFiles())->toBe(["{$directory}/media/logo.png"])
        ->and($files->get($starter->mediaFiles()[0]))->toBe(Storage::disk($logo->disk)->get($logo->path));
})->with([
    'media write returns false' => ['media/logo.png', false],
    'media write reports full length with partial bytes' => ['media/logo.png', true],
    'manifest write reports full length with partial bytes' => ['site.json', true],
]);

it('puts the previous directory back when publishing the staged starter fails', function () {
    $directory = "{$this->root}/starter";
    $files = new Filesystem;
    $files->ensureDirectoryExists($directory);
    $files->put("{$directory}/user-notes.txt", 'existing user data');
    $failure = Mockery::mock(Filesystem::class)->makePartial();
    $failure->shouldReceive('moveDirectory')->andReturnUsing(function (string $from, string $to) use ($files, $directory): bool {
        if ($to === $directory && ! str_ends_with($from, '-previous')) {
            return false;
        }

        return $files->moveDirectory($from, $to);
    });

    expect(fn () => (new MakeStarter(app(StructureExporter::class), $failure))->handle('retry', $directory, force: true))
        ->toThrow(StarterWriteFailed::class, "Couldn't publish the starter");
    expect($files->get("{$directory}/user-notes.txt"))->toBe('existing user data')
        ->and($files->exists("{$directory}/starter.json"))->toBeFalse()
        ->and($files->directories($this->root, []))->toBe([$directory])
        ->and(glob("{$this->root}/.sunrice-starter-*", GLOB_ONLYDIR))->toBe([]);

    expect((new MakeStarter(app(StructureExporter::class), $files))->handle('retry', $directory, force: true)->name)->toBe('retry');
});

it('refuses a destination that is an input folder or contains one', function (bool $ancestor) {
    $files = new Filesystem;
    $public = "{$this->root}/public";
    $source = "{$public}/assets";
    $files->ensureDirectoryExists($source);
    $files->put("{$source}/site.css", 'fixture source bytes');
    app()->usePublicPath($public);

    expect(fn () => app(MakeStarter::class)->handle('starter', $ancestor ? $public : $source, public: ['assets'], force: true))
        ->toThrow(StarterWriteFailed::class, 'Choose an output folder that does not overlap');
    expect($files->get("{$source}/site.css"))->toBe('fixture source bytes');

    $sibling = "{$public}/assets-export";
    $starter = app(MakeStarter::class)->handle('starter', $sibling, public: ['assets']);
    expect($files->get("{$starter->path}/public/assets/site.css"))->toBe('fixture source bytes')
        ->and($files->get("{$source}/site.css"))->toBe('fixture source bytes');
})->with(['identical' => false, 'ancestor' => true]);

it('refuses the app root and its parent even with force', function (bool $ancestor) {
    $files = new Filesystem;
    $app = "{$this->root}/app";
    $files->ensureDirectoryExists($app);
    $files->put("{$app}/app-source.txt", 'fixture app bytes');
    $previous = app()->basePath();
    app()->setBasePath($app);
    try {
        expect(fn () => app(MakeStarter::class)->handle('starter', $ancestor ? $this->root : $app, force: true))
            ->toThrow(StarterWriteFailed::class, 'Choose an output folder that does not contain the app.');
    } finally {
        app()->setBasePath($previous);
    }
    expect($files->get("{$app}/app-source.txt"))->toBe('fixture app bytes');
})->with(['app root' => false, 'app parent' => true]);

it('protects a referenced local media file while allowing a sibling export on the same disk', function (bool $rootDestination) {
    $library = "{$this->root}/media-library";
    config([
        'sunrice-admin.media.disk' => 'starter-source',
        'filesystems.disks.starter-source' => ['driver' => 'local', 'root' => $library],
    ]);
    $logo = app(UploadMedia::class)->handle(UploadedFile::fake()->image('logo.png', 80, 60));
    app(SaveSettings::class)->handle(new SiteSettings, ['logo' => $logo->id]);
    $disk = Storage::disk('starter-source');
    $bytes = $disk->get($logo->path);
    $destination = $rootDestination ? $library : dirname($disk->path($logo->path));

    expect(fn () => app(MakeStarter::class)->handle('starter', $destination, force: true))
        ->toThrow(StarterWriteFailed::class, 'Choose an output folder that does not contain the media file logo.png.');
    expect($disk->get($logo->path))->toBe($bytes);

    $starter = app(MakeStarter::class)->handle('starter', "{$library}/exports/starter");
    expect(file_get_contents("{$starter->path}/media/logo.png"))->toBe($bytes)
        ->and($disk->get($logo->path))->toBe($bytes);
})->with(['file directory' => false, 'media disk root' => true]);

it('reports the retained recovery path when the previous directory cannot move back', function () {
    $directory = "{$this->root}/starter";
    $files = new Filesystem;
    $files->ensureDirectoryExists($directory);
    $files->put("{$directory}/user-notes.txt", 'existing user data');
    $failure = Mockery::mock(Filesystem::class)->makePartial();
    $failure->shouldReceive('moveDirectory')->andReturnUsing(
        fn (string $from, string $to): bool => $to !== $directory && $files->moveDirectory($from, $to),
    );
    $action = new MakeStarter(app(StructureExporter::class), $failure);

    $message = '';
    try {
        $action->handle('retry', $directory, force: true);
        $this->fail('The failed directory swap returned success.');
    } catch (StarterWriteFailed $e) {
        $message = $e->getMessage();
    }
    $paths = glob("{$this->root}/.sunrice-starter-*", GLOB_ONLYDIR);
    expect($paths)->toHaveCount(1)
        ->and($paths[0])->toEndWith('-previous')
        ->and($message)->toContain($paths[0])
        ->and($files->get("{$paths[0]}/user-notes.txt"))->toBe('existing user data');
});
