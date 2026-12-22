<?php

declare(strict_types=1);

namespace Sunrice\Admin\Actions\Users;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Sunrice\Admin\Security\SecurityLog;
use Sunrice\Admin\Users\Impersonation;

/**
 * Ends impersonating: the session is the original user's again, or
 * nobody's when they log out or their own session would have ended
 * meanwhile (deleted, locked, signed out everywhere, a new password).
 * The security event "impersonation stopped", with why.
 *
 * Neither user's "remember me" token changes.
 *
 * @internal
 */
final class EndImpersonation
{
    public function __construct(private Impersonation $impersonation, private SecurityLog $security) {}

    /** @return (Model&Authenticatable)|null the original user, signed in again; null when nobody is */
    public function handle(?string $note = null, bool $logOut = false): (Model&Authenticatable)|null
    {
        $state = $this->impersonation->state();
        if ($state === null) {
            return null;
        }
        $target = $this->impersonation->find($state['target']);
        $original = $this->impersonation->original();
        $properties = $note === null ? [] : ['note' => $note];

        if ($original !== null && ! $logOut) {
            $this->impersonation->become($original, $state['login_at']);
            $this->stopped($target, $state['target'], $properties);

            return $original;
        }

        $guard = $this->impersonation->guard();
        $this->impersonation->forget();
        // The log's "who" is the original user, also when they may not stay signed in.
        $who = $original ?? $this->impersonation->find($state['id']);
        if ($who !== null) {
            $guard->setUser($who);
        }
        $this->stopped($target, $state['target'], $who === null ? [...$properties, 'impersonator' => ['id' => $state['id'], 'name' => $state['name']]] : $properties);
        if ($logOut && $who !== null) {
            $this->security->record('logged out', $who);
        }
        // Not logout(): that would give the user a new "remember me" token.
        $guard->logoutCurrentDevice();
        $guard->getSession()->invalidate();
        $guard->getSession()->regenerateToken();

        return null;
    }

    /** @param array<string, mixed> $properties */
    private function stopped(?Model $target, string $id, array $properties): void
    {
        $this->security->record('impersonation stopped', $target, $target === null ? "#{$id}" : null, $properties);
    }
}
