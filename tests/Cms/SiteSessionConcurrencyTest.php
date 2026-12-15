<?php

declare(strict_types=1);

use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Spatie\ResponseCache\Events\ResponseCacheHitEvent;
use Sunrice\Admin\Panel;
use Sunrice\Cms\Actions\Entries\CreateEntry;
use Sunrice\Cms\Actions\Entries\PublishEntry;
use Sunrice\Cms\Actions\Entries\SaveDraft;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Models\Blueprint;
use Sunrice\Cms\Models\Collection;
use Sunrice\Cms\Models\Form;

beforeEach(function (): void {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    Blueprint::query()->create(['handle' => 'post', 'title' => 'Post', 'fields' => [['handle' => 'intro', 'type' => 'text']]]);
    Blueprint::query()->create(['handle' => 'contact', 'title' => 'Contact', 'fields' => [['handle' => 'name', 'type' => 'text', 'required' => true]]]);
    Form::query()->create(['handle' => 'contact', 'title' => 'Contact', 'blueprint' => 'contact']);
    View::addNamespace('cached', __DIR__.'/Fixtures/views');
    config([
        'sunrice-cms.site.template_prefixes' => ['cms.', 'cached::'],
        'honeypot.enabled' => false,
        'responsecache.debug.enabled' => true,
        'session.driver' => 'database',
        'session.lifetime' => 120,
    ]);
    $pages = Collection::query()->create(['handle' => 'pages', 'title' => 'Pages', 'blueprint' => 'post', 'route' => '/{slug}']);
    $contact = Collection::query()->create(['handle' => 'contact', 'title' => 'Contact', 'blueprint' => 'post', 'route' => '/contact/{slug}', 'template' => 'cached::cms.with-form']);
    test()->about = app(PublishEntry::class)->handle(app(CreateEntry::class)->handle($pages, ['title' => 'About', 'data' => ['intro' => 'Live words']]));
    app(PublishEntry::class)->handle(app(CreateEntry::class)->handle($contact, ['title' => 'Us']));
});

/**
 * Make a fresh request with only the given cookies and server headers (no carried-over in-memory session).
 *
 * @param  array<string, string>  $cookies
 * @param  array<string, mixed>  $input
 * @param  array<string, string>  $server
 */
function siteVisit(string $url, array $cookies = [], string $method = 'GET', array $input = [], array $server = []): TestResponse
{
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    app()->forgetInstance('redirect');
    app('auth')->forgetGuards();
    $encrypted = collect($cookies)
        ->map(fn (string $value, string $name): string => encrypt(CookieValuePrefix::create($name, app('encrypter')->getKey()).$value, false))
        ->all();

    return test()->call($method, $url, $input, $encrypted, [], $server);
}

/** @return array<string, mixed> */
function storedSessionPayload(string $sessionId): array
{
    $raw = DB::table('sessions')->where('id', $sessionId)->value('payload');
    expect($raw)->toBeString();
    $data = unserialize(base64_decode((string) $raw));
    expect($data)->toBeArray();

    return $data;
}

/**
 * Simulate a concurrent request mutating the visitor's session directly in storage
 * while another request is in flight (e.g. GET /checkout writing account.intended).
 *
 * @param  callable(array<string, mixed>): array<string, mixed>  $mutate
 */
function concurrentSessionWrite(string $sessionId, callable $mutate): void
{
    $data = storedSessionPayload($sessionId);
    $updated = $mutate($data);

    DB::table('sessions')
        ->where('id', $sessionId)
        ->update([
            'payload' => base64_encode(serialize($updated)),
            'last_activity' => now()->getTimestamp(),
        ]);
}

function sessionCookieFrom(TestResponse $response): string
{
    $cookie = $response->getCookie((string) config('session.cookie'))?->getValue();
    expect($cookie)->toBeString()->not->toBe('');

    return (string) $cookie;
}

