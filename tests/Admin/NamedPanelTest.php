<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Sunrice\Admin\Activity\Activity;
use Sunrice\Admin\Activity\ActivityLog;
use Sunrice\Admin\Assets\AdminAssets;
use Sunrice\Admin\Assets\PluginBundle;
use Sunrice\Admin\BasePlugin;
use Sunrice\Admin\Exceptions\PanelMisconfigured;
use Sunrice\Admin\Mail\SecurityAlert;
use Sunrice\Admin\Navigation\NavigationItem;
use Sunrice\Admin\Panel;
use Sunrice\Admin\PanelProvider;
use Sunrice\Admin\Panels;
use Sunrice\Admin\Permissions\Permission;
use Sunrice\Admin\Preferences\Preferences;
use Sunrice\Admin\Security\AccountGuard;
use Sunrice\Admin\Support\PanelLocale;
use Sunrice\Admin\Users\Impersonation;
use Sunrice\Admin\Users\RoleResource;
use Sunrice\Admin\Users\UserResource;
use Sunrice\Tests\Admin\Fixtures\CustomerPanelProvider;
use Sunrice\Tests\Admin\Fixtures\Note;
use Sunrice\Tests\Admin\Fixtures\NoteResource;
use Sunrice\Tests\Admin\Fixtures\ShopReadTool;
use Sunrice\Tests\Admin\Fixtures\ShopSettings;
use Sunrice\Tests\Admin\Fixtures\TestPanelProvider;
use Sunrice\Tests\OnePanel\SeenPanels;
use Workbench\App\Models\User;

use function Illuminate\Support\defer;
use function Pest\Laravel\call;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\post;
use function Pest\Laravel\withHeaders;

/*
 * A named panel for an app's customers beside the staff's: what it has,
 * who gets in, and that nothing leads from it to the staff's. Real
 * sign-ins (customerSignsIn()), and each request finds out who it is again.
 */

/** Refuses every request, before the app looks for its route. */
final class ClosedForEveryone
{
    public function handle(): never
    {
        abort(403);
    }
}

/** The staff's panel and the customers', as an app has them: every provider registered, then every one booted. */
function useCustomerPanel(?Closure $configure = null, string $id = 'customer', bool $first = false, ?Closure $staff = null): void
{
    config(['auth.guards.customer' => ['driver' => 'session', 'provider' => 'users']]);
    TestPanelProvider::$configure = $staff;
    CustomerPanelProvider::$configure = $configure === null ? null : fn (Panel $panel): Panel => $configure(CustomerPanelProvider::complete($panel)) ?? $panel;
    bootProviders(...($first ? [CustomerPanelProvider::as($id), new TestPanelProvider(app())] : [new TestPanelProvider(app()), CustomerPanelProvider::as($id)]));
    // The app's own pages.
    Route::middleware('web')->group(function (): void {
        Route::get('sign-in', fn (): string => 'sign in here');
        Route::get('signs-in/{user}', function (string $user) {
            Auth::guard('customer')->loginUsingId($user);

            return redirect()->intended('/home');
        });
    });
}

function bootProviders(PanelProvider ...$providers): void
{
    array_map(fn ($provider) => $provider->register(), $providers);
    array_map(fn ($provider) => $provider->boot(), $providers);
    app('router')->getRoutes()->refreshNameLookups();
}

function aCustomer(string $name = 'Budi', bool $verified = true): User
{
    $user = User::query()->create(['name' => $name, 'email' => strtolower($name).'@example.com', 'password' => 'Secret-passw0rd!']);
    $user->forceFill(['email_verified_at' => $verified ? now() : null])->save();

    return $user;
}

/** Signs in on the app's own page; what comes after is another request. */
function customerSignsIn(User $user): TestResponse
{
    $response = get("/signs-in/{$user->id}");
    asANewRequest();

    return $response;
}

