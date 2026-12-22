<?php

declare(strict_types=1);

namespace Sunrice\Admin\Http\Controllers\Auth;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use Sunrice\Admin\Actions\Auth\AttemptLogin;
use Sunrice\Admin\Actions\Users\EndImpersonation;
use Sunrice\Admin\Auth\TwoFactorLogin;
use Sunrice\Admin\Auth\WeakPasswordAtLogin;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Security\AccountGuard;
use Sunrice\Admin\Security\SecurityLog;
use Sunrice\Admin\Users\Impersonation;

/** @internal */
final class LoginController
{
    public function create(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function store(Request $request, AttemptLogin $login, Panel $panel, WeakPasswordAtLogin $weak, TwoFactorLogin $twoFactor): RedirectResponse
    {
        $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:1000'],
            'remember' => ['boolean'],
        ]);

        $codeSent = $login->handle(
            $request->string('email')->toString(),
            $request->string('password')->toString(),
            $request->boolean('remember'),
            (string) $request->ip(),
            $request,
        );
        $password = $request->string('password')->toString();
        if ($codeSent) {
            // A weak password is checked now, while it's at hand; it counts once the code signs them in.
            $pending = $twoFactor->user($request);
            if ($pending !== null) {
                $weak->check($request, $pending, $password, signedIn: false);
            }

            return redirect()->route('sunrice.admin.login.code');
        }
        $request->session()->regenerate();
        // Sessions that signed in before "sign out everywhere" end (AccountGuard).
        $request->session()->put(AccountGuard::LOGIN_AT, now()->getTimestamp());
        $user = Auth::guard($panel->getGuard())->user();
        if ($user !== null) {
            $weak->check($request, $user, $password, signedIn: true);
        }

        return redirect()->intended(route('sunrice.admin.dashboard'));
    }

    public function destroy(Request $request, Panel $panel, SecurityLog $security, Impersonation $impersonation, EndImpersonation $end): RedirectResponse
    {
        // Logging out while impersonating signs the original user out, and leaves the other one's "remember me" alone.
        if ($impersonation->active()) {
            $end->handle('logged out', logOut: true);

            return redirect()->route('sunrice.admin.login');
        }
        $user = Auth::guard($panel->getGuard())->user();
        if ($user instanceof Model) {
            $security->record('logged out', $user);
        }
        Auth::guard($panel->getGuard())->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('sunrice.admin.login');
    }
}
