<?php

declare(strict_types=1);

namespace Sunrice\Tests\Admin\Fixtures;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Sunrice\Admin\Panel;
use Sunrice\Admin\PanelProvider;

/** An app's named panel, which each test may configure further or differently (see useCustomerPanel()). */
final class CustomerPanelProvider extends PanelProvider
{
    protected string $id = 'customer';

    /** @var (Closure(Panel): Panel)|null */
    public static ?Closure $configure = null;

    public static function as(string $id): self
    {
        $provider = new self(app());
        $provider->id = $id;

        return $provider;
    }

    public function panel(Panel $panel): Panel
    {
        return self::$configure === null ? self::complete($panel) : (self::$configure)($panel);
    }

    public static function complete(Panel $panel): Panel
    {
        return $panel->path('app')->guard('customer')
            ->access(fn (Authenticatable $user): bool => $user->getAttribute('email_verified_at') !== null)
            ->signIn(function (string $returnTo) {
                session()->put('url.intended', $returnTo);

                return redirect('/sign-in');
            })
            ->accountUrls(signOut: '/sign-out', profile: fn (): string => route('my-account'));
    }
}
