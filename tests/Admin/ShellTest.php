<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Events\VendorTagPublished;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Sunrice\Admin\Assets\PluginBundle;
use Sunrice\Admin\Assets\Precompress;
use Sunrice\Admin\Exceptions\PanelMisconfigured;
use Sunrice\Admin\Http\Middleware\Authenticate;
use Sunrice\Admin\Http\Middleware\EnsureCanAccessPanel;
use Sunrice\Admin\Navigation\NavigationItem;
use Sunrice\Admin\Panel;
use Sunrice\Admin\PanelRoutes;
use Sunrice\Admin\Settings\BrandingSettings;
use Workbench\App\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;

/** A signed-in user; `$admin` users may open the panel. */
function signIn(bool $admin = true): User
{
    $user = $admin ? adminUser(Panel::ACCESS) : adminUser();
    actingAs($user);

    return $user;
}

it('turns away guests and users who may not open the panel', function () {
    usePanel();

    get('/admin')->assertRedirect('/admin/login');
    getJson('/admin')->assertUnauthorized();

    signIn(admin: false);
    get('/admin')->assertForbidden();
});

it('shows the dashboard with the shell\'s page data', function () {
    usePanel(fn (Panel $panel) => $panel->path('backend')->brand('Acme')->navigation(
        NavigationItem::make('reports')->label('Reports')->url('reports')->group('Tools'),
    )->share('shop', fn () => ['currency' => 'IDR']));
    signIn();

    get('/backend')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Dashboard', shouldExist: false)
        ->where('sunrice.brand', 'Acme')
        ->where('sunrice.path', '/backend')
        ->where('sunrice.bundles', [])
        ->where('auth.user.name', 'Rina')
        ->where('navigation.0.group', 'Tools')
        ->where('navigation.0.items.0.key', 'reports')
        ->where('shop.currency', 'IDR'));
});

it('shows the brand\'s first letter where there is no logo', function () {
    usePanel(fn (Panel $panel) => $panel->brand('élan'));
    signIn();

    get('/admin')->assertInertia(fn (Assert $page) => $page
        ->where('sunrice.branding.name', 'élan')
        ->where('sunrice.branding.logo', null)
        ->where('sunrice.branding.lettermark', 'É'));

    // A logo id whose file is gone (or isn't an image) falls back too.
    app(BrandingSettings::class)->fill(['logo' => 12345, 'name' => ' '])->save();
    get('/admin')->assertInertia(fn (Assert $page) => $page
        ->where('sunrice.branding.name', 'élan')
        ->where('sunrice.branding.logo', null)
        ->where('sunrice.branding.lettermark', 'É'));
});

it('puts plugin routes behind sign-in, under the panel path and names', function () {
    usePanel(fn (Panel $panel) => $panel->routes(function () {
        Route::get('shop/orders', fn () => 'orders')->name('shop.orders.index');
    }));

    expect(route('sunrice.admin.shop.orders.index', absolute: false))->toBe('/admin/shop/orders');
    get('/admin/shop/orders')->assertRedirect('/admin/login');

    signIn();
    get('/admin/shop/orders')->assertOk()->assertSee('orders');
});

it('lists plugin bundles for the frontend to load on demand', function () {
    usePanel(fn (Panel $panel) => $panel->bundle(PluginBundle::make('shop')->module('/vendor/shop/admin.js')->style('/vendor/shop/admin.css')->pages('Shop/')));
    signIn();

    get('/admin')->assertInertia(fn (Assert $page) => $page->where('sunrice.bundles', [
        ['id' => 'shop', 'module' => '/vendor/shop/admin.js', 'styles' => ['/vendor/shop/admin.css'], 'pages' => ['Shop/'], 'extends' => []],
    ]));
});

it('shares command palette searches on every page, with their URLs', function () {
    usePanel(fn (Panel $panel) => $panel
        ->routes(fn () => Route::get('shop/search', fn () => ['items' => []])->name('shop.search'))
        ->commandSearch('shop.orders', fn () => route('sunrice.admin.shop.search'), minLength: 3));
    signIn();

    get('/admin')->assertInertia(fn (Assert $page) => $page->where('sunrice.commandSearches', [
        ['id' => 'shop.orders', 'url' => url('/admin/shop/search'), 'minLength' => 3],
        ['id' => 'sunrice.settings', 'url' => route('sunrice.admin.settings.search'), 'minLength' => 2],
    ]));
    get('/admin/media')->assertInertia(fn (Assert $page) => $page->where('sunrice.commandSearches.0.id', 'shop.orders'));
});

