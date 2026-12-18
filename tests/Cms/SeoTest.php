<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Panel;
use Sunrice\Cms\Actions\Entries\CreateEntry;
use Sunrice\Cms\Actions\Entries\CreateTranslation;
use Sunrice\Cms\Actions\Entries\PublishEntry;
use Sunrice\Cms\Actions\Entries\SaveDraft;
use Sunrice\Cms\Actions\Terms\SaveTerm;
use Sunrice\Cms\Actions\Terms\SaveTermContent;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Models\Blueprint;
use Sunrice\Cms\Models\Collection;
use Sunrice\Cms\Models\EntryTranslation;
use Sunrice\Cms\Models\Redirect;
use Sunrice\Cms\Models\Taxonomy;
use Sunrice\Cms\Settings\SiteSettings;
use Sunrice\Cms\Site\Page;
use Sunrice\Cms\Site\Sitemap;
use Sunrice\Cms\Support\SafeUrl;
use Sunrice\Cms\Support\Seo;
use Sunrice\Cms\Support\SiteCache;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;

beforeEach(function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    config(['sunrice-cms.locales' => ['en', 'id'], 'app.name' => 'Acme']);
    actingAs(adminUser(Panel::ACCESS, 'cms.entries.view', 'cms.entries.update'));
    Blueprint::query()->create(['handle' => 'post', 'title' => 'Post', 'fields' => [['handle' => 'intro', 'type' => 'text']]]);
    $this->blog = Collection::query()->create(['handle' => 'blog', 'title' => 'Blog', 'blueprint' => 'post', 'route' => '/blog/{slug}']);
});

function seoPost(Collection $collection, string $title, array $input = [], bool $publish = true): EntryTranslation
{
    $translation = app(CreateEntry::class)->handle($collection, ['title' => $title, ...$input]);

    return $publish ? app(PublishEntry::class)->handle($translation) : $translation;
}

function seoImage(string $mime = 'image/jpeg'): Media
{
    return Media::query()->create(['disk' => 'public', 'path' => 'a/'.uniqid().'.jpg', 'filename' => 'share.jpg', 'mime_type' => $mime, 'size' => 10]);
}

it('validates SEO and stores nothing when it\'s empty', function () {
    $image = seoImage();

    expect(Seo::validate(['title' => '  A   title ', 'description' => 'Words', 'image' => $image->id, 'noindex' => '1']))
        ->toBe(['title' => 'A title', 'description' => 'Words', 'image' => $image->id, 'noindex' => true])
        ->and(Seo::validate(['canonical' => 'https://example.com/elsewhere']))->toBe(['title' => null, 'description' => null, 'image' => null, 'noindex' => false, 'canonical' => 'https://example.com/elsewhere'])
        ->and(Seo::validate(['title' => ' ', 'noindex' => false]))->toBeNull()
        ->and(Seo::validate(null))->toBeNull()
        // An untouched card sends {}: the validator leaves empty arrays out of what it returns.
        ->and(Seo::validate([]))->toBeNull();

    expect(fn () => Seo::validate(['title' => str_repeat('a', 256)]))->toThrow(ValidationException::class);
    expect(fn () => Seo::validate(['image' => seoImage('application/pdf')->id]))->toThrow(ValidationException::class);
    expect(fn () => Seo::validate('nope'))->toThrow(ValidationException::class);
    expect(fn () => Seo::validate(['canonical' => 'javascript:alert(1)']))->toThrow(ValidationException::class);
});

it('puts SEO tags in the page head', function () {
    $image = seoImage();
    seoPost($this->blog, 'Hello', ['seo' => ['title' => 'Hello, search', 'description' => 'About <hello>', 'image' => $image->id]]);

    get('/blog/hello')->assertOk()
        ->assertSee('<title>Hello, search | Acme</title>', false)
        ->assertSee('<meta name="description" content="About &lt;hello&gt;">', false)
        ->assertSee('<link rel="canonical" href="'.url('/blog/hello').'">', false)
        ->assertSee('<meta property="og:image" content="'.$image->url().'">', false)
        ->assertDontSee('noindex');
});

