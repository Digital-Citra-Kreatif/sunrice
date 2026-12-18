<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Sunrice\Admin\Actions\Media\UploadMedia;
use Sunrice\Cms\Actions\Entries\CreateEntry;
use Sunrice\Cms\Actions\Entries\CreateTranslation;
use Sunrice\Cms\Actions\Entries\PublishEntry;
use Sunrice\Cms\Actions\Entries\SaveDraft;
use Sunrice\Cms\Actions\Menus\SaveMenu;
use Sunrice\Cms\Actions\Terms\SaveTerm;
use Sunrice\Cms\Content;
use Sunrice\Cms\Models\Blueprint;
use Sunrice\Cms\Models\Collection;
use Sunrice\Cms\Models\Fieldset;
use Sunrice\Cms\Models\Menu;
use Sunrice\Cms\Models\Taxonomy;
use Sunrice\Cms\Settings\SiteSettings;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;
use function Pest\Laravel\get;

/** What publishing the starter templates writes into the app (removed after each test: the test app is shared). */
function starterPaths(): array
{
    return [resource_path('views/cms'), resource_path('views/errors/404.blade.php'), resource_path('views/errors/500.blade.php'), public_path('cms/site.css')];
}

beforeEach(function () {
    foreach (starterPaths() as $path) {
        expect(file_exists($path))->toBeFalse("{$path} exists before the test: remove it.");
    }
});

afterEach(function () {
    File::deleteDirectory(resource_path('views/cms'));
    File::delete([resource_path('views/errors/404.blade.php'), resource_path('views/errors/500.blade.php'), public_path('cms/site.css')]);
    foreach ([resource_path('views/errors'), public_path('cms')] as $directory) {
        if (is_dir($directory) && File::isEmptyDirectory($directory)) {
            File::deleteDirectory($directory);
        }
    }
});

