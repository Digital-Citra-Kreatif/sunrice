<?php

declare(strict_types=1);

namespace Sunrice\Admin;

use Closure;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Sunrice\Admin\Assets\PluginBundle;
use Sunrice\Admin\Exceptions\PanelMisconfigured;
use Sunrice\Admin\Security\AccountGuard;
use Sunrice\Admin\Security\SecurityAlerts;
use Sunrice\Admin\Support\Say;
use Sunrice\Admin\Users\Impersonation;
use WeakMap;

/**
 * The app's panels by id, and which of them `app(Panel::class)` is.
 *
 * That's the default one, except during a request to a route that carries
 * another panel's id (ROUTE) and inside run(). A queued job always starts
 * with the default one, whatever queued it, also when it runs inside a
 * request.
 *
 * An app with one panel never comes by here: add() sets all of this up for
 * the first panel beside the default one.
 *
 * @internal
 */
final class Panels
{
    /** The key of a route's action with its panel's id; the default panel's routes have none. */
    public const ROUTE = 'sunrice_panel';

    /** @var array<string, Panel> */
    private array $panels;

    /** @var WeakMap<Request, Panel> each request's panel now, for when another one that ran inside it is over */
    private WeakMap $requests;

    /** @var WeakMap<Job, Panel> the panel each running job took the place of */
    private WeakMap $jobs;

    public function __construct(private readonly Panel $default)
    {
        $this->panels = [$default->getId() => $default];
        $this->requests = new WeakMap;
        $this->jobs = new WeakMap;
    }

    /** Adds a panel beside the default one. Called when it boots: the default one is made first if it wasn't yet. */
    public static function add(Panel $panel): void
    {
        $id = $panel->getId();
        if (! app()->bound(Panel::class)) {
            throw new PanelMisconfigured("The panel \"{$id}\" needs the app's default panel beside it: register its provider too.");
        }
        $panels = app(self::class);
        if (isset($panels->panels[$id])) {
            throw new PanelMisconfigured("Two panels have the id \"{$id}\".");
        }
        foreach ($panels->panels as $other) {
            if ($panel->getPath() === '' || str_starts_with("{$panel->getPath()}/", "{$other->getPath()}/") || str_starts_with("{$other->getPath()}/", "{$panel->getPath()}/")) {
                throw new PanelMisconfigured("The panel \"{$id}\" needs a path() of its own, not \"{$other->getPath()}\", which is the panel \"{$other->getId()}\"'s, nor one inside or around it.");
            }
        }
        if (in_array($panel->getGuard(), ['', $panels->default->getGuard()], true)) {
            throw new PanelMisconfigured("The panel \"{$id}\" needs a guard() of its own: with the default panel's, signing in to one would open the other.");
        }
        $panels->panels[$id] = $panel;
        if (! app()->bound(self::class)) {
            app()->instance(self::class, $panels);
            $panels->listen();
        }
    }

    public static function get(string $id): Panel
    {
        return app(self::class)->panels[$id] ?? throw new PanelMisconfigured("There is no panel \"{$id}\".");
    }

    /** The app's own panel, the staff's, whatever the request is to. */
    public static function default(): Panel
    {
        return app()->bound(self::class) ? app(self::class)->default : app(Panel::class);
    }

    /** @return list<PluginBundle> every panel's, to publish and check: a plugin on two panels gives the same one twice */
    public static function bundles(): array
    {
        return array_merge(...array_map(fn (Panel $panel): array => array_values($panel->getBundles()), self::all()));
    }

    /** @return list<Panel> the default one first */
    public static function all(): array
    {
        return app()->bound(self::class) ? array_values(app(self::class)->panels) : [app(Panel::class)];
    }

    /** The panel this address is under, also when no route matched it. */
    public static function at(Request $request): ?Panel
    {
        foreach (self::all() as $panel) {
            $path = trim($panel->getPath(), '/');
            if ($request->is($path, $path.'/*')) {
                return $panel;
            }
        }

        return null;
    }

    /**
     * After signing in to the default panel: the page asked for, or its
     * dashboard. Not a named panel's page, asked for in the same browser before.
     */
    public static function afterSignIn(): RedirectResponse
    {
        $intended = session()->get('url.intended');
        if (is_string($intended) && self::at(Request::create($intended))?->isDefault() === false) {
            session()->forget('url.intended');
        }

        return redirect()->intended(route('sunrice.admin.dashboard'));
    }

    /** A named panel in plain words: "Customer panel" for "customer", also once that panel is gone. */
    public static function called(string $id): string
    {
        return (string) __(':name panel', ['name' => Say::it(Str::headline($id))]);
    }

    /** The current panel when it's a named one, else null. */
    public static function named(): ?Panel
    {
        return app()->bound(self::class) && ! app(Panel::class)->isDefault() ? app(Panel::class) : null;
    }

    /** Whether this is a permission of the default panel, asked in a named one: nobody has it there. */
    public static function refuses(string $ability): bool
    {
        return self::named() !== null && isset(self::default()->getPermissions()[$ability]);
    }

    /**
     * Runs the callback with this panel as `app(Panel::class)`, then puts back the one before.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function run(string $id, Closure $callback): mixed
    {
        $panels = app(self::class);
        $before = app(Panel::class);
        $panel = self::get($id);
        if ($panel === $before) {
            return $callback();
        }
        $panels->use($panel);
        try {
            return $callback();
        } finally {
            $panels->use($before);
        }
    }

    private function listen(): void
    {
        // Before the route's middleware and controller are made, so they get their panel in their constructors.
        Event::listen(RouteMatched::class, fn (RouteMatched $event) => $this->use($this->of($event->route)));
        // A new request, without a route yet, or one coming back after another ran inside it (the CMS renders pages that way).
        app()->rebinding('request', fn (mixed $app, Request $request) => $this->use($this->requests[$request] ?? $this->default));

        Event::listen(JobProcessing::class, function (JobProcessing $event): void {
            $this->jobs[$event->job] = app(Panel::class);
            $this->use($this->default);
        });
        // The last event of every job, also of one that failed.
        Event::listen(JobAttempted::class, function (JobAttempted $event): void {
            if (isset($this->jobs[$event->job])) {
                $this->use($this->jobs[$event->job]);
            }
        });

        // The app signs people in to a named panel itself; "Sign out everywhere" ends the sign-ins before it (AccountGuard).
        Event::listen(Login::class, function (Login $event): void {
            $guards = array_map(fn (Panel $panel): string => $panel->getGuard(), $this->panels);
            if ($event->guard !== $this->default->getGuard() && in_array($event->guard, $guards, true) && request()->hasSession()) {
                request()->session()->put(AccountGuard::LOGINS_AT.'.'.$event->guard, now()->getTimestamp());
            }
        });

        // They're about the default panel's users and mails, also on another panel's pages.
        app()->when([Impersonation::class, SecurityAlerts::class])->needs(Panel::class)->give(fn (): Panel => $this->default);
    }

    private function of(Route $route): Panel
    {
        $id = $route->getAction(self::ROUTE);

        return match (true) {
            $id === null => $this->default,
            // Left in the route cache after its provider was taken out.
            is_string($id) => $this->panels[$id] ?? abort(404),
            default => throw new PanelMisconfigured('A route belongs to one panel.'),
        };
    }

    private function use(Panel $panel): void
    {
        app()->instance(Panel::class, $panel);
        $this->requests[app(Request::class)] = $panel;
    }
}
