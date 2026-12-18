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
        ->and($files->directories($this->root, []))->toBe([$directory]);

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
        ->and($files->directories($this->root, []))->toBe([$directory]);

    expect((new MakeStarter(app(StructureExporter::class), $files))->handle('retry', $directory, force: true)->name)->toBe('retry');
});