it('falls back to the title, and links the other languages', function () {
    $hello = seoPost($this->blog, 'Hello');
    $id = app(CreateTranslation::class)->handle($hello->entry, 'id');
    app(SaveDraft::class)->handle($id, ['title' => 'Halo', 'slug' => 'halo']);
    app(PublishEntry::class)->handle($id);

    get('/id/blog/halo')->assertOk()
        ->assertSee('<title>Halo | Acme</title>', false)
        ->assertSee('<link rel="alternate" hreflang="en" href="'.url('/blog/hello').'">', false)
        ->assertSee('<link rel="alternate" hreflang="id" href="'.url('/id/blog/halo').'">', false)
        ->assertSee('<link rel="alternate" hreflang="x-default" href="'.url('/blog/hello').'">', false)
        ->assertSee('<meta property="og:locale" content="id_ID">', false)
        ->assertSee('<meta property="og:locale:alternate" content="en_US">', false);
});

it('uses the bare SEO title for sharing while the saved site settings brand the browser title', function () {
    actingAs(adminUser(Panel::ACCESS, 'cms.settings.site'));
    put('/admin/settings/seo', ['site' => ['noindex' => false, 'appendName' => true, 'separator' => '~'], 'mappings' => []])
        ->assertSessionHasNoErrors();
    $entry = seoPost($this->blog, 'Hello', ['seo' => ['title' => 'Hello & friends']]);
    actingAs(adminUser(Panel::ACCESS, 'cms.entries.view', 'cms.entries.update'));
    put('/admin/cms/entries/'.$entry->entry_id, ['seo' => ['title' => 'Draft & friends'], 'version' => $entry->version])
        ->assertSessionHasNoErrors();

    $preview = URL::temporarySignedRoute('sunrice.cms.preview', now()->addMinutes(5), ['translation' => $entry->id]);
    get($preview)->assertOk()->assertSee('<title>Draft &amp; friends ~ Acme</title>', false)
        ->assertSee('<meta property="og:title" content="Draft &amp; friends">', false)
        ->assertSee('<meta name="twitter:title" content="Draft &amp; friends">', false);

    auth()->logout();
    get('/blog/hello')->assertOk()->assertSee('<title>Hello &amp; friends ~ Acme</title>', false)
        ->assertSee('<meta property="og:title" content="Hello &amp; friends">', false)
        ->assertSee('<meta name="twitter:title" content="Hello &amp; friends">', false);

    config(['sunrice-cms.seo.brand_share_titles' => true]);
    get('/blog/hello')->assertOk()->assertSee('<meta property="og:title" content="Hello &amp; friends ~ Acme">', false);
});

it('gives each page of a listing or term its own canonical and alternate URLs', function () {
    $this->blog->update(['listing_route' => '/blog', 'per_page' => 1]);
    $topics = Taxonomy::query()->create(['handle' => 'topics', 'title' => 'Topics', 'route' => '/topics/{slug}']);
    $news = app(SaveTerm::class)->handle($topics, ['title' => 'News']);
    $topics->collections()->attach($this->blog);
    foreach (range(1, 11) as $n) {
        seoPost($this->blog, "Post {$n}", ['terms' => ['topics' => [$news->id]]]);
    }

    get('/blog')->assertOk()->assertSee('<link rel="canonical" href="'.url('/blog').'">', false);
    get('/blog?page=2')->assertOk()
        ->assertSee('<link rel="canonical" href="'.url('/blog?page=2').'">', false)
        ->assertSee('<link rel="alternate" hreflang="en" href="'.url('/blog?page=2').'">', false)
        ->assertSee('<link rel="alternate" hreflang="id" href="'.url('/id/blog?page=2').'">', false)
        ->assertSee('<link rel="alternate" hreflang="x-default" href="'.url('/blog?page=2').'">', false);
    get('/topics/news?page=2')->assertOk()->assertSee('<link rel="canonical" href="'.url('/topics/news?page=2').'">', false);
    // Named (<x-sunrice-cms::seo :term="$term">), the term's tags still carry the page shown.
    expect(Seo::forTerm($news->translations()->firstOrFail())['canonical'])->toBe(url('/topics/news?page=2'));

    expect(Seo::forListing($this->blog, 'en', 3)['canonical'])->toBe(url('/blog?page=3'))
        ->and(Seo::forTerm($news->translations()->firstOrFail(), 1)['canonical'])->toBe(url('/topics/news'))
        ->and((new Page(Page::LISTING, 'en', 'cms.listing', collection: $this->blog, pageNumber: 2))->localeUrls())->toBe(['en' => url('/blog?page=2'), 'id' => url('/id/blog?page=2')])
        ->and((new Page(Page::SEARCH, 'en', 'cms.search', pageNumber: 2))->localeUrls()['id'])->toBe(url('/id/search?page=2'));
});

