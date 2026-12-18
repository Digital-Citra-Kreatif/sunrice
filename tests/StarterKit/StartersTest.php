<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Sunrice\Admin\Actions\Media\UploadMedia;
use Sunrice\Admin\Actions\Settings\SaveSettings;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Panel;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Models\Blueprint;
use Sunrice\Cms\Models\Collection;
use Sunrice\Cms\Models\Entry;
use Sunrice\Cms\Models\EntryTranslation;
use Sunrice\Cms\Models\Menu;
use Sunrice\Cms\Settings\SiteSettings;
use Sunrice\StarterKit\Actions\InstallStarter;
use Sunrice\StarterKit\Actions\MakeStarter;
use Sunrice\StarterKit\Installation;
use Sunrice\StarterKit\Starter;
use Sunrice\StarterKit\Starters;

use function Pest\Laravel\artisan;
use function Pest\Laravel\get;

beforeEach(function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    Storage::fake('public');
    $this->made = sys_get_temp_dir().'/sunrice-starter-'.uniqid();
});

// The starter's files land in the test app: gone after each test.
afterEach(function () {
    $files = new Filesystem;
    $files->deleteDirectory(lang_path('en'));
    $files->deleteDirectory(lang_path('id'));
    $files->deleteDirectory(lang_path('vendor'));
    foreach ([resource_path('views/cms'), resource_path('views/errors'), public_path('cms'), $this->made] as $directory) {
        $files->deleteDirectory($directory);
    }
});

function blogStarter(): Starter
{
    return app(Starters::class)->find('blog') ?? throw new RuntimeException('No blog starter.');
}

it('lists the starters, the kit\'s blog among them', function () {
    artisan('sunrice:starters')->expectsTable(['Name', 'Title', 'Description', 'Languages'], [
        ['blog', 'Blog', 'A small blog: pages, posts with topics and a quote block, a main menu and a footer, with the CMS\'s own templates.', 'en'],
    ])->assertSuccessful();

    expect(blogStarter()->title)->toBe('Blog')
        ->and(blogStarter()->locales)->toBe(['en'])
        ->and(blogStarter()->mediaFiles())->toHaveCount(2);
});

it('installs over the Pages and Posts collections sunrice:install makes, adding to them', function () {
    artisan('sunrice:scaffold-collections')->assertSuccessful();

    artisan('sunrice:starter', ['name' => 'blog'])->expectsOutputToContain('installed')->assertSuccessful();

    $posts = Collection::query()->where('handle', 'posts')->sole();
    expect(Collection::query()->count())->toBe(2)
        ->and($posts->listing_blueprint)->toBe('listing')
        ->and(collect(Blueprint::query()->where('handle', 'post')->sole()->fields)->pluck('handle')->all())->toBe(['excerpt', 'image', 'body', 'sections']);
    get('/blog/hello-world')->assertOk();
});

it('changes nothing on a dry run, saying what it would do', function () {
    artisan('sunrice:starter', ['name' => 'blog', '--dry-run' => true])
        ->expectsOutputToContain('dry run: nothing saved')
        ->expectsOutputToContain('2 to upload')
        ->assertSuccessful();

    expect(Collection::query()->count())->toBe(0)
        ->and(Media::query()->count())->toBe(0)
        ->and(is_file(resource_path('views/cms/layout.blade.php')))->toBeFalse();
});

