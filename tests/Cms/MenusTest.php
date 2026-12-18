<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Sunrice\Admin\Actions\Permissions\SeedRoles;
use Sunrice\Admin\Panel;
use Sunrice\Cms\Actions\Entries\CreateEntry;
use Sunrice\Cms\Actions\Entries\CreateTranslation;
use Sunrice\Cms\Actions\Entries\PublishEntry;
use Sunrice\Cms\Actions\Entries\SaveDraft;
use Sunrice\Cms\Actions\Menus\ReorderMenuItems;
use Sunrice\Cms\Actions\Menus\SaveMenu;
use Sunrice\Cms\Actions\Terms\SaveTerm;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Content;
use Sunrice\Cms\Menus;
use Sunrice\Cms\Models\Collection;
use Sunrice\Cms\Models\EntryTranslation;
use Sunrice\Cms\Models\Menu;
use Sunrice\Cms\Models\Taxonomy;
use Sunrice\Cms\Site\Page;
use Sunrice\Cms\Support\SiteCache;
use Sunrice\Cms\Support\Versioned;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;

beforeEach(function () {
    config(['sunrice-cms.locales' => ['en', 'id']]);
    actingAs(adminUser());
    $this->pages = Collection::query()->create(['handle' => 'pages', 'title' => 'Pages', 'route' => '/{slug}']);
    $this->main = Menu::query()->create(['handle' => 'main', 'title' => 'Main']);
});

function page(string $title, bool $publish = true): EntryTranslation
{
    $translation = app(CreateEntry::class)->handle(test()->pages, ['title' => $title]);

    return $publish ? app(PublishEntry::class)->handle($translation) : $translation;
}

it('resolves links to entries and addresses, nested', function () {
    $about = page('About');
    $team = page('Team');
    app(SaveMenu::class)->handle($this->main, [
        ['entry_id' => $about->entry_id, 'children' => [
            ['entry_id' => $team->entry_id, 'labels' => ['en' => 'Our team']],
        ]],
        ['url' => 'https://example.com/shop', 'labels' => ['en' => 'Shop'], 'new_tab' => true],
    ]);

    expect(app(Menus::class)->get('main'))->toBe([
        ['label' => 'About', 'url' => url('/about'), 'new_tab' => false, 'active' => false, 'active_trail' => false, 'children' => [
            ['label' => 'Our team', 'url' => url('/team'), 'new_tab' => false, 'active' => false, 'active_trail' => false, 'children' => []],
        ]],
        ['label' => 'Shop', 'url' => 'https://example.com/shop', 'new_tab' => true, 'active' => false, 'active_trail' => false, 'children' => []],
    ])->and(Content::menu('nope'))->toBe([]);
});

it('leaves out entries that aren\'t on the site, with what\'s under them', function () {
    $draft = page('Draft', publish: false);
    $gone = page('Gone');
    app(SaveMenu::class)->handle($this->main, [
        ['entry_id' => $draft->entry_id, 'children' => [['url' => '/x', 'labels' => ['en' => 'Under a draft']]]],
        ['entry_id' => $gone->entry_id],
        ['url' => '/contact', 'labels' => ['en' => 'Contact']],
    ]);
    $gone->entry->delete();

    expect(array_column(app(Menus::class)->get('main'), 'label'))->toBe(['Contact']);
});

it('uses each language\'s label and address', function () {
    $about = page('About');
    $tentang = app(CreateTranslation::class)->handle($about->entry, 'id');
    app(SaveDraft::class)->handle($tentang, ['title' => 'Tentang', 'slug' => 'tentang']);
    app(PublishEntry::class)->handle($tentang);
    app(SaveMenu::class)->handle($this->main, [
        ['entry_id' => $about->entry_id],
        ['url' => '/contact', 'labels' => ['en' => 'Contact', 'id' => 'Kontak']],
        ['url' => '/faq', 'labels' => ['en' => 'FAQ']],
    ]);

    expect(array_map(fn (array $item) => [$item['label'], $item['url']], app(Menus::class)->get('main', 'id')))->toBe([
        ['Tentang', url('/id/tentang')],
        ['Kontak', '/contact'],
        ['FAQ', '/faq'],
    ]);
});

