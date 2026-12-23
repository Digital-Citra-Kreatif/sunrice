<?php

declare(strict_types=1);

namespace Sunrice\Admin;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Sunrice\Admin\Ai\PanelServer;
use Sunrice\Admin\Exceptions\PanelMisconfigured;
use Sunrice\Admin\Http\Controllers\AiAccessController;
use Sunrice\Admin\Http\Controllers\AiFileUploadController;
use Sunrice\Admin\Http\Controllers\Auth\LoginController;
use Sunrice\Admin\Http\Controllers\BrandingIconController;
use Sunrice\Admin\Http\Controllers\ImpersonationController;
use Sunrice\Admin\Http\Controllers\MissingPageController;
use Sunrice\Admin\Http\Middleware\Authenticate;
use Sunrice\Admin\Http\Middleware\AuthenticateAiToken;
use Sunrice\Admin\Http\Middleware\EnforceImpersonation;
use Sunrice\Admin\Http\Middleware\EnsureAccountActive;
use Sunrice\Admin\Http\Middleware\EnsureCanAccessPanel;
use Sunrice\Admin\Http\Middleware\EnsureRouteOfPanel;
use Sunrice\Admin\Http\Middleware\HandleInertiaRequests;
use Sunrice\Admin\Http\Middleware\KeepResourceValidationErrors;
use Sunrice\Admin\Http\Middleware\PanelSecurityHeaders;
use Sunrice\Admin\Http\Middleware\RecordRefusedPages;
use Sunrice\Admin\Http\Middleware\RedirectIfAuthenticated;
use Sunrice\Admin\Http\Middleware\RequireStrongPassword;
use Sunrice\Admin\Http\Middleware\SetPanelLocale;
use Sunrice\Admin\Resources\Http\ResourceController;
use Sunrice\Admin\Resources\RegisteredResource;

/**
 * Registers the panel's routes: the panel's own and the plugins', all
 * under the panel's path and names "sunrice.admin.*", and all behind
 * sign-in and Panel::ACCESS.
 *
 * @internal
 */
final class PanelRoutes
{
    /** @return list<string|class-string> */
    public static function middleware(Panel $panel): array
    {
        return ['web', EnforceImpersonation::class, SetPanelLocale::class, PanelSecurityHeaders::class, HandleInertiaRequests::class, RecordRefusedPages::class, ...$panel->getMiddleware()];
    }

    /** Route names reachable without Panel::ACCESS: the guest pages, logout, the way back from impersonating and the lettermark icon. */
    public const PUBLIC_ROUTES = [
        'sunrice.admin.branding.icon',
        'sunrice.admin.login', 'sunrice.admin.login.store', 'sunrice.admin.login.code', 'sunrice.admin.login.code.verify', 'sunrice.admin.login.code.resend',
        'sunrice.admin.password.request', 'sunrice.admin.password.email',
        'sunrice.admin.password.reset', 'sunrice.admin.password.update', 'sunrice.admin.logout', 'sunrice.admin.impersonation.stop',
    ];

    /** @return list<class-string> */
    public static function authenticated(): array
    {
        return [Authenticate::class, EnsureAccountActive::class, EnsureCanAccessPanel::class, RequireStrongPassword::class];
    }

    /**
     * The routes of one resource: "/admin/products" (a plugin's
     * "/admin/shop/products"), named "sunrice.admin.products.*"
     * ("sunrice.admin.shop.products.*"). Records are addressed by
     * Resource::recordKey().
     */
    private static function resource(RegisteredResource $resource): void
    {
        $key = $resource->key();
        Route::prefix($resource->path())->name($resource->routeArea().'.')->group(function () use ($key, $resource): void {
            $routes = [
                Route::get('/', [ResourceController::class, 'index'])->name('index'),
                Route::get('create', [ResourceController::class, 'create'])->name('create'),
                Route::post('/', [ResourceController::class, 'store'])->middleware(KeepResourceValidationErrors::class)->name('store'),
                Route::get('export', [ResourceController::class, 'export'])->name('export'),
                // The action ("delete", or a bulk action's key) and "ids" in the body.
                Route::post('bulk', [ResourceController::class, 'bulk'])->name('bulk'),
                // What a relation field may choose: "/admin/shop/products/options/category?q=".
                Route::get('options/{field}', [ResourceController::class, 'options'])->name('options'),
                Route::get('{record}/edit', [ResourceController::class, 'edit'])->name('edit'),
                Route::put('{record}', [ResourceController::class, 'update'])->middleware(KeepResourceValidationErrors::class)->name('update'),
                Route::delete('{record}', [ResourceController::class, 'destroy'])->name('destroy'),
                Route::post('{record}/actions/{action}', [ResourceController::class, 'action'])->name('action'),
            ];
            if ($resource->softDeletes()) {
                $routes[] = Route::post('{record}/restore', [ResourceController::class, 'restore'])->name('restore');
                $routes[] = Route::delete('{record}/force', [ResourceController::class, 'forceDelete'])->name('force-delete');
            }
            foreach ($routes as $route) {
                $route->defaults('resource', $key);
            }
        });
    }