it('installs a whole site: structure, content with its dates, media with alt text, templates and assets', function () {
    // The starter sets the homepage, so the last line doesn't ask for one.
    artisan('sunrice:starter', ['name' => 'blog'])->expectsOutputToContain('installed')
        ->expectsOutputToContain('Done. Check Settings → Site in the admin.')
        ->doesntExpectOutputToContain('Choose the homepage')->assertSuccessful();

    expect(Collection::query()->orderBy('handle')->pluck('handle')->all())->toBe(['pages', 'posts'])
        ->and(Menu::query()->where('handle', 'main')->firstOrFail()->items()->count())->toBe(3);
    $hello = EntryTranslation::query()->where('draft_slug', 'hello-world')->sole();
    $morning = Media::query()->where('filename', 'morning.jpg')->sole();
    expect($hello->isLive())->toBeTrue()
        ->and($hello->published_at?->toDateString())->toBe('2026-01-10')
        ->and($hello->data['image'])->toBe($morning->id)
        ->and($morning->alt)->toBe('A warm sunrise over a calm horizon')
        ->and(EntryTranslation::query()->where('draft_slug', 'a-draft')->sole()->isPublished())->toBeFalse();
    expect(is_file(resource_path('views/cms/layout.blade.php')))->toBeTrue()
        ->and(is_file(resource_path('views/cms/blocks/quote.blade.php')))->toBeTrue()
        ->and(is_file(public_path('cms/site.css')))->toBeTrue();

    // The site shows it with the starter's templates: its own block view, the menu and the footer.
    get('/blog/hello-world')->assertOk()
        ->assertSee('class="block-quote"', false)->assertSee('Start where you are.')
        ->assertSee('Made with Sunrice.');
    // Its home page is the homepage, so / answers at once.
    expect(app(SiteSettings::class)->homepage)->toBe(EntryTranslation::query()->where('draft_slug', 'home')->sole()->entry_id);
    get('/')->assertOk()->assertSee('<h1>Welcome</h1>', false);
});

it('shows the CMS\'s language switcher in the blog\'s layout, once the site has another language', function () {
    artisan('sunrice:starter', ['name' => 'blog'])->assertSuccessful();
    get('/blog/hello-world')->assertOk()->assertDontSee('aria-label="Languages"', false);

    config(['sunrice-cms.locales' => ['en', 'id']]);
    get('/blog/hello-world')->assertOk()
        ->assertSee('<nav aria-label="Languages" class="language-switcher">', false)
        ->assertSee('<span aria-current="true" lang="en">English</span>', false)
        // Not translated yet: the English post at the Indonesian address.
        ->assertSee('<a href="'.url('/id/blog/hello-world').'" hreflang="id" lang="id" data-fallback>Bahasa Indonesia</a>', false);
    expect((string) file_get_contents(public_path('cms/site.css')))->toContain('.language-switcher [aria-current="true"]');
});

it('lays the blog out right to left in a language written so, its untranslated posts left to right', function () {
    artisan('sunrice:starter', ['name' => 'blog'])->assertSuccessful();
    config(['sunrice-cms.locales' => ['en', 'ar']]);

    get('/blog/hello-world')->assertOk()->assertSee('<html lang="en" dir="ltr">', false)
        ->assertSee('<a href="'.url('/ar/blog/hello-world').'" hreflang="ar" lang="ar" dir="rtl" data-fallback>العربية</a>', false);
    $page = get('/ar/blog/hello-world')->assertOk()->assertSee('<html lang="ar" dir="rtl">', false)
        ->assertSee('<span aria-current="true" lang="ar" data-fallback>العربية</span>', false)
        ->assertSee('hreflang="en" lang="en" dir="ltr">English</a>', false);
    expect($page->getContent())->toContain('<article class="entry" lang="en" dir="ltr">')
        // Its date is in the page's language, Arabic.
        ->toMatch('~<time datetime="[^"]+" lang="ar" dir="rtl">~');
    expect(get('/blog/hello-world')->getContent())->toMatch('~<time datetime="[^"]+">~');
    get('/ar/blog')->assertOk()->assertSee('<html lang="ar" dir="rtl">', false);
    expect((string) file_get_contents(public_path('cms/site.css')))->toContain('.sunrice-img-left { float: inline-start;')
        ->toContain('[dir="rtl"] .site-logo');
});

it('shows taxonomy index pages in the blog\'s layout, with its look', function () {
    artisan('sunrice:starter', ['name' => 'blog'])->assertSuccessful();

    expect(is_file(resource_path('views/cms/taxonomies/index.blade.php')))->toBeTrue();
    get('/blog/topics')->assertOk()->assertViewIs('cms.taxonomies.index')
        ->assertSee('<a class="skip-link" href="#main">Skip to content</a>', false)
        ->assertSee('<header class="site-header">', false)
        ->assertSee('<ul class="terms">', false)
        ->assertSee('<footer class="site-footer">', false)
        ->assertSee(url('/cms/site.css'), false);
    expect((string) file_get_contents(public_path('cms/site.css')))->toContain('.terms {');
});