it('refuses unsafe addresses, unlabelled ones, unknown entries and a fourth level', function (array $items, string $error) {
    expect(fn () => app(SaveMenu::class)->handle($this->main, $items))->toThrow(function (ValidationException $e) use ($error) {
        expect($e->errors())->toHaveKey($error);
    });
})->with([
    [[['url' => 'javascript:alert(1)', 'labels' => ['en' => 'X']]], 'items.0.url'],
    [[['url' => '/x']], 'items.0.labels.en'],
    [[['entry_id' => 999]], 'items.0.entry_id'],
    [[[]], 'items.0.entry_id'],
    [[['entry_id' => 1, 'url' => '/x', 'labels' => ['en' => 'X']]], 'items.0.entry_id'],
    [[['term_id' => 999]], 'items.0.term_id'],
    [[['url' => '/a', 'labels' => ['en' => 'A'], 'children' => [['url' => '/b', 'labels' => ['en' => 'B'], 'children' => [
        ['url' => '/c', 'labels' => ['en' => 'C'], 'children' => [['url' => '/d', 'labels' => ['en' => 'D']]]],
    ]]]]], 'items.0.children.0.children.0.children'],
]);

it('edits menus in the admin', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    $about = page('About');
    app(SaveMenu::class)->handle($this->main, [['entry_id' => $about->entry_id]]);
    actingAs(adminUser(Panel::ACCESS, 'cms.menus.view'));

    get('/admin/cms/menus/main/links')->assertInertia(fn (Assert $page) => $page
        ->component('Cms/Menus/Edit', shouldExist: false)
        ->where('items.0.target', ['title' => 'About', 'kind' => 'Pages', 'live' => true])
        ->where('can.update', false));
    put('/admin/cms/menus/main/links', ['items' => []])->assertForbidden();

    actingAs(adminUser(Panel::ACCESS, 'cms.menus.view', 'cms.menus.update'));
    put('/admin/cms/menus/main/links', ['version' => $this->main->refresh()->version, 'items' => [['url' => '/contact', 'labels' => ['en' => 'Contact']]]])->assertSessionHasNoErrors();
    expect(array_column(app(Menus::class)->get('main'), 'label'))->toBe(['Contact']);
});

it('requires the links when saving them: an empty list clears the menu, a missing one is refused', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    app(SaveMenu::class)->handle($this->main, [['url' => '/a', 'labels' => ['en' => 'A']], ['url' => '/b', 'labels' => ['en' => 'B']]]);
    actingAs(adminUser(Panel::ACCESS, 'cms.menus.view', 'cms.menus.update'));

    put('/admin/cms/menus/main/links', [])->assertSessionHasErrors('items');
    $this->putJson('/admin/cms/menus/main/links', [])->assertStatus(422)->assertJsonValidationErrors('items');
    $this->putJson('/admin/cms/menus/main/links', ['items' => 'nope'])->assertStatus(422)->assertJsonValidationErrors('items');
    expect($this->main->items()->count())->toBe(2);

    put('/admin/cms/menus/main/links', ['version' => $this->main->refresh()->version, 'items' => [['url' => '/c', 'labels' => ['en' => 'C']]]])->assertSessionHasNoErrors();
    expect(array_column(app(Menus::class)->get('main'), 'label'))->toBe(['C']);

    $this->putJson('/admin/cms/menus/main/links', ['version' => $this->main->refresh()->version, 'items' => []])->assertSessionHasNoErrors();
    expect($this->main->items()->count())->toBe(0);
});

it('shows a target\'s title in the language over a label only given in the main language', function () {
    $about = page('About');
    $tentang = app(CreateTranslation::class)->handle($about->entry, 'id');
    app(SaveDraft::class)->handle($tentang, ['title' => 'Tentang kami', 'slug' => 'tentang']);
    app(PublishEntry::class)->handle($tentang);
    $contact = page('Contact');
    $tags = Taxonomy::query()->create(['handle' => 'tags', 'title' => 'Tags', 'route' => '/tags/{slug}']);
    $news = app(SaveTerm::class)->handle($tags, ['title' => 'News']);
    app(SaveTerm::class)->handle($tags, ['title' => 'Berita', 'locale' => 'id'], $news);
    $this->pages->update(['listing_route' => '/pages']);
    $team = Collection::query()->create(['handle' => 'team', 'title' => 'Team', 'listing_route' => '/team', 'translations' => ['id' => ['title' => 'Tim']]]);
    app(SaveMenu::class)->handle($this->main, [
        ['entry_id' => $about->entry_id, 'labels' => ['en' => 'Our story']],
        ['entry_id' => $contact->entry_id, 'labels' => ['en' => 'Get in touch']],
        ['term_id' => $news->id, 'labels' => ['en' => 'Latest']],
        ['collection_id' => $team->id, 'labels' => ['en' => 'Our team']],
        ['collection_id' => $this->pages->id, 'labels' => ['en' => 'All pages']],
        ['collection_id' => $team->id, 'labels' => ['en' => 'People', 'id' => 'Orang']],
    ]);

    expect(array_column(app(Menus::class)->get('main', 'id'), 'label'))->toBe([
        'Tentang kami', // translated: its title there
        'Get in touch', // not translated: the main language's label
        'Berita',
        'Tim',
        'All pages',    // no title in Indonesian
        'Orang',        // a label in the language wins
    ])->and(array_column(app(Menus::class)->get('main'), 'label'))->toBe(['Our story', 'Get in touch', 'Latest', 'Our team', 'All pages', 'People']);
});

