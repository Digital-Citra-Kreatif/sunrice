<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Vite;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Panel;
use Sunrice\Cms\Actions\Entries\CreateEntry;
use Sunrice\Cms\Actions\Entries\CreateTranslation;
use Sunrice\Cms\Actions\Entries\PublishEntry;
use Sunrice\Cms\Actions\Entries\SaveDraft;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Content;
use Sunrice\Cms\Models\Blueprint;
use Sunrice\Cms\Models\Collection;
use Sunrice\Cms\Models\EntryTranslation;
use Sunrice\Cms\Site\Search;
use Sunrice\Cms\Site\SearchResult;
use Sunrice\Cms\Site\SearchWords;

use function Pest\Laravel\get;
use function Pest\Laravel\getJson;

/*
 * Site search as visitors use it: matching words in any order, plurals and
 * synonyms, "Did you mean", the live results and the search components.
 * On every database (on MySQL committing as it goes: commitForFullText()).
 */
beforeEach(function () {
    commitForFullText();
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    config(['sunrice-cms.locales' => ['en', 'id']]);
    Blueprint::query()->create(['handle' => 'page', 'title' => 'Page', 'fields' => [
        ['handle' => 'intro', 'type' => 'text'],
        ['handle' => 'body', 'type' => 'rich_text'],
        ['handle' => 'image', 'type' => 'media'],
    ]]);
    $this->blog = Collection::query()->create(['handle' => 'blog', 'title' => 'Blog', 'blueprint' => 'page', 'route' => '/blog/{slug}', 'dated' => true]);
    $this->help = Collection::query()->create(['handle' => 'help', 'title' => 'Help', 'blueprint' => 'page', 'route' => '/help/{slug}']);
    $this->snippets = Collection::query()->create(['handle' => 'snippets', 'title' => 'Snippets', 'blueprint' => 'page']); // no pages
});

function searchEntry(Collection $collection, string $title, array $data = [], bool $publish = true, ?string $publishedAt = null): EntryTranslation
{
    $translation = app(CreateEntry::class)->handle($collection, ['title' => $title, 'data' => $data]);
    if (! $publish) {
        return $translation;
    }
    $translation = app(PublishEntry::class)->handle($translation);
    if ($publishedAt !== null) {
        $translation->forceFill(['published_at' => $publishedAt])->save();
    }

    return $translation;
}

function searchTitles(string $query, ?array $collections = null, ?string $locale = null): array
{
    return collect(app(Search::class)->entries($query, $collections, locale: $locale)->items())->pluck('title')->all();
}

it('reads the words searched: lower case, small words skipped, plurals and synonyms', function () {
    config(['sunrice-cms.search.synonyms' => [['Kopi', 'coffee'], ['harga', 'price', 'pricing'], ['lonely']]]);
    $words = app(SearchWords::class);

    expect($words->words('  The Coffee, for  tea!  '))->toBe(['coffee', 'tea'])
        ->and($words->words('the of'))->toBe(['the', 'of']) // nothing else: kept
        ->and($words->words('%'))->toBe(['%'])
        ->and($words->words('x tea y'))->toBe(['tea']) // single letters skipped
        ->and($words->words('one two three four five six seven eight'))->toHaveCount(SearchWords::MAX_WORDS)
        ->and(SearchWords::stems('guides'))->toBe(['guide'])
        ->and(SearchWords::stems('stories'))->toBe(['storie', 'story'])
        ->and(SearchWords::stems('boxes'))->toBe(['boxe', 'box'])
        ->and(SearchWords::stems('shelves'))->toBe(['shelve', 'shelf'])
        ->and(SearchWords::stems('buku-buku'))->toBe(['buku'])
        ->and(SearchWords::stems('glass'))->toBe([])
        ->and(SearchWords::stems('status'))->toBe([])
        ->and(SearchWords::stems('bus'))->toBe([])
        ->and($words->synonyms())->toBe([['kopi', 'coffee'], ['harga', 'price', 'pricing']])
        ->and($words->groups('kopi prices'))->toBe([['kopi', 'coffee'], ['prices', 'price', 'harga', 'pricing']]);
});

