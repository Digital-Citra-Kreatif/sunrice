<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Sunrice\Admin\Assets\AdminAssets;
use Sunrice\Admin\Assets\PluginBundle;
use Sunrice\Admin\Exceptions\PanelMisconfigured;
use Sunrice\Admin\Navigation\NavigationItem;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Panels;
use Sunrice\Admin\Settings\BrandingSettings;
use Sunrice\Tests\Admin\Fixtures\NoteResource;
use Sunrice\Tests\Admin\Fixtures\ShopSettings;
use Sunrice\Tests\Admin\Fixtures\Site;
use Sunrice\Tests\Admin\Fixtures\SiteResource;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\withHeaders;

/*
 * How a named panel looks and where its user menu leads: its own, whatever
 * the staff set for theirs, and nothing of theirs in its pages' data.
 */

require_once __DIR__.'/namedPanelHelpers.php';

beforeEach(function () {
    SiteResource::$refused = [];
    SiteResource::$form = null;
    SiteResource::$table = null;
});

afterEach(fn () => File::deleteDirectory(storage_path('customer-ui')));

/** A bundle of the app's, built (with these files) or not. */
function customerBundle(array $files = ['admin.js' => "definePlugin({pages:{'Customer/Layout':a,\"Customer/Home\":b,`Customer/List`:c}})"]): PluginBundle
{
    foreach ($files as $name => $content) {
        File::ensureDirectoryExists(dirname(storage_path("customer-ui/{$name}")));
        File::put(storage_path("customer-ui/{$name}"), $content);
    }

    return PluginBundle::make('customer')->publishedFrom(storage_path('customer-ui'), storage_path('customer-ui'), 'https://app.test/customer-ui')->module('admin.js')->pages('Customer/');
}

/** A panel's page without what differs between any two requests. */
function lookOf(TestResponse $response): string
{
    return (string) preg_replace('/nonce="[^"]+"|nonce-[\w+\/=]+|&quot;token&quot;:&quot;\w+&quot;|"token":"\w+"|<meta name="csrf-token"[^>]+>/', '', $response->assertOk()->getContent());
}

/** @return list<string> */
function dataKeys(array $props, string $in = ''): array
{
    $keys = [];
    foreach ($props as $key => $value) {
        $keys[] = $in.$key;
        if (is_array($value) && ! array_is_list($value) && $in === '') {
            array_push($keys, ...dataKeys($value, "{$key}."));
        }
    }
    sort($keys);

    return $keys;
}

function pageOf(TestResponse $response): array
{
    return $response->viewData('page');
}

it('looks finished with nothing set: the app\'s name, its letter and no font or theme of the staff\'s', function () {
    config(['app.name' => 'Kebun', 'sunrice-admin.font' => ['stylesheet' => 'https://fonts.example.com/staff.css', 'family' => 'Staff Sans'], 'sunrice-admin.theme.stylesheet' => 'https://example.com/staff.css']);
    useCustomerPanel();
    customerSignsIn(aCustomer());

    $response = get('/app')->assertOk()->assertDontSee('staff.css')->assertDontSee('Staff Sans');
    expect(pageOf($response)['props']['sunrice']['branding'])->toBe(['name' => 'Kebun', 'tagline' => '', 'logo' => null, 'logoWide' => false, 'display' => 'logo_name', 'mark' => null, 'lettermark' => 'K', 'color' => null])
        ->and($response->getContent())->toContain('Kebun</title>')->toContain('href="data:image/svg+xml,');
});

it('shows the brand, logo and theme it is given', function () {
    useCustomerPanel(fn (Panel $panel) => $panel->brand('Kebun Hosting')->logo('images/kebun.png')->theme('css/customer.css'));
    customerSignsIn(aCustomer());

    $response = get('/app')->assertOk();
    expect(pageOf($response)['props']['sunrice']['branding'])->toMatchArray(['name' => 'Kebun Hosting', 'logo' => asset('images/kebun.png'), 'mark' => asset('images/kebun.png')])
        ->and($response->getContent())->toContain('Kebun Hosting</title>')->toContain('type="image/png"')
        ->toMatch('#<link rel="stylesheet" href="'.preg_quote(asset('css/customer.css'), '#').'[^>]+data-sunrice-theme#');
});

