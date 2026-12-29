<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Sunrice\Admin\Actions\Media\UploadMedia;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Media\MediaFolder;
use Sunrice\Admin\Panel;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    config(['sunrice-admin.media.trash_disk' => 'local']); // the default (tests/Pest.php fakes another)
    usePanel();
});

/** Signed in with the panel and these media permissions ("view", "upload" …). */
function mediaUser(string ...$abilities): void
{
    actingAs(adminUser(Panel::ACCESS, ...array_map(fn ($a) => "sunrice.media.{$a}", $abilities)));
}

function mediaFile(string $name = 'photo.jpg', ?MediaFolder $folder = null): Media
{
    return app(UploadMedia::class)->handle(UploadedFile::fake()->image($name, 400, 300), ['folder_id' => $folder?->id]);
}

it('adds the Media page and its permissions, and can leave them out', function () {
    expect(array_keys(app(Panel::class)->getPermissions()))->toContain('sunrice.media.view', 'sunrice.media.upload', 'sunrice.media.update', 'sunrice.media.delete');

    mediaUser();
    get('/admin/media')->assertForbidden();
    get('/admin')->assertInertia(fn (Assert $page) => $page->where('navigation', []));

    mediaUser('view');
    get('/admin')->assertInertia(fn (Assert $page) => $page->where('navigation.0.items.0.url', 'media'));
    get('/admin/media')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Media/Index', shouldExist: false)
        ->where('can', ['upload' => false, 'update' => false, 'delete' => false]));
    post('/admin/media', ['file' => UploadedFile::fake()->image('a.jpg')])->assertForbidden();

    $panel = Panel::make()->mediaLibrary(false)->aiAccess(false);
    $panel->boot();
    expect(array_keys($panel->getPermissions()))->not->toContain('sunrice.media.view');
});

it('browses folders, searches everywhere and filters by type', function () {
    $trips = MediaFolder::query()->create(['name' => 'Trips']);
    $bali = MediaFolder::query()->create(['name' => 'Bali', 'parent_id' => $trips->id]);
    mediaFile('logo.png');
    mediaFile('beach.jpg', $bali);
    app(UploadMedia::class)->handle(UploadedFile::fake()->create('menu.pdf', 10, 'application/pdf'));
    mediaUser('view');

    get('/admin/media')->assertInertia(fn (Assert $page) => $page
        ->where('folders', [['id' => $trips->id, 'name' => 'Trips']])
        ->where('media.total', 2)
        ->where('media.from', 1)
        ->where('media.to', 2)
        ->where('tree', [['id' => $trips->id, 'name' => 'Trips', 'depth' => 0], ['id' => $bali->id, 'name' => 'Bali', 'depth' => 1]]));

    get("/admin/media?folder={$bali->id}")->assertInertia(fn (Assert $page) => $page
        ->where('path', [['id' => $trips->id, 'name' => 'Trips'], ['id' => $bali->id, 'name' => 'Bali']])
        ->where('media.total', 1)
        ->where('media.data.0.title', 'beach')
        ->where('media.data.0.thumbnail', fn ($url) => str_contains($url, '-thumbnail.jpg')));

    get('/admin/media?search=BEA')->assertInertia(fn (Assert $page) => $page->where('media.total', 1)->where('folders', []));
    get('/admin/media?search=%25')->assertInertia(fn (Assert $page) => $page->where('media.total', 0)->where('media.from', null)->where('media.to', null));
    get('/admin/media?type=document')->assertInertia(fn (Assert $page) => $page->where('media.data.0.filename', 'menu.pdf')->where('media.total', 1));
    get('/admin/media?type=image')->assertInertia(fn (Assert $page) => $page->where('media.total', 1));
    get('/admin/media?type=nope')->assertSessionHasErrors('type');
});