it('refuses addresses that lead off the site in disguise', function () {
    expect(SafeUrl::isSafe('/about'))->toBeTrue()
        ->and(SafeUrl::isSafe('https://example.com/x'))->toBeTrue()
        ->and(SafeUrl::isSafe('//evil.com/x'))->toBeFalse()
        ->and(SafeUrl::isSafe('/ /evil.com'))->toBeFalse()
        ->and(SafeUrl::isSafe('/\\evil.com'))->toBeFalse()
        ->and(SafeUrl::isSafe('javascript:alert(1)'))->toBeFalse();
});

it('tells addresses on this site from others', function () {
    config(['app.url' => 'https://www.acme.test']);
    foreach (['/about', '/about?x=1#y', 'http://localhost/about', 'http://localhost:80/x', 'https://www.acme.test/about', 'https://WWW.acme.test:443'] as $local) {
        expect(SafeUrl::isLocal($local))->toBeTrue();
    }
    foreach (['https://evil.example/about', '//evil.example/x', '/\\evil.example', 'http://localhost.evil.example/', 'http://localhost:8080/x',
        'https://localhost/x', 'http://www.acme.test/x', 'http://user@evil.example/', 'javascript:alert(1)', 'about', '', "/\t/evil.example"] as $foreign) {
        expect(SafeUrl::isLocal($foreign))->toBeFalse();
    }
    request()->headers->set('referer', 'https://evil.example/x');
    expect(SafeUrl::previous('/fallback'))->toBe('/fallback');
    request()->headers->set('referer', 'http://localhost/about');
    expect(SafeUrl::previous('/fallback'))->toBe('http://localhost/about');
});

it('asks search engines to skip noindex pages', function () {
    seoPost($this->blog, 'Hidden', ['seo' => ['noindex' => true]]);

    get('/blog/hidden')->assertOk()->assertSee('<meta name="robots" content="noindex">', false);
});

it('saves SEO from the editor with the draft', function () {
    $translation = seoPost($this->blog, 'Hello', publish: false);

    put("/admin/cms/entries/{$translation->entry_id}", ['title' => 'Hello', 'seo' => ['description' => 'New words'], 'version' => $translation->version])
        ->assertSessionHasNoErrors();
    expect($translation->fresh()?->draft_data['seo'])->toEqual(['title' => null, 'description' => 'New words', 'image' => null, 'noindex' => false]);

    // The editor sends an empty card as {}.
    put("/admin/cms/entries/{$translation->entry_id}", ['title' => 'Hello again', 'seo' => [], 'version' => $translation->fresh()?->version])->assertSessionHasNoErrors();
    expect($translation->fresh()?->draft_data['seo'])->toBeNull();

    put("/admin/cms/entries/{$translation->entry_id}", ['seo' => ['title' => str_repeat('a', 300)], 'version' => $translation->fresh()?->version])
        ->assertSessionHasErrors('seo.title');
});

it('redirects the old address when a published slug changes', function () {
    $hello = seoPost($this->blog, 'Hello');
    app(SaveDraft::class)->handle($hello, ['slug' => 'hello-there']);
    app(PublishEntry::class)->handle($hello->fresh() ?? $hello);

    get('/blog/hello')->assertRedirect('/blog/hello-there')->assertStatus(301);
    get('/blog/hello-there')->assertOk();
});

it('flattens chains and drops a redirect away from a page that came back', function () {
    $hello = seoPost($this->blog, 'Hello');
    foreach (['two', 'three'] as $slug) {
        app(SaveDraft::class)->handle($hello = $hello->fresh() ?? $hello, ['slug' => $slug]);
        app(PublishEntry::class)->handle($hello->fresh() ?? $hello);
    }

    expect(Redirect::query()->orderBy('from_path')->pluck('to_url', 'from_path')->all())
        ->toBe([
            '/blog/hello' => '/blog/three',
            '/blog/two' => '/blog/three',
            '/id/blog/hello' => '/id/blog/three',
            '/id/blog/two' => '/id/blog/three',
        ]);

    app(SaveDraft::class)->handle($hello = $hello->fresh() ?? $hello, ['slug' => 'hello']);
    app(PublishEntry::class)->handle($hello->fresh() ?? $hello);

    get('/blog/hello')->assertOk();
    get('/id/blog/hello')->assertOk();
    expect(Redirect::query()->orderBy('from_path')->pluck('to_url', 'from_path')->all())
        ->toBe([
            '/blog/three' => '/blog/hello',
            '/blog/two' => '/blog/hello',
            '/id/blog/three' => '/id/blog/hello',
            '/id/blog/two' => '/id/blog/hello',
        ]);
});