it('marks the words searched in titles and excerpts, escaping everything else', function () {
    expect((string) SearchWords::highlight('Green <b>tea</b> & Teas', 'tea'))->toBe('Green &lt;b&gt;<mark>tea</mark>&lt;/b&gt; &amp; <mark>Tea</mark>s')
        ->and((string) SearchWords::highlight('Plain', ''))->toBe('Plain')
        ->and((string) SearchWords::highlight('axb a.b', 'a.b'))->toBe('axb <mark>a.b</mark>'); // never a pattern

    $text = str_repeat('Lorem ipsum dolor sit amet. ', 20).'Fresh coffee from Bandung. '.str_repeat('More words here. ', 20);
    $excerpt = (string) SearchWords::excerpt($text, 'coffee', 120);
    expect($excerpt)->toStartWith('… ')->toEndWith(' …')->toContain('<mark>coffee</mark>')
        ->and(mb_strlen(strip_tags($excerpt)))->toBeLessThanOrEqual(126)
        ->and((string) SearchWords::excerpt($text, 'nothing', 60))->toStartWith('Lorem ipsum')->toEndWith(' …')
        ->and((string) SearchWords::excerpt(null, 'x'))->toBe('');
});

it('finds every word in any order, across title and text, plurals as their singular', function () {
    searchEntry($this->blog, 'Green tea', ['intro' => 'Leaves from Java']);
    searchEntry($this->blog, 'Brewing guide', ['body' => '<p>Use fresh <strong>beans</strong></p>']);
    searchEntry($this->help, 'Our story', ['intro' => 'Coffee since 1990']);
    searchEntry($this->help, 'Buku tamu');

    expect(searchTitles('tea green'))->toBe(['Green tea'])
        ->and(searchTitles('java tea'))->toBe(['Green tea'])          // title and text
        ->and(searchTitles('tea beans'))->toBe([])                     // every word must match
        ->and(searchTitles('guides beans'))->toBe(['Brewing guide'])   // plural
        ->and(searchTitles('stories'))->toBe(['Our story'])
        ->and(searchTitles('buku-buku'))->toBe(['Buku tamu'])          // Indonesian doubling
        ->and(searchTitles('the coffee'))->toBe(['Our story']);        // small words skipped
});

it('finds synonyms, as a site configures them', function () {
    searchEntry($this->blog, 'Coffee guide');
    searchEntry($this->blog, 'Pricing', ['intro' => 'What it costs']);

    expect(searchTitles('kopi'))->toBe([]);
    config(['sunrice-cms.search.synonyms' => [['kopi', 'coffee'], ['harga', 'pricing']]]);
    expect(searchTitles('kopi'))->toBe(['Coffee guide'])
        ->and(searchTitles('harga'))->toBe(['Pricing'])
        ->and(searchTitles('coffee'))->toBe(['Coffee guide']);
});

it('ranks titles holding what was typed first, then more of the words in the title, then newest', function () {
    searchEntry($this->blog, 'Tea notes', ['intro' => 'Green leaves'], publishedAt: '2026-01-03 00:00:00');
    searchEntry($this->blog, 'Morning', ['intro' => 'Green tea at dawn'], publishedAt: '2026-01-05 00:00:00');
    searchEntry($this->blog, 'Green tea guide', publishedAt: '2026-01-01 00:00:00');
    searchEntry($this->blog, 'Tea and green', publishedAt: '2026-01-02 00:00:00');

    expect(searchTitles('green tea'))->toBe(['Green tea guide', 'Tea and green', 'Tea notes', 'Morning'])
        ->and(searchTitles('tea'))->toBe(['Tea notes', 'Tea and green', 'Green tea guide', 'Morning']);
});

it('suggests a search for a typo from the site\'s own words, only when it finds something', function () {
    searchEntry($this->blog, 'Coffee guide', ['intro' => 'Arabica beans roasted daily']);
    searchEntry($this->blog, 'Secretproject', publish: false); // a draft's words are never offered
    $search = app(Search::class);

    expect($search->suggest('cofee'))->toBe('coffee')
        ->and($search->suggest('cofee gide'))->toBe('coffee guide')
        ->and($search->suggest('arabika'))->toBe('arabica')                // from the text
        ->and($search->suggest('coffee'))->toBeNull()                      // nothing to correct
        ->and($search->suggest('xyzzyq'))->toBeNull()
        ->and($search->suggest('secretprojec'))->toBeNull()
        ->and($search->vocabulary())->not->toContain('secretproject')
        ->and($search->suggest('cofee', ['help']))->toBeNull();            // nothing there to find
});

