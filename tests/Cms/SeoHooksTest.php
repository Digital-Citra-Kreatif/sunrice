<?php

declare(strict_types=1);

use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Panel;
use Sunrice\Cms\Actions\Entries\CreateEntry;
use Sunrice\Cms\Actions\Entries\PublishEntry;
use Sunrice\Cms\Actions\Terms\SaveTerm;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Content as Cms;
use Sunrice\Cms\Models\Blueprint;
use Sunrice\Cms\Models\Collection;
use Sunrice\Cms\Models\Taxonomy;
use Sunrice\Cms\Site\Page;
use Sunrice\Cms\Site\Sitemap;
use Sunrice\Cms\Support\SiteCache;

use function Pest\Laravel\get;

beforeEach(function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    config(['sunrice-cms.locales' => ['en'], 'app.name' => 'Acme']);
    Blueprint::query()->create(['handle' => 'post', 'title' => 'Post', 'fields' => [['handle' => 'intro', 'type' => 'text']]]);
    $this->blog = Collection::query()->create(['handle' => 'blog', 'title' => 'Blog', 'blueprint' => 'post', 'route' => '/blog/{slug}']);
});

function hookPost(string $title, array $input = [])
{
    return app(PublishEntry::class)->handle(app(CreateEntry::class)->handle(test()->blog, ['title' => $title, ...$input]));
}

/** The page's JSON-LD graph. */
function hookGraph(string $html): array
{
    preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);

    return json_decode($m[1], true, flags: JSON_THROW_ON_ERROR)['@graph'];
}

it('prints the share image\'s size and alt text, and says whether the description is the page\'s own', function () {
    $image = Media::query()->create(['disk' => 'public', 'path' => 'a/share.jpg', 'filename' => 'share.jpg', 'mime_type' => 'image/jpeg', 'size' => 10,
        'width' => 1200, 'height' => 630, 'alt' => 'A teak chair']);
    hookPost('Hello', ['seo' => ['image' => $image->id]]);
    $seen = [];
    Cms::seoUsing(function (array $tags) use (&$seen): array {
        $seen = $tags;

        return [];
    });

    get('/blog/hello')->assertOk()
        ->assertSee('<meta property="og:image:width" content="1200">', false)
        ->assertSee('<meta property="og:image:height" content="630">', false)
        ->assertSee('<meta property="og:image:alt" content="A teak chair">', false)
        ->assertSee('<meta name="twitter:image:alt" content="A teak chair">', false);
    expect($seen['own_description'])->toBeFalse()->and($seen['image_width'])->toBe(1200)->and($seen['meta'])->toBe([]);
});

it('lets plugins change the tags and add meta properties, kept consistent in the structured data', function () {
    hookPost('Hello');
    Cms::seoUsing(fn (array $tags, ?Page $page): array => $page?->entry === null ? [] : [
        'type' => 'product', 'description' => 'Made for the page', 'own_description' => true,
        'robots' => 'noindex, follow', 'noindex' => true,
        'meta' => ['product:price:amount' => '120000', 'product:price:currency' => 'IDR', 'og:see_also' => ['https://a.test/1', 'https://a.test/2']],
    ]);
    // Each hook sees the one before's tags.
    Cms::seoUsing(fn (array $tags): array => ['title' => $tags['type'] === 'product' ? 'Hello — Shop | Acme' : $tags['title']]);

    $html = get('/blog/hello')->assertOk()
        ->assertSee('<title>Hello — Shop | Acme</title>', false)
        ->assertSee('<meta property="og:title" content="Hello — Shop | Acme">', false)
        ->assertSee('<meta name="twitter:title" content="Hello — Shop | Acme">', false)
        ->assertSee('<meta property="og:type" content="product">', false)
        ->assertSee('<meta name="description" content="Made for the page">', false)
        ->assertSee('<meta name="robots" content="noindex, follow">', false)
        ->assertSee('<meta property="product:price:amount" content="120000">', false)
        ->assertSee('<meta property="product:price:currency" content="IDR">', false)
        ->assertSee('<meta property="og:see_also" content="https://a.test/2">', false)
        ->getContent();
    $page = collect(hookGraph($html))->firstWhere('@id', url('/blog/hello').'#webpage');

    expect($page['description'])->toBe('Made for the page');
});