it('shares a command palette search only with those it is for', function () {
    usePanel(fn (Panel $panel) => $panel
        ->routes(fn () => Route::get('shop/search', fn () => ['items' => []])->name('shop.search'))
        ->commandSearch('shop.orders', fn () => route('sunrice.admin.shop.search'), visible: fn (Authorizable $user): bool => $user->can('shop.orders.view'))
        ->commandSearch('shop.help', fn () => route('sunrice.admin.shop.search')));

    // Without the permission: the other search only, so their palette never asks the one it would be refused.
    actingAs(adminUser(Panel::ACCESS));
    get('/admin')->assertInertia(fn (Assert $page) => $page->where('sunrice.commandSearches', [
        ['id' => 'shop.help', 'url' => url('/admin/shop/search'), 'minLength' => 2],
    ]));

    actingAs(adminUser(Panel::ACCESS, 'shop.orders.view'));
    get('/admin/media')->assertInertia(fn (Assert $page) => $page->where('sunrice.commandSearches', [
        ['id' => 'shop.orders', 'url' => url('/admin/shop/search'), 'minLength' => 2],
        ['id' => 'shop.help', 'url' => url('/admin/shop/search'), 'minLength' => 2],
    ]));

    // Asked of no one, the panel gives every search: what a page for a user starts from.
    expect(array_column(app(Panel::class)->getCommandSearches(), 'id'))->toBe(['shop.orders', 'shop.help']);
});

it('refuses two command searches with the same id', function () {
    expect(fn () => Panel::make()->commandSearch('a', fn () => '/a')->commandSearch('a', fn () => '/b'))
        ->toThrow(PanelMisconfigured::class, 'Two command searches have the id "a"');
});

it('guards every panel route but the login pages', function () {
    usePanel(fn (Panel $panel) => $panel->routes(fn () => Route::get('anything', fn () => 'x')->name('anything')));

    $unguarded = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'sunrice.admin.'))
        ->reject(fn ($route) => in_array($route->getName(), PanelRoutes::PUBLIC_ROUTES, true))
        ->reject(fn ($route) => in_array(Authenticate::class, $route->gatherMiddleware(), true)
            && in_array(EnsureCanAccessPanel::class, $route->gatherMiddleware(), true))
        ->map(fn ($route) => $route->getName())
        ->values()->all();

    expect($unguarded)->toBe([]);
});

it('tells you when the assets are not published, and publishes them', function () {
    $public = sys_get_temp_dir().'/sunrice-public-'.uniqid();
    mkdir($public);
    app()->usePublicPath($public);
    usePanel();
    signIn();

    get('/admin')->assertOk()->assertSee('php artisan sunrice:assets');

    artisan('sunrice:assets')->assertSuccessful();
    expect(file_exists($public.'/vendor/sunrice-admin/manifest.json'))->toBeTrue();
    get('/admin')->assertOk()
        ->assertDontSee('php artisan sunrice:assets')
        ->assertSee('/vendor/sunrice-admin/assets/app-', false);

    (new Filesystem)->deleteDirectory($public);
});

