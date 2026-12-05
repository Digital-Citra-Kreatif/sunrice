<?php

declare(strict_types=1);

use Sunrice\Admin\Panel;
use Sunrice\Cms\Actions\Entries\CreateEntry;
use Sunrice\Cms\Actions\Entries\PublishEntry;
use Sunrice\Cms\Actions\Menus\SaveMenu;
use Sunrice\Cms\Actions\Terms\SaveTerm;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Content;
use Sunrice\Cms\Menus;
use Sunrice\Cms\Models\Blueprint;
use Sunrice\Cms\Models\Collection;
use Sunrice\Cms\Models\Menu;
use Sunrice\Cms\Models\Taxonomy;
use Sunrice\Cms\Models\TermTranslation;
use Sunrice\Cms\Site\Site;
use Sunrice\Cms\Site\Sitemap;
use Sunrice\Cms\Support\SiteCache;

use function Pest\Laravel\get;

beforeEach(function () {
    config(['sunrice-cms.locales' => ['en', 'id']]);
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    Blueprint::query()->create(['handle' => 'post', 'title' => 'Post', 'fields' => [
        ['handle' => 'tags', 'type' => 'terms', 'config' => ['taxonomy' => 'tags', 'multiple' => true]],
        ['handle' => 'topics', 'type' => 'terms', 'config' => ['taxonomy' => 'topics', 'multiple' => true]],
    ]]);
    // A store's taxonomy with a shared page (/tags/x), also shown in each collection (/books/tags/x)…
    $this->tags = Taxonomy::query()->create(['handle' => 'tags', 'title' => 'Tags', 'route' => '/tags/{slug}']);
    // … and a blog's, which no plugin claims.
    $this->topics = Taxonomy::query()->create(['handle' => 'topics', 'title' => 'Topics', 'route' => '/topics/{slug}']);
    $this->books = Collection::query()->create(['handle' => 'books', 'title' => 'Books', 'blueprint' => 'post', 'route' => '/books/{slug}', 'listing_route' => '/books']);
    $this->films = Collection::query()->create(['handle' => 'films', 'title' => 'Films', 'blueprint' => 'post', 'route' => '/films/{slug}']);
    $this->tags->collections()->attach([$this->books->id, $this->films->id]);
    $this->topics->collections()->attach([$this->books->id]);
    $this->featured = app(SaveTerm::class)->handle($this->tags, ['title' => 'Featured']);
    app(SaveTerm::class)->handle($this->tags, ['title' => 'Unggulan', 'locale' => 'id'], $this->featured);
    $this->news = app(SaveTerm::class)->handle($this->topics, ['title' => 'News']);
    $publish = fn (Collection $c, string $title, array $terms) => app(PublishEntry::class)->handle(app(CreateEntry::class)->handle($c, ['title' => $title, 'terms' => $terms]));
    $publish($this->books, 'Dune', ['tags' => [$this->featured->id], 'topics' => [$this->news->id]]);
    $publish($this->films, 'Alien', ['tags' => [$this->featured->id]]);
});

/** The sitemap's addresses (not their other languages' links), fresh. */
function claimedSitemap(): array
{
    app(SiteCache::class)->changed('test');
    preg_match_all('#<loc>(.*?)</loc>#', (string) get('/sitemap.xml')->assertOk()->getContent(), $m);

    return $m[1];
}

/** Claims the shared term page (and /books as the index page) for tags, as a store does. */
function claimSharedTags(): void
{
    Content::taxonomyUrlUsing(fn (Taxonomy $taxonomy, ?TermTranslation $term, string $locale): ?string => $taxonomy->handle !== 'tags' ? null
        : ($term === null ? '/books' : app(Site::class)->termUrl($term, $locale, followPage: false)));
}

it('serves every page as before when no plugin claims an address', function () {
    get('/books/tags/featured')->assertOk()->assertSee('<link rel="canonical" href="'.url('/books/tags/featured').'">', false);
    get('/tags/featured')->assertOk();
    get('/books/tags')->assertOk();
    expect($this->featured->url('en', 'books'))->toBe(url('/books/tags/featured'))
        ->and(claimedSitemap())->toContain(url('/tags/featured'), url('/books/tags/featured'), url('/films/tags/featured'));
});

