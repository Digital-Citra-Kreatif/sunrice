<?php

declare(strict_types=1);

namespace Sunrice\Admin\Users;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Sunrice\Admin\Ai\TokenScope;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Security\AccountGuard;
use Sunrice\Admin\Security\SecuritySettings;

/**
 * Using the panel as another user ("Impersonate" on the Users screen):
 * who may, whether this session is doing it, and as whom. Starting and
 * ending are StartImpersonation and EndImpersonation; EnforceImpersonation
 * checks it again on every request.
 *
 *     app(Impersonation::class)->active();       // someone is acting as the signed-in user
 *     app(Impersonation::class)->impersonator(); // ['id' => '1', 'name' => 'Admin'], or null
 *
 * The signed-in user is the impersonated one everywhere (Auth, Gate,
 * policies), so permissions are exactly theirs. Who is really there is
 * kept only in the session. A plugin that lets people change credentials
 * of its own (passkeys, API keys) refuses it with refuseCredentialChange().
 *
 * @api
 */
final class Impersonation
{
    public const PERMISSION = 'sunrice.users.impersonate';

    /** @internal session key: who is impersonating whom */
    public const SESSION = 'sunrice.impersonation';

    /** Columns of the user's table that sign someone in (Fortify's two-factor columns too). */
    private const CREDENTIALS = ['email', 'password', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'];

    public function __construct(private Panel $panel, private PermissionRank $rank) {}

    /** Whether it's on: Settings → Security → Allow impersonation. */
    public function enabled(): bool
    {
        return app(SecuritySettings::class)->impersonation;
    }

    /** Whether this session is acting as another user. */
    public function active(): bool
    {
        return $this->state() !== null;
    }

    /**
     * Who is really there while impersonating; null otherwise.
     *
     * @return array{id: string, name: string}|null
     */
    public function impersonator(): ?array
    {
        $state = $this->state();

        return $state === null ? null : ['id' => $state['id'], 'name' => $state['name']];
    }

    /**
     * Whether to offer impersonating this user to the signed-in user: never
     * without a session (AI access tokens), nor while already impersonating.
     */
    public function mayStart(Authorizable $actor, Model $target): bool
    {
        return $this->startable() && $actor instanceof Model && $this->refusal($actor, $target) === null;
    }

    /** Whether this request could start one: a browser session that isn't impersonating, not an AI access token. */
    public function startable(): bool
    {
        return self::session() !== null && app(TokenScope::class)->token === null && ! $this->active();
    }

    /**
     * Why `$actor` may not act as `$target` (in the panel's language), or
     * null when they may. Checked to start and again on every request.
     */
    public function refusal(Model $actor, Model $target): ?string
    {
        $refusal = match (true) {
            ! $this->enabled() => __('Impersonation is turned off in Settings → Security.'),
            ! $actor instanceof Authorizable || ! $actor->can(Panel::ACCESS) || ! $actor->can(self::PERMISSION) => __('You may not impersonate users.'),
            $target->is($actor) => __('You can\'t impersonate yourself.'),
            ! $this->rank->canManageUser($actor, $target) => __('You can only impersonate users with less access than yours.'),
            ! $target instanceof Authenticatable || ! $target instanceof Authorizable || ! $target->can(Panel::ACCESS) => __('This user may not open the admin panel.'),
            app(AccountGuard::class)->isLocked($target) => __('This account is locked.'),
            default => null,
        };

        return is_string($refusal) ? $refusal : null;
    }

    /**
     * Refuse to change how someone signs in while impersonating: back to
     * the page with the reason (JSON: a 403). Does nothing otherwise.
     *
     * @throws HttpResponseException
     */
    public function refuseCredentialChange(): void
    {
        if (! $this->active()) {
            return;
        }
        $message = self::credentialsMessage();
        $request = request();

        throw new HttpResponseException($request->expectsJson() && ! $request->hasHeader('X-Inertia')
            ? response()->json(['message' => $message], 403)
            : back(303)->with('error', $message));
    }

    /**
     * The same as an error on a form's field.
     *
     * @throws ValidationException
     */
    public function refuseCredentialField(string $field): void
    {
        if ($this->active()) {
            throw ValidationException::withMessages([$field => self::credentialsMessage()]);
        }
    }

    /** Whether this is the impersonated or the original user of this session. */
    public function involves(Model $user): bool
    {
        $state = $this->state();

        return $state !== null && in_array(self::key($user), [$state['id'], $state['target']], true);
    }

    /**
     * The last line of defence, whatever page or package saves the user:
     * their credentials stay as they are, and a new "remember me" token
     * (the app's own logout makes one) isn't kept.
     *
     * @internal the panel listens for the user model's "updating" event
     */
    public function guardSave(Model $user): ?bool
    {
        if (! $this->involves($user)) {
            return null;
        }
        if ($user->isDirty(self::CREDENTIALS)) {
            $this->refuseCredentialChange();
        }
        $token = $user instanceof Authenticatable ? $user->getRememberTokenName() : '';
        if ($token !== '' && $user->isDirty($token)) {
            $user->setAttribute($token, $user->getOriginal($token));

            // Nothing else to save: false cancels it.
            return $user->isDirty() ? null : false;
        }

        return null;
    }

    /**
     * What the session keeps, or null.
     *
     * @internal
     *
     * @return array{id: string, name: string, target: string, login_at: int|null, password: string}|null
     */
    public function state(): ?array
    {
        $state = self::session()?->get(self::SESSION);
        if (! is_array($state) || ! is_string($state['id'] ?? null) || ! is_string($state['name'] ?? null)
            || ! is_string($state['target'] ?? null) || ! is_string($state['password'] ?? null)) {
            return null;
        }
        $loginAt = $state['login_at'] ?? null;

        return ['id' => $state['id'], 'name' => $state['name'], 'target' => $state['target'], 'login_at' => is_int($loginAt) ? $loginAt : null, 'password' => $state['password']];
    }

    /** @internal kept by StartImpersonation, once the session is the target's */
    public function remember(Model&Authenticatable $actor, Model $target, ?int $loginAt): void
    {
        $name = $actor->getAttribute('name') ?? $actor->getAttribute('email');
        self::session()?->put(self::SESSION, [
            'id' => self::key($actor),
            'name' => is_string($name) && $name !== '' ? $name : '#'.self::key($actor),
            'target' => self::key($target),
            'login_at' => $loginAt,
            'password' => self::fingerprint($actor),
        ]);
    }

    /** @internal */
    public function forget(): void
    {
        self::session()?->forget(self::SESSION);
    }

    /**
     * The original user, when their own session would still be good: they
     * exist, aren't locked, weren't signed out everywhere since they signed
     * in, and have the same password.
     *
     * @internal
     */
    public function original(): (Model&Authenticatable)|null
    {
        $state = $this->state();
        if ($state === null) {
            return null;
        }
        $user = $this->find($state['id']);

        return $user !== null
            && app(AccountGuard::class)->signInStands($user, $state['login_at'])
            && hash_equals($state['password'], self::fingerprint($user)) ? $user : null;
    }

    /** @internal */
    public function find(string $id): (Model&Authenticatable)|null
    {
        $user = $this->panel->getUserModel()::query()->whereKey($id)->first();

        return $user instanceof Authenticatable ? $user : null;
    }

    /** @internal */
    public function guard(): SessionGuard
    {
        $guard = Auth::guard($this->panel->getGuard());
        if (! $guard instanceof SessionGuard) {
            throw new \LogicException("The panel's guard \"{$this->panel->getGuard()}\" must be a session guard.");
        }

        return $guard;
    }

    /**
     * Makes this session `$user`'s, with a new id and nothing left of whoever
     * had it: a confirmed password, a page to go on to, another guard's
     * login. Not SessionGuard::login(): nobody logged in, so no Login event
     * ("last login", a cart to merge) and no "remember me" cookie.
     *
     * @internal
     */
    public function become(Model&Authenticatable $user, ?int $loginAt): void
    {
        $guard = $this->guard();
        $session = $guard->getSession();
        $session->flush();
        $session->put($guard->getName(), $user->getAuthIdentifier());
        if ($loginAt !== null) {
            $session->put(AccountGuard::LOGIN_AT, $loginAt);
        }
        // A new id and CSRF token; the old session is deleted.
        $session->regenerate(true);
        $guard->setUser($user);
    }

    /** @internal */
    public static function key(Model $user): string
    {
        $key = $user->getKey();

        return is_scalar($key) ? (string) $key : '';
    }

    private static function credentialsMessage(): string
    {
        return __('You can\'t change how someone signs in while impersonating. Return to your own account first.');
    }

    private static function session(): ?Session
    {
        $request = request();

        return $request->hasSession() ? $request->session() : null;
    }

    /** The password hash an account has now, keyed (never kept as it is), to see that it changed. */
    private static function fingerprint(Authenticatable $user): string
    {
        $key = config('app.key');

        return hash_hmac('sha256', (string) $user->getAuthPassword(), 'sunrice-impersonation|'.(is_string($key) ? $key : ''));
    }
}