it('has its own words in English and Indonesian, the same keys in each, used on each language\'s pages', function () {
    $lang = blogStarter()->path.'/lang';
    $keys = fn (string $locale): array => array_keys(Arr::dot(require "{$lang}/{$locale}/site.php"));
    expect(array_map(basename(...), glob("{$lang}/*", GLOB_ONLYDIR) ?: []))->toBe(['en', 'id'])
        ->and($keys('id'))->toBe($keys('en'));

    // Every word the views use is in the files, and none is written into a template.
    $views = '';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(blogStarter()->path.'/views', FilesystemIterator::SKIP_DOTS)) as $file) {
        $views .= preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents((string) $file)); // not the comments
    }
    preg_match_all("/(?:__|trans_choice)\\('([^']+)'/", $views, $used);
    $ours = array_values(array_unique(array_filter($used[1], fn (string $key): bool => ! str_starts_with($key, 'sunrice-cms::'))));
    expect($ours)->not->toBeEmpty()
        ->and(array_filter($ours, fn (string $key): bool => ! str_starts_with($key, 'site.')))->toBe([])
        ->and(array_diff(array_map(fn (string $key): string => substr($key, 5), $ours), $keys('en')))->toBe([]);

    artisan('sunrice:starter', ['name' => 'blog'])->assertSuccessful();
    expect(is_file(lang_path('id/site.php')))->toBeTrue();
    get('/search?q=morning')->assertOk()->assertSee('Skip to content')->assertSee('Search the site');

    config(['sunrice-cms.locales' => ['en', 'id']]);
    get('/id/search?q=morning')->assertOk()
        ->assertSee('Langsung ke konten')->assertSee('Cari di situs')->assertSee('hasil untuk “morning”')
        ->assertDontSee('Skip to content')->assertDontSee('Search the site');
    get('/id/blog/topics')->assertOk()->assertSee('<a class="skip-link" href="#main">Langsung ke konten</a>', false);
});

it('styles the comment form in its site.css', function () {
    artisan('sunrice:starter', ['name' => 'blog'])->assertSuccessful();

    get('/blog/hello-world')->assertOk()
        ->assertSee('<section class="sunrice-comments" id="comments">', false)
        ->assertSee('<form class="sunrice-comment-form" id="comment-form"', false)
        ->assertSee('<label for="comment-body">', false);
    expect((string) file_get_contents(public_path('cms/site.css')))
        ->toContain('.sunrice-comment-form { display: grid;')
        ->toContain('.sunrice-comment-form label:not(:has(input[type="checkbox"])) { display: block;')
        ->toContain('main textarea')
        ->toContain('textarea:focus-visible')
        ->toContain('main form [role="alert"]');
});

it('adds only what\'s missing when run again, keeping files changed since unless forced', function () {
    $install = app(InstallStarter::class);
    $install->handle(blogStarter());
    file_put_contents(resource_path('views/cms/collections/show.blade.php'), 'mine');

    $again = $install->handle(blogStarter());
    expect($again->files(Installation::KEPT))->toBe(['resources/views/cms/collections/show.blade.php'])
        ->and($again->files(Installation::COPIED))->toBe([])
        ->and($again->uploaded)->toBe([])->and($again->reused)->toBe(['evening.jpg', 'morning.jpg'])
        ->and(Media::query()->count())->toBe(2)
        ->and(Entry::query()->count())->toBe(5)
        ->and(file_get_contents(resource_path('views/cms/collections/show.blade.php')))->toBe('mine');

    $forced = $install->handle(blogStarter(), force: true);
    expect($forced->files(Installation::COPIED))->toBe(['resources/views/cms/collections/show.blade.php'])
        ->and(file_get_contents(resource_path('views/cms/collections/show.blade.php')))->not->toBe('mine');
});

