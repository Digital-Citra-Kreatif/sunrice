<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\ResponseCache\ResponseCache;
use Sunrice\Admin\Panel;
use Sunrice\Cms\Actions\Entries\CreateEntry;
use Sunrice\Cms\Actions\Entries\PublishEntry;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Models\Blueprint;
use Sunrice\Cms\Models\Collection;
use Sunrice\Cms\Settings\SiteSettings;
use Sunrice\Cms\Site\Site;
use Sunrice\Cms\Site\WhatsApp;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\put;

/*
 * <x-sunrice-cms::whatsapp> and Sunrice\Cms\Site\WhatsApp: a chat link to the site's number with a message
 * about the page ({title}, {url}, {query.NAME}), as a button, a link or a floating button.
 */
beforeEach(function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    config(['sunrice-cms.locales' => ['en', 'id'], 'app.name' => 'Acme']);
    Blueprint::query()->create(['handle' => 'page', 'title' => 'Page', 'fields' => []]);
    $this->pages = Collection::query()->create(['handle' => 'pages', 'title' => 'Pages', 'blueprint' => 'page', 'route' => '/{slug}']);
    app(PublishEntry::class)->handle(app(CreateEntry::class)->handle($this->pages, ['title' => 'Sofa Lounge']));
});

function whatsappSite(array $values): void
{
    app(SiteSettings::class)->fill($values)->save();
    app()->forgetInstance(SiteSettings::class);
    app(Site::class)->flush();
}

/** The wa.me link's decoded message. */
function whatsappText(string $html): string
{
    preg_match('/href="https:\/\/wa\.me\/\d+\?text=([^"]*)"/', $html, $m);

    return rawurldecode(html_entity_decode($m[1] ?? ''));
}

it('normalizes numbers to international digits, Indonesian 08… to 628…', function () {
    expect(WhatsApp::normalize('0812-3456-7890'))->toBe('6281234567890')
        ->and(WhatsApp::normalize('+62 812 3456 7890'))->toBe('6281234567890')
        ->and(WhatsApp::normalize('62 812 3456 7890'))->toBe('6281234567890')
        ->and(WhatsApp::normalize('+65 9123 4567'))->toBe('6591234567')
        ->and(WhatsApp::normalize('0065 9123 4567'))->toBe('6591234567')
        ->and(WhatsApp::normalize('(021) 555-0100'))->toBe('62215550100')
        ->and(WhatsApp::normalize('12345'))->toBeNull()
        ->and(WhatsApp::normalize(''))->toBeNull()
        ->and(WhatsApp::normalize(null))->toBeNull()
        ->and(WhatsApp::normalize('+0 812 3456 7890'))->toBeNull();
});

it('fills placeholders, leaving out those without a value with what they leave behind', function () {
    expect(WhatsApp::fill("Hi, I'm interested in {product} ({variant}) — {price}\nSKU: {sku}\nQuantity: {quantity}\n{url}", ['product' => 'Sofa', 'variant' => '', 'quantity' => 2, 'url' => 'https://acme.test/sofa']))
        ->toBe("Hi, I'm interested in Sofa\nQuantity: 2\nhttps://acme.test/sofa")
        ->and(WhatsApp::fill("{product} — {price}\n-- signed -", ['product' => 'Sofa']))->toBe("Sofa\n-- signed -")
        ->and(WhatsApp::fill("About {title}, ref {query.ref}\n\n\n\n{url}", ['title' => 'Sofa', 'query.ref' => 'ig', 'url' => 'https://acme.test']))->toBe("About Sofa, ref ig\n\nhttps://acme.test")
        ->and(WhatsApp::fill('{nope} Hello {title}', ['title' => 'Home']))->toBe('Hello Home')
        ->and(WhatsApp::placeholders('{title} {url} {query.utm_source} {title} {Bad}'))->toBe(['title', 'url', 'query.utm_source'])
        ->and(WhatsApp::link('6281234567890', 'Hi & bye?'))->toBe('https://wa.me/6281234567890?text=Hi%20%26%20bye%3F')
        ->and(WhatsApp::link('6281234567890'))->toBe('https://wa.me/6281234567890')
        ->and(WhatsApp::withQuery('https://acme.test/p?x=1#top', ['variant' => '3', 'x' => '1', 'utm_source' => ''], ['variant', 'utm_source']))->toBe('https://acme.test/p?variant=3')
        ->and(WhatsApp::queryNames('variant, utm_source,bad name,variant'))->toBe(['variant', 'utm_source']);
});