function asANewRequest(): void
{
    Auth::forgetGuards();
    Auth::setDefaultDriver('web');
    Cookie::flushQueuedCookies();
    app()->forgetScopedInstances();
}

/** Something done to an account by someone else, whose session isn't this one. */
function fromAnotherBrowser(Closure $do): void
{
    $session = session()->all();
    session()->flush();
    asANewRequest();
    Panels::run('admin', $do);
    session()->flush();
    session()->put($session);
    asANewRequest();
}

/** @return list<RoutingRoute> */
function staffRoutes(): array
{
    return array_values(array_filter(Route::getRoutes()->getRoutes(), fn (RoutingRoute $route): bool => str_starts_with((string) $route->getName(), 'sunrice.admin.') || str_starts_with((string) $route->getName(), 'sunrice.ai.')));
}

/** An address of the route, with something for each parameter. */
function anAddressOf(RoutingRoute $route): string
{
    return '/'.trim((string) preg_replace('/\{[^}]+\}/', '1', $route->uri()), '/');
}

// What it has ------------------------------------------------------------

it('starts with a dashboard, the user\'s own preferences and a 404 page, and nothing else', function (bool $first) {
    useCustomerPanel(first: $first);
    $routes = array_filter(Route::getRoutes()->getRoutes(), fn (RoutingRoute $route): bool => $route->uri() === 'app' || str_starts_with($route->uri(), 'app/'));

    expect(array_values(array_map(fn (RoutingRoute $route): string => $route->methods()[0].' '.$route->uri().' '.$route->getName(), $routes)))->toBe([
        'GET app sunrice.customer.dashboard',
        'PUT app/language sunrice.customer.language.update',
        'GET app/preferences/{key} sunrice.customer.preferences.show',
        'PUT app/preferences/{key} sunrice.customer.preferences.update',
        'GET app/{fallbackPlaceholder} sunrice.customer.missing',
        'POST app/{fallbackPlaceholder} sunrice.customer.missing.other',
    ]);

    customerSignsIn(aCustomer());
    get('/app')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Dashboard', false)
        ->where('widgets', [])->where('notices', [])->where('navigation', [])->where('sunrice.path', '/app')
        ->where('sunrice.commandSearches', [])->where('auth.user.name', 'Budi'));
    get('/app/nothing')->assertNotFound()->assertInertia(fn (Assert $page) => $page->component('Error', false)->where('sunrice.path', '/app'));
})->with(['staff provider first' => false, 'customer provider first' => true]);

it('has the pages, menu and widgets the app gives it, apart from the staff\'s', function () {
    useCustomerPanel(fn (Panel $panel) => $panel
        ->navigation(NavigationItem::make('sites')->label('Sites')->url('sites'), NavigationItem::make('staff')->label('Staff')->url('staff')->permission(Panel::ACCESS))
        ->bundle(PluginBundle::make('portal')->module('/portal.js')->pages('Portal/'))
        ->routes(fn () => Route::get('sites', fn (): string => app(Panel::class)->getId())->name('sites')));
    customerSignsIn(aCustomer()->givePermissionTo(Spatie\Permission\Models\Permission::findOrCreate(Panel::ACCESS, 'web')));

    get('/app/sites')->assertOk()->assertSee('customer');
    expect(route('sunrice.customer.sites', [], false))->toBe('/app/sites');
    get('/app')->assertInertia(fn (Assert $page) => $page->has('navigation', 1)->has('navigation.0.items', 1)->where('navigation.0.items.0.key', 'sites')
        ->has('sunrice.bundles', 1));
    expect(Panels::default()->getBundles())->toBe([])
        ->and(array_column(Panels::bundles(), 'id'))->toBe(['portal']);
});

// Who gets in --------------------------------------------------------------