it('doesn\'t redirect when a live page has the address', function () {
    seoPost($this->blog, 'Hello');
    Redirect::query()->create(['from_path' => '/blog/hello', 'to_url' => '/elsewhere', 'status' => 302]);

    get('/blog/hello')->assertOk();
});

it('lists live, indexable pages in the sitemap', function () {
    $hello = seoPost($this->blog, 'Hello');
    $id = app(CreateTranslation::class)->handle($hello->entry, 'id');
    app(SaveDraft::class)->handle($id, ['title' => 'Halo', 'slug' => 'halo']);
    app(PublishEntry::class)->handle($id);
    seoPost($this->blog, 'Draft', publish: false);
    seoPost($this->blog, 'Hidden', ['seo' => ['noindex' => true]]);
    Collection::query()->create(['handle' => 'snippets', 'title' => 'Snippets', 'blueprint' => 'post']);

    $xml = get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8')->getContent();

    expect($xml)->toContain('<loc>'.url('/blog/hello').'</loc>')
        ->toContain('<loc>'.url('/id/blog/halo').'</loc>')
        ->toContain('hreflang="id" href="'.url('/id/blog/halo').'"')
        ->not->toContain('draft')
        ->not->toContain('hidden');
    expect(simplexml_load_string((string) $xml))->not->toBeFalse();
    get('/sitemap-1.xml')->assertOk()->assertSee('<loc>'.url('/blog/hello').'</loc>', false);
    get('/sitemap-2.xml')->assertNotFound();
});

it('splits the sitemap into an index of files past the limit', function () {
    app()->bind(Sitemap::class, fn () => new Sitemap(app(SiteCache::class), limit: 2));
    foreach (range(1, 5) as $i) {
        seoPost($this->blog, "Post {$i}");
    }
    $tags = Taxonomy::query()->create(['handle' => 'tags', 'title' => 'Tags', 'route' => '/tags/{slug}']);
    app(SaveTerm::class)->handle($tags, ['title' => 'News']);

    $index = get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8')->getContent();
    expect($index)->toContain('<sitemapindex')->not->toContain('<url>');
    foreach ([1, 2, 3] as $n) {
        expect($index)->toContain('<loc>'.url("/sitemap-{$n}.xml").'</loc>');
    }
    expect($index)->not->toContain('sitemap-4.xml');
    expect(simplexml_load_string((string) $index))->not->toBeFalse();

    $all = '';
    foreach ([1, 2, 3] as $n) {
        $part = get("/sitemap-{$n}.xml")->assertOk()->getContent();
        expect(substr_count((string) $part, '<url>'))->toBe(2)->and(simplexml_load_string((string) $part))->not->toBeFalse();
        $all .= $part;
    }
    foreach (range(1, 5) as $i) {
        expect($all)->toContain('<loc>'.url("/blog/post-{$i}").'</loc>');
    }
    expect($all)->toContain('<loc>'.url('/tags/news').'</loc>')
        ->not->toContain('<loc>'.url('/tags/news').'</loc><lastmod>');
    get('/sitemap-4.xml')->assertNotFound();
    get('/sitemap-0.xml')->assertNotFound();

    // Built once: every file is read from the cache afterwards.
    DB::enableQueryLog();
    get('/sitemap-2.xml')->assertOk();
    get('/sitemap.xml')->assertOk();
    expect(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();
});

it('guards redirects with their permissions', function () {
    actingAs(adminUser(Panel::ACCESS));
    get('/admin/cms/redirects')->assertForbidden();

    actingAs(adminUser(Panel::ACCESS, 'cms.redirects.view', 'cms.redirects.create'));
    get('/admin/cms/redirects')->assertOk();
    post('/admin/cms/redirects', ['from_path' => '/old', 'to_url' => '/new', 'status' => '301'])->assertSessionHasNoErrors();
    post('/admin/cms/redirects', ['from_path' => 'no-slash', 'to_url' => 'javascript:alert(1)', 'status' => '301'])
        ->assertSessionHasErrors(['from_path', 'to_url']);

    get('/old')->assertRedirect('/new');
});

it('names a redirect\'s type Permanent (301) or Temporary (302), in the form and the list', function () {
    actingAs(adminUser(Panel::ACCESS, 'cms.redirects.view', 'cms.redirects.create'));
    Redirect::query()->create(['from_path' => '/old', 'to_url' => '/new', 'status' => 302]);

    get('/admin/cms/redirects/create')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('sections.0.fields.2.label', 'Type')
        ->where('sections.0.fields.2.options', [['value' => '301', 'label' => 'Permanent (301)'], ['value' => '302', 'label' => 'Temporary (302)']]));
    get('/admin/cms/redirects')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('columns.3.label', 'Type')
        ->where('rows.data.0.cells.status', 'Temporary (302)'));

    put('/admin/language', ['locale' => 'id']);
    get('/admin/cms/redirects')->assertInertia(fn (Assert $page) => $page->where('rows.data.0.cells.status', 'Sementara (302)'));
});

