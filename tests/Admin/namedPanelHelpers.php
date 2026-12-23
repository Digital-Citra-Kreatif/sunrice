<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Sunrice\Admin\Panel;
use Sunrice\Admin\PanelProvider;
use Sunrice\Admin\Panels;
use Sunrice\Tests\Admin\Fixtures\CustomerPanelProvider;
use Sunrice\Tests\Admin\Fixtures\TestPanelProvider;
use Workbench\App\Models\User;

use function Pest\Laravel\get;

/** The staff's panel and the customers', as an app has them: every provider registered, then every one booted. */
function useCustomerPanel(?Closure $configure = null, string $id = 'customer', bool $first = false, ?Closure $staff = null): void
{
    config(['auth.guards.customer' => ['driver' => 'session', 'provider' => 'users']]);
    TestPanelProvider::$configure = $staff;
    CustomerPanelProvider::$configure = $configure === null ? null : fn (Panel $panel): Panel => $configure(CustomerPanelProvider::complete($panel)) ?? $panel;
    bootProviders(...($first ? [CustomerPanelProvider::as($id), new TestPanelProvider(app())] : [new TestPanelProvider(app()), CustomerPanelProvider::as($id)]));
}

/** The app's own pages, where a customer signs in and out and has their account. */
function theAppsPages(): void
{
    Route::middleware('web')->group(function (): void {
        Route::get('sign-in', fn (): string => 'sign in here');
        Route::get('my-account', fn (): string => 'my account')->name('my-account');
        Route::post('sign-out', function () {
            Auth::guard('customer')->logout();

            return redirect('/sign-in');
        });
        Route::get('signs-in/{user}', function (string $user) {
            Auth::guard('customer')->loginUsingId($user);

            return redirect()->intended('/home');
        });
    });
}

function bootProviders(PanelProvider ...$providers): void
{
    if (! Route::has('my-account')) {
        theAppsPages();
    }
    array_map(fn ($provider) => $provider->register(), $providers);
    array_map(fn ($provider) => $provider->boot(), $providers);
    app('router')->getRoutes()->refreshNameLookups();
}

function aCustomer(string $name = 'Budi', bool $verified = true): User
{
    $user = User::query()->create(['name' => $name, 'email' => strtolower($name).'@example.com', 'password' => 'Secret-passw0rd!']);
    $user->forceFill(['email_verified_at' => $verified ? now() : null])->save();

    return $user;
}

/** Signs in on the app's own page; what comes after is another request. */
function customerSignsIn(User $user): TestResponse
{
    $response = get("/signs-in/{$user->id}");
    asANewRequest();

    return $response;
}

function asANewRequest(): void
{
    Auth::forgetGuards();
    Auth::setDefaultDriver('web');
    Cookie::flushQueuedCookies();
    app()->forgetScopedInstances();
}

/** Something done to an account by someone else, whose session isn't this one. */
function fromAnotherBrowser(Closure $do): void
{
    $session = session()->all();
    session()->flush();
    asANewRequest();
    Panels::run('admin', $do);
    session()->flush();
    session()->put($session);
    asANewRequest();
}
