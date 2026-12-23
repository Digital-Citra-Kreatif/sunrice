<?php

declare(strict_types=1);

namespace Sunrice\Admin\Http\Middleware;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Sunrice\Admin\Actions\Users\EndImpersonation;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Panels;
use Sunrice\Admin\Security\AccountGuard;
use Sunrice\Admin\Users\Impersonation;
use Symfony\Component\HttpFoundation\Response;

/**
 * Checks on every request of a session that is impersonating that it still
 * may be: the setting is on, the original user's own session would still be
 * good and they may still act as this user, who may still open the panel.
 * If not, it ends there and then; the request itself isn't run as anyone.
 *
 * In the app's "web" group too, so a page of the site ends it as well.
 *
 * @internal
 */
final class EnforceImpersonation
{
    /** They end it themselves. */
    private const ENDING = ['sunrice.admin.impersonation.stop', 'sunrice.admin.logout'];

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        // Every page of the app comes by here: nothing is made for a session that isn't impersonating.
        if (! $request->hasSession() || ! $request->session()->has(Impersonation::SESSION) || ! app()->bound(Panel::class)
            || $request->routeIs(...self::ENDING)) {
            return $next($request);
        }
        $impersonation = app(Impersonation::class);
        if (! $impersonation->active()) {
            return $next($request);
        }
        // Staff permissions count in the default panel only, and this may be another one's page.
        $reason = Panels::run(Panel::DEFAULT, fn (): ?string => self::reasonToEnd($request, $impersonation));
        if ($reason === null) {
            return $next($request);
        }

        $original = Panels::run(Panel::DEFAULT, fn (): ?Model => app(EndImpersonation::class)->handle($reason));
        $message = $original === null ? __('You were signed out. Please log in again.') : __('Impersonating ended: you\'re back in your own account.');
        if ($request->expectsJson() && ! $request->hasHeader('X-Inertia')) {
            return response()->json(['message' => $message], $original === null ? 401 : 409);
        }
        $request->session()->flash('error', $message);
        $path = trim(Panels::default()->getPath(), '/');
        if (! $request->is($path, $path.'/*')) {
            return redirect()->to($request->isMethod('GET') ? $request->fullUrl() : url('/'), 303);
        }

        // The whole page again: its words are in the user's language, and it's another user's.
        return Inertia::location(route($original === null ? 'sunrice.admin.login' : 'sunrice.admin.dashboard'));
    }

    /** Why it must end (for the activity log), or null. */
    private static function reasonToEnd(Request $request, Impersonation $impersonation): ?string
    {
        $original = $impersonation->original();
        if ($original === null) {
            return 'the original account can\'t stay signed in';
        }
        if (! $impersonation->enabled()) {
            return 'impersonation was turned off';
        }
        // Looked up, not asked of the guard: for a deleted user it would try the original one's "remember me" cookie.
        $target = $impersonation->find($impersonation->state()['target'] ?? '');
        if ($target === null) {
            return 'the user is gone';
        }

        return $impersonation->refusal($original, $target) !== null || ! app(AccountGuard::class)->sessionAllowed($request, $target)
            ? 'no longer allowed' : null;
    }
}