it('applies a redirect in every language when asked, to the same language\'s address', function () {
    actingAs(adminUser(Panel::ACCESS, 'cms.redirects.view', 'cms.redirects.create'));
    get('/admin/cms/redirects/create')->assertInertia(fn (Assert $page) => $page
        ->where('sections.0.fields.3.name', 'every_language')
        ->where('sections.0.fields.3.label', 'In every language'));
    post('/admin/cms/redirects', ['from_path' => '/listings', 'to_url' => '/properties', 'status' => '301', 'every_language' => '1'])->assertSessionHasNoErrors();
    post('/admin/cms/redirects', ['from_path' => '/old', 'to_url' => '/new', 'status' => '302'])->assertSessionHasNoErrors();
    Redirect::query()->create(['from_path' => '/away', 'to_url' => 'https://example.com/', 'status' => 301, 'every_language' => true]);

    expect(Redirect::query()->where('from_path', '/listings')->value('every_language'))->toBeTrue()
        ->and(Redirect::query()->where('from_path', '/old')->value('every_language'))->toBeFalse();
    get('/listings')->assertRedirect('/properties');
    get('/id/listings?page=2')->assertRedirect('/id/properties?page=2');
    get('/id/away')->assertRedirect('https://example.com/');
    get('/old')->assertRedirect('/new');
    get('/id/old')->assertNotFound(); // off by default

    // A path written with a language's prefix still applies in the others.
    Redirect::query()->create(['from_path' => '/id/promo', 'to_url' => '/id/offers', 'status' => 301, 'every_language' => true]);
    get('/promo')->assertRedirect('/offers');
});

it('offers the every-language switch only on a multilingual site', function () {
    config(['sunrice-cms.locales' => ['en']]);
    actingAs(adminUser(Panel::ACCESS, 'cms.redirects.view', 'cms.redirects.create'));

    get('/admin/cms/redirects/create')->assertInertia(fn (Assert $page) => $page->count('sections.0.fields', 3));
});

it('fills in what the SEO card leaves empty from the fields the collection names', function () {
    $image = seoImage();
    $pdf = seoImage('application/pdf');
    Blueprint::query()->create(['handle' => 'article', 'title' => 'Article', 'fields' => [
        ['handle' => 'headline', 'type' => 'text'],
        ['handle' => 'summary', 'type' => 'textarea'],
        ['handle' => 'cover', 'type' => 'media', 'config' => ['multiple' => true]],
    ]]);
    $this->blog->update(['blueprint' => 'article', 'seo_title_field' => 'headline', 'seo_description_field' => 'summary', 'seo_image_field' => 'cover']);

    seoPost($this->blog, 'Hello', ['data' => ['headline' => 'A <em>better</em> headline', 'summary' => "Two\nlines", 'cover' => [$image->id]]]);
    get('/blog/hello')->assertOk()
        ->assertSee('<title>A better headline | Acme</title>', false)
        ->assertSee('<meta name="description" content="Two lines">', false)
        ->assertSee('<meta property="og:image" content="'.$image->url().'">', false);

    // The SEO card wins; a file that isn't an image is no share image.
    seoPost($this->blog, 'Own', ['data' => ['headline' => 'Ignored', 'cover' => [$pdf->id]], 'seo' => ['title' => 'Own title']]);
    get('/blog/own')->assertOk()->assertSee('<title>Own title | Acme</title>', false)->assertDontSee('og:image', false);
});