it('writes compressed copies of the published scripts and stylesheets, the panel\'s and the plugin bundles\'', function () {
    $public = sys_get_temp_dir().'/sunrice-public-'.uniqid();
    $dist = sys_get_temp_dir().'/sunrice-dist-'.uniqid();
    mkdir($public);
    mkdir($dist);
    file_put_contents($dist.'/admin.js', str_repeat('console.log("shop");', 50));
    file_put_contents($dist.'/admin.json', '{}');
    // A bundle that splits keeps its chunks in a folder.
    mkdir($dist.'/chunks');
    file_put_contents($dist.'/chunks/Orders-abc123.js', str_repeat('console.log("orders");', 50));
    app()->usePublicPath($public);
    usePanel(fn (Panel $panel) => $panel->bundle(PluginBundle::make('shop')->module('/vendor/shop/admin.js')->pages('Shop/')->publishedFrom($dist, $public.'/vendor/shop')));

    artisan('sunrice:assets')->assertSuccessful();
    $script = glob($public.'/vendor/sunrice-admin/assets/app-*.js')[0];
    $style = glob($public.'/vendor/sunrice-admin/assets/app-*.css')[0];
    expect(gzdecode((string) file_get_contents($script.'.gz')))->toBe(file_get_contents($script))
        ->and(is_file($style.'.gz'))->toBeTrue()
        ->and(is_file($public.'/vendor/sunrice-admin/manifest.json.gz'))->toBeFalse();
    if (function_exists('brotli_uncompress')) {
        expect(brotli_uncompress((string) file_get_contents($script.'.br')))->toBe(file_get_contents($script));
    }

    // A plugin bundle's, as vendor:publish copies it (and then says so).
    (new Filesystem)->copyDirectory($dist, $public.'/vendor/shop');
    event(new VendorTagPublished('laravel-assets', [$dist => $public.'/vendor/shop']));
    expect(gzdecode((string) file_get_contents($public.'/vendor/shop/admin.js.gz')))->toBe(file_get_contents($dist.'/admin.js'))
        ->and(gzdecode((string) file_get_contents($public.'/vendor/shop/chunks/Orders-abc123.js.gz')))->toBe(file_get_contents($dist.'/chunks/Orders-abc123.js'))
        ->and(is_file($public.'/vendor/shop/admin.json.gz'))->toBeFalse();

    // A copy newer than its file is kept.
    file_put_contents($public.'/vendor/shop/admin.js.gz', 'kept');
    touch($public.'/vendor/shop/admin.js.gz', time() + 60);
    Precompress::directory($public.'/vendor/shop');
    expect(file_get_contents($public.'/vendor/shop/admin.js.gz'))->toBe('kept');

    (new Filesystem)->deleteDirectory($public);
    (new Filesystem)->deleteDirectory($dist);
});

it('warns super admins when the published assets are older than the installed packages', function () {
    $public = sys_get_temp_dir().'/sunrice-public-'.uniqid();
    $dist = sys_get_temp_dir().'/sunrice-dist-'.uniqid();
    mkdir($public);
    mkdir($dist);
    file_put_contents($dist.'/admin.js', 'new();');
    mkdir($public.'/vendor/shop', recursive: true);
    file_put_contents($public.'/vendor/shop/admin.js', 'new();');
    app()->usePublicPath($public);
    usePanel(fn (Panel $panel) => $panel->bundle(PluginBundle::make('shop')->module('/vendor/shop/admin.js')->pages('Shop/')->named('Acme <Shop>')->publishedFrom($dist, $public.'/vendor/shop')));
    artisan('sunrice:assets')->assertSuccessful();
    $admin = adminUser(Panel::ACCESS);
    Role::findOrCreate(SyncPermissions::superAdminRole(), 'web');
    $admin->assignRole(SyncPermissions::superAdminRole());
    $warning = 'are older than the installed packages';

    actingAs($admin);
    get('/admin')->assertOk()->assertDontSee($warning);

    // An update without publishing: the panel's manifest and the plugin's build changed.
    file_put_contents($public.'/vendor/sunrice-admin/manifest.json', '{"old": true}');
    file_put_contents($dist.'/admin.js', 'newer();');
    // Named by the bundle's display name, with the commands to run as code; in the page's flow, above the shell (NEW2-front-3).
    get('/admin')->assertOk()
        ->assertSee('The admin assets of Sunrice and Acme &lt;Shop&gt; are older than the installed packages, so the panel may run old code.', false)
        ->assertSee('On the server, run <code>php artisan sunrice:assets</code>.', false)
        ->assertSee('id="sunrice-stale-assets"', false)
        ->assertSee('--sunrice-banner', false);
    expect(PluginBundle::make('shop')->displayName())->toBe('shop');
    // Only to super admins, and only on full page loads.
    actingAs(adminUser(Panel::ACCESS));
    get('/admin')->assertOk()->assertDontSee($warning);

    actingAs($admin);
    artisan('sunrice:assets')->assertSuccessful();
    copy($dist.'/admin.js', $public.'/vendor/shop/admin.js');
    get('/admin')->assertOk()->assertDontSee($warning);

    (new Filesystem)->deleteDirectory($public);
    (new Filesystem)->deleteDirectory($dist);
});