it('renders nothing without a number', function () {
    expect(trim(Blade::render('<x-sunrice-cms::whatsapp />')))->toBe('');
});

it('links to the site number with the page title and address, as a button with the glyph', function () {
    whatsappSite(['whatsapp' => '0812 3456 7890']);
    $html = (string) get('/sofa-lounge')->assertOk()->getContent();
    expect($html)->not->toContain('sunrice-whatsapp--button'); // not in the page's template

    $this->get('/sofa-lounge');
    $button = Blade::render('<x-sunrice-cms::whatsapp class="cta" />');
    expect($button)->toContain('class="sunrice-whatsapp sunrice-whatsapp--button cta"')
        ->toContain('target="_blank"')->toContain('rel="noopener"')
        ->toContain('<svg class="sunrice-whatsapp__icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">')
        ->toContain('<span class="sunrice-whatsapp__label">Chat on WhatsApp</span>')
        ->toContain('href="https://wa.me/6281234567890?text=')
        ->toContain('<style nonce="">')->toContain('@media print')
        ->toContain('<script nonce="">')->toContain('window.SunriceWhatsApp')
        ->and(whatsappText($button))->toBe("Hi, I'd like to ask about Sofa Lounge: ".url('/sofa-lounge'));
});

it('takes a message template, a label, a number of its own, query parameters and more values', function () {
    whatsappSite(['whatsapp' => '+62 812 3456 7890']);
    $this->get('/sofa-lounge?variant=3&utm_source=ig&secret=x');
    $html = Blade::render('<x-sunrice-cms::whatsapp variant="link" label="Ask us" phone="0811 111 1111" query="variant, utm_source" message="Re {title} [{query.utm_source}] {product}: {url}" :values="[\'product\' => \'Sofa\']" />');

    expect($html)->toContain('class="sunrice-whatsapp sunrice-whatsapp--link"')
        ->toContain('href="https://wa.me/628111111111?text=')
        ->toContain('<span class="sunrice-whatsapp__label">Ask us</span>')
        // Rendered with the path only (a kept page is shared by every query string): the browser adds the rest.
        ->and(whatsappText($html))->toBe('Re Sofa Lounge Sofa: '.url('/sofa-lounge'))
        ->and($html)->not->toContain('secret');
    preg_match('/data-sunrice-whatsapp="([^"]+)"/', $html, $m);
    expect(json_decode(html_entity_decode($m[1]), true))->toBe([
        'phone' => '628111111111',
        'message' => 'Re {title} [{query.utm_source}] {product}: {url}',
        'values' => ['product' => 'Sofa', 'title' => 'Sofa Lounge', 'url' => url('/sofa-lounge')],
        'query' => ['variant', 'utm_source'],
        'documentTitle' => false,
    ]);
});

it('floats in a corner, labelled for screen readers, and the site can show it on every page', function () {
    whatsappSite(['whatsapp' => '0812 3456 7890']);
    $this->get('/sofa-lounge');
    $html = Blade::render('<x-sunrice-cms::whatsapp variant="floating" position="bottom-left" label="Chat with us" />');
    expect($html)->toContain('class="sunrice-whatsapp sunrice-whatsapp--floating sunrice-whatsapp--left"')
        ->toContain('title="Chat with us"')->toContain('<span class="sunrice-whatsapp__label">Chat with us</span>');

    // Settings → Site → WhatsApp → on every page: printed with the layout's body-end code.
    $page = (string) get('/sofa-lounge')->getContent();
    expect($page)->not->toContain('sunrice-whatsapp--floating');
    whatsappSite(['whatsappFloating' => true]);
    $page = (string) get('/sofa-lounge')->getContent();
    expect(substr_count($page, 'sunrice-whatsapp--floating sunrice-whatsapp--right'))->toBe(1)
        ->and(strpos($page, 'sunrice-whatsapp--floating'))->toBeLessThan((int) strpos($page, '</body>'));

    // On, but without a number: nothing.
    whatsappSite(['whatsapp' => '']);
    expect((string) get('/sofa-lounge')->getContent())->not->toContain('sunrice-whatsapp');
});