it('fills in a term page\'s SEO from the fields its taxonomy names', function () {
    Blueprint::query()->create(['handle' => 'topic', 'title' => 'Topic', 'fields' => [['handle' => 'blurb', 'type' => 'textarea']]]);
    $topics = Taxonomy::query()->create(['handle' => 'topics', 'title' => 'Topics', 'route' => '/topics/{slug}', 'blueprint' => 'topic', 'seo_description_field' => 'blurb']);
    $news = app(SaveTerm::class)->handle($topics, ['title' => 'News']);
    app(SaveTermContent::class)->handle($news, ['data' => ['blurb' => 'All the news']]);

    expect(Seo::forTerm($news->translations()->firstOrFail())['description'])->toBe('All the news');
});

it('uses the configured default when the first mapped media item cannot be shared as an image', function () {
    $default = seoImage();
    $cover = seoImage();
    $own = seoImage();
    $pdf = seoImage('application/pdf');
    Blueprint::query()->create(['handle' => 'article', 'title' => 'Article', 'fields' => [
        ['handle' => 'cover', 'type' => 'media', 'config' => ['multiple' => true]],
    ]]);
    actingAs(adminUser(Panel::ACCESS, 'cms.settings.site', 'cms.collections.update'));
    $this->blog->update(['blueprint' => 'article']);
    put('/admin/settings/seo', [
        'site' => ['noindex' => false, 'appendName' => true, 'separator' => '|', 'image' => $default->id],
        'mappings' => [['kind' => 'collection', 'id' => $this->blog->id, 'image' => 'cover']],
    ])->assertSessionHasNoErrors();
    auth()->logout();

    seoPost($this->blog->refresh(), 'PDF first', ['data' => ['cover' => [$pdf->id, $cover->id]]]);
    seoPost($this->blog, 'Image first', ['data' => ['cover' => [$cover->id, $pdf->id]]]);
    seoPost($this->blog, 'Explicit image', ['data' => ['cover' => [$cover->id]], 'seo' => ['image' => $own->id]]);

    foreach (['pdf-first' => $default, 'image-first' => $cover, 'explicit-image' => $own] as $slug => $expected) {
        get('/blog/'.$slug)->assertOk()
            ->assertSee('<meta property="og:image" content="'.$expected->url().'">', false)
            ->assertSee('<meta name="twitter:image" content="'.$expected->url().'">', false);
    }
});

it('sets the site\'s SEO and each collection\'s and taxonomy\'s SEO fields in Settings → SEO', function () {
    Blueprint::query()->create(['handle' => 'article', 'title' => 'Article', 'fields' => [
        ['handle' => 'headline', 'type' => 'text', 'label' => 'Headline'],
        ['handle' => 'cover', 'type' => 'media'],
    ]]);
    $this->blog->update(['blueprint' => 'article']);
    $topics = Taxonomy::query()->create(['handle' => 'topics', 'title' => 'Topics', 'blueprint' => 'article']);
    actingAs(adminUser(Panel::ACCESS));
    get('/admin/settings/seo')->assertForbidden();

    // Without the structure permissions: only the site's settings.
    actingAs(adminUser(Panel::ACCESS, 'cms.settings.site'));
    get('/admin/settings/seo')->assertOk()->assertInertia(fn ($page) => $page->component('Cms/Seo/Edit', shouldExist: false)
        ->where('collections', null)->where('taxonomies', null)->where('site.appendName', true));
    put('/admin/settings/seo', ['site' => ['noindex' => false, 'appendName' => true, 'separator' => '·', 'twitter' => 'not a handle!']])->assertSessionHasErrors('site.twitter');
    put('/admin/settings/seo', ['site' => ['noindex' => true, 'appendName' => true, 'separator' => '·', 'twitter' => '@acme'],
        'mappings' => [['kind' => 'collection', 'id' => $this->blog->id, 'title' => 'headline']]])->assertSessionHasNoErrors();
    expect(app(SiteSettings::class)->title('About'))->toBe('About · Acme')
        ->and(app(SiteSettings::class)->noindex)->toBeTrue()
        ->and($this->blog->fresh()?->seo_title_field)->toBeNull();

    actingAs(adminUser(Panel::ACCESS, 'cms.settings.site', 'cms.collections.update', 'cms.taxonomies.update'));
    get('/admin/settings/seo')->assertInertia(fn ($page) => $page
        ->where('collections.0.title', 'Blog')->where('collections.0.blueprint', 'Article')
        ->where('collections.0.options.title', [['value' => 'headline', 'label' => 'Headline']])
        ->where('collections.0.options.image', [['value' => 'cover', 'label' => 'Cover']])
        ->where('taxonomies.0.title', 'Topics'));
    $site = ['noindex' => false, 'appendName' => true, 'separator' => '|', 'twitter' => ''];
    $image = seoImage();
    put('/admin/settings/seo', ['site' => $site, 'mappings' => [['kind' => 'collection', 'id' => $this->blog->id, 'image' => 'headline']]])->assertSessionHasErrors('mappings.0.image');
    put('/admin/settings/seo', ['site' => $site + ['image' => $image->id], 'mappings' => [
        ['kind' => 'collection', 'id' => $this->blog->id, 'title' => 'headline', 'image' => 'cover'],
        ['kind' => 'taxonomy', 'id' => $topics->id, 'title' => 'headline'],
    ]])->assertSessionHasNoErrors();
    get('/admin/settings/seo')->assertOk()->assertInertia(fn (Assert $page) => $page->where('site.image', $image->id));
    expect($this->blog->fresh()?->only(['seo_title_field', 'seo_description_field', 'seo_image_field']))->toBe(['seo_title_field' => 'headline', 'seo_description_field' => null, 'seo_image_field' => 'cover'])
        ->and($topics->fresh()?->seo_title_field)->toBe('headline')
        ->and(app(SiteSettings::class)->noindex)->toBeFalse();
});