it('sends guests to the app\'s sign-in and back to the page they asked for', function () {
    useCustomerPanel(fn (Panel $panel) => $panel->routes(fn () => Route::any('sites', fn (): string => 'the sites')));

    get('/app/sites?page=2')->assertRedirect('/sign-in');
    customerSignsIn(aCustomer())->assertRedirect(url('/app/sites?page=2'));
    get('/app/sites?page=2')->assertOk()->assertSee('the sites');
});

it('answers a guest\'s Inertia visit so the browser opens the sign-in page, and JSON with 401', function () {
    useCustomerPanel();

    withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) AdminAssets::inertiaVersion(Panels::get('customer')), 'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html, application/xhtml+xml'])
        ->get('/app/preferences/x')->assertStatus(409)->assertHeader('X-Inertia-Location', url('/sign-in'));
    getJson('/app/preferences/x')->assertUnauthorized();
});

it('comes back from a form to the page it was on, and never to another site or panel', function (string $from, string $to) {
    useCustomerPanel();
    $from = str_replace('SITE', url('/'), $from);

    post('/app/language', [], ['Referer' => $from])->assertRedirect('/sign-in');
    customerSignsIn(aCustomer())->assertRedirect(url($to));
})->with([
    ['SITE/app/sites?page=2', '/app/sites?page=2'],
    ['SITE/app?x=1', '/app?x=1'],
    ['', '/app'],
    ['https://evil.example/app/sites', '/app'],
    ['SITE/admin/users', '/app'],
    ['SITE/apple', '/app'],
    ['SITE.evil.example/app', '/app'],
    ['SITE@evil.example/app', '/app'],
    ['//evil.example/app', '/app'],
    ['javascript:alert(1)', '/app'],
]);

it('refuses who access() refuses, and shows them no menu', function () {
    useCustomerPanel(fn (Panel $panel) => $panel->navigation(NavigationItem::make('sites')->label('Sites')->url('sites')));
    customerSignsIn(aCustomer(verified: false));

    get('/app')->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('Error', false)->where('navigation', []));
    get('/app/anything')->assertForbidden();
});

it('takes only true from access()', function () {
    useCustomerPanel(fn (Panel $panel) => $panel->access(fn (User $user): string => 'yes'));
    customerSignsIn(aCustomer());

    get('/app')->assertForbidden();
});

it('lets someone who was signed out everywhere sign in again, and keeps each panel\'s sign-ins apart', function () {
    useCustomerPanel();
    app(SyncPermissions::class)->handle();
    $boss = aCustomer('Boss')->assignRole('super-admin');
    customerSignsIn($budi = aCustomer());
    post('/admin/login', ['email' => $boss->email, 'password' => 'Secret-passw0rd!'])->assertRedirect('/admin');
    $this->travel(1)->minutes();
    fromAnotherBrowser(fn () => app(AccountGuard::class)->signOutEverywhere($budi));

    // The staff sign-in in this browser stands, but doesn't make the customer's good again.
    get('/admin')->assertOk();
    asANewRequest();
    get('/app')->assertRedirect('/sign-in');
    asANewRequest();
    customerSignsIn($budi);
    get('/app')->assertOk();
});

it('keeps the session in which someone signs themselves out everywhere, whichever page they do it on', function () {
    useCustomerPanel();
    $budi = aCustomer();
    Route::middleware('web')->get('new-password', fn () => app(AccountGuard::class)->signOutEverywhere($budi));
    customerSignsIn($budi);
    $this->travel(1)->minutes();
    get('/new-password');
    asANewRequest();

    get('/app')->assertOk();
});