it('preserves concurrent session writes (account.intended) across CMS site GET requests', function (string $url, array $server) {
    $sessionId = sessionCookieFrom(siteVisit('/contact/us')->assertOk());

    $triggered = false;
    View::composer('*', function () use ($sessionId, &$triggered): void {
        if ($triggered) {
            return;
        }
        $triggered = true;
        concurrentSessionWrite($sessionId, function (array $data): array {
            $data['account'] = ['intended' => url('/checkout')];

            return $data;
        });
    });

    siteVisit($url, [(string) config('session.cookie') => $sessionId], server: $server)->assertOk();

    expect($triggered)->toBeTrue()
        ->and(storedSessionPayload($sessionId)['account']['intended'] ?? null)->toBe(url('/checkout'));
})->with([
    'deferred sections XHR (?deferred=1)' => ['/about?deferred=1', ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'text/html']],
    'listing fragment XHR (?page=1&fragment=products)' => ['/about?page=1&fragment=products', ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'text/html']],
    'listing filters fetch (?sort=name, no X-Requested-With)' => ['/about?sort=name', ['HTTP_ACCEPT' => 'text/html']],
    'ordinary page view' => ['/about', ['HTTP_ACCEPT' => 'text/html']],
]);

it('preserves concurrent session writes when serving a full-page cache HIT', function () {
    config(['sunrice-cms.cache.pages' => true]);

    // Warm the page cache as a cookieless visitor.
    siteVisit('/about')->assertOk()->assertHeader('X-Cache-Status', 'MISS');
    expect(DB::table('sessions')->count())->toBe(0);

    // Establish an existing visitor session.
    $sessionId = sessionCookieFrom(siteVisit('/contact/us')->assertOk());

    $triggered = false;
    Event::listen(ResponseCacheHitEvent::class, function () use ($sessionId, &$triggered): void {
        $triggered = true;
        concurrentSessionWrite($sessionId, function (array $data): array {
            $data['account'] = ['intended' => url('/checkout')];

            return $data;
        });
    });

    siteVisit('/about', [(string) config('session.cookie') => $sessionId])
        ->assertOk()
        ->assertHeader('X-Cache-Status', 'HIT');

    expect($triggered)->toBeTrue()
        ->and(storedSessionPayload($sessionId)['account']['intended'] ?? null)->toBe(url('/checkout'));
});

it('preserves concurrent flash messages written while a CMS page renders', function () {
    $sessionId = sessionCookieFrom(siteVisit('/contact/us')->assertOk());

    $triggered = false;
    View::composer('*', function () use ($sessionId, &$triggered): void {
        if ($triggered) {
            return;
        }
        $triggered = true;
        concurrentSessionWrite($sessionId, function (array $data): array {
            $data['status'] = 'Order placed';
            $data['_flash']['old'] = array_values(array_unique([...($data['_flash']['old'] ?? []), 'status']));

            return $data;
        });
    });

    siteVisit('/about', [(string) config('session.cookie') => $sessionId])->assertOk();

    // The concurrent flash message must still be available for the next page view.
    $payload = storedSessionPayload($sessionId);
    expect($payload['status'] ?? null)->toBe('Order placed')
        ->and($payload['_flash']['old'] ?? [])->toContain('status');

    // Once a subsequent normal page view renders, the flash message ages out.
    siteVisit('/about', [(string) config('session.cookie') => $sessionId])->assertOk();
    expect(storedSessionPayload($sessionId)['status'] ?? null)->toBeNull();
});

it('does not prematurely age out pending flash messages on background AJAX requests', function () {
    $sessionId = sessionCookieFrom(siteVisit('/contact/us')->assertOk());

    concurrentSessionWrite($sessionId, function (array $data): array {
        $data['status'] = 'Saved';
        $data['_flash']['old'] = ['status'];

        return $data;
    });

    siteVisit('/about?deferred=1', [(string) config('session.cookie') => $sessionId], server: [
        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        'HTTP_ACCEPT' => 'text/html',
    ])->assertOk();

    $payload = storedSessionPayload($sessionId);
    expect($payload['status'] ?? null)->toBe('Saved')
        ->and($payload['_flash']['old'] ?? [])->toContain('status');
});