it('never lists drafts, scheduled, private, unrouted or other languages\' entries', function () {
    searchEntry($this->blog, 'Coffee live');
    searchEntry($this->blog, 'Coffee draft', publish: false);
    searchEntry($this->blog, 'Coffee later', publishedAt: now()->addDay()->toDateTimeString());
    searchEntry($this->blog, 'Members coffee club');
    searchEntry($this->snippets, 'Coffee snippet');
    $kopi = searchEntry($this->help, 'Kopi help');
    $id = app(CreateTranslation::class)->handle($kopi->entry, 'id');
    app(SaveDraft::class)->handle($id, ['title' => 'Coffee bantuan', 'slug' => 'kopi', 'data' => []]);
    app(PublishEntry::class)->handle($id);
    Content::hideEntriesUsing(fn (Builder $query) => $query->where('title', 'not like', 'Members%'), fn (): string => 'guest');

    expect(searchTitles('coffee'))->toBe(['Coffee live'])
        ->and(app(Search::class)->collections('coffee'))->toBe([['handle' => 'blog', 'title' => 'Blog', 'count' => 1]])
        ->and(searchTitles('coffee', locale: 'id'))->toContain('Coffee bantuan')->not->toContain('Members coffee club');

    $json = getJson('/search/suggestions?q=coffee')->assertOk()->json();
    expect($json['count'])->toBe(1)
        ->and(array_column($json['results'], 'title'))->toBe(['Coffee live'])
        ->and($json['html'])->not->toContain('draft')->not->toContain('later')->not->toContain('Members')->not->toContain('snippet')->not->toContain('bantuan');
    expect(getJson('/search/suggestions?q=members')->json('count'))->toBe(0)
        ->and(app(Search::class)->vocabulary())->not->toContain('members');
});

it('answers live results as JSON or HTML, never cached, for what the box asks', function () {
    $cover = Media::query()->create(['disk' => 'public', 'path' => 'media/cover.jpg', 'filename' => 'cover.jpg', 'mime_type' => 'image/jpeg', 'size' => 1]);
    searchEntry($this->blog, 'Coffee <guide>', ['image' => $cover->id, 'intro' => 'Beans']);
    searchEntry($this->help, 'Coffee help');
    $post = searchEntry($this->blog, 'Tea');
    $id = app(CreateTranslation::class)->handle($post->entry, 'id');
    app(SaveDraft::class)->handle($id, ['title' => 'Teh hijau', 'slug' => 'teh', 'data' => []]);
    app(PublishEntry::class)->handle($id);

    $response = getJson('/search/suggestions?q=coffee')->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertHeader('Cache-Control', 'no-store, private');
    $json = $response->json();
    expect($json['count'])->toBe(2)
        ->and($json['message'])->toBe('2 results')
        ->and($json['url'])->toBe(url('/search').'?q=coffee')
        ->and($json['results'][1])->toMatchArray(['title' => 'Coffee <guide>', 'url' => url('/blog/coffee-guide'), 'type' => 'Blog', 'collection' => 'blog'])
        ->and($json['results'][1]['image'])->toContain('media/cover.jpg')
        ->and($json['results'][0])->toMatchArray(['title' => 'Coffee help', 'type' => 'Help', 'image' => null])
        ->and($json['html'])->toContain('role="option"')->toContain('data-url="'.url('/blog/coffee-guide').'"')
        ->toContain('<mark>Coffee</mark> &lt;guide&gt;')->not->toContain('<guide>')
        ->and($json['suggestion'])->toBeNull();

    // One collection, another language, too short, a typo, HTML.
    expect(getJson('/search/suggestions?q=coffee&collection=help,nope')->json())->toMatchArray(['count' => 1, 'url' => url('/search').'?q=coffee&collection=help'])
        ->and(getJson('/search/suggestions?q=teh&locale=id')->json('results.0.url'))->toBe(url('/id/blog/teh'))
        ->and(getJson('/search/suggestions?q=teh&locale=id')->json('message'))->toBe('1 hasil')
        ->and(getJson('/search/suggestions?q=teh&locale=xx')->json('count'))->toBe(0)
        ->and(getJson('/search/suggestions?q=c')->json())->toMatchArray(['count' => 0, 'message' => '', 'url' => null])
        ->and(getJson('/search/suggestions?q=cofee')->json())->toMatchArray([
            'count' => 0, 'message' => 'No results for “cofee”', 'suggestion' => 'coffee',
            'suggestion_url' => url('/search').'?q=coffee', 'suggestion_message' => 'Did you mean “coffee”?',
        ]);
    get('/search/suggestions?q=coffee&format=html')->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')
        ->assertSee('class="sunrice-search-box__option"', false)->assertDontSee('{"', false);

    config(['sunrice-cms.search.suggestions.enabled' => false]);
    getJson('/search/suggestions?q=coffee')->assertNotFound();
});

