<?php

declare(strict_types=1);

use Illuminate\Support\Facades\View;
use Spatie\ResponseCache\ResponseCache;
use Sunrice\Admin\Panel;
use Sunrice\Cms\Actions\Entries\CreateEntry;
use Sunrice\Cms\Actions\Entries\PublishEntry;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Models\Blueprint;
use Sunrice\Cms\Models\Collection;
use Sunrice\Cms\Models\Form;
use Sunrice\Cms\Settings\CodeSettings;

use function Pest\Laravel\get;

it('CMS-003: does not rewrite attacker-reflected placeholder literals or leak sentinel headers on cached pages', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    config([
        'sunrice-cms.site.csp.enabled' => true,
        'sunrice-cms.cache.pages' => true,
        'sunrice-cms.site.template_prefixes' => ['cms.', 'cached::'],
        'responsecache.debug.enabled' => true,
        'honeypot.enabled' => true,
        'honeypot.amount_of_seconds' => 3,
    ]);
    Blueprint::query()->create(['handle' => 'contact', 'title' => 'Contact', 'fields' => [['handle' => 'name', 'type' => 'text']]]);
    Form::query()->create(['handle' => 'contact', 'title' => 'Contact', 'blueprint' => 'contact']);
    View::addNamespace('cached', __DIR__.'/Fixtures/views');

    $blog = Collection::query()->create([
        'handle' => 'blog',
        'title' => 'Blog',
        'blueprint' => 'contact',
        'route' => '/blog/{slug}',
    ]);
    $cspEntry = app(CreateEntry::class)->handle($blog, [
        'title' => '__sunrice_csp_nonce__',
        'slug' => 'csp-marker',
    ]);
    app(PublishEntry::class)->handle($cspEntry);

    $forms = Collection::query()->create([
        'handle' => 'forms',
        'title' => 'Forms',
        'blueprint' => 'contact',
        'route' => '/forms-page/{slug}',
        'template' => 'cached::cms.with-form',
    ]);
    $honeypotEntry = app(CreateEntry::class)->handle($forms, [
        'title' => '__sunrice_honeypot_valid_from__ __sunrice_honeypot_name__',
        'slug' => 'honeypot-marker',
    ]);
    app(PublishEntry::class)->handle($honeypotEntry);

    app(CodeSettings::class)->fill(['head' => '<script>window.ok = true;</script>'])->save();
    app(ResponseCache::class)->clear();

    $cspMiss = get('/blog/csp-marker')->assertOk()->assertHeader('X-Cache-Status', 'MISS');
    $cspHit = get('/blog/csp-marker')->assertOk()->assertHeader('X-Cache-Status', 'HIT');

    foreach ([$cspMiss, $cspHit] as $response) {
        expect($response->headers->has('X-Sunrice-Csp-Placeholder'))->toBeFalse()
            ->and((string) $response->getContent())->toContain('<h1>__sunrice_csp_nonce__</h1>');
    }

    preg_match("/'nonce-([A-Za-z0-9]+)'/", (string) $cspHit->headers->get('Content-Security-Policy'), $nonceMatch);
    $hitNonce = $nonceMatch[1] ?? '';
    expect($hitNonce)->not->toBe('')
        ->and((string) $cspHit->getContent())->toContain('<script nonce="'.$hitNonce.'">window.ok = true;</script>');

    $hpMiss = get('/forms-page/honeypot-marker')->assertOk()->assertHeader('X-Cache-Status', 'MISS');
    $this->travelTo(now()->addSeconds(10));
    $hpHit = get('/forms-page/honeypot-marker')->assertOk()->assertHeader('X-Cache-Status', 'HIT');

    foreach ([$hpMiss, $hpHit] as $response) {
        expect($response->headers->has('X-Sunrice-Honeypot-Placeholder'))->toBeFalse()
            ->and((string) $response->getContent())->toContain('<h1>__sunrice_honeypot_valid_from__ __sunrice_honeypot_name__</h1>');
    }

    preg_match('/name="(my_name_[A-Za-z0-9]{16})"/', (string) $hpMiss->getContent(), $missName);
    preg_match('/name="(my_name_[A-Za-z0-9]{16})"/', (string) $hpHit->getContent(), $hitName);
    expect($missName[1] ?? null)->not->toBeNull()
        ->and($hitName[1] ?? null)->not->toBeNull()
        ->and($hitName[1])->not->toBe($missName[1]);
});