it('goes through an address of the app\'s own, or takes the site\'s classes, when asked', function () {
    // No site number needed: the address makes the message (a plugin counting clicks, choosing among numbers).
    $html = Blade::render('<x-sunrice-cms::whatsapp variant="plain" class="shop-button" href="/go/whatsapp/7?variant=3" label="Ask" />');
    expect($html)->toContain('href="/go/whatsapp/7?variant=3"')->toContain('class="sunrice-whatsapp sunrice-whatsapp--plain shop-button"')
        ->not->toContain('data-sunrice-whatsapp=')
        ->and(fn () => Blade::render('<x-sunrice-cms::whatsapp href="javascript:alert(1)" />'))->toThrow(Exception::class, 'href: use an http(s) address or a path.');
});

it('refuses an unknown variant or position', function () {
    whatsappSite(['whatsapp' => '0812 3456 7890']);
    Blade::render('<x-sunrice-cms::whatsapp variant="banner" />');
})->throws(Exception::class, 'variant="banner": use button or floating or link or plain.');

it('says the site\'s default message in the page\'s language, or the one set for it', function () {
    whatsappSite(['whatsapp' => '0812 3456 7890']);
    $whatsapp = app(WhatsApp::class);
    expect($whatsapp->message('en'))->toBe("Hi, I'd like to ask about {title}: {url}")
        ->and($whatsapp->message('id'))->toBe('Halo, saya ingin bertanya tentang {title}: {url}');

    whatsappSite(['whatsappMessage' => "Hello!\n{url}", 'whatsappMessages' => 'id: Halo dari {title}']);
    $whatsapp = app(WhatsApp::class);
    expect($whatsapp->message('en'))->toBe("Hello!\n{url}")->and($whatsapp->message('id'))->toBe('Halo dari {title}');

    app()->setLocale('id');
    $this->get('/id/sofa-lounge');
    expect(whatsappText(Blade::render('<x-sunrice-cms::whatsapp />')))->toBe('Halo dari Sofa Lounge');
});

it('uses the document title on the app\'s own pages', function () {
    whatsappSite(['whatsapp' => '0812 3456 7890']);
    $html = Blade::render('<x-sunrice-cms::whatsapp />');
    expect($html)->toContain('&quot;documentTitle&quot;:true')
        ->and(Blade::render('<x-sunrice-cms::whatsapp title="Contact" />'))->toContain('&quot;documentTitle&quot;:false');
});

it('carries the CSP nonce and stays the same for every visitor of a kept page', function () {
    config(['sunrice-cms.site.csp.enabled' => true, 'sunrice-cms.cache.pages' => true, 'responsecache.debug.enabled' => true]);
    app(ResponseCache::class)->clear();
    whatsappSite(['whatsapp' => '0812 3456 7890', 'whatsappFloating' => true]);

    $first = get('/sofa-lounge?utm_source=ig')->assertOk();
    preg_match("/'nonce-([^']+)'/", (string) $first->headers->get('Content-Security-Policy'), $nonce);
    expect((string) $first->getContent())->toContain('<script nonce="'.$nonce[1].'">/*')
        ->toContain('<style nonce="'.$nonce[1].'">')
        ->and(whatsappText((string) $first->getContent()))->toBe("Hi, I'd like to ask about Sofa Lounge: ".url('/sofa-lounge'));
    $second = get('/sofa-lounge')->assertOk()->assertHeader('X-Cache-Status', 'HIT');
    expect(whatsappText((string) $second->getContent()))->toBe(whatsappText((string) $first->getContent()));
});

it('is set in Settings → Site, checking the number', function () {
    actingAs(adminUser(Panel::ACCESS, 'cms.settings.site'));
    get('/admin/settings/site')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('form', fn ($form) => str_contains(json_encode($form), 'WhatsApp number') && str_contains(json_encode($form), 'whatsappFloating')));

    put('/admin/settings/site', ['whatsapp' => '12'])->assertSessionHasErrors('whatsapp');
    put('/admin/settings/site', ['whatsapp' => '0812-3456-7890', 'whatsappFloating' => true, 'whatsappMessage' => 'Hi {title}'])->assertSessionHasNoErrors();
    app()->forgetInstance(SiteSettings::class);
    expect(app(WhatsApp::class)->number())->toBe('6281234567890')->and(app(WhatsApp::class)->floatingEverywhere())->toBeTrue();
});