it('limits live results apart from searches, per visitor and for everyone', function () {
    config(['sunrice-cms.search.suggestions.per_minute' => 3, 'sunrice-cms.search.per_minute' => 2]);

    foreach (range(1, 3) as $i) {
        getJson('/search/suggestions?q=coffee')->assertOk();
    }
    getJson('/search/suggestions?q=coffee')->assertStatus(429)->assertJson(['message' => 'Too many searches. Please wait a moment.']);
    get('/search?q=coffee')->assertOk(); // the search page counts on its own

    config(['sunrice-cms.search.suggestions.per_minute' => 100, 'sunrice-cms.search.suggestions.per_minute_global' => 3]);
    getJson('/search/suggestions?q=tea')->assertStatus(429);
});

it('shows results with their collection, excerpt, image, a filter by collection and page links', function () {
    $cover = Media::query()->create(['disk' => 'public', 'path' => 'media/beans.jpg', 'filename' => 'beans.jpg', 'mime_type' => 'image/jpeg', 'size' => 1]);
    searchEntry($this->blog, 'Coffee guide', ['image' => $cover->id, 'intro' => 'How to brew coffee at home']);
    searchEntry($this->blog, 'Morning', ['intro' => 'A cup of coffee']);
    searchEntry($this->help, 'Coffee machine help');
    config(['sunrice-cms.search.per_page' => 2]);

    get('/search?q=coffee')->assertOk()
        ->assertSee('<title>Results for “coffee” | Laravel</title>', false)
        ->assertSee('3 results for “coffee”', false)
        ->assertSee('class="sunrice-search-result__type">Blog<', false)
        ->assertSee('How to brew <mark>coffee</mark> at home', false)
        ->assertSee('class="sunrice-search-result__image" src="', false)
        ->assertSee('media/beans.jpg', false)
        ->assertSee('aria-current="page"', false)
        ->assertSee('href="'.url('/search').'?q=coffee&amp;collection=help"', false)
        ->assertSee('Page 1 of 2')
        ->assertSee('rel="next"', false)
        ->assertSee('enterkeyhint="search"', false)
        ->assertSee('value="coffee"', false);

    get('/search?q=coffee&collection=help')->assertOk()
        ->assertSee('1 result for “coffee”', false)
        ->assertSee('<mark>Coffee</mark> machine help</a>', false)
        ->assertDontSee('Coffee</mark> guide', false)
        ->assertSee('collection=help" aria-current="page"', false);
    get('/search?q=coffee&collection=snippets')->assertOk()->assertSee('3 results for “coffee”', false); // not searched: ignored

    // One collection only: no filter.
    get('/search?q=machine')->assertOk()->assertDontSee('<ul class="sunrice-search-results__filters"', false);
});