it('gives a claimed address for every link to a term\'s pages, and redirects the CMS\'s copies there', function () {
    claimSharedTags();

    // Links, whatever collection's page they named.
    expect($this->featured->url('en', 'books'))->toBe(url('/tags/featured'))
        ->and($this->featured->url('en', $this->films))->toBe(url('/tags/featured'))
        ->and($this->featured->url('id', 'books'))->toBe(url('/id/tags/unggulan'))
        ->and($this->tags->indexUrl('en', $this->books))->toBe(url('/books'));

    // The collections' copies: a 301, with the query string but the CMS's page number.
    get('/books/tags/featured')->assertStatus(301)->assertRedirect(url('/tags/featured'));
    get('/films/tags/featured?utm_source=mail&page=2&ref=x')->assertStatus(301)->assertRedirect(url('/tags/featured').'?ref=x&utm_source=mail');
    get('/id/books/tags/unggulan')->assertStatus(301)->assertRedirect(url('/id/tags/unggulan'));
    get('/books/tags')->assertStatus(301)->assertRedirect(url('/books'));
    get('/books/tags/nothing')->assertNotFound();

    // The claimed page itself is served, canonical to itself.
    get('/tags/featured?page=1')->assertOk()->assertSee('Dune')->assertSee('Alien')
        ->assertSee('<link rel="canonical" href="'.url('/tags/featured').'">', false);
    get('/id/tags/unggulan')->assertOk()->assertSee('hreflang="en" href="'.url('/tags/featured').'"', false);
});

it('lists a claimed address in the sitemap once, and leaves other taxonomies as they were', function () {
    claimSharedTags();
    Content::sitemapUrlsUsing(fn (): array => [url('/books'), url('/shop/extra')]);

    $locs = claimedSitemap();
    expect(array_count_values($locs))->each->toBe(1)
        ->and($locs)->toContain(url('/tags/featured'), url('/id/tags/unggulan'), url('/books'), url('/shop/extra'))
        ->not->toContain(url('/books/tags/featured'), url('/films/tags/featured'), url('/books/tags'), url('/films/tags'))
        // Not claimed: the blog's topics keep their collection page, listed and served.
        ->toContain(url('/topics/news'), url('/books/topics/news'));
    get('/books/topics/news')->assertOk()->assertSee('<link rel="canonical" href="'.url('/books/topics/news').'">', false);

    $preload = array_column(iterator_to_array(app(Sitemap::class)->pages('en'), false), 'url');
    expect(array_count_values($preload))->each->toBe(1)->and($preload)->not->toContain(url('/books/tags/featured'));
});

it('links menus to the claimed address', function () {
    claimSharedTags();
    $menu = Menu::query()->create(['handle' => 'main', 'title' => 'Main']);
    app(SaveMenu::class)->handle($menu, [['term_id' => $this->featured->id, 'collection_id' => $this->books->id], ['term_id' => $this->news->id, 'collection_id' => $this->books->id]]);

    expect(array_column(app(Menus::class)->get('main'), 'url'))->toBe([url('/tags/featured'), url('/books/topics/news')]);
});

it('claims an address of a plugin\'s own route, and lets a hook read the CMS\'s addresses without claiming again', function () {
    $seen = [];
    Content::taxonomyUrlUsing(function (Taxonomy $taxonomy, ?TermTranslation $term, string $locale) use (&$seen): ?string {
        // Inside the hook, the CMS's own address: the shared page, not the collection's being shown.
        $seen[] = $term?->url();

        return $taxonomy->handle === 'tags' && $term !== null ? url('/shop/c/'.$term->slug) : null;
    });

    get('/tags/featured?utm_source=a')->assertStatus(301)->assertRedirect(url('/shop/c/featured?utm_source=a'));
    get('/books/tags/featured')->assertStatus(301)->assertRedirect(url('/shop/c/featured'));
    expect($seen)->toContain(url('/tags/featured'))
        // The index page not claimed: served.
        ->and($this->tags->indexUrl('en', $this->books))->toBe(url('/books/tags'));
    get('/books/tags')->assertOk()->assertSee(url('/shop/c/featured'), false);
});
