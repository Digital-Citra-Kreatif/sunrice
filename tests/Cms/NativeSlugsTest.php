<?php

declare(strict_types=1);

use Sunrice\Admin\Panel;
use Sunrice\Cms\Actions\Entries\CreateEntry;
use Sunrice\Cms\Actions\Entries\CreateTranslation;
use Sunrice\Cms\Actions\Entries\PublishEntry;
use Sunrice\Cms\Actions\Terms\SaveTerm;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Models\Collection;
use Sunrice\Cms\Models\EntryTranslation;
use Sunrice\Cms\Models\Redirect;
use Sunrice\Cms\Models\Taxonomy;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;

beforeEach(function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    $this->blog = Collection::query()->create(['handle' => 'blog', 'title' => 'Blog', 'route' => '/blog/{slug}', 'listing_route' => '/blog']);
    $this->topics = Taxonomy::query()->create(['handle' => 'topics', 'title' => 'Topics', 'route' => '/topics/{slug}']);
});

it('keeps automatic and manual ASCII slug rules unless native slugs are enabled', function () {
    $user = adminUser(Panel::ACCESS, 'cms.entries.create', 'cms.terms.create');
    actingAs($user);
    post('/admin/cms/collections/blog/entries', ['title' => '中文测试', 'slug' => '中文测试'])->assertSessionHasErrors('slug');
    post('/admin/cms/taxonomies/topics/terms', ['title' => '日本語', 'slug' => '日本語'])->assertSessionHasErrors('slug');
    post('/admin/cms/collections/blog/entries', ['title' => '中文测试'])->assertSessionHasNoErrors();
    post('/admin/cms/taxonomies/topics/terms', ['title' => '日本語'])->assertSessionHasNoErrors();

    expect(EntryTranslation::query()->value('draft_slug'))->toBe('entry')
        ->and($this->topics->terms()->firstOrFail()->translations()->value('slug'))->toBe('term');
});

it('creates native slugs through the editor and publishes encoded addresses under the configured prefix', function (string $locale, string $title) {
    $ascii = app(PublishEntry::class)->handle(app(CreateEntry::class)->handle($this->blog, ['title' => 'Existing ASCII entry']));
    config([
        'sunrice-cms.locales' => ['en', $locale],
        'sunrice-cms.locale_prefixes' => [$locale => 'translated'],
        'sunrice-cms.native_cjk_slugs' => true,
        'sunrice-cms.cache.enabled' => true,
    ]);
    $user = adminUser(Panel::ACCESS, 'cms.entries.view', 'cms.entries.create', 'cms.entries.update', 'cms.entries.publish', 'cms.terms.create');
    actingAs($user);
    for ($i = 0; $i < 2; $i++) {
        post('/admin/cms/collections/blog/entries', ['title' => $title.' Latin 123'])->assertSessionHasNoErrors();
        post('/admin/cms/taxonomies/topics/terms', ['title' => $title, 'locale' => $locale])->assertSessionHasNoErrors();
    }
    $entry = EntryTranslation::query()->where('draft_slug', $title.'-latin-123')->firstOrFail();
    expect(EntryTranslation::query()->where('draft_slug', $title.'-latin-123-2')->exists())->toBeTrue();
    expect($this->topics->terms()->with('translations')->get()->flatMap->translations->pluck('slug')->all())
        ->toContain($title, $title.'-2');

    post("/admin/cms/entries/{$entry->entry_id}/publish")->assertSessionHas('success', 'Published.');
    auth()->logout();
    $slug = rawurlencode($title.'-latin-123');
    $url = "/blog/{$slug}";
    $fallbackUrl = '/translated'.$url;
    $termUrl = '/translated/topics/'.rawurlencode($title);
    get($url)->assertOk()->assertSee($title.' Latin 123')->assertSee('<link rel="canonical" href="'.url($url).'">', false);
    get($fallbackUrl)->assertOk()->assertSee($title.' Latin 123');
    get('/translated/blog')->assertOk()->assertSee('href="'.url($fallbackUrl).'"', false);
    get($termUrl)->assertOk()->assertSee($title);
    get('/sitemap.xml')->assertOk()->assertSee('<loc>'.url($url).'</loc>', false)
        ->assertSee('<loc>'.url($termUrl).'</loc>', false);
    get('/blog/'.rawurlencode($ascii->slug ?? ''))->assertOk()->assertSee('Existing ASCII entry');
    get('/blog/'.rawurlencode($slug))->assertNotFound();
    get('/blog/'.$slug.'%2Fextra')->assertNotFound();

    $translation = app(CreateTranslation::class)->handle($entry->entry, $locale);
    actingAs($user);
    put("/admin/cms/entries/{$entry->entry_id}", ['locale' => $locale, 'title' => $title, 'slug' => $title.'-local', 'version' => $translation->version])
        ->assertSessionHasNoErrors();
    post("/admin/cms/entries/{$entry->entry_id}/publish", ['locale' => $locale])->assertSessionHas('success', 'Published.');
    auth()->logout();
    $translated = '/translated/blog/'.rawurlencode($title.'-local');
    get($translated)->assertOk()->assertSee('<link rel="canonical" href="'.url($translated).'">', false);
    get($url)->assertOk()->assertSee('hreflang="'.$locale.'" href="'.url($translated).'"', false);
    get('/sitemap.xml')->assertOk()->assertSee('<loc>'.url($translated).'</loc>', false);
})->with([['zh', '中文测试'], ['ja', '日本語テスト'], ['ko', '한국어-테스트']]);

