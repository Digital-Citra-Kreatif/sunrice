<?php

declare(strict_types=1);

namespace Sunrice\Admin;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Facades\Mcp;
use Sunrice\Admin\Ai\PanelServer;
use Sunrice\Admin\Exceptions\PanelMisconfigured;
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
 * An app has one panel.
 *
 * @api
 */
abstract class PanelProvider extends ServiceProvider
{
    abstract public function panel(Panel $panel): Panel;

    public function register(): void
    {
        if ($this->app->bound(Panel::class)) {
            throw new PanelMisconfigured('An app has one panel, but '.static::class.' sets up a second one.');
        }

        $this->app->singleton(Panel::class, fn (): Panel => $this->panel(Panel::make()));
    }

    public function boot(): void
    {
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
}
