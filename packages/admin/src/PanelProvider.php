<?php

declare(strict_types=1);

namespace Sunrice\Admin;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\BootProviders;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Facades\Mcp;
use Sunrice\Admin\Ai\PanelServer;
use Sunrice\Admin\Exceptions\PanelMisconfigured;
use Sunrice\Admin\Resources\NamedPanelRules;
use Sunrice\Admin\Users\Impersonation;

/**
 * Extend this in your app to set up the panel, and register it like any
 * service provider:
 *
 *     final class AdminPanelProvider extends PanelProvider
 *     {
 *         public function panel(Panel $panel): Panel
 *         {
 *             return $panel->path('admin')->brand('Acme')->plugin(CmsPlugin::make());
 *         }
 *     }
 *
 * That's the app's own panel, the staff's. A panel for other people (an
 * app's customers) is a second provider with an id: a named panel. It has
 * its own path, guard, access rule and sign-in, starts empty, and has none
 * of the staff's screens or permissions:
 *
 *     final class CustomerPanelProvider extends PanelProvider
 *     {
 *         protected string $id = 'customer';
 *
 *         public function panel(Panel $panel): Panel
 *         {
 *             return $panel->path('app')->guard('customer')
 *                 ->access(fn (User $user): bool => $user->hasVerifiedEmail())
 *                 ->signIn(fn (string $returnTo) => redirect()->route('login'))
 *                 ->accountUrls(signOut: fn () => route('logout'));
 *         }
 *     }
 *
 * @api
 */
abstract class PanelProvider extends ServiceProvider
{
    /** A named panel's id: its routes are "sunrice.{id}.*". The app's own panel keeps this one. */
    protected string $id = Panel::DEFAULT;

    abstract public function panel(Panel $panel): Panel;

    public function register(): void
    {
        if ($this->id !== Panel::DEFAULT) {
            return; // boot() adds it beside the default panel, whichever provider is first.
        }
        if ($this->app->bound(Panel::class)) {
            throw new PanelMisconfigured('An app has one panel, but '.static::class.' sets up a second one.');
        }

        $this->app->singleton(Panel::class, fn (): Panel => $this->panel(Panel::make()));
    }

    public function boot(): void
    {
        if ($this->id !== Panel::DEFAULT) {
            $this->bootNamed();

            return;
        }
        $panel = app()->make(Panel::class);
        $panel->boot();
        // Whatever saves the user (the panel, the app's own pages, a plugin): their credentials stay as they are while impersonating.
        $provider = config("auth.guards.{$panel->getGuard()}.provider");
        $model = is_string($provider) ? config("auth.providers.{$provider}.model") : null;
        if (is_string($model)) {
            Event::listen('eloquent.updating: '.ltrim($model, '\\'), fn (Model $user): ?bool => app(Impersonation::class)->guardSave($user));
        }

        if (! $this->app->routesAreCached()) {
            PanelRoutes::register($panel);
        }
        // For an agent on the server itself: `php artisan mcp:start sunrice` (stdio), as sunrice-admin.ai.local_user.
        if ($this->app->runningInConsole() && $panel->hasAiAccess() && config('sunrice-admin.ai.enabled', true) !== false) {
            Mcp::local('sunrice', PanelServer::class);
        }
    }

    private function bootNamed(): void
    {
        $panel = $this->panel(Panel::make($this->id));
        Panels::add($panel);
        // Locks, preferences and the activity log know a user by id alone.
        if ($panel->getUserModel() !== Panels::default()->getUserModel()) {
            throw new PanelMisconfigured("The guard of the panel \"{$this->id}\" has other users than the default panel's: give it one with the same user model.");
        }
        Panels::run($this->id, function () use ($panel): void {
            $panel->boot();
            if (! $this->app->routesAreCached()) {
                PanelRoutes::registerNamed($panel);
                // Once every provider has added its routes.
                $this->app->booted(fn () => PanelRoutes::assertOwnNames($panel));
            }
        });
        $check = fn () => Panels::run($this->id, function () use ($panel): void {
            foreach ($panel->getResources() as $resource) {
                NamedPanelRules::check($resource->class);
            }
            array_map(NamedPanelRules::tool(...), $panel->getTools());
            NamedPanelLook::check($panel, $this->app->runningInConsole() || config('app.debug') === true);
        });
        // Once the default panel has its resources too, and there are routes for a form or a table to link to.
        // Cached routes are read in the last booted() callbacks, after this one.
        if ($this->app->routesAreCached() && $this->app instanceof Application && ! $this->app->isBooted()) {
            $this->app->afterBootstrapping(BootProviders::class, $check);
        } else {
            $this->app->booted($check);
        }
    }
}