it('publishes the starter templates, and the site renders with them', function () {
    config(['sunrice-cms.locales' => ['en', 'id'], 'app.name' => 'Acme']);
    actingAs(adminUser());
    Fieldset::query()->create(['handle' => 'text_block', 'title' => 'Text', 'fields' => [['handle' => 'heading', 'type' => 'text'], ['handle' => 'body', 'type' => 'rich_text'], ['handle' => 'example', 'type' => 'code']]]);
    Blueprint::query()->create(['handle' => 'post', 'title' => 'Post', 'fields' => [
        ['handle' => 'excerpt', 'type' => 'text'],
        ['handle' => 'embed', 'type' => 'code', 'config' => ['language' => 'html']],
        ['handle' => 'body', 'type' => 'rich_text'],
        ['handle' => 'cta', 'type' => 'link'],
        ['handle' => 'sections', 'type' => 'flexible', 'config' => ['blocks' => ['text_block']]],
        ['handle' => 'topics', 'type' => 'terms', 'config' => ['taxonomy' => 'topics', 'multiple' => true]],
    ]]);
    $topics = Taxonomy::query()->create(['handle' => 'topics', 'title' => 'Topics', 'route' => '/topics/{slug}']);
    $news = app(SaveTerm::class)->handle($topics, ['title' => 'News']);
    $blog = Collection::query()->create(['handle' => 'blog', 'title' => 'Blog', 'blueprint' => 'post', 'route' => '/blog/{slug}', 'listing_route' => '/blog', 'dated' => true]);
    $hello = app(PublishEntry::class)->handle(app(CreateEntry::class)->handle($blog, ['title' => 'Hello <world>', 'slug' => 'hello', 'data' => [
        'excerpt' => 'A first post',
        'embed' => '<div>Hi</div>',
        'body' => '<p>The <strong>body</strong></p>',
        'cta' => ['type' => 'url', 'url' => 'https://example.com', 'label' => 'Read on'],
        'sections' => [['id' => 'b1', 'type' => 'text_block', 'key' => 'intro', 'hidden' => false, 'values' => ['heading' => 'A block', 'body' => '<p>Block <em>text</em></p>', 'example' => 'npm run build']]],
        'topics' => [$news->id],
    ]]));
    $halo = app(CreateTranslation::class)->handle($hello->entry, 'id');
    app(SaveDraft::class)->handle($halo, ['title' => 'Halo', 'slug' => 'halo']);
    app(PublishEntry::class)->handle($halo->refresh());
    app(PublishEntry::class)->handle(app(CreateEntry::class)->handle($blog, ['title' => 'English only', 'slug' => 'english-only']));
    app(SaveMenu::class)->handle(Menu::query()->create(['handle' => 'main', 'title' => 'Main']), [
        ['collection_id' => $blog->id, 'labels' => ['en' => 'Blog'], 'children' => [['entry_id' => $hello->entry_id]]],
    ]);
    auth()->logout();

    artisan('vendor:publish', ['--tag' => 'sunrice-cms-templates'])->assertSuccessful();
    foreach (['layout', 'collections/show', 'collections/index', 'taxonomies/show', 'taxonomies/index', 'search', 'comment-unsubscribe', 'partials/card', 'partials/pagination', 'partials/menu', 'partials/blocks', 'partials/block', 'partials/fields'] as $view) {
        expect(resource_path("views/cms/{$view}.blade.php"))->toBeFile();
    }
    expect(resource_path('views/errors/404.blade.php'))->toBeFile()
        ->and(resource_path('views/errors/500.blade.php'))->toBeFile()
        ->and(public_path('cms/site.css'))->toBeFile();

    get('/blog/hello')->assertOk()
        ->assertViewIs('cms.collections.show')
        ->assertSee('<title>Hello &lt;world&gt; | Acme</title>', false)
        ->assertSee('<h1>Hello &lt;world&gt;</h1>', false)
        ->assertSee('<strong>body</strong>', false)
        ->assertSee('<section class="block block-text_block" id="intro">', false)
        ->assertSee('Block <em>text</em>', false)
        // Code fields as code blocks (a block's too, plain without a language), not as paragraphs.
        ->assertSee('<pre><code class="language-html">&lt;div&gt;Hi&lt;/div&gt;</code></pre>', false)
        ->assertSee('<pre><code>npm run build</code></pre>', false)
        ->assertDontSee('<p>&lt;div&gt;', false)
        ->assertSee('<a href="https://example.com" class="button"', false)
        ->assertSee('href="'.asset('cms/site.css').'"', false)
        ->assertSee('<a class="skip-link" href="#main">', false)
        ->assertSee('<body class="page-entry collection-blog', false)
        // The menu marks the page, and the switcher links the other language.
        ->assertSee('<a href="'.url('/blog/hello').'" aria-current="page"', false)
        ->assertSee('<nav aria-label="Languages" class="language-switcher">', false)
        ->assertSee('<span aria-current="true" lang="en">English</span>', false)
        ->assertSee('href="'.url('/id/blog/halo').'" hreflang="id" lang="id"', false)
        ->assertDontSee('<script>', false);

    get('/blog')->assertOk()->assertViewIs('cms.collections.index')->assertSee('<li class="card">', false)->assertSee('A first post');
    get('/topics/news')->assertOk()->assertViewIs('cms.taxonomies.show')->assertSee('<p class="eyebrow">Topics</p>', false)->assertSee('Hello &lt;world&gt;', false);
    commitForFullText();
    get('/search?q=hello')->assertOk()->assertViewIs('cms.search')->assertSee('1 result for “hello”')->assertSee(url('/blog/hello'));
    // Not translated: the main language's content, marked with its language, and no note.
    $page = get('/id/topics/news')->assertOk()->assertDontSee('class="notice"', false);
    expect($page->getContent())->toMatch('~<div lang="en">\s*<h1>News</h1>~');
    expect(get('/blog/hello')->getContent())->toContain('<article class="entry">');
    expect(get('/id/blog/english-only')->assertOk()->getContent())->toContain('<article class="entry" lang="en">')
        ->not->toContain('class="notice"');
    get('/nowhere')->assertNotFound()->assertSee('Page not found')->assertSee('role="search"', false);

    expect(view('errors.500')->render())->toContain('Something went wrong')->toContain(asset('cms/site.css'));
});