it('stays as it is whatever the staff set for their panel, and the reverse', function () {
    $customers = fn () => lookOf(get('/app'));
    $staffs = function () use (&$staff) {
        asANewRequest();
        $page = lookOf(actingAs($staff->refresh(), 'web')->get('/admin'));
        asANewRequest();

        return $page;
    };
    useCustomerPanel();
    $staff = adminUser(Panel::ACCESS);
    customerSignsIn(aCustomer());
    $before = $customers();
    $staffBefore = $staffs();

    app(BrandingSettings::class)->fill(['name' => 'Staff Only Ltd', 'tagline' => 'Secret tagline', 'color' => '#ff0055', 'font' => 'Manrope'])->save();
    config(['sunrice-admin.theme.stylesheet' => 'https://example.com/staff.css', 'sunrice-admin.font' => ['stylesheet' => 'https://fonts.example.com/s.css', 'family' => 'Staff Sans']]);
    asANewRequest();
    expect($customers())->toBe($before)->and($staffs())->not->toBe($staffBefore)->toContain('Staff Only Ltd')->toContain('staff.css');

    $staffAfter = $staffs();
    // The customers' look changes, as in a new release of the app.
    (fn () => [$this->brand, $this->logo, $this->theme] = ['Kebun Hosting', 'images/kebun.png', 'css/customer.css'])->call(Panels::get('customer'));
    expect($staffs())->toBe($staffAfter)->and($customers())->toContain('Kebun Hosting')->not->toContain('Staff Only');
});

it('sends a page only what is decided here', function () {
    $staff = fn (Panel $panel): Panel => $panel->resources(NoteResource::class)->settings(ShopSettings::class)->share('staffOnly', fn (): string => 'secret');
    useCustomerPanel(fn (Panel $panel) => $panel->resources(SiteResource::class), staff: $staff);
    app(SyncPermissions::class)->handle();
    $customer = aCustomer();
    $customer->assignRole('super-admin');
    $site = Site::query()->create(['user_id' => $customer->id, 'name' => 'Kebun']);
    customerSignsIn($customer);

    $shared = ['auth', 'auth.user', 'errors', 'flash', 'flash.action', 'flash.error', 'flash.id', 'flash.success', 'impersonation', 'navigation',
        'sunrice', 'sunrice.accountUrls', 'sunrice.brand', 'sunrice.branding', 'sunrice.bundles', 'sunrice.commandSearches', 'sunrice.direction', 'sunrice.layout',
        'sunrice.locale', 'sunrice.locales', 'sunrice.path', 'sunrice.richTextLinks'];
    $own = fn (string $address): array => array_values(array_filter(array_diff(dataKeys(pageOf(get($address))['props']), $shared), fn (string $key): bool => ! str_contains($key, '.')));
    // Of the page's own, only the first level.
    expect(array_diff($shared, dataKeys(pageOf(get('/app'))['props'])))->toBe([])
        ->and($own('/app'))->toBe(['collapsed', 'notices', 'widgets'])
        ->and($own('/app/sites'))->toBe(['bulkActions', 'can', 'columns', 'filters', 'links', 'perPageOptions', 'preferences', 'query', 'resource', 'rowActions', 'rows', 'trashedCount'])
        ->and($own("/app/sites/{$site->id}/edit"))->toBe(['aside', 'can', 'deleteAction', 'editVersion', 'record', 'resource', 'sections', 'values'])
        ->and($own('/app/nothing'))->toBe(['status']);

    $page = pageOf(get('/app'));
    expect($page['props']['auth']['user'])->toBe(['id' => $customer->id, 'name' => 'Budi', 'email' => 'budi@example.com'])
        ->and($page['props']['impersonation'])->toBeNull()
        ->and($page['props']['sunrice']['bundles'])->toBe([])
        ->and($page['version'])->toBe(AdminAssets::inertiaVersion(Panels::get('customer')));
    foreach (['/app', '/app/sites', "/app/sites/{$site->id}/edit", '/app/nothing'] as $address) {
        expect(get($address)->getContent())->not->toContain('staffOnly')->not->toContain('/admin')->not->toContain('sunrice.')->not->toContain('notes')->not->toContain(app()->version());
    }
});

it('leads the user menu to the app\'s own pages, with a token for signing out', function () {
    useCustomerPanel();
    customerSignsIn(aCustomer());

    $urls = pageOf(get('/app'))['props']['sunrice']['accountUrls'];
    expect($urls)->toBe(['signOut' => url('/sign-out'), 'profile' => url('/my-account'), 'token' => session()->token()]);
    post($urls['signOut'], ['_token' => $urls['token']])->assertRedirect('/sign-in');
    asANewRequest();
    get('/app')->assertRedirect('/sign-in');
});

it('has no link that leads nowhere', function () {
    useCustomerPanel(fn (Panel $panel) => $panel->resources(SiteResource::class)->navigation(NavigationItem::make('help')->url('sites')));
    $customer = aCustomer();
    customerSignsIn($customer);
    ['navigation' => $menu, 'sunrice' => $sunrice] = pageOf(get('/app'))['props'];

    $links = collect($menu)->flatMap(fn (array $group): array => $group['items'])->pluck('url')
        // The error pages' way back is the dashboard.
        ->push('')->map(fn (string $url): string => str_starts_with($url, '/') ? $url : rtrim("{$sunrice['path']}/{$url}", '/'))->push($sunrice['accountUrls']['profile']);
    expect($links->all())->toContain('/app/sites');
    $links->each(fn (string $link) => get($link)->assertOk());
});