it('keeps only the sign-ins that still stood when someone signs themselves out everywhere', function (bool $staffEnded) {
    useCustomerPanel();
    app(SyncPermissions::class)->handle();
    $both = aCustomer()->assignRole('super-admin');
    Route::middleware('web')->get('new-password', fn () => app(AccountGuard::class)->signOutEverywhere($both));
    $signIn = [
        'staff' => function () use ($both): void {
            post('/admin/login', ['email' => $both->email, 'password' => 'Secret-passw0rd!'])->assertRedirect('/admin');
            asANewRequest();
        },
        'customer' => fn () => customerSignsIn($both),
    ];
    $signIn[$staffEnded ? 'staff' : 'customer']();
    $this->travel(1)->minutes();
    fromAnotherBrowser(fn () => app(AccountGuard::class)->signOutEverywhere($both));
    $signIn[$staffEnded ? 'customer' : 'staff']();
    $this->travel(1)->minutes();

    get('/new-password')->assertOk();
    asANewRequest();

    // The other one first: a panel that refuses someone ends the whole session.
    get($staffEnded ? '/app' : '/admin')->assertOk();
    asANewRequest();
    $staffEnded ? get('/admin')->assertRedirect('/admin/login') : get('/app')->assertRedirect('/sign-in');
})->with(['the staff\'s had ended' => true, 'the customer\'s had ended' => false]);

it('doesn\'t bring a locked account\'s sign-in back when it\'s unlocked', function () {
    useCustomerPanel();
    customerSignsIn($budi = aCustomer());
    Route::middleware('web')->get('lock', fn () => app(AccountGuard::class)->lock($budi));
    get('/lock')->assertOk();
    asANewRequest();
    fromAnotherBrowser(fn () => app(AccountGuard::class)->unlock($budi));

    get('/app')->assertRedirect('/sign-in');
});

it('signs a locked account out to the app\'s sign-in, and one that was signed out everywhere', function (string $how) {
    useCustomerPanel();
    customerSignsIn($user = aCustomer());
    get('/app')->assertOk();
    $this->travel(1)->minutes();
    fromAnotherBrowser(fn () => app(AccountGuard::class)->{$how}($user));

    get('/app')->assertRedirect('/sign-in');
    expect(Auth::guard('customer')->guest())->toBeTrue();
    getJson('/app/preferences/x')->assertUnauthorized();
})->with(['lock', 'signOutEverywhere']);

// From it to the staff's -----------------------------------------------------

it('has none of the staff\'s addresses, also for a super admin signed in as a customer', function () {
    useCustomerPanel();
    app(SyncPermissions::class)->handle();
    customerSignsIn(aCustomer()->assignRole('super-admin'));
    $own = ['/app', '/app/language', '/app/preferences/1'];
    $tried = 0;

    foreach (staffRoutes() as $route) {
        $address = (string) preg_replace('#^/admin(?=/|$)#', '/app', anAddressOf($route));
        if (str_starts_with($address, '/app') && ! in_array($address, $own, true)) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                asANewRequest();
                expect([$method, $address, call($method, $address)->getStatusCode()])->toBe([$method, $address, 404]);
                $tried++;
            }
        }
    }
    expect($tried)->toBeGreaterThan(70);
});

it('keeps every staff page shut to someone signed in as a customer, also a super admin', function () {
    useCustomerPanel();
    app(SyncPermissions::class)->handle();
    customerSignsIn(aCustomer()->assignRole('super-admin'));
    get('/app')->assertOk();
    $open = ['sunrice.admin.branding.icon', 'sunrice.admin.login', 'sunrice.admin.password.request', 'sunrice.admin.password.reset'];
    $elsewhere = ['sunrice.admin.kept-edits.show' => [404, null]]; // the record is looked for first, and there is none
    $tried = 0;

    foreach (staffRoutes() as $route) {
        if (! in_array('GET', $route->methods(), true) || in_array($route->getName(), $open, true)) {
            continue;
        }
        asANewRequest();
        $response = get(anAddressOf($route));
        expect([$route->uri(), $response->getStatusCode(), $response->headers->get('Location')])->toBe([$route->uri(), ...($elsewhere[$route->getName()] ?? [302, route('sunrice.admin.login')])]);
        $tried++;
    }
    expect($tried)->toBeGreaterThan(30);
    asANewRequest();
    post('/admin/users')->assertRedirect(route('sunrice.admin.login'));
    post('/mcp')->assertUnauthorized();
});