it('installs the structure alone, without its entries, terms and global values', function () {
    // No entries, so no homepage yet: the last line says to choose one.
    artisan('sunrice:starter', ['name' => 'blog', '--no-content' => true])
        ->expectsOutputToContain('Done. Choose the homepage and check Settings → Site in the admin.')->assertSuccessful();

    expect(Collection::query()->count())->toBe(2)
        ->and(Entry::query()->count())->toBe(0)
        ->and(InstallStarter::withoutContent(['entries' => [], 'terms' => [], 'globals' => [['handle' => 'footer', 'values' => []]]]))
        ->toBe(['globals' => [['handle' => 'footer']]]);
});

it('makes a starter from a site, which installs on another as it was', function () {
    app(InstallStarter::class)->handle(blogStarter());
    mkdir(public_path('cms/fonts'), recursive: true);
    file_put_contents(public_path('cms/fonts/x.woff2'), 'font');

    artisan('sunrice:make-starter', ['name' => 'my-blog', '--to' => $this->made, '--title' => 'My blog', '--public' => ['cms']])
        ->expectsOutputToContain('Wrote the starter "My blog"')->assertSuccessful();

    $made = Starter::load($this->made);
    $site = $made->site();
    $hello = collect($site['entries'])->firstWhere('slug', 'hello-world');
    expect($made->name)->toBe('my-blog')
        ->and($hello['translations']['en']['data']['image'])->toBe(['media' => 'morning.jpg'])
        ->and(array_map(basename(...), $made->mediaFiles()))->toBe(['evening.jpg', 'morning.jpg'])
        ->and($made->mediaDetails()['morning.jpg']['alt'])->toBe('A warm sunrise over a calm horizon')
        ->and(is_file("{$this->made}/views/cms/blocks/quote.blade.php"))->toBeTrue()
        ->and(is_file("{$this->made}/public/cms/fonts/x.woff2"))->toBeTrue();

    // On this site everything is there already; a folder that isn't empty is refused without --force.
    $again = app(InstallStarter::class)->handle($made);
    expect($again->files(Installation::COPIED))->toBe([])->and($again->uploaded)->toBe([]);
    artisan('sunrice:make-starter', ['name' => 'my-blog', '--to' => $this->made])->expectsOutputToContain('isn\'t empty')->assertFailed();
    artisan('sunrice:make-starter', ['name' => 'My Blog', '--to' => $this->made.'-x'])->expectsOutputToContain('lowercase letters')->assertFailed();
    artisan('sunrice:make-starter', ['name' => 'x', '--to' => $this->made.'-x', '--public' => ['nope']])->expectsOutputToContain('"nope" isn\'t a folder of public/')->assertFailed();
    expect(is_dir($this->made.'-x'))->toBeFalse();
});

it('packages different files that share a relative path and filename', function () {
    $logo = app(UploadMedia::class)->handle(UploadedFile::fake()->image('logo.png', 20, 20));
    $icon = $logo->replicate()->forceFill(['disk' => 'secondary', 'sizes' => []]);
    $icon->save();
    $secondary = Storage::fake('secondary');
    $iconBytes = UploadedFile::fake()->image('logo.png', 32, 32)->getContent();
    $secondary->put($icon->path, $iconBytes);
    $logoBytes = Storage::disk($logo->disk)->get($logo->path);
    app(SaveSettings::class)->handle(new SiteSettings, ['name' => 'Different logos', 'logo' => $logo->id, 'icon' => $icon->id]);

    $starter = app(MakeStarter::class)->handle('different-logos', $this->made);
    $settings = $starter->site()['settings']['site'];
    $names = array_column([$settings['logo'], $settings['icon']], 'media');

    expect($names)->toHaveCount(2)
        ->and($names[0])->not->toBe($names[1])
        ->and(file_get_contents("{$this->made}/media/{$names[0]}"))->toBe($logoBytes)
        ->and(file_get_contents("{$this->made}/media/{$names[1]}"))->toBe($iconBytes);

    Schema::withoutForeignKeyConstraints(function (): void {
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (str_starts_with($table, 'sunrice_')) {
                DB::table($table)->delete();
            }
        }
    });
    Cache::flush();
    app()->forgetScopedInstances();
    $target = Storage::fake('destination');
    config(['sunrice-admin.media.disk' => 'destination']);
    app(InstallStarter::class)->handle($starter);

    $site = new SiteSettings;
    $newLogo = Media::query()->findOrFail($site->logo);
    $newIcon = Media::query()->findOrFail($site->icon);
    expect($newLogo->id)->not->toBe($newIcon->id)
        ->and($newLogo->disk)->toBe('destination')
        ->and($newIcon->disk)->toBe('destination')
        ->and($target->get($newLogo->path))->toBe($logoBytes)
        ->and($target->get($newIcon->path))->toBe($iconBytes);
});