it('normalizes manual slugs, rejects collisions and unsafe segments, and redirects a published native rename', function () {
    config([
        'sunrice-cms.native_cjk_slugs' => true,
        'sunrice-cms.cache.enabled' => true,
        'sunrice-cms.locales' => ['en', 'id'],
        'sunrice-cms.locale_prefixes' => ['id' => 'indonesia'],
    ]);
    $user = adminUser(Panel::ACCESS, 'cms.entries.view', 'cms.entries.create', 'cms.entries.update', 'cms.entries.publish', 'cms.terms.create');
    actingAs($user);
    $create = '/admin/cms/collections/blog/entries';
    Collection::query()->create(['handle' => 'pages', 'title' => 'Pages', 'route' => '/{slug}', 'listing_route' => '/pages']);
    post('/admin/cms/collections/pages/entries', ['title' => 'Reserved', 'slug' => 'pages'])->assertSessionHasErrors('slug');
    $decomposed = "か\u{3099}く";
    post($create, ['title' => 'A Japanese entry', 'slug' => $decomposed])->assertSessionHasNoErrors();
    $entry = EntryTranslation::query()->where('draft_slug', 'がく')->firstOrFail();
    post($create, ['title' => 'Duplicate', 'slug' => 'がく'])->assertSessionHasErrors('slug');
    foreach (['中文/日本語', '中文%2f日本語', '中文?', '中文😀', 'UPPER中文'] as $invalid) {
        post($create, ['title' => 'Invalid', 'slug' => $invalid])->assertSessionHasErrors('slug');
    }
    app(SaveTerm::class)->handle($this->topics, ['title' => 'A term', 'slug' => $decomposed]);
    post('/admin/cms/taxonomies/topics/terms', ['title' => 'Duplicate term', 'slug' => 'がく'])->assertSessionHasErrors('slug');

    $editor = "/admin/cms/entries/{$entry->entry_id}";
    post("{$editor}/publish")->assertSessionHas('success', 'Published.');
    auth()->logout();
    $old = '/blog/'.rawurlencode('がく');
    get($old)->assertOk();
    get('/indonesia'.$old)->assertOk();
    get('/blog/'.rawurlencode($decomposed))->assertOk()->assertSee('<link rel="canonical" href="'.url($old).'">', false);

    actingAs($user);
    put($editor, ['slug' => '新しい', 'version' => $entry->refresh()->version])->assertSessionHasNoErrors();
    post("{$editor}/publish")->assertSessionHas('success', 'Published.');
    auth()->logout();
    $new = '/blog/'.rawurlencode('新しい');
    get($old.'?from=old')->assertStatus(301)->assertHeader('Location', $new.'?from=old');
    get('/indonesia'.$old.'?from=old')->assertStatus(301)->assertHeader('Location', '/indonesia'.$new.'?from=old');
    get($new)->assertOk();
    get('/indonesia'.$new)->assertOk();
    Redirect::query()->create(['from_path' => '/旧/*', 'to_url' => '/blog/*']);
    get('/'.rawurlencode('旧').'/'.rawurlencode('新しい'))->assertStatus(301)->assertHeader('Location', $new);
    config(['sunrice-cms.native_cjk_slugs' => false]);
    get($new)->assertOk();
});

it('routes a 190-character native slug and redirects it after publication of another', function (string $first, string $second) {
    config([
        'sunrice-cms.native_cjk_slugs' => true,
        'sunrice-cms.locales' => ['en', 'id'],
        'sunrice-cms.locale_prefixes' => ['id' => 'indonesia'],
    ]);
    $oldSlug = str_repeat($first, 190);
    $newSlug = str_repeat($second, 190);
    $entry = app(CreateEntry::class)->handle($this->blog, ['title' => $oldSlug]);
    expect($entry->draft_slug)->toBe($oldSlug);
    app(PublishEntry::class)->handle($entry);

    $old = '/blog/'.rawurlencode($oldSlug);
    $new = '/blog/'.rawurlencode($newSlug);
    get($old)->assertOk()->assertSee('<link rel="canonical" href="'.url($old).'">', false);
    get('/indonesia'.$old)->assertOk();

    actingAs(adminUser(Panel::ACCESS, 'cms.entries.view', 'cms.entries.update', 'cms.entries.publish'));
    $editor = "/admin/cms/entries/{$entry->entry_id}";
    put($editor, ['slug' => $newSlug, 'version' => $entry->refresh()->version])->assertSessionHasNoErrors();
    post("{$editor}/publish")->assertSessionHas('success', 'Published.');
    auth()->logout();

    expect(Redirect::query()->where('from_path', '/blog/'.$oldSlug)->value('to_url'))->toBe('/blog/'.$newSlug);
    get($old.'?ref=archive')->assertStatus(301)->assertHeader('Location', $new.'?ref=archive');
    get('/indonesia'.$old)->assertStatus(301)->assertHeader('Location', '/indonesia'.$new);
    get($new)->assertOk();
    get('/indonesia'.$new)->assertOk();
})->with(['BMP Han' => ['漢', '新'], 'supplementary Han' => ['𠮷', '𠮶']]);
