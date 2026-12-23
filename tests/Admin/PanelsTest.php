<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Sunrice\Admin\Exceptions\PanelMisconfigured;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Panels;
use Sunrice\Admin\Users\Impersonation;
use Sunrice\Tests\Admin\Fixtures\TestPanelProvider;
use Sunrice\Tests\OnePanel\SeenPanels;

use function Pest\Laravel\get;

/** Notes the panel it's made with, as the panel's own middleware and controllers keep theirs. */
final class PanelSeeingMiddleware
{
    public function __construct(private Panel $panel) {}

    public function handle(Request $request, Closure $next): mixed
    {
        SeenPanels::$seen['middleware'] = $this->panel;

        return $next($request);
    }
}

/** Has middleware of its own, so Laravel makes it before any middleware runs. */
final class PanelSeeingController extends Controller
{
    public function __construct(private Panel $panel)
    {
        $this->middleware(PanelSeeingMiddleware::class);
    }

    public function __invoke(): void
    {
        SeenPanels::$seen['controller'] = $this->panel;
        SeenPanels::see('request');
    }
}

/** What a provider of a second panel does; apps can't have one yet. */
final class CustomerPanelTestProvider extends ServiceProvider
{
    public function boot(): void
    {
        Panels::add(Panel::make('customer')->path('app')->guard('customer'));
        Route::group([Panels::ROUTE => 'customer', 'middleware' => 'web', 'prefix' => 'app'], function (): void {
            Route::get('see', PanelSeeingController::class);
            Route::get('job', function (): void {
                dispatch(static function (): void {
                    SeenPanels::see('job');
                    dispatch(static fn () => SeenPanels::see('job in the job'));
                    SeenPanels::see('job after it');
                });
                SeenPanels::see('request');
            });
            Route::get('failing-job', function (): void {
                try {
                    dispatch(static function (): void {
                        SeenPanels::see('job');
                        throw new RuntimeException('It failed.');
                    });
                } catch (RuntimeException) {
                    SeenPanels::see('request');
                }
            });
        });
    }
}

/** Both providers as Laravel starts an app: every one registered, then every one booted. */
function useTwoPanels(string ...$providers): void
{
    TestPanelProvider::$configure = null;
    $providers = array_map(fn (string $class) => new $class(app()), $providers ?: [TestPanelProvider::class, CustomerPanelTestProvider::class]);
    array_map(fn (ServiceProvider $provider) => $provider->register(), $providers);
    array_map(fn (ServiceProvider $provider) => $provider->boot(), $providers);
    Route::middleware('web')->get('admin/see', PanelSeeingController::class);
    Route::middleware('web')->get('see', PanelSeeingController::class);
}

/** A page rendered inside a request, the way the CMS's cache preload and page tool do it. */
function requestInside(string $path): void
{
    $outer = request();
    app(Kernel::class)->handle(Request::create($path));
    app()->instance('request', $outer);
}

/** @return array<string, string> where => the id of the panel there */
function seenPanels(): array
{
    return array_map(fn (Panel $panel): string => $panel->getId(), SeenPanels::$seen);
}

/** Opens a page and says which panel its middleware, its controller and it itself had. */
function panelsOn(string $path): array
{
    SeenPanels::$seen = [];
    get($path)->assertOk();

    return array_values(seenPanels());
}

beforeEach(function () {
    SeenPanels::$seen = [];
});

it('gives each request the panel of its route, whichever provider is first, with cached routes too', function (array $providers, bool $cached) {
    useTwoPanels(...$providers);
    if ($cached) {
        cacheRoutes();
    }
    $admin = app(Panel::class);

    expect(panelsOn('/app/see'))->toBe(['customer', 'customer', 'customer'])
        ->and(SeenPanels::$seen['request'])->toBe(Panels::get('customer'))
        ->and(panelsOn('/admin/see'))->toBe(['admin', 'admin', 'admin'])
        ->and(SeenPanels::$seen['request'])->toBe($admin)
        ->and(panelsOn('/app/see'))->toBe(['customer', 'customer', 'customer'])
        ->and(panelsOn('/see'))->toBe(['admin', 'admin', 'admin']);

    get('/app/see');
    get('/no/such/page')->assertNotFound();
    expect(app(Panel::class))->toBe($admin);
})->with([
    'default first' => [[TestPanelProvider::class, CustomerPanelTestProvider::class]],
    'default last' => [[CustomerPanelTestProvider::class, TestPanelProvider::class]],
])->with(['routes' => false, 'cached routes' => true]);

it('makes the default panel once, before the other one, so what waits for it is done', function () {
    $made = [];
    app()->afterResolving(Panel::class, function (Panel $panel) use (&$made): void {
        $made[] = $panel->getId();
    });
    useTwoPanels(CustomerPanelTestProvider::class, TestPanelProvider::class);
    panelsOn('/app/see');
    panelsOn('/admin/see');

    expect($made)->toBe(['admin']);
});