it('lists media move destinations in sibling name order through depth twenty', function () {
    $other = MediaFolder::query()->create(['name' => 'Other']);
    $archive = MediaFolder::query()->create(['name' => 'Archive']);
    $zebra = MediaFolder::query()->create(['name' => 'Zebra', 'parent_id' => $archive->id]);
    $alpha = MediaFolder::query()->create(['name' => 'Alpha', 'parent_id' => $archive->id]);
    $parent = $alpha;
    $tree = [
        ['id' => $archive->id, 'name' => 'Archive', 'depth' => 0],
        ['id' => $alpha->id, 'name' => 'Alpha', 'depth' => 1],
    ];
    for ($depth = 2; $depth <= 20; $depth++) {
        $parent = MediaFolder::query()->create(['name' => "Level {$depth}", 'parent_id' => $parent->id]);
        $tree[] = ['id' => $parent->id, 'name' => $parent->name, 'depth' => $depth];
    }
    $beyond = MediaFolder::query()->create(['name' => 'Level 21', 'parent_id' => $parent->id]);
    $tree[] = ['id' => $zebra->id, 'name' => 'Zebra', 'depth' => 1];
    $tree[] = ['id' => $other->id, 'name' => 'Other', 'depth' => 0];
    mediaUser('view', 'update');

    get("/admin/media?folder={$parent->id}")->assertInertia(fn (Assert $page) => $page
        ->where('tree', $tree)
        ->where('folders', [['id' => $beyond->id, 'name' => 'Level 21']])
        ->has('path', 21)
        ->where('path.20', ['id' => $parent->id, 'name' => 'Level 20']));
});

it('offers bulk selection permissions to users who can move or trash media', function (string $ability) {
    mediaFile('selectable.jpg');
    mediaUser('view', $ability);

    get('/admin/media')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('media.data', 1)
        ->where('can', ['upload' => false, 'update' => $ability === 'update', 'delete' => $ability === 'delete']));
})->with(['update', 'delete']);

it('includes the original filename and size even when a file has no title', function () {
    $file = mediaFile('Untitled.png');
    $file->forceFill(['title' => null])->save();
    mediaUser('view');

    get('/admin/media')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('media.data.0.title', null)
        ->where('media.data.0.filename', 'Untitled.png')
        ->where('media.data.0.size', $file->size));
});

it('uploads into a folder, edits details and replaces the file', function () {
    $folder = MediaFolder::query()->create(['name' => 'Logos']);
    mediaUser('view', 'upload');
    post('/admin/media', ['file' => UploadedFile::fake()->image('Logo.png', 200, 200), 'folder_id' => $folder->id])
        ->assertRedirect()->assertSessionHasNoErrors();
    $media = Media::query()->sole();
    expect($media->folder_id)->toBe($folder->id)
        ->and($media->title)->toBe('Logo')
        ->and($media->uploaded_by)->toBe((string) auth()->id());

    // A title and alternative text may come with the file; empty ones mean none.
    post('/admin/media', ['file' => UploadedFile::fake()->image('sun.jpg', 20, 20), 'title' => ' The sun ', 'alt' => 'A sun over the sea'])->assertSessionHasNoErrors();
    expect(Media::query()->latest('id')->first())->title->toBe('The sun')->alt->toBe('A sun over the sea');
    post('/admin/media', ['file' => UploadedFile::fake()->image('moon.jpg', 20, 20), 'title' => '', 'alt' => ''])->assertSessionHasNoErrors();
    expect(Media::query()->latest('id')->first())->title->toBe('moon')->alt->toBeNull();
    post('/admin/media', ['file' => UploadedFile::fake()->image('x.jpg', 20, 20), 'title' => str_repeat('x', 251)])->assertSessionHasErrors('title');
    post('/admin/media', ['file' => UploadedFile::fake()->image('x.jpg', 20, 20), 'alt' => ['no']])->assertSessionHasErrors('alt');

    post('/admin/media', ['file' => UploadedFile::fake()->createWithContent('x.php', '<?php')])->assertSessionHasErrors('file');
    put("/admin/media/{$media->id}", ['title' => 'Logo'])->assertForbidden();

    mediaUser('view', 'update');
    put("/admin/media/{$media->id}", ['title' => ' Our logo ', 'alt' => 'A sun', 'caption' => '', 'folder_id' => 999])->assertSessionHas('success');
    expect($media->fresh())->title->toBe('Our logo')->alt->toBe('A sun')->caption->toBeNull()->folder_id->toBe($folder->id);

    post("/admin/media/{$media->id}/replace", ['file' => UploadedFile::fake()->image('new.png', 50, 50)])->assertSessionHas('success', 'File replaced.');
    expect($media->fresh())->version->toBe(2)->width->toBe(50);
});