it('merges session data written by a site template without erasing concurrent writes', function () {
    View::addLocation($views = sys_get_temp_dir().'/sunrice-views-'.uniqid());
    mkdir("{$views}/cms/collections/pages", recursive: true);
    file_put_contents("{$views}/cms/collections/pages/about.blade.php", '{{ session()->put(\'site_locale\', \'id\') }}About');

    $sessionId = sessionCookieFrom(siteVisit('/contact/us')->assertOk());

    $triggered = false;
    View::composer('cms.collections.pages.about', function () use ($sessionId, &$triggered): void {
        if ($triggered) {
            return;
        }
        $triggered = true;
        concurrentSessionWrite($sessionId, function (array $data): array {
            $data['account'] = ['intended' => url('/checkout')];

            return $data;
        });
    });

    siteVisit('/about', [(string) config('session.cookie') => $sessionId])->assertOk();

    $payload = storedSessionPayload($sessionId);
    expect($payload['site_locale'] ?? null)->toBe('id')
        ->and($payload['account']['intended'] ?? null)->toBe(url('/checkout'));
});

it('keeps back() after a validation error and ages out form flash messages', function (bool $kept) {
    config(['sunrice-cms.cache.pages' => $kept]);

    // First visit /about, then /contact/us so _previous.url must update to /contact/us.
    $contact = siteVisit('/contact/us')->assertOk();
    $sessionId = sessionCookieFrom($contact);
    siteVisit('/about', [(string) config('session.cookie') => $sessionId])->assertOk();
    $contactAgain = siteVisit('/contact/us', [(string) config('session.cookie') => $sessionId])->assertOk();

    preg_match('/name="_token" value="([^"]+)"/', (string) $contactAgain->getContent(), $matches);
    $token = $matches[1] ?? '';
    expect($token)->not->toBe('');

    // Submit invalid form with NO HTTP_REFERER so back() relies solely on session _previous.url.
    siteVisit(
        '/forms/contact',
        [(string) config('session.cookie') => $sessionId],
        'POST',
        ['_token' => $token, 'data' => ['name' => '']],
    )->assertRedirect(url('/contact/us').'#form-contact-errors');

    // Validation errors are stored in flash and shown on the redirected page (bypassing page cache).
    $afterError = siteVisit('/contact/us', [(string) config('session.cookie') => $sessionId])->assertOk();
    if ($kept) {
        $afterError->assertHeaderMissing('X-Cache-Status');
    }
    expect(storedSessionPayload($sessionId)['errors'] ?? null)->toBeNull();

    // Submit valid form -> thank-you flash shown once, then aged out.
    siteVisit(
        '/forms/contact',
        [(string) config('session.cookie') => $sessionId],
        'POST',
        ['_token' => $token, 'data' => ['name' => 'Ana']],
    )->assertRedirect(url('/contact/us').'#form-contact-status');

    expect(storedSessionPayload($sessionId)['sunrice-cms']['form']['contact'] ?? null)->toBeString();

    siteVisit('/contact/us', [(string) config('session.cookie') => $sessionId])->assertOk();
    expect(storedSessionPayload($sessionId)['sunrice-cms']['form']['contact'] ?? null)->toBeNull();
})->with(['rendered' => false, 'kept' => true]);