it('lets plugins change the structured data graph', function () {
    hookPost('Hello');
    Cms::structuredDataUsing(function (array $graph, ?Page $page, array $tags): array {
        foreach ($graph as $i => $node) {
            if (($node['@id'] ?? null) === $tags['canonical'].'#webpage') {
                $graph[$i]['@type'] = 'ItemPage';
                $graph[$i]['mainEntity'] = ['@id' => $tags['canonical'].'#product'];
            }
        }
        $graph[] = ['@type' => 'Product', '@id' => $tags['canonical'].'#product', 'name' => $page?->entry?->title];

        return $graph;
    });

    $graph = collect(hookGraph(get('/blog/hello')->assertOk()->getContent()));

    expect($graph->firstWhere('@id', url('/blog/hello').'#webpage')['@type'])->toBe('ItemPage')
        ->and($graph->firstWhere('@type', 'Product'))->toBe(['@type' => 'Product', '@id' => url('/blog/hello').'#product', 'name' => 'Hello'])
        ->and($graph->where('@type', 'WebSite'))->toHaveCount(1);
});

it('describes fallback content in its own language and the website in the requested language', function () {
    config(['sunrice-cms.locales' => ['en', 'ar'], 'sunrice-cms.locale_prefixes' => ['ar' => 'arabic']]);
    hookPost('Hello');
    $topics = Taxonomy::query()->create(['handle' => 'topics', 'title' => 'Topics', 'route' => '/topics/{slug}']);
    app(SaveTerm::class)->handle($topics, ['title' => 'News']);

    foreach (['/blog/hello', '/topics/news'] as $path) {
        $html = get('/arabic'.$path)->assertOk()->assertSee('<html lang="ar"', false)->getContent();
        $graph = collect(hookGraph($html))->keyBy('@id');

        expect($graph[url($path).'#webpage']['inLanguage'])->toBe('en')
            ->and($graph[url('/arabic').'#website']['inLanguage'])->toBe('ar');
    }
});

it('lists plugins\' images and pages in the sitemap', function () {
    $hello = hookPost('Hello');
    hookPost('Other');
    $asked = [];
    Cms::sitemapImagesUsing(function (array $ids) use (&$asked, $hello): array {
        $asked[] = $ids;

        return [$hello->entry_id => ['https://cdn.test/a.jpg', '/storage/b.jpg', '/storage/b.jpg', '']];
    });
    Cms::sitemapUrlsUsing(fn (): array => ['https://example.test/brands', ['loc' => url('/flash-sale'), 'lastmod' => now()->setDate(2026, 1, 2)->startOfDay()], ['loc' => '']]);

    $xml = (string) (new Sitemap(app(SiteCache::class)))->part(1);

    expect($xml)->toContain('xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"')
        ->toContain('<loc>'.url('/blog/hello').'</loc>')
        ->toContain('<image:image><image:loc>https://cdn.test/a.jpg</image:loc></image:image><image:image><image:loc>'.url('/storage/b.jpg').'</image:loc></image:image></url>')
        ->toContain('<url><loc>https://example.test/brands</loc></url>')
        ->toContain('<url><loc>'.url('/flash-sale').'</loc><lastmod>2026-01-02T00:00:00')
        ->and(substr_count($xml, '<image:image>'))->toBe(2)
        // One call per chunk of entries, not per entry.
        ->and($asked)->toHaveCount(1)
        ->and($asked[0])->toHaveCount(2);
    // Well-formed XML.
    expect(simplexml_load_string($xml))->not->toBeFalse();
});

it('leaves out of the sitemap and the preload the entry pages a plugin asks', function () {
    $hello = hookPost('Hello');
    hookPost('Other');
    Cms::sitemapEntriesUsing(fn ($query) => $query->where('entry_id', '!=', $hello->entry_id));

    $xml = (string) (new Sitemap(app(SiteCache::class)))->part(1);
    expect($xml)->toContain('<loc>'.url('/blog/other').'</loc>')->not->toContain(url('/blog/hello'))
        ->and(array_column(iterator_to_array(app(Sitemap::class)->pages(), false), 'url'))->toContain(url('/blog/other'))->not->toContain(url('/blog/hello'));
    // The page itself is still served.
    get('/blog/hello')->assertOk();
});