it('links to term pages and listing pages, in each language', function () {
    $tags = Taxonomy::query()->create(['handle' => 'tags', 'title' => 'Tags', 'route' => '/tags/{slug}']);
    $news = app(SaveTerm::class)->handle($tags, ['title' => 'News']);
    app(SaveTerm::class)->handle($tags, ['title' => 'Berita', 'locale' => 'id'], $news);
    $this->pages->update(['listing_route' => '/pages']);
    app(SaveMenu::class)->handle($this->main, [['term_id' => $news->id], ['collection_id' => $this->pages->id, 'labels' => ['en' => 'All pages']]]);

    expect(array_map(fn (array $item) => [$item['label'], $item['url']], app(Menus::class)->get('main')))->toBe([['News', url('/tags/news')], ['All pages', url('/pages')]])
        ->and(app(Menus::class)->get('main', 'id')[0]['url'])->toBe(url('/id/tags/berita'));

    $news->delete();
    $this->pages->update(['listing_route' => null]);
    app(Menus::class)->flush();
    expect(app(Menus::class)->get('main'))->toBe([]);
});

it('links to a listing page with filters, in each language', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    $this->pages->update(['listing_route' => '/pages']);
    app(SaveMenu::class)->handle($this->main, [
        ['collection_id' => $this->pages->id, 'labels' => ['en' => 'For sale', 'id' => 'Dijual'], 'query' => '?listing_type=for-sale&city[]=jakarta'],
        ['collection_id' => $this->pages->id, 'labels' => ['en' => 'All']],
    ]);

    expect(app(Menus::class)->get('main')[0]['url'])->toBe(url('/pages').'?listing_type=for-sale&city%5B0%5D=jakarta')
        ->and(app(Menus::class)->get('main', 'id')[0])->toMatchArray(['label' => 'Dijual', 'url' => url('/id/pages').'?listing_type=for-sale&city%5B0%5D=jakarta']);

    // Without a label in the language, a filtered link keeps its own meaning (the main language's label), not the
    // listing's title, which the plain link already shows (NEW2-i18n-2).
    $this->pages->update(['translations' => ['id' => ['title' => 'Halaman']]]);
    app(SaveMenu::class)->handle($this->main, [
        ['collection_id' => $this->pages->id, 'labels' => ['en' => 'For sale'], 'query' => 'listing_type=for-sale'],
        ['collection_id' => $this->pages->id, 'labels' => ['en' => 'All']],
    ]);
    app(Menus::class)->flush();
    expect(array_column(app(Menus::class)->get('main', 'id'), 'label'))->toBe(['For sale', 'Halaman']);
    app(SaveMenu::class)->handle($this->main, [
        ['collection_id' => $this->pages->id, 'labels' => ['en' => 'For sale', 'id' => 'Dijual'], 'query' => '?listing_type=for-sale&city[]=jakarta'],
        ['collection_id' => $this->pages->id, 'labels' => ['en' => 'All']],
    ]);
    app(Menus::class)->flush();

    // Shown: the filtered link on the filtered page, the plain one on its trail; the plain one alone on the page without filters.
    $this->app->instance('request', Request::create('/pages', 'GET', ['listing_type' => 'for-sale', 'city' => ['jakarta'], 'page' => '2']));
    app(Menus::class)->flush();
    expect(array_column(app(Menus::class)->get('main'), 'active'))->toBe([true, false])
        ->and(array_column(app(Menus::class)->get('main'), 'active_trail'))->toBe([true, true]);
    $this->app->instance('request', Request::create('/pages'));
    expect(array_column(app(Menus::class)->get('main'), 'active'))->toBe([false, true]);

    // The editor gets them back; only listing links take them, as a query string.
    actingAs(adminUser(Panel::ACCESS, 'cms.menus.view'));
    get('/admin/cms/menus/main/links')->assertInertia(fn (Assert $page) => $page->where('items.0.query', 'listing_type=for-sale&city%5B0%5D=jakarta')->where('items.1.query', null));
    expect(fn () => app(SaveMenu::class)->handle($this->main, [['url' => '/x', 'labels' => ['en' => 'X'], 'query' => 'a=1']]))->toThrow(ValidationException::class, 'Only a link to a listing page')
        ->and(fn () => app(SaveMenu::class)->handle($this->main, [['collection_id' => $this->pages->id, 'query' => 'a=1#top']]))->toThrow(ValidationException::class, 'listing_type=for-sale');
});

