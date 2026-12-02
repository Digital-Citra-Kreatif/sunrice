<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia as Assert;
use Sunrice\Admin\Panel;
use Sunrice\Tests\Admin\Fixtures\ShopCheckoutController;
use Sunrice\Tests\Admin\Fixtures\SignInSettings;
use Sunrice\Tests\Admin\Fixtures\TestPlugin;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;

beforeEach(function () {
    usePanel(fn (Panel $panel) => $panel->path('backoffice')
        ->plugin(new TestPlugin('account', register: fn (Panel $p) => $p->settings(SignInSettings::class)))
        ->settingsPage('checkout', 'Checkout', ShopCheckoutController::class, 'test.checkout', fields: ShopCheckoutController::fields(...)));
});

it('finds the Accounts email sign-in field from any admin page and links to the field', function () {
    actingAs(adminUser(Panel::ACCESS, 'account.settings.accounts', 'sunrice.media.view'));

    foreach (['/backoffice', '/backoffice/media'] as $path) {
        get($path)->assertOk()->assertInertia(fn (Assert $page) => $page->where('sunrice.commandSearches', [
            ['id' => 'sunrice.settings', 'url' => url('/backoffice/settings-search'), 'minLength' => 2],
        ]));
    }

    $link = url('/backoffice/settings/accounts?field=loginCode');
    foreach (['OTP', 'email code', 'Sign in with a code sent by email'] as $query) {
        getJson('/backoffice/settings-search?q='.rawurlencode($query))->assertOk()->assertJsonPath('items.0', [
            'id' => 'field:accounts:loginCode',
            'label' => 'Sign in with a code sent by email',
            'group' => 'Settings',
            'icon' => 'settings',
            'url' => $link,
            'description' => 'Accounts · Sign-in',
        ]);
    }

    get($link)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Settings/Edit', false)
        ->where('section.key', 'accounts')->where('form.0.fields.0.name', 'loginCode'));

    getJson('/backoffice/settings-search?q=Accounts')->assertJsonPath('items.0.url', url('/backoffice/settings/accounts'));
    getJson('/backoffice/settings-search?q=sign-in')->assertJsonPath('items.0.url', $link);
    foreach (['landing page', 'return url'] as $query) {
        getJson('/backoffice/settings-search?q='.rawurlencode($query))->assertJsonPath('items.0.url', url('/backoffice/settings/accounts?field=redirect'));
    }
    getJson('/backoffice/settings-search?q[]=otp')->assertUnprocessable();
});

it('guards section and field results and searches visible metadata only', function () {
    getJson('/backoffice/settings-search?q=otp')->assertUnauthorized();
    actingAs(adminUser());
    getJson('/backoffice/settings-search?q=otp')->assertForbidden();

    actingAs(adminUser(Panel::ACCESS));
    getJson('/backoffice/settings-search?q=accounts')->assertExactJson(['items' => []]);
    getJson('/backoffice/settings-search?q=otp')->assertExactJson(['items' => []]);
    getJson('/backoffice/settings-search?q=guest')->assertExactJson(['items' => []]);

    actingAs(adminUser(Panel::ACCESS, 'account.settings.accounts', 'test.checkout'));
    getJson('/backoffice/settings-search?q=guest')->assertJsonPath('items.0.url', url('/backoffice/settings/checkout'));
    foreach (['private.example', 'gated', 'hiddenalias', 'credential', 'secretvalue', 'encryptedvalue'] as $query) {
        getJson('/backoffice/settings-search?q='.rawurlencode($query))->assertExactJson(['items' => []]);
    }

    getJson('/backoffice/settings-search?q=minutes')->assertJsonPath('items.0.url', url('/backoffice/settings/accounts?field=codeMinutes'));
    app(SignInSettings::class)->fill(['loginCode' => false])->save();
    getJson('/backoffice/settings-search?q=minutes')->assertExactJson(['items' => []]);

    actingAs(adminUser(Panel::ACCESS, 'account.settings.accounts', 'test.field.view'));
    getJson('/backoffice/settings-search?q=gated')->assertJsonPath('items.0.url', url('/backoffice/settings/accounts?field=gated'));
    getJson('/backoffice/settings-search?q=dynamichelp')->assertExactJson(['items' => []]);

    config(['tests.show-account-settings' => false]);
    getJson('/backoffice/settings-search?q=accounts')->assertExactJson(['items' => []]);
    getJson('/backoffice/settings-search?q=otp')->assertExactJson(['items' => []]);
    get('/backoffice/settings/accounts?field=loginCode')->assertNotFound();
});
