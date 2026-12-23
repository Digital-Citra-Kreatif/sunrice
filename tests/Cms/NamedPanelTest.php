<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Sunrice\Admin\Exceptions\PanelMisconfigured;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Panels;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Tests\Admin\Fixtures\CustomerPanelProvider;
use Sunrice\Tests\Admin\Fixtures\TestPanelProvider;

use function Pest\Laravel\get;

/* A named panel (tests/Admin/NamedPanelTest.php) in an app whose own panel has the CMS. */

/** Both providers, as Laravel starts them after the packages'. */
function useCmsAndCustomerPanel(CustomerPanelProvider $customers): void
{
    config(['auth.guards.customer' => ['driver' => 'session', 'provider' => 'users']]);
    TestPanelProvider::$configure = fn (Panel $panel): Panel => $panel->plugin(CmsPlugin::make());
    $providers = [$customers, new TestPanelProvider(app())];
    array_map(fn ($provider) => $provider->register(), $providers);
    array_map(fn ($provider) => $provider->boot(), $providers);
    app('router')->getRoutes()->refreshNameLookups();
}

beforeEach(function () {
    CustomerPanelProvider::$configure = null;
});

it('keeps the customers\' addresses from the site\'s pages, and the CMS out of their panel', function () {
    useCmsAndCustomerPanel(CustomerPanelProvider::as('customer'));
    app(SyncPermissions::class)->handle();
    get('/app')->assertRedirect('/sign-in');
    // The CMS's own catch-all answers this one, as under /admin; the 404 page is still the customers' panel's.
    get('/app/nothing')->assertNotFound()->assertInertia(fn (Assert $page) => $page->component('Error', false)->where('sunrice.path', '/app')->where('auth.user', null));

    Auth::guard('customer')->login(adminUser()->forceFill(['email_verified_at' => now()])->assignRole('super-admin'));
    foreach (['/app/nothing', '/app/cms', '/app/cms/collections', '/app/cms/menus'] as $address) {
        get($address)->assertNotFound()->assertInertia(fn (Assert $page) => $page->component('Error', false)->where('sunrice.path', '/app')->where('navigation', []));
    }
    get('/admin/cms/collections')->assertRedirect('/admin/login');
    expect(Panels::get('customer')->getPlugins())->toBe([]);
});

it('refuses the CMS\'s word for the routes of a named panel', function () {
    expect(fn () => useCmsAndCustomerPanel(CustomerPanelProvider::as('cms')))->toThrow(PanelMisconfigured::class, 'The panel id "cms" is taken');
});

it('refuses the CMS in a named panel', function () {
    CustomerPanelProvider::$configure = fn (Panel $panel): Panel => CustomerPanelProvider::complete($panel)->plugin(CmsPlugin::make());

    expect(fn () => useCmsAndCustomerPanel(CustomerPanelProvider::as('customer')))->toThrow(PanelMisconfigured::class, 'only the app\'s default panel can');
});