it('takes the app\'s translation files, the site\'s settings and the files they use, which install on a fresh app', function () {
    app(InstallStarter::class)->handle(blogStarter());
    $logo = app(UploadMedia::class)->handle(UploadedFile::fake()->image('logo.png', 20, 20));
    $icon = app(UploadMedia::class)->handle(UploadedFile::fake()->image('icon.png', 64, 64));
    $about = EntryTranslation::query()->where('draft_slug', 'about')->sole();
    app(SaveSettings::class)->handle(new SiteSettings, ['name' => 'Morning Notes', 'description' => 'Notes at sunrise.', 'logo' => $logo->id, 'icon' => $icon->id, 'homepage' => $about->entry_id,
        'publisherType' => 'NewsMediaOrganization', 'sameAs' => 'https://example.com/notes', 'noindex' => true]);
    (new Filesystem)->ensureDirectoryExists(lang_path('en'));
    file_put_contents(lang_path('en/site.php'), "<?php\n\nreturn ['tagline' => 'Slow mornings'];\n");
    (new Filesystem)->ensureDirectoryExists(lang_path('vendor/sunrice-admin/en'));
    file_put_contents(lang_path('vendor/sunrice-admin/en/admin.php'), "<?php\n\nreturn [];\n");

    app(MakeStarter::class)->handle('morning', $this->made);
    $settings = Starter::load($this->made)->site()['settings']['site'];
    expect($settings)->toMatchArray(['name' => 'Morning Notes', 'logo' => ['media' => 'logo.png'], 'icon' => ['media' => 'icon.png'], 'homepage' => ['entry' => 'pages/about']])
        ->and($settings)->not->toHaveKey('noindex')
        ->and(is_file("{$this->made}/media/logo.png"))->toBeTrue()
        ->and(is_file("{$this->made}/media/icon.png"))->toBeTrue()
        ->and(is_file("{$this->made}/lang/en/site.php"))->toBeTrue()
        ->and(is_dir("{$this->made}/lang/vendor/sunrice-admin"))->toBeFalse();

    // A fresh app: no content, settings, media or translation files of its own.
    Schema::withoutForeignKeyConstraints(function (): void {
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (str_starts_with($table, 'sunrice_')) {
                DB::table($table)->delete();
            }
        }
    });
    Cache::flush();
    app()->forgetScopedInstances();
    Storage::fake('public');
    (new Filesystem)->deleteDirectory(lang_path('en'));

    app(InstallStarter::class)->handle(Starter::load($this->made));

    $site = new SiteSettings;
    expect($site->name)->toBe('Morning Notes')
        ->and($site->description)->toBe('Notes at sunrise.')
        ->and($site->publisherType)->toBe('NewsMediaOrganization')
        ->and($site->logo)->toBe(Media::query()->where('filename', 'logo.png')->sole()->id)
        ->and($site->icon)->toBe(Media::query()->where('filename', 'icon.png')->sole()->id)
        ->and($site->homepage)->toBe(EntryTranslation::query()->where('draft_slug', 'about')->sole()->entry_id)
        ->and($site->noindex)->toBeFalse()
        ->and(require lang_path('en/site.php'))->toBe(['tagline' => 'Slow mornings']);
    // The Blog starter's header shows the logo, named by the site; the head has the icon, made on install.
    $logoUrl = Media::query()->where('filename', 'logo.png')->sole()->url();
    get('/')->assertOk()->assertSee('Morning Notes')
        ->assertSee('<img class="site-logo" src="'.$logoUrl.'" alt="Morning Notes" width="20" height="20">', false)
        ->assertSee('<link rel="apple-touch-icon" sizes="180x180" href="'.$site->iconUrl(180).'">', false);
});