it('preserves concurrent writes for signed-in visitors and keeps their drafts working', function () {
    app(SaveDraft::class)->handle($this->about->refresh(), ['title' => 'About', 'data' => ['intro' => 'Draft words']]);
    $user = adminUser(Panel::ACCESS, 'cms.entries.view-drafts', 'cms.entries.view');

    // Sign in through a real session persisted in the database.
    $sessionId = sessionCookieFrom(siteVisit('/contact/us')->assertOk());
    $guardKey = app('auth')->guard()->getName();
    concurrentSessionWrite($sessionId, function (array $data) use ($guardKey, $user): array {
        $data[$guardKey] = $user->getAuthIdentifier();

        return $data;
    });

    siteVisit('/about', [(string) config('session.cookie') => $sessionId])
        ->assertOk()
        ->assertSee('data-sunrice-draft-banner', false);

    $triggered = false;
    View::composer('*', function () use ($sessionId, &$triggered): void {
        if ($triggered) {
            return;
        }
        $triggered = true;
        concurrentSessionWrite($sessionId, function (array $data): array {
            $data['account'] = ['intended' => url('/checkout')];

            return $data;
        });
    });

    siteVisit('/about?draft', [(string) config('session.cookie') => $sessionId])
        ->assertOk()
        ->assertSee('Draft words');

    $payload = storedSessionPayload($sessionId);
    expect($payload[$guardKey] ?? null)->toBe($user->getAuthIdentifier())
        ->and($payload['account']['intended'] ?? null)->toBe(url('/checkout'));
});

it('keeps a browsing-only visitor signed in past the initial session lifetime', function () {
    config(['session.lifetime' => 2]); // 120 seconds (touch interval = 30 seconds)
    $user = adminUser(Panel::ACCESS);
    $guardKey = app('auth')->guard()->getName();

    $sessionId = sessionCookieFrom(siteVisit('/contact/us')->assertOk());
    concurrentSessionWrite($sessionId, function (array $data) use ($guardKey, $user): array {
        $data[$guardKey] = $user->getAuthIdentifier();

        return $data;
    });

    // Visit /about at T=0.
    siteVisit('/about', [(string) config('session.cookie') => $sessionId])->assertOk();
    $initialActivity = (int) DB::table('sessions')->where('id', $sessionId)->value('last_activity');

    // 5 seconds later on the same URL: save is skipped (no unnecessary write).
    $this->travel(5)->seconds();
    siteVisit('/about', [(string) config('session.cookie') => $sessionId])->assertOk();
    expect((int) DB::table('sessions')->where('id', $sessionId)->value('last_activity'))->toBe($initialActivity);

    // 45 seconds later (past 30s touch interval): session is touched so lifetime extends.
    $this->travel(40)->seconds();
    $touched = siteVisit('/about', [(string) config('session.cookie') => $sessionId])->assertOk();
    $refreshedActivity = (int) DB::table('sessions')->where('id', $sessionId)->value('last_activity');
    expect($refreshedActivity)->toBeGreaterThan($initialActivity)
        ->and($touched->getCookie((string) config('session.cookie'))?->getValue())->toBe($sessionId);

    // Travel another 45s (T=90s) and touch again.
    $this->travel(45)->seconds();
    siteVisit('/about', [(string) config('session.cookie') => $sessionId])->assertOk();

    // Travel another 45s (T=135s, past original 120s lifetime): visitor is still signed in.
    $this->travel(45)->seconds();
    app('auth')->forgetGuards();
    siteVisit('/about', [(string) config('session.cookie') => $sessionId])->assertOk();
    expect(storedSessionPayload($sessionId)[$guardKey] ?? null)->toBe($user->getAuthIdentifier());
});

it('keeps first-time visitors without a session cookie stateless on pages without a form', function (bool $kept) {
    config(['sunrice-cms.cache.pages' => $kept]);

    $response = siteVisit('/about')->assertOk()->assertSee('Live words');
    expect($response->headers->getCookies())->toBe([])
        ->and(DB::table('sessions')->count())->toBe(0);
})->with(['rendered' => false, 'kept' => true]);

it('does not resurrect a session invalidated concurrently while a CMS page renders', function () {
    $sessionId = sessionCookieFrom(siteVisit('/contact/us')->assertOk());

    $triggered = false;
    View::composer('*', function () use ($sessionId, &$triggered): void {
        if ($triggered) {
            return;
        }
        $triggered = true;
        DB::table('sessions')->where('id', $sessionId)->delete();
    });

    siteVisit('/about', [(string) config('session.cookie') => $sessionId])->assertOk();

    expect($triggered)->toBeTrue()
        ->and(DB::table('sessions')->where('id', $sessionId)->exists())->toBeFalse();
});