it('trashes, restores and permanently deletes, one or many', function () {
    $one = mediaFile('one.jpg');
    $two = mediaFile('two.jpg');
    mediaUser('view', 'update');
    delete("/admin/media/{$one->id}")->assertForbidden();
    post('/admin/media/bulk', ['action' => 'trash', 'ids' => [$one->id]])->assertForbidden();

    mediaUser('view', 'delete');
    delete("/admin/media/{$one->id}")->assertSessionHas('success', 'Moved to the trash.');
    get('/admin/media')->assertInertia(fn (Assert $page) => $page->where('media.total', 1)->where('media.data.0.id', $two->id));
    get('/admin/media?status=trashed')->assertInertia(fn (Assert $page) => $page->where('media.total', 1)->where('media.data.0.trashed', true));
    post("/admin/media/{$one->id}/restore")->assertSessionHas('success', 'Restored.');
    delete("/admin/media/{$one->id}/force")->assertNotFound(); // only from the trash

    post('/admin/media/bulk', ['action' => 'trash', 'ids' => [$one->id, $two->id]])->assertSessionHas('success', '2 files moved to the trash.');
    post('/admin/media/bulk', ['action' => 'delete', 'ids' => [$one->id, $two->id, 999]])->assertSessionHas('success', '2 files permanently deleted.');
    expect(Media::withTrashed()->count())->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('organises folders: create, rename, move files, delete without losing anything', function () {
    mediaUser('view', 'update');
    post('/admin/media/folders', ['name' => 'Trips'])->assertSessionHas('success', 'Folder "Trips" created.');
    post('/admin/media/folders', ['name' => 'Trips'])->assertSessionHasErrors(['name' => 'There is already a folder called "Trips" here.']);
    $trips = MediaFolder::query()->sole();
    post('/admin/media/folders', ['name' => 'Bali', 'parent_id' => $trips->id]);
    $bali = MediaFolder::query()->where('name', 'Bali')->sole();
    put("/admin/media/folders/{$bali->id}", ['name' => 'Lombok'])->assertSessionHas('success');
    expect($bali->fresh()->name)->toBe('Lombok');

    $photo = mediaFile('photo.jpg');
    post('/admin/media/bulk', ['action' => 'move', 'ids' => [$photo->id], 'folder_id' => $trips->id])->assertSessionHas('success', '1 file moved.');
    expect($photo->fresh()->folder_id)->toBe($trips->id);

    delete("/admin/media/folders/{$trips->id}")->assertRedirect('/admin/media');
    expect($photo->fresh()->folder_id)->toBeNull()
        ->and($bali->fresh()->parent_id)->toBeNull()
        ->and(MediaFolder::query()->count())->toBe(1);

    mediaUser('view', 'upload');
    post('/admin/media/folders', ['name' => 'Nope'])->assertForbidden();
});

it('warns uploaders when the public disk\'s storage link is missing', function () {
    $root = sys_get_temp_dir().'/sunrice-media-'.uniqid();
    $link = sys_get_temp_dir().'/sunrice-link-'.uniqid();
    config([
        'filesystems.disks.media-test' => ['driver' => 'local', 'root' => $root, 'url' => '/storage', 'visibility' => 'public'],
        'filesystems.links' => [$link => $root],
        'sunrice-admin.media.disk' => 'media-test',
    ]);

    mediaUser('view', 'upload');
    get('/admin/media')->assertInertia(fn (Assert $page) => $page->where('storageLinkMissing', true));

    mkdir($link);
    get('/admin/media')->assertInertia(fn (Assert $page) => $page->where('storageLinkMissing', false));
    rmdir($link);

    // Nobody who can't upload is told; other disks never are.
    mediaUser('view');
    get('/admin/media')->assertInertia(fn (Assert $page) => $page->where('storageLinkMissing', false));
    config(['sunrice-admin.media.disk' => 'public']);
    mediaUser('view', 'upload');
    get('/admin/media')->assertInertia(fn (Assert $page) => $page->where('storageLinkMissing', false));
});

it('takes alt text and captions in the content\'s other languages, when a plugin gives them', function () {
    $media = mediaFile();
    mediaUser('view', 'update');
    get('/admin/media')->assertInertia(fn (Assert $page) => $page->where('locales', [])->where('mainLocale', null));
    // Without content languages, translations are ignored.
    put("/admin/media/{$media->id}", ['alt' => 'A sun', 'translations' => ['id' => ['alt' => 'Matahari']]])->assertSessionHas('success');
    expect($media->fresh()?->translations)->toBeNull();
});

it('keeps alt text and captions per content language', function () {
    $this->app->forgetInstance(Panel::class);
    usePanel(fn (Panel $panel) => $panel->contentLocales(fn (): array => ['en' => 'English', 'id' => 'Indonesian']));
    $media = mediaFile();
    $media->update(['alt' => 'A sun']);
    mediaUser('view', 'update');
    // The main language first in the language tabs, the others after it.
    get('/admin/media')->assertInertia(fn (Assert $page) => $page->where('locales', [['code' => 'id', 'name' => 'Indonesian']])
        ->where('mainLocale', ['code' => 'en', 'name' => 'English']));
    put("/admin/media/{$media->id}", ['translations' => ['id' => ['alt' => ' Matahari ', 'caption' => ''], 'fr' => ['alt' => 'Soleil']]])->assertSessionHas('success');
    $media = $media->fresh();
    expect($media?->translations)->toBe(['id' => ['alt' => 'Matahari']])
        ->and($media?->altIn('id'))->toBe('Matahari')
        ->and($media?->altIn('en'))->toBe('A sun')
        ->and($media?->captionIn('id'))->toBeNull();
    app()->setLocale('id');
    expect($media?->altIn())->toBe('Matahari');
    app()->setLocale('en');
    put("/admin/media/{$media?->id}", ['translations' => ['id' => ['alt' => '']]])->assertSessionHas('success');
    expect($media?->fresh()?->translations)->toBeNull();
    put("/admin/media/{$media?->id}", ['translations' => ['id' => ['alt' => str_repeat('x', 251)]]])->assertSessionHasErrors('translations.id.alt');
});

it('renames a folder that moves up to where its name is taken, when its folder is deleted', function () {
    mediaUser('view', 'update');
    $photos = MediaFolder::query()->create(['name' => 'Photos']);
    $archive = MediaFolder::query()->create(['name' => 'Archive']);
    $old = MediaFolder::query()->create(['name' => 'Photos', 'parent_id' => $archive->id]);
    $file = mediaFile('old.jpg', $old);

    delete("/admin/media/folders/{$archive->id}")->assertRedirect('/admin/media');

    expect(MediaFolder::query()->whereNull('parent_id')->orderBy('name')->pluck('name')->all())->toBe(['Photos', 'Photos (2)'])
        ->and($photos->fresh()?->name)->toBe('Photos')
        ->and($file->fresh()?->folder_id)->toBe($old->id);
});