it('isn\'t led to the staff\'s by the address, the request or a page inside it', function () {
    useCustomerPanel(fn (Panel $panel) => $panel->routes(function (): void {
        Route::get('inside', function (): string {
            $outer = request();
            $response = app(Kernel::class)->handle(Request::create('/admin/users', cookies: $outer->cookies->all()));
            app()->instance('request', $outer);

            return $response->getStatusCode().' '.$response->headers->get('Location').' '.app(Panel::class)->getId();
        });
    }));
    app(SyncPermissions::class)->handle();
    customerSignsIn(aCustomer()->assignRole('super-admin'));

    foreach (['/app/../admin/users', '/app/%2e%2e/admin/users', '/app//admin/users', '/app/admin/users', '/app/%2Fadmin%2Fusers'] as $address) {
        asANewRequest();
        expect([$address, get($address)->getStatusCode()])->toBe([$address, 404]);
    }
    asANewRequest();
    get('/app?'.Panels::ROUTE.'=admin&panel=admin', ['X-Panel' => 'admin'])->assertInertia(fn (Assert $page) => $page->where('sunrice.path', '/app'));
    asANewRequest();
    get('/admin?'.Panels::ROUTE.'=customer')->assertRedirect(route('sunrice.admin.login'));
    asANewRequest();
    get('/app/inside')->assertSee('302 '.route('sunrice.admin.login').' customer');
});

it('gives a super admin no rights in it, nor anyone their staff permissions', function () {
    $can = fn (): array => array_map(fn (string $ability): bool => (bool) auth()->user()?->can($ability), [Panel::ACCESS, 'sunrice.users.view', 'reports.view', 'anything', 'own']);
    Gate::define('own', fn (): bool => true);
    Gate::define('reports.view', fn (): bool => true);
    useCustomerPanel(fn (Panel $panel) => $panel->routes(fn () => Route::get('can', $can)), staff: fn (Panel $panel): Panel => $panel
        ->permissions(Permission::make('reports.view', 'View reports', 'Reports'))->routes(fn () => Route::get('can', $can)));
    app(SyncPermissions::class)->handle();
    $boss = aCustomer('Boss')->assignRole('super-admin');
    $clerk = aCustomer('Clerk')->givePermissionTo(Panel::ACCESS, 'sunrice.users.view');

    foreach ([$boss, $clerk] as $user) {
        customerSignsIn($user);
        get('/app/can')->assertExactJson([false, false, false, false, true]);
        asANewRequest();
    }
    // The same people at work, in the same process.
    Pest\Laravel\actingAs($boss, 'web')->get('/admin/can')->assertExactJson([true, true, true, true, true]);
    Pest\Laravel\actingAs($clerk, 'web')->get('/admin/can')->assertExactJson([true, true, true, false, true]);
});

it('tells a super admin signed in as a customer nothing of the site\'s state', function () {
    config(['app.debug' => true, 'app.env' => 'production']);
    app()->detectEnvironment(fn (): string => 'production');
    useCustomerPanel();
    app(SyncPermissions::class)->handle();
    $boss = aCustomer()->assignRole('super-admin');
    Pest\Laravel\actingAs($boss, 'web')->get('/admin')->assertSee('role="alert"', false);
    asANewRequest();
    customerSignsIn($boss);

    get('/app')->assertOk()->assertDontSee('role="alert"', false);
});