it('marks the page shown and the links leading to it', function () {
    $about = page('About');
    $team = page('Team');
    app(SaveMenu::class)->handle($this->main, [
        ['entry_id' => $about->entry_id, 'children' => [['entry_id' => $team->entry_id]]],
        ['url' => '/contact', 'labels' => ['en' => 'Contact']],
    ]);

    $this->app->instance('request', Request::create('/team/?ref=x'));
    $menu = app(Menus::class)->get('main');
    expect([$menu[0]['active'], $menu[0]['active_trail'], $menu[0]['children'][0]['active'], $menu[1]['active_trail']])->toBe([false, true, true, false]);

    $this->app->instance('request', Request::create('/contact'));
    expect(app(Menus::class)->get('main')[1]['active'])->toBeTrue();
});

it('marks a link with a query string only when the address has its values, ahead of the one without', function () {
    $this->pages->update(['listing_route' => '/pages']);
    app(SaveMenu::class)->handle($this->main, [
        ['collection_id' => $this->pages->id, 'labels' => ['en' => 'Pages'], 'children' => [
            ['url' => '/pages?type=sale', 'labels' => ['en' => 'For sale']],
            ['url' => '/pages?type=rent', 'labels' => ['en' => 'For rent']],
        ]],
    ]);
    $marks = function (string $address): array {
        app()->instance('request', Request::create($address));
        $menu = app(Menus::class)->get('main');

        return [$menu[0]['active'], $menu[0]['active_trail'], $menu[0]['children'][0]['active'], $menu[0]['children'][1]['active']];
    };

    expect($marks('/pages'))->toBe([true, true, false, false])
        ->and($marks('/pages?type=sale&page=2'))->toBe([false, true, true, false])
        ->and($marks('/pages?type=other'))->toBe([true, true, false, false]);
});

it('puts the listing page and the parent entries of the entry shown on the trail', function () {
    $this->pages->update(['listing_route' => '/pages', 'hierarchical' => true]);
    $services = page('Services');
    $design = page('Design');
    $design->entry->update(['parent_id' => $services->entry_id]);
    app(SaveMenu::class)->handle($this->main, [
        ['collection_id' => $this->pages->id, 'labels' => ['en' => 'Pages']],
        ['entry_id' => $services->entry_id],
        ['url' => '/contact', 'labels' => ['en' => 'Contact']],
    ]);

    $this->app->instance('request', Request::create('/design'));
    (new Page(Page::ENTRY, 'en', 'cms.entry', entry: $design->fresh()))->share();
    $menu = app(Menus::class)->get('main');
    expect(array_map(fn (array $item) => [$item['active'], $item['active_trail']], $menu))->toBe([[false, true], [false, true], [false, false]]);
});