it('offers only the fields of the collection\'s or taxonomy\'s own blueprints for SEO', function () {
    Blueprint::query()->create(['handle' => 'area', 'title' => 'Area', 'fields' => [['handle' => 'summary', 'type' => 'textarea', 'label' => 'Summary']]]);
    Blueprint::query()->create(['handle' => 'contact_form', 'title' => 'Contact form', 'fields' => [['handle' => 'message', 'type' => 'textarea', 'label' => 'Message']]]);
    $areas = Taxonomy::query()->create(['handle' => 'areas', 'title' => 'Areas', 'blueprint' => 'area']);
    actingAs(adminUser(Panel::ACCESS, 'cms.settings.site', 'cms.collections.update', 'cms.taxonomies.update'));
    $props = get('/admin/settings/seo')->assertOk()->viewData('page')['props'];
    $choices = fn (string $kind, int $id) => array_column(collect($props[$kind])->firstWhere('id', $id)['options']['description'], 'value');

    expect($choices('collections', $this->blog->id))->toBe(['intro'])
        ->and($choices('taxonomies', $areas->id))->toBe(['summary']);
    put('/admin/settings/seo', ['site' => ['noindex' => false, 'appendName' => true, 'separator' => '|', 'twitter' => ''], 'mappings' => [['kind' => 'collection', 'id' => $this->blog->id, 'description' => 'message']]])
        ->assertSessionHasErrors('mappings.0.description');
});

it('gives listing pages SEO of their own, per language', function () {
    $image = seoImage();
    $this->blog->update(['listing_route' => '/blog']);
    actingAs(adminUser(Panel::ACCESS, 'cms.entries.view', 'cms.entries.update'));

    get('/admin/cms/collections/blog/listing/edit')->assertOk()->assertInertia(fn ($page) => $page->where('seo', null));
    put('/admin/cms/collections/blog/listing', ['locale' => 'en', 'data' => [], 'seo' => ['title' => 'All our posts', 'description' => 'Read them', 'image' => $image->id]])->assertSessionHasNoErrors();
    put('/admin/cms/collections/blog/listing', ['locale' => 'id', 'data' => [], 'seo' => ['title' => 'Semua tulisan']])->assertSessionHasNoErrors();
    put('/admin/cms/collections/blog/listing', ['locale' => 'en', 'data' => [], 'seo' => ['title' => str_repeat('a', 300)]])->assertSessionHasErrors('seo.title');
    get('/admin/cms/collections/blog/listing/edit')->assertInertia(fn ($page) => $page->where('seo.title', 'All our posts')->missing('values.seo'));

    get('/blog')->assertOk()
        ->assertSee('<title>All our posts | Acme</title>', false)
        ->assertSee('<meta name="description" content="Read them">', false)
        ->assertSee('<meta property="og:image" content="'.$image->url().'">', false);
    get('/id/blog')->assertOk()->assertSee('<title>Semua tulisan | Acme</title>', false);
    // Saving the fields alone keeps it.
    put('/admin/cms/collections/blog/listing', ['locale' => 'en', 'data' => []])->assertSessionHasNoErrors();
    expect(Seo::forListing($this->blog->fresh() ?? $this->blog, 'en')['page_title'])->toBe('All our posts');
});