it('counts a split bundle\'s chunks when telling whether its published copy is outdated', function () {
    $dist = sys_get_temp_dir().'/sunrice-dist-'.uniqid();
    $public = sys_get_temp_dir().'/sunrice-public-'.uniqid();
    mkdir($dist.'/chunks', recursive: true);
    file_put_contents($dist.'/admin.js', "export * from './chunks/admin-abc.js';");
    file_put_contents($dist.'/chunks/admin-abc.js', 'main();');
    file_put_contents($dist.'/chunks/Orders-def.js', 'orders();');
    (new Filesystem)->copyDirectory($dist, $public);
    $bundle = PluginBundle::make('shop')->module('/vendor/shop/admin.js')->pages('Shop/')->publishedFrom($dist, $public);

    expect($bundle->outdated())->toBeFalse();

    // An update brought a new chunk, not published yet.
    file_put_contents($dist.'/chunks/Orders-ghi.js', 'orders(2);');
    expect($bundle->outdated())->toBeTrue();
    copy($dist.'/chunks/Orders-ghi.js', $public.'/chunks/Orders-ghi.js');
    expect($bundle->outdated())->toBeFalse();

    // A chunk changed in place.
    file_put_contents($public.'/chunks/Orders-def.js', 'stale();');
    expect($bundle->outdated())->toBeTrue();

    (new Filesystem)->deleteDirectory($public);
    (new Filesystem)->deleteDirectory($dist);
});

it('warns super admins when production runs with debug on or on http', function () {
    usePanel();
    $admin = adminUser(Panel::ACCESS);
    Role::findOrCreate(SyncPermissions::superAdminRole(), 'web');
    $admin->assignRole(SyncPermissions::superAdminRole());
    $debug = 'APP_DEBUG is on in production';
    $http = 'APP_URL starts with http:// in production';
    actingAs($admin);

    config(['app.env' => 'production', 'app.debug' => true, 'app.url' => 'http://acme.test']);
    get('/admin')->assertOk()->assertSee($debug)->assertSee($http);
    // Only to super admins.
    actingAs(adminUser(Panel::ACCESS));
    get('/admin')->assertOk()->assertDontSee($debug)->assertDontSee($http);

    actingAs($admin);
    config(['app.debug' => false, 'app.url' => 'https://acme.test']);
    get('/admin')->assertOk()->assertDontSee($debug)->assertDontSee($http);
    // Elsewhere than production, debug and http are fine.
    config(['app.env' => 'local', 'app.debug' => true, 'app.url' => 'http://localhost']);
    get('/admin')->assertOk()->assertDontSee($debug)->assertDontSee($http);
});

it('loads the panel font, or the one configured instead', function () {
    usePanel();

    // Instrument Sans is built into the panel's CSS: no font service by default.
    get('/admin/login')->assertOk()
        ->assertDontSee('fonts.bunny.net')
        ->assertDontSee('rel="preconnect"', false)
        ->assertDontSee('--sunrice-font');
    expect(file_get_contents(dirname(__DIR__, 2).'/packages/admin/resources/css/admin.css'))->toContain('@font-face')->toContain('../fonts/instrument-sans-latin.woff2');

    config(['sunrice-admin.font' => ['stylesheet' => 'https://fonts.bunny.net/css?family=instrument-sans:400,500,600&display=swap', 'family' => null]]);
    get('/admin/login')->assertOk()
        ->assertSee('<link rel="preconnect" href="https://fonts.bunny.net" crossorigin>', false)
        ->assertSee('https://fonts.bunny.net/css?family=instrument-sans:400,500,600&amp;display=swap', false);

    config(['sunrice-admin.font' => ['stylesheet' => null, 'family' => 'Instrument "Sans"']]);
    get('/admin/login')->assertOk()
        ->assertDontSee('fonts.bunny.net')
        ->assertSee('html:root{--sunrice-font:"Instrument Sans";}', false);
});

it('gives each flash message an id, so the same text twice shows twice', function () {
    usePanel();
    signIn();

    get('/admin')->assertInertia(fn (Assert $page) => $page->where('flash', ['id' => null, 'success' => null, 'error' => null, 'action' => null]));

    $ids = [];
    foreach ([1, 2] as $_) {
        session()->flash('success', 'Saved.');
        get('/admin')->assertInertia(function (Assert $page) use (&$ids) {
            $page->where('flash.success', 'Saved.')->where('flash.error', null);
            $ids[] = $page->toArray()['props']['flash']['id'];
        });
    }
    expect($ids[0])->toBeString()->not->toBe($ids[1]);
});