it('says what\'s wrong with a starter it can\'t install', function () {
    artisan('sunrice:starter', ['name' => 'nope'])->expectsOutputToContain('There is no starter "nope"')->assertFailed();
    artisan('sunrice:starter')->expectsOutputToContain('Name a starter')->assertFailed();
    artisan('sunrice:starter', ['--path' => sys_get_temp_dir()])->expectsOutputToContain('has no starter.json')->assertFailed();

    expect(fn () => (new Starters)->register(blogStarter()->path)->register(blogStarter()->path.'/')->all())->not->toThrow(InvalidArgumentException::class)
        ->and(Collection::query()->count())->toBe(0);
});

it('reads the database cache store a few times per page of the site', function () {
    config(['cache.default' => 'database', 'cache.stores.database.connection' => null]);
    app('cache')->forgetDriver('database');
    artisan('sunrice:starter', ['name' => 'blog'])->assertSuccessful();

    foreach (['/blog' => 4, '/blog/hello-world' => 6, '/about' => 5] as $path => $budget) {
        get($path)->assertOk(); // warms the cache
        app()->forgetScopedInstances(); // a new request, as in production
        DB::flushQueryLog();
        DB::enableQueryLog();
        get($path)->assertOk();
        $reads = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains(str_replace(['"', '`'], '', $query['query']).' ', ' cache '));
        DB::disableQueryLog();

        // The panel's settings, the content versions, what every page reads, then the page's own (its address, share image, the menus).
        expect(count($reads))->toBeLessThanOrEqual($budget, $path);
    }
});

it('styles rich text images\' width and alignment presets in the blog\'s site.css and the starter templates\'', function () {
    foreach ([dirname(__DIR__, 2).'/packages/starter-kit/starters/blog/public/cms/site.css', dirname(__DIR__, 2).'/packages/cms/stubs/public/site.css'] as $file) {
        $css = (string) file_get_contents($file);
        foreach (['sunrice-img', 'sunrice-img-w-25', 'sunrice-img-w-50', 'sunrice-img-w-75', 'sunrice-img-w-100', 'sunrice-img-left', 'sunrice-img-right', 'sunrice-img-center', 'sunrice-img-full'] as $class) {
            expect($css)->toContain(".{$class}");
        }
        // Floats become full-width blocks on narrow screens (640px), those without a width too: the rule names the
        // :not() selectors of their 50% limit, else that more specific rule kept them at half the width on phones.
        expect($css)->toMatch('/@media \(max-width: 40em\) \{\s*(\/\*[^*]*\*\/\s*)?\.sunrice-img-left, \.sunrice-img-right, \.sunrice-img-left:not\(\[class\*="sunrice-img-w-"\]\), \.sunrice-img-right:not\(\[class\*="sunrice-img-w-"\]\) \{ float: none; width: 100%; max-width: 100%;/')
            // A heading after a float clears it, with the float's bottom margin (clearance takes the heading's own) as the space.
            ->toContain('.prose :is(h2, h3, h4, hr, pre, blockquote, figure) { clear: both; }')
            ->toContain('.sunrice-img-left { float: inline-start; margin-block: 0.35rem 1.5rem; margin-inline: 0 1.5rem; }');
    }
    foreach (['entry', 'term', 'listing', 'taxonomy-index'] as $view) {
        expect((string) file_get_contents(dirname(__DIR__, 2)."/packages/cms/resources/views/{$view}.blade.php"))
            ->toContain('@media(max-width:40em){.sunrice-img-left,.sunrice-img-right,.sunrice-img-left:not([class*=sunrice-img-w-]),.sunrice-img-right:not([class*=sunrice-img-w-]){float:none;width:100%;max-width:100%')
            ->toContain(':is(h2,h3,h4,hr,pre,blockquote,figure){clear:both}');
    }
});