it('adds alternate locales, article times and X card tags', function () {
    $publishedAt = now()->startOfSecond();
    $this->travelTo($publishedAt);
    $image = seoImage();
    $this->blog->update(['dated' => true]);
    $hello = seoPost($this->blog, 'Hello', ['seo' => ['description' => 'Words', 'image' => $image->id]]);
    $id = app(CreateTranslation::class)->handle($hello->entry, 'id');
    app(SaveDraft::class)->handle($id, ['title' => 'Halo', 'slug' => 'halo']);
    app(PublishEntry::class)->handle($id);
    $draftAt = $publishedAt->copy()->addMinute();
    $this->travelTo($draftAt);
    app(SaveDraft::class)->handle($hello, ['title' => 'Draft title']);
    $hello->refresh();
    expect($hello->updated_at?->toIso8601String())->toBe($draftAt->toIso8601String());
    auth()->logout();

    get('/blog/hello')->assertOk()
        ->assertSee('<meta property="og:locale" content="en_US">', false)
        ->assertSee('<meta property="og:locale:alternate" content="id_ID">', false)
        ->assertDontSee('og:locale:alternate" content="en', false)
        ->assertDontSee('x-default" content', false)
        ->assertSee('<meta property="article:published_time" content="'.$publishedAt->toIso8601String().'">', false)
        ->assertSee('<meta property="article:modified_time" content="'.$publishedAt->toIso8601String().'">', false)
        ->assertSee('<meta name="twitter:title" content="Hello">', false)
        ->assertSee('<meta name="twitter:description" content="Words">', false)
        ->assertSee('<meta name="twitter:image" content="'.$image->url().'">', false);

    $republishedAt = $draftAt->copy()->addMinute();
    $this->travelTo($republishedAt);
    app(PublishEntry::class)->handle($hello);
    get('/blog/hello')->assertOk()
        ->assertSee('<meta property="article:published_time" content="'.$publishedAt->toIso8601String().'">', false)
        ->assertSee('<meta property="article:modified_time" content="'.$republishedAt->toIso8601String().'">', false);

    // Not dated: no article times.
    $this->blog->update(['dated' => false]);
    get('/blog/hello')->assertDontSee('article:published_time', false);
});

it('points a page shown in the main language at the main page, without hreflang links', function () {
    seoPost($this->blog, 'Hello');

    get('/id/blog/hello')->assertOk()
        ->assertSee('<link rel="canonical" href="'.url('/blog/hello').'">', false)
        ->assertDontSee('hreflang', false);
    expect(Seo::forPage(Page::current())['canonical'])->toBe(url('/blog/hello'))
        ->and(Seo::forPage(Page::current())['alternates'])->toBe([]);

    // The main page doesn't list the language it isn't translated into, nor does the sitemap.
    get('/blog/hello')->assertOk()->assertDontSee('hreflang="id"', false);
    get('/sitemap.xml')->assertOk()->assertDontSee(url('/id/blog/hello'));
});

it('names languages for share cards as language_TERRITORY', function (string $locale, string $og) {
    expect(Seo::ogLocale($locale))->toBe($og);
})->with([['en', 'en_US'], ['id', 'id_ID'], ['fr', 'fr_FR'], ['ja', 'ja_JP'], ['pt-BR', 'pt_BR'], ['zh_Hant', 'zh_TW'], ['en-gb', 'en_GB']]);

it('keeps conditional rich text out of descriptions and social previews', function () {
    Blueprint::query()->create(['handle' => 'article', 'title' => 'Article', 'fields' => [
        ['handle' => 'body', 'type' => 'rich_text'],
    ]]);
    $this->blog->update(['blueprint' => 'article', 'seo_description_field' => 'body']);
    seoPost($this->blog, 'Sample', ['data' => ['body' => '<p>Opening words</p><section data-audience="members"><p>Hidden block</p></section><hr data-paywall="1"><p>Hidden ending</p>']]);
    get('/blog/sample')->assertOk()
        ->assertSee('<meta name="description" content="Opening words">', false)
        ->assertDontSee('Hidden block')->assertDontSee('Hidden ending');
});