it('runs a job inside a request on the default panel, and gives the request its panel back', function () {
    useTwoPanels();

    get('/app/job')->assertOk();
    expect(seenPanels())->toBe(['job' => 'admin', 'job in the job' => 'admin', 'job after it' => 'admin', 'request' => 'customer']);

    SeenPanels::$seen = [];
    get('/app/failing-job')->assertOk();
    expect(seenPanels())->toBe(['job' => 'admin', 'request' => 'customer']);
});

it('runs a worker\'s job on the default panel, right after another panel\'s request', function () {
    useTwoPanels();
    config(['queue.default' => 'database']);

    get('/app/job')->assertOk();
    expect(seenPanels())->toBe(['request' => 'customer']);
    Artisan::call('queue:work', ['--once' => true]);

    expect(seenPanels())->toBe(['request' => 'customer', 'job' => 'admin', 'job after it' => 'admin']);
});

it('puts the panel back after a request made inside another one, a job or run()', function () {
    useTwoPanels();
    Route::group([Panels::ROUTE => 'customer'], fn () => Route::get('app/inner', function (): void {
        requestInside('/admin/see');
        SeenPanels::see('request in run()');
    }));
    Route::group([Panels::ROUTE => 'customer'], fn () => Route::get('app/outer', function (): void {
        requestInside('/admin/see');
        SeenPanels::see('after a page');
        dispatch(static function (): void {
            requestInside('/app/see');
            SeenPanels::see('job');
        });
        Panels::run('admin', function (): void {
            requestInside('/app/inner');
            SeenPanels::see('run');
        });
        SeenPanels::see('request at the end');
    }));

    get('/app/outer')->assertOk();
    expect(array_diff_key(seenPanels(), ['middleware' => 1, 'controller' => 1, 'request' => 1]))
        ->toBe(['after a page' => 'customer', 'job' => 'admin', 'request in run()' => 'customer', 'run' => 'admin', 'request at the end' => 'customer']);
});

it('runs a callback with another panel, also when it fails', function () {
    useTwoPanels();
    $admin = app(Panel::class);

    expect(Panels::run('customer', fn (): string => app(Panel::class)->getId().' '.Panels::run('admin', fn (): string => app(Panel::class)->getId()).' '.app(Panel::class)->getId()))->toBe('customer admin customer')
        ->and(app(Panel::class))->toBe($admin)
        ->and(fn () => Panels::run('customer', fn () => throw new RuntimeException('It failed.')))->toThrow(RuntimeException::class, 'It failed.')
        ->and(app(Panel::class))->toBe($admin)
        ->and(fn () => Panels::run('nobody', fn () => null))->toThrow(PanelMisconfigured::class, 'There is no panel "nobody".');
});

it('switches in the copy of the app that Octane gives each request, not in the app it copies', function () {
    useTwoPanels();
    $app = app();
    $route = Route::getRoutes()->match(Request::create('/app/see'));
    Container::setInstance($copy = clone $app);
    try {
        event(new RouteMatched($route, Request::create('/app/see')));
    } finally {
        Container::setInstance($app);
    }

    expect($copy->make(Panel::class)->getId())->toBe('customer')
        ->and($app->make(Panel::class)->getId())->toBe('admin');
});

it('keeps impersonation on the default panel, also on another panel\'s page', function () {
    useTwoPanels();
    Route::group([Panels::ROUTE => 'customer'], fn () => Route::get('app/guard', fn (): string => app(Impersonation::class)->guard()->getName()));

    // The customer panel's guard isn't even defined here.
    get('/app/guard')->assertOk()->assertSee(auth('web')->getName());
});

it('refuses a route that names no panel of the app, or two', function (string|array $id, int $status) {
    useTwoPanels();
    Route::group([Panels::ROUTE => $id], fn () => Route::get('app/odd', fn () => SeenPanels::see('request')));

    get('/app/odd')->assertStatus($status);
    expect(SeenPanels::$seen)->toBe([]);
})->with(['unknown' => ['nobody', 404], 'two' => [['admin', 'customer'], 500]]);

it('refuses a second panel with the same id, and one without a default panel', function () {
    expect(fn () => Panels::add(Panel::make('customer')))->toThrow(PanelMisconfigured::class, 'needs the app\'s default panel');

    useTwoPanels();
    expect(fn () => Panels::add(Panel::make('customer')))->toThrow(PanelMisconfigured::class, 'Two panels have the id "customer".')
        ->and(fn () => Panels::add(Panel::make()))->toThrow(PanelMisconfigured::class, 'Two panels have the id "admin".')
        ->and(fn () => Panel::make('Customer panel'))->toThrow(PanelMisconfigured::class);
});

it('sets nothing up in an app with one panel, where its own can still be named', function () {
    $panel = usePanel();
    Route::get('see', fn () => Panels::run('admin', fn () => SeenPanels::see('run')));

    get('/see')->assertOk();
    expect(app()->bound(Panels::class))->toBeFalse()
        ->and(SeenPanels::$seen['run'])->toBe($panel)
        ->and(Panels::get('admin'))->toBe($panel)
        ->and($panel->getId())->toBe('admin');
});
