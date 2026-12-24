<?php

declare(strict_types=1);

namespace Workbench\App\Providers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Sunrice\Admin\Panel;
use Sunrice\Admin\PanelProvider;
use Workbench\App\Models\User;

/**
 * A named panel beside the staff's, at /members, the way an app's customers
 * would have one: signing in and out are the app's own plain pages. Sign in
 * at /members-login/admin@example.com.
 */
class MembersPanelProvider extends PanelProvider
{
    protected string $id = 'members';

    public function register(): void
    {
        config(['auth.guards.members' => ['driver' => 'session', 'provider' => 'users']]);
        parent::register();
    }

    public function boot(): void
    {
        Route::middleware('web')->group(function (): void {
            Route::get('members-login', fn (): string => '<h1>Sign in to your account</h1>');
            Route::get('members-login/{email}', function (string $email) {
                Auth::guard('members')->login(User::query()->where('email', $email)->firstOrFail());

                return redirect('/members');
            });
            Route::post('members-logout', function (Request $request) {
                Auth::guard('members')->logout();
                $request->session()->regenerate(true);

                return redirect('/members-login');
            });
            Route::get('members-profile', fn (): string => '<h1>Your profile</h1>');
        });
        parent::boot();
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->path('members')
            ->guard('members')
            ->access(fn (): bool => true)
            ->signIn(fn () => redirect('/members-login'))
            ->accountUrls(signOut: '/members-logout', profile: '/members-profile');
    }
}