it('refuses a named panel\'s route left in the route cache after its provider is gone', function (string $path, bool $another) {
    useCustomerPanel(fn (Panel $panel) => $panel->routes(fn () => Route::get('sites', fn (): string => 'the sites')));
    // What route:cache writes, read by an app without the customers' provider.
    $routes = Route::getRoutes();
    foreach ($routes as $route) {
        $route->prepareForSerialization();
    }
    $file = tempnam(sys_get_temp_dir(), 'sunrice-routes');
    file_put_contents($file, '<?php app("router")->setCompiledRoutes('.var_export($routes->compile(), true).');');
    $app = app();
    try {
        $next = $this->createApplication();
        (new TestPanelProvider($next))->register();
        if ($another) {
            config(['auth.guards.partner' => ['driver' => 'session', 'provider' => 'users']]);
            CustomerPanelProvider::$configure = fn (Panel $panel): Panel => CustomerPanelProvider::complete($panel)->path('partners')->guard('partner');
            bootProviders(CustomerPanelProvider::as('partner'));
        }
        require $file;
        $response = $next->make(Kernel::class)->handle(Request::create($path));
        $staff = $next->make(Kernel::class)->handle(Request::create('/admin'));
        expect($next->bound(Panels::class))->toBe($another);
    } finally {
        unlink($file);
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
    }

    expect($response->getStatusCode())->toBe(404)
        ->and($staff->getStatusCode())->toBe(302);
})->with(['/app', '/app/sites', '/app/anything'])->with(['no named panel left' => false, 'another one left' => true]);

// Beside it --------------------------------------------------------------

it('records what customers change with the panel\'s id', function () {
    $change = fn () => app(ActivityLog::class)->record('updated', 'site', 7, 'My site');
    useCustomerPanel(fn (Panel $panel) => $panel->routes(fn () => Route::get('change', $change)), staff: fn (Panel $panel): Panel => $panel->routes(fn () => Route::get('change', $change)));
    $user = aCustomer();
    customerSignsIn($user);
    get('/app/change');
    asANewRequest();
    Pest\Laravel\actingAs(adminUser(Panel::ACCESS), 'web')->get('/admin/change');

    expect(Activity::query()->where('subject_type', 'site')->orderBy('id')->get()->map(fn (Activity $line): array => [$line->source, $line->via, $line->user_name])->all())
        ->toBe([['admin', 'customer', 'Budi'], ['admin', null, 'Rina']]);
});

it('doesn\'t say that a customer\'s change was made by the staff member impersonating someone in the same browser', function () {
    useCustomerPanel(fn (Panel $panel) => $panel->routes(fn () => Route::get('change', fn () => app(ActivityLog::class)->record('updated', 'site', 7, 'My site'))));
    app(SyncPermissions::class)->handle();
    $boss = aCustomer('Boss')->assignRole('super-admin');
    post('/admin/login', ['email' => $boss->email, 'password' => 'Secret-passw0rd!']);
    asANewRequest();
    post('/admin/users/'.adminUser(Panel::ACCESS)->id.'/actions/impersonate');
    asANewRequest();
    customerSignsIn(aCustomer());
    get('/app/change');

    expect(session()->has(Impersonation::SESSION))->toBeTrue();
    $line = Activity::query()->where('subject_type', 'site')->sole();
    expect($line->user_name)->toBe('Budi')->and($line->properties ?? [])->not->toHaveKey('impersonator');
});

it('speaks the customer\'s language, not that of the staff member in the same browser', function () {
    useCustomerPanel();
    $rina = adminUser(Panel::ACCESS);
    $budi = aCustomer();
    app(Preferences::class)->set($rina, PanelLocale::PREFERENCE, 'en');
    app(Preferences::class)->set($budi, PanelLocale::PREFERENCE, 'id');
    Auth::guard('web')->login($rina);
    asANewRequest();
    customerSignsIn($budi);

    get('/app')->assertInertia(fn (Assert $page) => $page->where('sunrice.locale', 'id'));
    asANewRequest();
    get('/admin')->assertInertia(fn (Assert $page) => $page->where('auth.user.name', 'Rina')->where('sunrice.locale', 'en'));
});

