<?php

declare(strict_types=1);

namespace Sunrice\Admin\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Sunrice\Admin\Panel;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requires a user signed in with the panel's guard, and makes that guard
 * the default for the request. Guests go to the login page, or where a
 * named panel sends them (Panel::signIn()).
 *
 * @internal
 */
final class Authenticate
{
    public function __construct(private Panel $panel) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $guard = $this->panel->getGuard();

        if (Auth::guard($guard)->guest()) {
            if (! $this->panel->isDefault()) {
                return self::signIn($this->panel, $request);
            }
            if ($request->expectsJson() || ! Route::has('sunrice.admin.login')) {
                abort(401);
            }

            return redirect()->guest(route('sunrice.admin.login'));
        }

        Auth::shouldUse($guard);

        return $next($request);
    }

    /** A named panel's sign-in page, which isn't the panel's own: the browser opens it, also from an Inertia visit. */
    public static function signIn(Panel $panel, Request $request): Response
    {
        abort_if($request->expectsJson(), 401);
        // The page they asked for; from a form or a button, the page it's on when that's one of this panel's.
        $home = url($panel->getPath());
        $from = (string) $request->headers->get('referer');
        $response = $panel->signInResponse(match (true) {
            $request->isMethod('GET') => $request->fullUrl(),
            preg_match('#^'.preg_quote($home, '#').'(?:[/?]|$)#', $from) === 1 => $from,
            default => $home,
        });

        return $response instanceof RedirectResponse ? Inertia::location($response) : $response;
    }
}