it('helps when nothing is found: Did you mean, tips, clear search and popular searches', function () {
    searchEntry($this->blog, 'Coffee guide');
    config(['sunrice-cms.search.popular' => ['en' => ['coffee', 'pricing'], 'id' => ['kopi']]]);

    get('/search?q=cofee')->assertOk()
        ->assertSee('No results for “cofee”', false)
        ->assertSee('Did you mean <a href="'.url('/search').'?q=coffee">coffee</a>?', false)
        ->assertSee('Check the spelling.')
        ->assertSee('<a class="sunrice-search-results__clear" href="'.url('/search').'">Clear search</a>', false)
        ->assertSee('Popular searches')
        ->assertSee('href="'.url('/search').'?q=pricing"', false);
    get('/search')->assertOk()->assertSee('Popular searches')->assertDontSee('No results');
    get('/id/search?q=zzzz')->assertOk()
        ->assertSee('Tidak ada hasil untuk “zzzz”', false)
        ->assertSee('Periksa ejaannya.')
        ->assertSee('href="'.url('/id/search').'?q=kopi"', false)
        ->assertSee('<title>Hasil untuk “zzzz” | Laravel</title>', false);

    expect(Search::popular('en'))->toBe(['coffee', 'pricing']);
    config(['sunrice-cms.search.popular' => ['contact', '', 'contact', 5]]);
    expect(Search::popular('id'))->toBe(['contact']);
});

it('renders the search box with its hooks, its script and styles once a page', function () {
    $this->app->instance('request', Request::create('/somewhere', 'GET', ['q' => 'tea "time"']));

    $html = Blade::render('<x-sunrice-cms::search-box class="header-search" /><x-sunrice-cms::search-box collection="help, blog" :placeholder="\'Find\'" />');
    expect($html)
        ->toContain('<form class="sunrice-search-box sunrice-search-box--live header-search" method="get" action="'.url('/search').'" role="search"')
        ->toContain('data-sunrice-search-box="'.url('/search/suggestions').'" data-locale="en" data-delay="350"')
        ->toContain('data-collection="help,blog"')
        ->toContain('id="sunrice-search" type="search" name="q" value="tea &quot;time&quot;"')
        ->toContain('id="sunrice-search-2"')
        ->toContain('role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="sunrice-search-results"')
        ->toContain('role="listbox"')
        ->toContain('role="status"')
        ->toContain('placeholder="Find"')
        ->and(substr_count($html, '<script'))->toBe(1)
        ->and(substr_count($html, '<style'))->toBe(1)
        ->and($html)->toContain('window.SunriceSearchBox');

    $this->app->instance('request', Request::create('/elsewhere'));
    $plain = Blade::render('<x-sunrice-cms::search-box :live="false" :styles="false" />');
    expect($plain)->toContain('role="search"')->not->toContain('<script')->not->toContain('<style')->not->toContain('combobox')
        ->not->toContain('data-sunrice-search-box=');

    // Under the site's Content-Security-Policy, with its nonce.
    config(['sunrice-cms.site.csp.enabled' => true]);
    $this->app->instance('request', Request::create('/csp'));
    Vite::useCspNonce('abc123');
    expect(Blade::render('<x-sunrice-cms::search-box />'))->toContain('<script nonce="abc123">')->toContain('<style nonce="abc123">');
});

it('renders results anywhere, searching ?q= itself, or with markup of a template\'s own', function () {
    searchEntry($this->blog, 'Coffee guide');
    searchEntry($this->help, 'Coffee help');
    $this->app->instance('request', Request::create('/somewhere', 'GET', ['q' => 'coffee']));

    $html = Blade::render('<x-sunrice-cms::search-results collection="help" :styles="false" />');
    expect($html)->toContain('1 result for “coffee”')->toContain('<mark>Coffee</mark> help')->not->toContain('guide')->not->toContain('<style');

    $own = Blade::render('<x-sunrice-cms::search-results>@foreach ($component->items as $r){{ $r->plainTitle() }}|{{ $r->type }};@endforeach</x-sunrice-cms::search-results>');
    expect($own)->toContain('Coffee guide|Blog;')->toContain('Coffee help|Help;')->not->toContain('result for');

    $items = SearchResult::many(app(Search::class)->entries('coffee')->items(), 'coffee');
    expect($items)->toHaveCount(2)
        ->and((string) $items[1]->title)->toBe('<mark>Coffee</mark> guide')
        ->and($items[1]->url)->toBe(url('/blog/coffee-guide'))
        ->and($items[1]->type)->toBe('Blog')
        ->and($items[1]->image)->toBeNull();
});