it('alerts the staff about a customer who is kept out again and again', function () {
    Mail::fake();
    config(['sunrice-admin.security.alerts.forbidden' => 2]);
    useCustomerPanel();
    app(SyncPermissions::class)->handle();
    adminUser()->forceFill(['email' => 'boss@example.com'])->assignRole('super-admin')->save();
    customerSignsIn(aCustomer(verified: false));
    get('/app');
    get('/app');

    Mail::assertQueued(SecurityAlert::class, fn (SecurityAlert $mail): bool => $mail->hasTo('boss@example.com'));
});

it('lets staff go on impersonating while a customer\'s page is open, and ends it there when it must', function () {
    useCustomerPanel();
    app(SyncPermissions::class)->handle();
    $boss = aCustomer('Boss')->assignRole('super-admin');
    $rina = adminUser(Panel::ACCESS);
    post('/admin/login', ['email' => $boss->email, 'password' => 'Secret-passw0rd!'])->assertRedirect('/admin');
    asANewRequest();
    post("/admin/users/{$rina->id}/actions/impersonate");
    expect(session()->has(Impersonation::SESSION))->toBeTrue();
    asANewRequest();
    customerSignsIn(aCustomer());
    get('/app')->assertOk()->assertInertia(fn (Assert $page) => $page->where('auth.user.name', 'Budi')->where('impersonation', null));
    asANewRequest();
    // It may not go on: it ends here too, and as always with nothing left in the session but the original user.
    Panels::run('admin', fn () => app(AccountGuard::class)->lock($rina));
    asANewRequest();
    get('/app')->assertRedirect(url('/app'));
    expect(session()->has(Impersonation::SESSION))->toBeFalse();
    asANewRequest();
    get('/app')->assertRedirect('/sign-in');
    asANewRequest();
    get('/admin')->assertInertia(fn (Assert $page) => $page->where('auth.user.name', 'Boss'));
});

it('is still the request\'s panel in what runs after the response, but not in its jobs', function () {
    SeenPanels::$seen = [];
    useCustomerPanel(fn (Panel $panel) => $panel->routes(fn () => Route::get('end', function (): void {
        defer(fn () => SeenPanels::see('deferred'));
        app()->terminating(fn () => SeenPanels::see('terminating'));
        dispatch(static fn () => SeenPanels::see('job'))->afterResponse();
    })));
    customerSignsIn(aCustomer());
    get('/app/end')->assertOk();
    app()->terminate();

    expect(array_map(fn (Panel $panel): string => $panel->getId(), SeenPanels::$seen))->toBe(['deferred' => 'customer', 'terminating' => 'customer', 'job' => 'admin']);
});

it('shows each panel\'s error page under its own path, also before a route is matched', function () {
    useCustomerPanel();
    app(Kernel::class)->pushMiddleware(ClosedForEveryone::class);

    get('/app/anything')->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('Error', false)->where('sunrice.path', '/app'));
    get('/admin/anything')->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('Error', false)->where('sunrice.path', '/admin'));
    get('/apple')->assertForbidden()->assertDontSee('data-page', false);
    expect(app(Panel::class)->isDefault())->toBeTrue();
});

// What isn't safe doesn't boot ----------------------------------------------