it('loads ancestor translations together when marking the trail on a warm menu', function () {
    $this->pages->update(['hierarchical' => true]);
    $items = [];
    $last = null;
    foreach (range(1, 6) as $number) {
        $entry = page("Section {$number}");
        $entry->entry->update(['parent_id' => $last?->entry_id]);
        $items[] = ['entry_id' => $entry->entry_id];
        $last = $entry;
    }
    $links = array_map(fn (int $number): array => ['url' => "/link-{$number}", 'labels' => ['en' => "Link {$number}"]], range(1, 48));
    app(SaveMenu::class)->handle($this->main, [...$items, ...$links]);
    $menu = app(Menus::class);
    $menu->get('main', 'id');
    $this->app->instance('request', Request::create(url('/id/section-6')));
    (new Page(Page::ENTRY, 'id', 'cms.entry', entry: $last->fresh(['entry.collection'])))->share();

    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $marked = $menu->get('main', 'id');
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    $translationQueries = array_filter($queries, fn (array $query): bool => str_contains($query['query'], 'sunrice_entry_translations'));
    expect(array_column(array_slice($marked, 0, 6), 'active_trail'))->toBe([true, true, true, true, true, true])
        ->and(array_column(array_slice($marked, 0, 6), 'active'))->toBe([false, false, false, false, false, true])
        ->and($translationQueries)->toHaveCount(1);
});

it('marks translated ancestor links on a cached menu and respects visitor visibility', function () {
    config(['sunrice-cms.cache.enabled' => true]);
    $this->pages->update(['hierarchical' => true]);
    $members = page('Members');
    $services = page('Services');
    $services->entry->update(['parent_id' => $members->entry_id]);
    $design = page('Design');
    $design->entry->update(['parent_id' => $services->entry_id]);
    $layanan = app(CreateTranslation::class)->handle($services->entry, 'id');
    app(SaveDraft::class)->handle($layanan, ['title' => 'Layanan', 'slug' => 'layanan']);
    app(PublishEntry::class)->handle($layanan);
    app(SaveMenu::class)->handle($this->main, [
        ['entry_id' => $members->entry_id, 'children' => [['url' => '/club', 'labels' => ['en' => 'Club']]]],
        ['entry_id' => $services->entry_id],
        ['entry_id' => $design->entry_id],
    ]);

    $member = false;
    Content::hideEntriesUsing(
        function (Builder $query, bool $everyone) use (&$member): void {
            if ($everyone || ! $member) {
                $query->where('title', '!=', 'Members');
            }
        },
        function () use (&$member): string {
            return $member ? 'member' : 'guest';
        },
    );
    $render = function (string $slug, EntryTranslation $translation): array {
        app()->forgetInstance(Menus::class);
        app()->forgetInstance(SiteCache::class);
        app()->instance('request', Request::create(url('/id/'.$slug)));
        (new Page(Page::ENTRY, 'id', 'cms.entry', entry: $translation->fresh()))->share();

        return app(Menus::class)->get('main', 'id');
    };

    $guestMenu = $render('design', $design);
    expect(array_column($guestMenu, 'url'))->toBe([url('/id/layanan'), url('/id/design')])
        ->and(array_column($guestMenu, 'active'))->toBe([false, true])
        ->and(array_column($guestMenu, 'active_trail'))->toBe([true, true]);

    $member = true;
    $memberMenu = $render('design', $design);
    expect(array_column($memberMenu, 'label'))->toBe(['Members', 'Layanan', 'Design'])
        ->and($memberMenu[0]['children'][0]['label'])->toBe('Club')
        ->and(array_column($memberMenu, 'active_trail'))->toBe([true, true, true]);

    $member = false;
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $cachedMenu = $render('layanan', $layanan);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    expect(array_column($cachedMenu, 'url'))->toBe(array_column($guestMenu, 'url'))
        ->and(array_column($cachedMenu, 'active'))->toBe([true, false])
        ->and(array_column($cachedMenu, 'active_trail'))->toBe([true, false])
        ->and(array_filter($queries, fn (array $query): bool => str_contains($query['query'], 'sunrice_menu')))->toBeEmpty();
});

it('links untranslated pages at the language\'s address, or the main page with the fallback off', function () {
    $about = page('About');
    $tags = Taxonomy::query()->create(['handle' => 'tags', 'title' => 'Tags', 'route' => '/tags/{slug}']);
    $news = app(SaveTerm::class)->handle($tags, ['title' => 'News']);
    app(SaveMenu::class)->handle($this->main, [['entry_id' => $about->entry_id], ['term_id' => $news->id]]);

    expect(array_map(fn (array $item) => [$item['label'], $item['url']], app(Menus::class)->get('main', 'id')))->toBe([
        ['About', url('/id/about')],
        ['News', url('/id/tags/news')],
    ]);

    config(['sunrice-cms.site.fallback' => false]);
    app(Menus::class)->flush();
    app(SiteCache::class)->changed('test');
    expect(array_column(app(Menus::class)->get('main', 'id'), 'url'))->toBe([url('/about'), url('/tags/news')]);
});

