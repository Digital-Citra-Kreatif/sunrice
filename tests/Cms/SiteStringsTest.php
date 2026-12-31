<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Validator;
use Sunrice\Cms\Actions\Entries\CreateEntry;
use Sunrice\Cms\Actions\Entries\CreateTranslation;
use Sunrice\Cms\Actions\Entries\PublishEntry;
use Sunrice\Cms\Actions\Entries\SaveDraft;
use Sunrice\Cms\Models\Blueprint;
use Sunrice\Cms\Models\Collection;

use function Pest\Laravel\get;

beforeEach(function () {
    config(['sunrice-cms.locales' => ['en', 'id']]);
    Blueprint::query()->create(['handle' => 'post', 'title' => 'Post', 'fields' => [['handle' => 'intro', 'type' => 'text']]]);
    $this->blog = Collection::query()->create(['handle' => 'blog', 'title' => 'Blog', 'blueprint' => 'post', 'route' => '/blog/{slug}', 'comments' => true, 'listing_route' => '/blog', 'per_page' => 1]);
    foreach (['Kopi', 'Teh'] as $title) {
        $post = app(PublishEntry::class)->handle(app(CreateEntry::class)->handle($this->blog, ['title' => $title, 'data' => ['intro' => $title]]));
        $id = app(CreateTranslation::class)->handle($post->entry, 'id');
        app(SaveDraft::class)->handle($id, ['slug' => strtolower($title)]);
        app(PublishEntry::class)->handle($id->fresh() ?? $id);
    }
});

it('shows the site\'s own words in the page\'s language', function () {
    get('/id/blog')->assertOk()->assertSee('Lebih lama')->assertDontSee('Older');
    get('/blog')->assertOk()->assertSee('Older');

    get('/id/blog/kopi')->assertOk()->assertSee('Tinggalkan komentar')->assertSee('Kirim komentar')->assertSee('Email (tidak ditampilkan)');
    get('/blog/kopi')->assertOk()->assertSee('Leave a comment')->assertSee('Post comment');

    commitForFullText();
    get('/id/search?q=kopi')->assertOk()->assertSee('<h1>Cari</h1>', false)->assertSee('1 hasil untuk “kopi”');
    get('/search?q=kopi')->assertOk()->assertSee('1 result for “kopi”');
});

it('brings Indonesian for Laravel\'s own lines the app has none of', function () {
    app()->setLocale('id');

    expect(__('pagination.next'))->toBe('Berikutnya &raquo;')
        ->and(__('auth.failed'))->toBe('Email atau kata sandi salah.')
        ->and(__('passwords.user'))->toBe('Tidak ada pengguna dengan alamat email itu.')
        ->and(__('Showing'))->toBe('Menampilkan')
        ->and(Validator::make(['email' => ''], ['email' => 'required'])->errors()->first('email'))->toBe('email wajib diisi.')
        ->and(Validator::make(['kabar' => true], ['pesan' => 'required_if_accepted:kabar'])->errors()->first('pesan'))->toBe('pesan wajib diisi jika "kabar" diaktifkan.')
        ->and(Validator::make(['kota' => 'Bandung'], ['pesan' => 'required_with:kota'])->errors()->first('pesan'))->toBe('pesan wajib diisi jika kota diisi.')
        ->and(__('sunrice-cms::site.comments.reply'))->toBe('Balas');

    app()->setLocale('en');
    expect(__('pagination.next'))->toBe('Next &raquo;')
        ->and(__('sunrice-cms::site.comments.reply'))->toBe('Reply');
});

it('reads its Laravel lines only when a page asks for them, below the app\'s own, key by key', function () {
    $translator = app('translator');
    $loaded = fn (): array => (fn (): array => $this->loaded)->call($translator);
    // Resolving the translator reads nothing yet.
    expect($loaded()['*']['validation']['id'] ?? null)->toBeNull();

    $file = lang_path('id/validation.php');
    @mkdir(dirname($file), 0777, true);
    file_put_contents($file, "<?php return ['required' => 'Isi :attribute dulu.'];");
    try {
        app()->setLocale('id');
        expect(__('validation.required', ['attribute' => 'nama']))->toBe('Isi nama dulu.')
            // What the app's file leaves out is still Indonesian.
            ->and(__('validation.email', ['attribute' => 'email']))->toBe('email harus berupa alamat email yang valid.');
    } finally {
        @unlink($file);
    }
});

it('gives the entry filter and the draft banner Indonesian too', function () {
    app()->setLocale('id');
    $filter = Blade::render('<x-sunrice-cms::entry-filter collection="blog" :filters="[\'q\' => \'search\']" :sorts="[\'new\' => \'latest\', \'old\' => \'oldest\']" />');
    $banner = view('sunrice-cms::draft-banner', ['entry' => null, 'draft' => true, 'liveUrl' => '/x', 'draftUrl' => null, 'editUrl' => '/admin'])->render();
    $unsubscribed = view('sunrice-cms::comment-unsubscribe', ['url' => null, 'locale' => 'id', 'title' => 'Kopi', 'done' => true, 'action' => '/x'])->render();

    expect($filter)->toContain('aria-label="Saring"')->toContain('Urutkan menurut')->toContain('Tampilkan hasil')->toContain('2 hasil')
        ->and($banner)->toContain('Perubahan belum terbit')->toContain('Lihat halaman yang tayang')->toContain('Sunting')
        ->and($unsubscribed)->toContain(__('sunrice-cms::site.comments.unsubscribed_title', [], 'id'))->not->toContain('Unsubscribed');
});