it('hides the account link without a profile, and doesn\'t boot without a way to sign out', function () {
    useCustomerPanel(fn (Panel $panel) => $panel->accountUrls(signOut: '/sign-out'));
    customerSignsIn(aCustomer());
    expect(pageOf(get('/app'))['props']['sunrice']['accountUrls']['profile'])->toBeNull();

    expect(fn () => Panel::make('other')->path('other')->guard('customer')->access(fn (): bool => true)->signIn(fn () => redirect('/'))->boot())
        ->toThrow(PanelMisconfigured::class, 'doesn\'t say how people sign out');
});

it('doesn\'t boot with an account address nothing answers', function (Closure $configure, string $message) {
    expect(fn () => useCustomerPanel($configure))->toThrow(PanelMisconfigured::class, $message);
})->with([
    'signing out misspelled' => [fn (Panel $panel) => $panel->accountUrls(signOut: '/sign-uot'), 'no route answers POST http://localhost/sign-uot, its signOut'],
    'signing out by a link' => [fn (Panel $panel) => $panel->accountUrls(signOut: '/my-account'), 'no route answers POST'],
    'an account page that is a form\'s' => [fn (Panel $panel) => $panel->accountUrls(signOut: '/sign-out', profile: '/sign-out'), 'no route answers GET http://localhost/sign-out, its profile'],
    'only the app\'s own 404 page' => [function (Panel $panel) {
        Route::fallback(fn (): string => 'not here');

        return $panel->accountUrls(signOut: '/sign-out', profile: '/acount');
    }, 'its profile'],
]);

it('knows a route by name that a package adds as the app boots', function () {
    useCustomerPanel(function (Panel $panel) {
        url('/'); // made before the route is, so Laravel hasn't its name yet
        Route::post('leave', fn (): string => 'left')->name('leave');

        return $panel->accountUrls(signOut: fn (): string => route('leave'));
    });
    expect(Panels::get('customer')->getAccountUrls()['signOut'])->toBe(url('/leave'));
});

it('knows the app\'s addresses when it\'s in a subfolder', function () {
    URL::forceRootUrl('http://localhost/shop');
    useCustomerPanel();
    expect(Panels::get('customer')->getAccountUrls()['signOut'])->toBe('http://localhost/shop/sign-out');
});

it('takes an address of another host as it is', function () {
    useCustomerPanel(fn (Panel $panel) => $panel->accountUrls(signOut: '/sign-out', profile: 'https://id.example.com/me'));
    customerSignsIn(aCustomer());
    expect(pageOf(get('/app'))['props']['sunrice']['accountUrls']['profile'])->toBe('https://id.example.com/me');
});

it('shows a bundle\'s page in place of its own, with the same data, and the frame it names', function () {
    useCustomerPanel(fn (Panel $panel) => $panel->resources(SiteResource::class)->bundle(customerBundle())
        ->layout('Customer/Layout')->replacePages(['Dashboard' => 'Customer/Home', 'Resources/Index' => 'Customer/List']));
    $customer = aCustomer();
    $site = Site::query()->create(['user_id' => $customer->id, 'name' => 'Kebun']);
    customerSignsIn($customer);

    get('/app')->assertInertia(fn (Assert $page) => $page->component('Customer/Home', false)->has('widgets')->where('sunrice.layout', 'Customer/Layout'));
    get('/app/sites')->assertInertia(fn (Assert $page) => $page->component('Customer/List', false)->where('rows.data.0.id', $site->id));
    get("/app/sites/{$site->id}/edit")->assertInertia(fn (Assert $page) => $page->component('Resources/Edit', false));
    get('/app/nothing')->assertNotFound()->assertInertia(fn (Assert $page) => $page->component('Error', false)->where('sunrice.layout', 'Customer/Layout'));
    asANewRequest();
    actingAs(adminUser(Panel::ACCESS), 'web')->get('/admin')->assertInertia(fn (Assert $page) => $page->component('Dashboard', false)->missing('sunrice.layout')->missing('sunrice.accountUrls'));
});