it('doesn\'t boot without a rule, a sign-in, a path and a guard of its own', function (Closure $configure, string $message) {
    config(['auth.guards.customer' => ['driver' => 'session', 'provider' => 'users'], 'auth.guards.other' => ['driver' => 'session', 'provider' => 'others'],
        'auth.providers.others' => ['driver' => 'eloquent', 'model' => Note::class]]);
    TestPanelProvider::$configure = fn (Panel $panel): Panel => $panel->path('backend/staff');
    CustomerPanelProvider::$configure = $configure;

    expect(fn () => bootProviders(CustomerPanelProvider::as('customer'), new TestPanelProvider(app())))->toThrow(PanelMisconfigured::class, $message);
})->with([
    'no access rule' => [fn (Panel $p) => $p->path('app')->guard('customer')->signIn(fn () => redirect('/')), 'who may open it'],
    'no sign-in' => [fn (Panel $p) => $p->path('app')->guard('customer')->access(fn (): bool => true), 'who may open it'],
    'no path' => [fn (Panel $p) => $p->guard('customer'), 'needs a path() of its own'],
    'the same path' => [fn (Panel $p) => CustomerPanelProvider::complete($p)->path('backend/staff'), 'needs a path() of its own'],
    'a path inside' => [fn (Panel $p) => CustomerPanelProvider::complete($p)->path('backend/staff/app'), 'needs a path() of its own'],
    'a path around' => [fn (Panel $p) => CustomerPanelProvider::complete($p)->path('backend'), 'needs a path() of its own'],
    'no guard' => [fn (Panel $p) => $p->path('app'), 'needs a guard() of its own'],
    'the staff\'s guard' => [fn (Panel $p) => CustomerPanelProvider::complete($p)->guard('web'), 'needs a guard() of its own'],
    'an unknown guard' => [fn (Panel $p) => CustomerPanelProvider::complete($p)->guard('nobody'), 'no Eloquent user model'],
    'a guard with other users' => [fn (Panel $p) => CustomerPanelProvider::complete($p)->guard('other'), 'other users'],
]);

it('boots with a path that only starts like the staff\'s', function () {
    useCustomerPanel(fn (Panel $panel) => $panel->path('administration'));

    expect(Panels::get('customer')->isBooted())->toBeTrue();
});

it('doesn\'t boot with anything of the staff\'s in it, from the app or a plugin', function (string $what, Closure $add) {
    expect(fn () => useCustomerPanel($add))->toThrow(PanelMisconfigured::class, "can't have {$what}");
})->with([
    ['permissions()', fn (Panel $p) => $p->permissions(Permission::make('sites.view', 'View sites', 'Sites'))],
    ['permissions()', fn (Panel $p) => $p->permissionsUsing(fn (): array => [])],
    ['resources()', fn (Panel $p) => $p->resources(NoteResource::class)],
    ['permissions(), settings()', fn (Panel $p) => $p->settings(ShopSettings::class)],
    ['userResource()', fn (Panel $p) => $p->userResource(UserResource::class)],
    ['roleResource()', fn (Panel $p) => $p->roleResource(RoleResource::class)],
    ['mediaLibrary()', fn (Panel $p) => $p->mediaLibrary()],
    ['aiAccess()', fn (Panel $p) => $p->aiAccess()],
    ['tools()', fn (Panel $p) => $p->tools(ShopReadTool::class)],
    ['docs()', fn (Panel $p) => $p->docs('Shop', __DIR__)],
    ['defaultRole()', fn (Panel $p) => $p->defaultRole('editor', ['*'])],
    ['permissions()', fn (Panel $p) => $p->plugin(new class extends BasePlugin
    {
        public function id(): string
        {
            return 'shop';
        }

        public function register(Panel $panel): void
        {
            $panel->permissions(Permission::make('shop.view', 'View', 'Shop'));
        }
    })],
]);

it('refuses an id that other routes are named with, whoever adds them last', function () {
    expect(fn () => useCustomerPanel(id: 'ai', staff: fn (Panel $panel): Panel => $panel->aiAccess(false)))->toThrow(PanelMisconfigured::class, 'The panel id "ai" is taken');
});

it('refuses the id of another package\'s routes', function () {
    Route::get('shop', fn (): string => 'the shop')->name('sunrice.shop.index');

    expect(fn () => useCustomerPanel(id: 'shop'))->toThrow(PanelMisconfigured::class, 'The panel id "shop" is taken');
});

it('keeps access() and signIn() off the default panel', function () {
    expect(fn () => Panel::make()->access(fn (): bool => true))->toThrow(PanelMisconfigured::class, 'is for a named panel')
        ->and(fn () => Panel::make()->signIn(fn () => redirect('/')))->toThrow(PanelMisconfigured::class, 'is for a named panel');
});