it('lists the menus once, under Content, each opening its links', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    actingAs(adminUser(Panel::ACCESS, 'cms.menus.view'));

    get('/admin/cms/menus')->assertOk()->assertInertia(function (Assert $page) {
        $items = collect($page->toArray()['props']['navigation'])->pluck('items')->flatten(1)->keyBy('key');

        expect($items['resources.menus']['label'])->toBe('Menus')
            ->and($items->keys()->filter(fn (string $key) => str_contains($key, 'menus'))->values()->all())->toBe(['resources.menus']);
        $page->where('rows.data.0.key', 'main')->where('rows.data.0.url', url('/admin/cms/menus/main/links'));
    });
    expect(app(Panel::class)->getPermissions()['cms.menus.view']->label)->toBe('View Menus');
});

it('replaces a nested menu\'s links when saved again, without duplicating them', function () {
    $tree = [
        ['url' => '/properties', 'labels' => ['en' => 'Properties'], 'children' => [
            ['url' => '/for-sale', 'labels' => ['en' => 'For sale']],
            ['url' => '/for-rent', 'labels' => ['en' => 'For rent'], 'children' => [
                ['url' => '/villas', 'labels' => ['en' => 'Villas']],
            ]],
        ]],
        ['url' => '/team', 'labels' => ['en' => 'Team']],
        ['url' => '/about', 'labels' => ['en' => 'About'], 'children' => [
            ['url' => '/story', 'labels' => ['en' => 'Our story']],
        ]],
        ['url' => '/contact', 'labels' => ['en' => 'Contact']],
    ];
    app(SaveMenu::class)->handle($this->main, $tree);
    app(SaveMenu::class)->handle($this->main->fresh(), $tree);
    app(SaveMenu::class)->handle($this->main->fresh(), $tree);

    expect($this->main->items()->count())->toBe(8)
        ->and(array_column(app(Menus::class)->get('main'), 'label'))->toBe(['Properties', 'Team', 'About', 'Contact']);
});

it('fills a new menu\'s handle from its title, and keeps it on the edit form, with the way to its links', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    actingAs(adminUser(Panel::ACCESS, 'cms.menus.view', 'cms.menus.create', 'cms.menus.update', 'cms.menus.configure'));

    get('/admin/cms/menus/create')->assertInertia(fn (Assert $page) => $page
        ->where('sections.0.fields.1.name', 'handle')->where('sections.0.fields.1.slugFrom', 'title'));
    post('/admin/cms/menus', ['title' => 'Footer', 'handle' => 'Footer Links'])
        ->assertSessionHasErrors(['handle' => 'Use lowercase letters, digits and underscores, starting with a letter: try "footer_links".']);

    get('/admin/cms/menus/main/edit')->assertInertia(fn (Assert $page) => $page
        ->where('sections.0.fields.1.name', 'handle')->where('values.handle', 'main')
        ->where('aside.0.title', 'Links')->where('aside.0.links.0.url', '/admin/cms/menus/main/links'));
    put('/admin/cms/menus/main', ['title' => 'Main menu', 'handle' => 'main'])->assertSessionHasNoErrors();
    expect($this->main->fresh()?->only(['title', 'handle']))->toBe(['title' => 'Main menu', 'handle' => 'main']);
});

it('lets editors edit a menu\'s links but not change its title or handle', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    app(SeedRoles::class)->handle();
    actingAs(adminUser()->assignRole('editor'));

    // No way to the menu's Settings: not from its links, not from the list.
    get('/admin/cms/menus/main/links')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('can.update', true)->where('settings', null));
    get('/admin/cms/menus')->assertInertia(fn (Assert $page) => $page->where('rows.data.0.can.update', false));
    get('/admin/cms/menus/main/edit')->assertForbidden();

    // Refused on the server, whatever the request sends.
    put('/admin/cms/menus/main', ['title' => 'Main', 'handle' => 'footer'])->assertForbidden();
    put('/admin/cms/menus/main', ['title' => 'Top', 'handle' => 'main'])->assertForbidden();
    expect($this->main->fresh())->handle->toBe('main')->title->toBe('Main');

    put('/admin/cms/menus/main/links', ['version' => $this->main->refresh()->version, 'items' => [['url' => '/contact', 'labels' => ['en' => 'Contact']]]])->assertSessionHasNoErrors();
    expect(array_column(app(Menus::class)->get('main'), 'label'))->toBe(['Contact']);
});