    /**
     * A named panel's routes: its dashboard, the signed-in user's own
     * preferences, its AI access when it has it, its resources and what the
     * app adds, as "sunrice.{id}.*". Nothing of the default panel's.
     */
    public static function registerNamed(Panel $panel): void
    {
        // Its MCP endpoint: like the default panel's, a bearer token and no session or CSRF.
        if ($panel->hasAiAccess()) {
            Route::group([
                Panels::ROUTE => $panel->getId(),
                'middleware' => EnsureRouteOfPanel::class,
                'prefix' => $panel->getPath(),
            ], fn () => Mcp::web('mcp', PanelServer::class)
                ->middleware(['throttle:sunrice-ai-preauth', AuthenticateAiToken::class, 'throttle:sunrice-ai'])
                ->name("sunrice.{$panel->getId()}.ai.mcp"));
        }

        Route::group([
            Panels::ROUTE => $panel->getId(),
            'middleware' => [EnsureRouteOfPanel::class, ...self::middleware($panel), Authenticate::class, EnsureAccountActive::class, EnsureCanAccessPanel::class],
            'prefix' => $panel->getPath(),
            'as' => "sunrice.{$panel->getId()}.",
        ], function () use ($panel): void {
            Route::get('/', $panel->getDashboard())->name('dashboard');
            require dirname(__DIR__).'/routes/preferences.php';
            if ($panel->hasAiAccess()) {
                Route::get('ai', [AiAccessController::class, 'index'])->name('ai.index');
                Route::post('ai/tokens', [AiAccessController::class, 'store'])->name('ai.tokens.store');
                Route::delete('ai/tokens/{token}', [AiAccessController::class, 'destroy'])->name('ai.tokens.destroy')->whereNumber('token');
            }
            foreach ($panel->getResources() as $resource) {
                self::resource($resource);
            }
            self::added($panel);
        });
    }

    /** A named panel's id can't be a word other routes start with ("ai", "cms"): one of the names would win over the other. */
    public static function assertOwnNames(Panel $panel): void
    {
        $id = $panel->getId();
        // "ai" also where AI access is off, or turning it on would break the panel.
        $taken = $id === 'ai' || Arr::first(Route::getRoutes()->getRoutes(), fn (RoutingRoute $route): bool => str_starts_with((string) $route->getName(), "sunrice.{$id}.") && $route->getAction(Panels::ROUTE) !== $id) !== null;
        if ($taken) {
            throw new PanelMisconfigured("The panel id \"{$id}\" is taken: other routes are called \"sunrice.{$id}.*\". Give the panel another id.");
        }
    }

    /** The routes the app and its plugins add, and the panel's 404 page after them. */
    private static function added(Panel $panel): void
    {
        foreach ($panel->getRoutes() as $routes) {
            $routes();
        }
        // Matched after every other route: an unknown panel address is the panel's 404 page.
        Route::fallback(MissingPageController::class)->name('missing');
        // Other methods too, so an unknown address answers 404, not 405.
        Route::match(['POST', 'PUT', 'PATCH', 'DELETE'], '{fallbackPlaceholder}', MissingPageController::class)
            ->where('fallbackPlaceholder', '.*')->fallback()->name('missing.other');
    }

    public static function register(Panel $panel): void
    {
        // The MCP endpoint: a bearer token, no session or CSRF, per-token limits.
        if ($panel->hasAiAccess() && config('sunrice-admin.ai.enabled', true) !== false) {
            $path = config('sunrice-admin.ai.path', 'mcp');
            Mcp::web(is_string($path) ? $path : 'mcp', PanelServer::class)
                ->middleware(['throttle:sunrice-ai-preauth', AuthenticateAiToken::class, 'throttle:sunrice-ai'])
                ->name('sunrice.ai.mcp');
            // Files straight from an agent with a shell: multipart "files[]", the same token.
            Route::post((is_string($path) ? $path : 'mcp').'/upload', AiFileUploadController::class)
                ->middleware(['throttle:sunrice-ai-preauth', AuthenticateAiToken::class, 'throttle:sunrice-ai'])
                ->name('sunrice.ai.upload');
        }

        // The lettermark browser icon: the sign-in page shows it too, so no sign-in; no
        // session or cookies either, so it can be cached. Only the name's initial and the colour.
        Route::middleware(PanelSecurityHeaders::class)->prefix($panel->getPath())->group(function (): void {
            Route::get('branding/icon.svg', BrandingIconController::class)->name('sunrice.admin.branding.icon');
        });

        Route::middleware(self::middleware($panel))
            ->prefix($panel->getPath())
            ->name('sunrice.admin.')
            ->group(function () use ($panel): void {
                Route::middleware(RedirectIfAuthenticated::class)->group(dirname(__DIR__).'/routes/guest.php');

                // Signed in is enough to sign out (also for accounts that may not open the panel).
                Route::post('logout', [LoginController::class, 'destroy'])->middleware(Authenticate::class)->name('logout');
                // And to return to your own account while impersonating, whatever the other user may open.
                Route::post('impersonation/stop', [ImpersonationController::class, 'stop'])->middleware(Authenticate::class)->name('impersonation.stop');

                Route::middleware(self::authenticated())->group(function () use ($panel): void {
                    require dirname(__DIR__).'/routes/admin.php';
                    if ($panel->hasMediaLibrary()) {
                        require dirname(__DIR__).'/routes/media.php';
                    }
                    if ($panel->hasAiAccess()) {
                        require dirname(__DIR__).'/routes/ai.php';
                    }
                    foreach ($panel->getResources() as $resource) {
                        self::resource($resource);
                    }
                    self::added($panel);
                });
            });
    }
}