it('shows the site\'s logo in the layout\'s header, named by the site, and the name without one', function () {
    Storage::fake('public');
    config(['app.name' => 'Acme']);
    $pages = Collection::query()->create(['handle' => 'pages', 'title' => 'Pages', 'route' => '/{slug}']);
    app(PublishEntry::class)->handle(app(CreateEntry::class)->handle($pages, ['title' => 'About']));
    artisan('vendor:publish', ['--tag' => 'sunrice-cms-templates'])->assertSuccessful();

    $header = fn (): string => (string) str(get('/about')->assertOk()->getContent())->between('<header class="site-header">', '</header>');
    expect($header())->toContain('Acme')->not->toContain('<img');

    $logo = app(UploadMedia::class)->handle(UploadedFile::fake()->image('logo.png', 300, 100), []);
    app(SiteSettings::class)->fill(['logo' => $logo->id])->save();
    expect($header())->toMatch('/<img class="site-logo" src="'.preg_quote(e($logo->url()), '/').'" alt="Acme" width="300" height="100">/')
        ->and(Content::site()->logoImage()?->id)->toBe($logo->id);
});

it('links the starter header and not-found action to the configured language homepages', function () {
    config([
        'sunrice-cms.locales' => ['en', 'id'],
        'sunrice-cms.locale_prefixes' => ['en' => 'english', 'id' => 'indonesia'],
    ]);
    $pages = Collection::query()->create(['handle' => 'pages', 'title' => 'Pages', 'route' => '/{slug}']);
    $home = app(PublishEntry::class)->handle(app(CreateEntry::class)->handle($pages, ['title' => 'Welcome']));
    app(PublishEntry::class)->handle(app(CreateEntry::class)->handle($pages, ['title' => 'About']));
    app(SiteSettings::class)->fill(['homepage' => $home->entry_id])->save();
    artisan('vendor:publish', ['--tag' => 'sunrice-cms-templates'])->assertSuccessful();

    foreach (['en' => 'english', 'id' => 'indonesia'] as $locale => $prefix) {
        $homeUrl = url($prefix);
        $label = __('Go to the home page', [], $locale);
        get("/{$prefix}/about")->assertOk()
            ->assertSee('<a class="site-name" href="'.$homeUrl.'"', false);
        get("/{$prefix}/missing")->assertNotFound()
            ->assertSee('<a class="site-name" href="'.$homeUrl.'"', false)
            ->assertSee('<a href="'.$homeUrl.'">'.$label.'</a>', false);
        get("/{$prefix}")->assertOk()->assertSee('Welcome');
    }
});

it('gives the starter templates\' pages the direction of their language', function () {
    config(['sunrice-cms.locales' => ['en', 'ar']]);
    actingAs(adminUser());
    $blog = Collection::query()->create(['handle' => 'blog', 'title' => 'Blog', 'route' => '/blog/{slug}', 'listing_route' => '/blog']);
    $topics = Taxonomy::query()->create(['handle' => 'topics', 'title' => 'Topics', 'route' => '/topics/{slug}']);
    app(SaveTerm::class)->handle($topics, ['title' => 'News']);
    app(PublishEntry::class)->handle(app(CreateEntry::class)->handle($blog, ['title' => 'Hello', 'slug' => 'hello']));
    auth()->logout();
    artisan('vendor:publish', ['--tag' => 'sunrice-cms-templates'])->assertSuccessful();

    get('/blog/hello')->assertOk()->assertSee('<html lang="en" dir="ltr">', false)
        ->assertSee('hreflang="ar" lang="ar" dir="rtl"', false);
    // Untranslated: the English post on an Arabic page, its content marked as English, written left to right.
    $page = get('/ar/blog/hello')->assertOk()->assertSee('<html lang="ar" dir="rtl">', false);
    expect($page->getContent())->toContain('<article class="entry" lang="en" dir="ltr">');
    expect(get('/ar/topics/news')->assertOk()->getContent())->toMatch('~<div lang="en" dir="ltr">\s*<h1>News</h1>~');
    get('/ar/blog')->assertOk()->assertSee('<html lang="ar" dir="rtl">', false);

    app()->setLocale('ar');
    expect(view('errors.500')->render())->toContain('<html lang="ar" dir="rtl">');
});
