<?php

declare(strict_types=1);

namespace Sunrice\Admin\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Panels;
use Symfony\Component\HttpFoundation\Response;

/**
 * The first middleware of a named panel's routes: such a route left in the
 * route cache after its panel is gone must not run as the default panel's.
 *
 * @internal
 */
final class EnsureRouteOfPanel
{
    public function __construct(private Panel $panel) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->route()?->getAction(Panels::ROUTE) === $this->panel->getId(), 404);

        return $next($request);
    }
}