it('gives a success toast the button flashed with it, as an Undo', function () {
    usePanel();
    signIn();

    session()->flash('success', 'Moved to the trash.');
    session()->flash('success_action', ['label' => 'Undo', 'url' => url('/admin/things/1/restore'), 'data' => ['ids' => [1]]]);
    get('/admin')->assertInertia(fn (Assert $page) => $page->where('flash.action', [
        'label' => 'Undo', 'url' => url('/admin/things/1/restore'), 'method' => 'post', 'data' => ['ids' => [1]],
    ]));

    // Without a success message, or malformed, there's no button.
    session()->flush();
    session()->flash('error', 'No.');
    session()->flash('success_action', ['label' => 'Undo', 'url' => '/x']);
    get('/admin')->assertInertia(fn (Assert $page) => $page->where('flash.action', null));
    session()->flush();
    session()->flash('success', 'Done.');
    session()->flash('success_action', ['label' => 'Undo']);
    get('/admin')->assertInertia(fn (Assert $page) => $page->where('flash.action', null));
});

it('publishes only its own files: another package\'s files beside them stay, builds it dropped go, nothing half-written', function () {
    $public = sys_get_temp_dir().'/sunrice-public-'.uniqid();
    $dist = sys_get_temp_dir().'/sunrice-dist-'.uniqid();
    mkdir($dist.'/chunks', 0777, true);
    file_put_contents($dist.'/admin.js', 'one();');
    file_put_contents($dist.'/chunks/Orders-aaa.js', 'orders();');
    // Another package published its storefront theme into the same vendor folder (Sunrice Commerce: theme/).
    mkdir($public.'/vendor/shop/theme', 0777, true);
    file_put_contents($public.'/vendor/shop/theme/shop.css', 'body{}');
    file_put_contents($public.'/vendor/shop/theme/shop.css.gz', 'old-gz');
    file_put_contents($public.'/vendor/shop/robots-note.txt', 'mine');
    app()->usePublicPath($public);
    usePanel(fn (Panel $panel) => $panel->bundle(PluginBundle::make('shop')->module('/vendor/shop/admin.js')->pages('Shop/')->publishedFrom($dist, $public.'/vendor/shop')));

    artisan('sunrice:assets')->assertSuccessful();
    expect(file_get_contents($public.'/vendor/shop/admin.js'))->toBe('one();')
        ->and(is_file($public.'/vendor/shop/chunks/Orders-aaa.js'))->toBeTrue()
        ->and(file_get_contents($public.'/vendor/shop/theme/shop.css'))->toBe('body{}')
        ->and(file_get_contents($public.'/vendor/shop/theme/shop.css.gz'))->toBe('old-gz')
        ->and(file_get_contents($public.'/vendor/shop/robots-note.txt'))->toBe('mine');

    // The next build renames its chunk: the old one (and its compressed copy) goes, the other package's files stay.
    unlink($dist.'/chunks/Orders-aaa.js');
    file_put_contents($dist.'/chunks/Orders-bbb.js', 'orders2();');
    file_put_contents($dist.'/admin.js', 'two();');
    artisan('sunrice:assets')->assertSuccessful();
    $left = array_map(fn (SplFileInfo $f) => $f->getRelativePathname(), (new Filesystem)->allFiles($public.'/vendor/shop', true));
    sort($left);
    expect(file_get_contents($public.'/vendor/shop/admin.js'))->toBe('two();')
        ->and(is_file($public.'/vendor/shop/chunks/Orders-aaa.js'))->toBeFalse()
        ->and(is_file($public.'/vendor/shop/chunks/Orders-aaa.js.gz'))->toBeFalse()
        ->and(is_file($public.'/vendor/shop/chunks/Orders-bbb.js'))->toBeTrue()
        ->and(file_get_contents($public.'/vendor/shop/theme/shop.css'))->toBe('body{}')
        ->and(file_get_contents($public.'/vendor/shop/robots-note.txt'))->toBe('mine')
        // No temporary files left behind (each file is written beside its place, then renamed over it).
        ->and(array_values(array_filter($left, fn (string $f) => str_ends_with($f, '.tmp'))))->toBe([]);

    (new Filesystem)->deleteDirectory($public);
    (new Filesystem)->deleteDirectory($dist);
});
