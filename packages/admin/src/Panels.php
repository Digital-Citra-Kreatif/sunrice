<?php

declare(strict_types=1);

namespace Sunrice\Admin;

use Closure;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Event;
use Sunrice\Admin\Exceptions\PanelMisconfigured;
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

    /** The panel of the job or run() going on, for when a request it made inside is over. */
    private ?Panel $held = null;

    /** @var WeakMap<Job, array{Panel, Panel|null}> what each running job took the place of */
    private WeakMap $jobs;

    public function __construct(private readonly Panel $default)
    {
        $this->panels = [$default->getId() => $default];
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
        $before = $panels->hold(self::get($id));
        try {
            return $callback();
        } finally {
            $panels->release($before);
        }
    }

    private function listen(): void
    {
        // Before the route's middleware and controller are made, so they get their panel in their constructors.
        Event::listen(RouteMatched::class, fn (RouteMatched $event) => self::use($this->of($event->route)));
        // A new request has no route yet. One coming back after another ran inside it (the CMS renders pages that way) has.
        app()->rebinding('request', fn (mixed $app, Request $request) => self::use($this->held ?? $this->of($request->route())));

        Event::listen(JobProcessing::class, function (JobProcessing $event): void {
            $this->jobs[$event->job] = $this->hold($this->default);
        });
        // The last event of every job, also of one that failed.
        Event::listen(JobAttempted::class, function (JobAttempted $event): void {
            if (isset($this->jobs[$event->job])) {
                $this->release($this->jobs[$event->job]);
            }
        });

        // It's about the default panel's users, also on another panel's pages.
        app()->when(Impersonation::class)->needs(Panel::class)->give(fn (): Panel => $this->default);
    }

    private function of(mixed $route): Panel
    {
        $id = $route instanceof Route ? $route->getAction(self::ROUTE) : null;

        return match (true) {
            $id === null => $this->default,
            is_string($id) => self::get($id),
            default => throw new PanelMisconfigured('A route belongs to one panel.'),
        };
    }

    /** @return array{Panel, Panel|null} what to release() */
    private function hold(Panel $panel): array
    {
        $before = [app(Panel::class), $this->held];
        self::use($this->held = $panel);

        return $before;
    }

    /** @param  array{Panel, Panel|null}  $before */
    private function release(array $before): void
    {
        [$panel, $this->held] = $before;
        self::use($panel);
    }

    private static function use(Panel $panel): void
    {
        app()->instance(Panel::class, $panel);
    }
}