it('doesn\'t boot with a page that isn\'t there', function (Closure $configure, string $message) {
    expect(fn () => useCustomerPanel($configure))->toThrow(PanelMisconfigured::class, $message);
})->with([
    'a misspelled page to replace' => [fn (Panel $panel) => $panel->bundle(customerBundle())->replacePages(['Dashbord' => 'Customer/Home']), 'has no page "Dashbord" to replace. It has Dashboard, Resources/Index, Resources/Edit'],
    'a staff page' => [fn (Panel $panel) => $panel->bundle(customerBundle())->replacePages(['Users/Index' => 'Customer/Home']), 'has no page "Users/Index"'],
    'no bundle' => [fn (Panel $panel) => $panel->layout('Customer/Layout'), 'none of its bundles has pages there'],
    'a misspelled page of a bundle' => [fn (Panel $panel) => $panel->bundle(customerBundle())->replacePages(['Dashboard' => 'Customer/Hom']), 'names the page "Customer/Hom" in replacePages() for Dashboard, but the built files of its bundle "customer" don\'t'],
    'a misspelled frame' => [fn (Panel $panel) => $panel->bundle(customerBundle())->layout('Customer/Layuot'), 'names the page "Customer/Layuot" in layout()'],
]);

it('boots with a bundle whose files have the page or can\'t tell', function (array $files) {
    useCustomerPanel(fn (Panel $panel) => $panel->bundle(customerBundle($files))->layout('Customer/Layout'));
    customerSignsIn(aCustomer());
    get('/app')->assertOk();
})->with([
    'a chunk' => [['admin.js' => 'import"./chunks/main.js"', 'chunks/main.js' => 'lazyPages:{"Customer/Layout":()=>1}']],
    'names put together as it runs' => [['admin.js' => 'const p="Customer/";definePlugin({pages:{[p+"Layout"]:a}})']],
    'not built' => [[]],
]);

it('reads no files and matches no addresses on a live site\'s requests', function () {
    config(['app.debug' => false]);
    $console = new ReflectionProperty(app(), 'isRunningInConsole');
    $console->setValue(app(), false);
    useCustomerPanel(fn (Panel $panel) => $panel->bundle(customerBundle())->layout('Customer/Typo')->accountUrls(signOut: fn () => throw new LogicException('asked at boot')));
    $console->setValue(app(), true);
    expect(Panels::get('customer')->getLayout())->toBe('Customer/Typo');
});

it('keeps these methods off the default panel', function (Closure $use) {
    expect(fn () => $use(Panel::make()))->toThrow(PanelMisconfigured::class, 'is for a named panel');
})->with([
    fn (Panel $panel) => $panel->logo('a.svg'), fn (Panel $panel) => $panel->theme('a.css'), fn (Panel $panel) => $panel->layout('A/B'),
    fn (Panel $panel) => $panel->replacePages([]), fn (Panel $panel) => $panel->accountUrls('/out'),
]);

it('loads a page of the other panel in full, so its look comes with it', function () {
    useCustomerPanel();
    customerSignsIn(aCustomer());
    $staffs = AdminAssets::inertiaVersion(Panels::default());

    withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $staffs])->get('/app')->assertStatus(409)->assertHeader('X-Inertia-Location', url('/app'));
});

it('doesn\'t bring staff to a customer\'s page they were asked to sign in for', function (string $asked, string $to) {
    useCustomerPanel(fn (Panel $panel) => $panel->resources(SiteResource::class));
    $staff = adminUser(Panel::ACCESS);
    $staff->forceFill(['password' => 'Secret-passw0rd!'])->save();
    session()->put('url.intended', url($asked));

    post('/admin/login', ['email' => $staff->email, 'password' => 'Secret-passw0rd!'])->assertRedirect($to);
})->with([['/app/sites', '/admin'], ['/admin/account', '/admin/account']]);

it('says on the activity page from which panel a line came, only when there is a named one', function () {
    $staff = fn (Panel $panel): Panel => $panel->resources(NoteResource::class);
    useCustomerPanel(fn (Panel $panel) => $panel->resources(SiteResource::class), staff: $staff);
    SiteResource::$refused = ['create'];
    $customer = aCustomer();
    $site = Site::query()->create(['user_id' => $customer->id, 'name' => 'Kebun']);
    customerSignsIn($customer);
    put("/app/sites/{$site->id}", ['name' => 'Kebun Studio']);
    get('/app/sites/create')->assertForbidden();
    asANewRequest();
    $reader = adminUser(Panel::ACCESS, 'sunrice.activity.view');
    $panels = fn () => collect(pageOf(actingAs($reader, 'web')->get('/admin/activity')->assertOk())['props']['rows']['data']);

    expect($panels()->mapWithKeys(fn (array $row): array => [$row['action'] => $row['panel']])->all())->toMatchArray(['updated' => 'Customer panel', 'page refused' => 'Customer panel']);
    app()->setLocale('id');
    expect(__(':name panel', ['name' => 'X']))->toBe('Panel X');
    app()->setLocale('en');

    // The provider is taken out: one panel again.
    app()->forgetInstance(Panels::class);
    app(Panels::class);
    expect($panels()->filter(fn (array $row): bool => array_key_exists('panel', $row))->all())->toBe([]);
});