it('lets administrators change a menu\'s title and handle', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    app(SeedRoles::class)->handle();
    actingAs(adminUser()->assignRole('administrator'));

    get('/admin/cms/menus/main/links')->assertInertia(fn (Assert $page) => $page->where('settings', url('/admin/cms/menus/main/edit')));
    get('/admin/cms/menus')->assertInertia(fn (Assert $page) => $page->where('rows.data.0.can.update', true));
    get('/admin/cms/menus/main/edit')->assertOk();
    put('/admin/cms/menus/main', ['title' => 'Top', 'handle' => 'top'])->assertSessionHasNoErrors();

    expect($this->main->fresh())->handle->toBe('top')->title->toBe('Top')
        ->and(Role::findByName('editor')->hasPermissionTo('cms.menus.configure'))->toBeFalse()
        ->and(app(Panel::class)->getPermissions()['cms.menus.configure']->label)->toBe('Change menus\' titles and handles');
});

it('gives cms.menus.configure to the administrator role through sunrice:roles, not to editors', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));

    $this->artisan('sunrice:roles')->assertSuccessful();

    // The administrator's "*" takes it; the editor looks after the menus' links only.
    expect(Role::findByName('administrator')->hasPermissionTo('cms.menus.configure'))->toBeTrue()
        ->and(Role::findByName('editor')->hasPermissionTo('cms.menus.update'))->toBeTrue()
        ->and(Role::findByName('editor')->hasPermissionTo('cms.menus.configure'))->toBeFalse();
});

it('builds a menu of entry links with the same queries however many there are (NEW2-front-2)', function () {
    $count = function (int $links, string $locale): int {
        Menu::query()->where('handle', 'nav')->delete();
        $menu = Menu::query()->create(['handle' => 'nav', 'title' => 'Nav']);
        $items = [];
        foreach (range(1, $links) as $i) {
            $items[] = ['entry_id' => page("Page {$locale} {$links} {$i}")->entry_id];
        }
        app(SaveMenu::class)->handle($menu, $items);
        app(Menus::class)->flush();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $menu = app(Menus::class)->get('nav', $locale);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        expect($menu)->toHaveCount($links);

        return $queries;
    };

    // In the main language and in another, where the main pages stand in at its addresses.
    expect($count(5, 'en'))->toBe($count(1, 'en'))
        ->and($count(5, 'id'))->toBe($count(1, 'id'));
});

it('refuses a save from an editor opened before someone else\'s save, and keeps theirs (CMS-002)', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    app(SaveMenu::class)->handle($this->main, [['url' => '/one', 'labels' => ['en' => 'One']], ['url' => '/two', 'labels' => ['en' => 'Two']]]);
    actingAs(adminUser(Panel::ACCESS, 'cms.menus.view', 'cms.menus.update'));
    // Two tabs open the links editor: the same tree and version.
    $opened = null;
    get('/admin/cms/menus/main/links')->assertInertia(function (Assert $page) use (&$opened) {
        $page->component('Cms/Menus/Edit', shouldExist: false)->where('version', fn (mixed $v): bool => is_int($v));
        $opened = $page->toArray()['props'];
    });
    $version = $opened['version'];
    $items = $opened['items'];

    // Tab A renames One and saves.
    $a = $items;
    $a[0]['labels'] = ['en' => 'One updated'];
    put('/admin/cms/menus/main/links', ['items' => $a, 'version' => $version])->assertSessionHasNoErrors();

    // Tab B, not reloaded, renames Two: refused, A's change kept.
    $b = $items;
    $b[1]['labels'] = ['en' => 'Two updated'];
    put('/admin/cms/menus/main/links', ['items' => $b, 'version' => $version])->assertSessionHasErrors(['version' => Versioned::CONFLICT]);
    $this->putJson('/admin/cms/menus/main/links', ['items' => $b, 'version' => $version])->assertStatus(422)->assertJsonValidationErrors('version');
    expect(array_column(app(Menus::class)->get('main'), 'label'))->toBe(['One updated', 'Two']);

    // With the current version (after "Load theirs"), it saves and counts up.
    get('/admin/cms/menus/main/links')->assertInertia(fn (Assert $page) => $page->where('version', $version + 1)->where('items.0.labels', ['en' => 'One updated']));
    $b[0]['labels'] = ['en' => 'One updated'];
    put('/admin/cms/menus/main/links', ['items' => $b, 'version' => $version + 1])->assertSessionHasNoErrors();
    expect(array_column(app(Menus::class)->get('main'), 'label'))->toBe(['One updated', 'Two updated'])
        ->and($this->main->fresh()?->version)->toBe($version + 2);

    // Even an explicit replacement must use the version seen at confirmation.
    put('/admin/cms/menus/main/links', ['items' => $items, 'version' => $version + 1])->assertSessionHasErrors('version');
    foreach ([[], ['version' => null], ['version' => false], ['version' => true], ['version' => []], ['version' => 'invalid']] as $input) {
        $this->putJson('/admin/cms/menus/main/links', $input + ['items' => []])->assertUnprocessable()->assertJsonValidationErrors('version');
    }
    expect($this->main->refresh()->version)->toBe($version + 2)
        ->and(array_column(app(Menus::class)->get('main'), 'label'))->toBe(['One updated', 'Two updated']);
    put('/admin/cms/menus/main/links', ['items' => $items, 'version' => $version + 2])->assertSessionHasNoErrors();
    expect(array_column(app(Menus::class)->get('main'), 'label'))->toBe(['One', 'Two'])
        ->and(fn () => app(SaveMenu::class)->handle($this->main->fresh() ?? $this->main, [], 'nope'))->toThrow(ValidationException::class, 'The version must be a number.');
});

