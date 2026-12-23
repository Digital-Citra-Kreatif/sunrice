<?php

declare(strict_types=1);

namespace Sunrice\Tests\OnePanel;

use Closure;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route as Router;
use ReflectionFunction;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Sunrice\Admin\Http\Middleware\HandleInertiaRequests;
use Sunrice\Admin\Panel;

/**
 * Everything of a running app that a change to the panel must not touch, one
 * line each, so two recordings compare with `diff`: its routes (in the order
 * they match), permissions and who has them, each role's navigation and page
 * data, commands, schedule, and how the container holds the panel.
 *
 * It only reads: roles are tried on users that are never saved. record.php
 * makes one of any app; tests/Cms/OnePanelTest.php keeps the test app's.
 */
final class AppRecording
{
    /** @return list<string> */
    public static function lines(): array
    {
        return [...self::routes(), ...self::permissions(), ...self::pages(), ...self::console(), ...self::container()];
    }

    /** @return list<string> */
    private static function routes(): array
    {
        $lines = [];
        $stacks = [];
        foreach (Router::getRoutes()->getRoutes() as $route) {
            $middleware = array_map(self::name(...), $route->gatherMiddleware());
            $stack = substr(md5(serialize($middleware)), 0, 8);
            $stacks[$stack] = self::line('middleware', $stack, $middleware);
            // The whole action: whatever else a route carries shows too.
            $action = array_map(self::name(...), $route->getAction());
            if (str_starts_with($route->getName() ?? '', 'generated::')) {
                unset($action['as']); // Laravel's own for a cached route without a name: random.
            }
            ksort($action);
            $lines[] = self::line('route', implode('|', $route->methods()).' '.$route->getDomain().'/'.ltrim($route->uri(), '/'), array_filter([
                ...$action,
                'middleware' => $stack,
                'defaults' => $route->defaults,
                'where' => $route->wheres,
                'fallback' => $route->isFallback,
            ]));
        }
        ksort($stacks);

        return [...$lines, ...array_values($stacks)];
    }

    /** @return list<string> */
    private static function permissions(): array
    {
        // Sorted here: databases order dots and dashes each their own way.
        return Permission::query()->with('roles')->get()->sortBy(['name', 'guard_name'])->values()
            ->map(fn (Permission $permission): string => self::line('permission', $permission->guard_name.' '.$permission->name, $permission->roles->pluck('name')->sort()->values()->all()))
            ->all();
    }

    /**
     * What someone with each role finds on every page of the panel, the navigation included.
     *
     * @return list<string>
     */
    private static function pages(): array
    {
        $panel = app(Panel::class);
        $lines = [];
        foreach (Role::query()->where('guard_name', $panel->getGuard())->get()->sortBy('name') as $role) {
            $user = new ($panel->getUserModel());
            $user->setRelation('roles', new Collection([$role]))->setRelation('permissions', new Collection);
            $request = Request::create('/'.$panel->getPath());
            $request->setUserResolver(fn () => $user);
            foreach (app(HandleInertiaRequests::class)->share($request) as $key => $value) {
                $lines[] = self::line('page', $role->name.' '.$key, self::resolved($value));
            }
            $lines[] = self::line('page', $role->name.' settings navigation', $panel->settingsNavigation($user));
        }

        return $lines;
    }

    /** @return list<string> */
    private static function console(): array
    {
        $commands = array_map(get_class(...), app(Kernel::class)->all());
        ksort($commands);
        $lines = [];
        foreach ($commands as $name => $class) {
            $lines[] = self::line('command', $name, $class);
        }
        foreach (app(Schedule::class)->events() as $event) {
            // The command without this machine's path to PHP.
            $lines[] = self::line('schedule', $event->expression, preg_replace("/^.*'artisan' /", '', $event->command ?? (string) $event->description));
        }

        return $lines;
    }

    /** @return list<string> */
    private static function container(): array
    {
        $lines = [
            self::line('container', 'panel is shared', app()->isShared(Panel::class)),
            self::line('container', 'panel is one object', app(Panel::class) === app(Panel::class)),
        ];
        // Who listens when a request or a job starts or ends.
        foreach ([RouteMatched::class, RequestHandled::class, JobProcessing::class, JobProcessed::class, JobExceptionOccurred::class, JobFailed::class, JobAttempted::class] as $event) {
            foreach (Event::getRawListeners()[$event] ?? [] as $listener) {
                $lines[] = self::line('listener', $event, self::name($listener));
            }
        }

        return $lines;
    }

    /** A closure (one of a cached route is serialized) as the class it was written in. */
    private static function name(mixed $value): mixed
    {
        if (is_string($value) && preg_match('/^O:\d+:"Laravel\\\\SerializableClosure/', $value) === 1) {
            $value = unserialize($value)->getClosure();
        }

        return $value instanceof Closure ? 'Closure in '.(new ReflectionFunction($value))->getClosureScopeClass()?->getName() : $value;
    }

    private static function resolved(mixed $value): mixed
    {
        $value = $value instanceof Closure ? app()->call($value) : $value;

        return is_array($value) ? array_map(self::resolved(...), $value) : $value;
    }

    private static function line(string $kind, string $name, mixed $value): string
    {
        return $kind.' '.$name.' '.json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
