<?php

declare(strict_types=1);

namespace Sunrice\Admin\Http\Controllers;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Sunrice\Admin\Actions\Users\EndImpersonation;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Users\Impersonation;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Return to …" in the notice shown while impersonating. Starting is the
 * Users screen's "impersonate" action.
 *
 * @internal
 */
final class ImpersonationController
{
    public function stop(Request $request, Impersonation $impersonation, EndImpersonation $end, Panel $panel): Response
    {
        if (! $impersonation->active()) {
            return Inertia::location(route('sunrice.admin.dashboard'));
        }
        $original = $end->handle();
        if ($original === null) {
            $request->session()->flash('error', __('You were signed out. Please log in again.'));

            return Inertia::location(route('sunrice.admin.login'));
        }
        $request->session()->flash('success', __('You\'re back in your own account.'));

        // The list it started from, when there is one they may open.
        $users = $panel->getResources()['users'] ?? null;

        return Inertia::location(route($users !== null && $original instanceof Authorizable && $users->allows($original, 'view') ? $users->routeName('index') : 'sunrice.admin.dashboard'));
    }
}