it('counts the version up when items are reordered, so an editor opened before refuses to save over it', function () {
    app(SaveMenu::class)->handle($this->main, [['url' => '/a', 'labels' => ['en' => 'A']], ['url' => '/b', 'labels' => ['en' => 'B']]]);
    $menu = $this->main->fresh() ?? $this->main;
    $version = $menu->version;
    $ids = $menu->items()->pluck('id')->all();

    expect(app(ReorderMenuItems::class)->handle($menu, [$ids[1]]))->toBeTrue()
        ->and($menu->fresh()?->version)->toBe($version + 1)
        ->and(fn () => app(SaveMenu::class)->handle($menu->fresh() ?? $menu, [['url' => '/a', 'labels' => ['en' => 'A']]], $version))->toThrow(ValidationException::class, 'Someone else saved')
        ->and(array_column(app(Menus::class)->get('main'), 'label'))->toBe(['B', 'A']);
});

it('saves a link\'s corrected address in place, with its labels, new tab and children, and checks it as a new one (CMS-005)', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    app(SaveMenu::class)->handle($this->main, [
        ['url' => '/home', 'labels' => ['en' => 'Home']],
        ['url' => '/oen', 'labels' => ['en' => 'One', 'id' => 'Satu'], 'new_tab' => true, 'children' => [['url' => '/one/child', 'labels' => ['en' => 'Child']]]],
    ]);
    actingAs(adminUser(Panel::ACCESS, 'cms.menus.view', 'cms.menus.update'));
    $opened = null;
    get('/admin/cms/menus/main/links')->assertInertia(function (Assert $page) use (&$opened) {
        $opened = $page->toArray()['props'];
    });
    $items = $opened['items'];

    // The editor's "Change where it links" changes only the address.
    $unsafe = $items;
    $unsafe[1]['url'] = 'javascript:alert(1)';
    put('/admin/cms/menus/main/links', ['items' => $unsafe, 'version' => $opened['version']])->assertSessionHasErrors('items.1.url');
    $items[1]['url'] = '/one';
    put('/admin/cms/menus/main/links', ['items' => $items, 'version' => $opened['version']])->assertSessionHasNoErrors();

    get('/admin/cms/menus/main/links')->assertInertia(fn (Assert $page) => $page
        ->where('items.0.url', '/home')
        ->where('items.1.url', '/one')->where('items.1.labels', ['en' => 'One', 'id' => 'Satu'])->where('items.1.new_tab', true)
        ->where('items.1.children.0.url', '/one/child')->where('items.1.children.0.labels', ['en' => 'Child']));
    expect(app(Menus::class)->get('main')[1])->toMatchArray(['label' => 'One', 'url' => '/one', 'new_tab' => true])
        ->and(array_column(app(Menus::class)->get('main')[1]['children'], 'label'))->toBe(['Child']);
});
