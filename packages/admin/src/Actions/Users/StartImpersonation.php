<?php

declare(strict_types=1);

namespace Sunrice\Admin\Actions\Users;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Sunrice\Admin\Auth\LoginThrottle;
use Sunrice\Admin\Resources\Tables\ActionFailed;
use Sunrice\Admin\Security\AccountGuard;
use Sunrice\Admin\Security\SecurityLog;
use Sunrice\Admin\Users\Impersonation;

/**
 * The signed-in user starts using the panel as another one. It checks
 * everything itself (Impersonation::refusal()), records the security event
 * "impersonation started" and makes the session the target's.
 *
 * @internal
 */
final class StartImpersonation
{
    public function __construct(private Impersonation $impersonation, private SecurityLog $security) {}

    /** @throws ActionFailed with the reason when it's refused */
    public function handle(Model $target): void
    {
        if (! $this->impersonation->startable()) {
            throw new ActionFailed(__('Impersonating starts from your own account, in the panel.'));
        }
        $actor = $this->impersonation->guard()->user();
        if (! $actor instanceof Model || ! $target instanceof Authenticatable) {
            throw new ActionFailed(__('You may not impersonate users.'));
        }
        // Their access now, not as it was when the page's list was loaded.
        $actor = $this->impersonation->find(Impersonation::key($actor)) ?? $actor;
        $refusal = $this->impersonation->refusal($actor, $target);
        if ($refusal !== null) {
            throw new ActionFailed($refusal);
        }
        // Locked for a while after wrong passwords: they couldn't sign in now either.
        $email = $target->getAttribute('email');
        if (is_string($email) && app(LoginThrottle::class)->accountLockedFor($email) > 0) {
            throw new ActionFailed(__('This account is locked.'));
        }

        // Recorded first, by whoever starts it.
        $this->security->record('impersonation started', $target);
        $loginAt = $this->impersonation->guard()->getSession()->get(AccountGuard::LOGIN_AT);
        $this->impersonation->become($target, now()->getTimestamp());
        $this->impersonation->remember($actor, $target, is_numeric($loginAt) ? (int) $loginAt : null);
    }
}
