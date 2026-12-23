<?php

declare(strict_types=1);

namespace Sunrice\Admin\Security;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Sunrice\Admin\Actions\Ai\RevokeAiTokens;
use Sunrice\Admin\Auth\LoginThrottle;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Panels;
use Sunrice\Admin\Users\Impersonation;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * What an administrator can do about an account that may be in the wrong
 * hands: sign it out everywhere, and lock it (no login and no panel pages
 * until it's unlocked). Each is a security event.
 *
 * Signing out works with any session driver: sessions that signed in
 * before it end on their next panel page, and "remember me" cookies stop
 * working. With the database session driver the other sessions are
 * deleted right away too. The account's AI access tokens are revoked
 * (a "tokens revoked" security event), so agents stop working as well.
 *
 * @api
 */
final class AccountGuard
{
    /** Session key: when this session signed in (a Unix time). */
    public const LOGIN_AT = 'sunrice.login_at';

    /** Session key: the same for the guard of each named panel, by its name (Panels notes it): two people's sign-ins may share a session. */
    public const LOGINS_AT = 'sunrice.logins_at';

    /** Cache key: the locked accounts and when each was signed out everywhere, read on every panel page. */
    private const CACHE = 'sunrice-admin:account-security';

    /** @var array{locked: list<string>, signed_out: array<string, int>}|null this request's copy */
    private ?array $states = null;

    public function __construct(private SecurityLog $security) {}

    public function isLocked(Model|Authenticatable $user): bool
    {
        return in_array($this->key($user), $this->states()['locked'], true);
    }

    /**
     * Narrows a query on users to the accounts that aren't locked, for a
     * query that decides who may do something:
     *
     *     $members->whereIn('user_id', $guard->notLocked(User::query())->select('id'));
     *
     * The database checks it when the query runs, not the cache when it's
     * built, so a lock set in between counts. It's a global scope of this
     * query: an orWhere(), before or after, can't get around it.
     *
     * @template TUser of Model
     *
     * @param  EloquentBuilder<TUser>  $users
     * @return EloquentBuilder<TUser>
     */
    public function notLocked(EloquentBuilder $users): EloquentBuilder
    {
        return $users->withGlobalScope('sunrice.not-locked', function (EloquentBuilder $users): void {
            $from = $users->getQuery()->from;
            // By its alias, if it has one: the table's name could be an outer query's.
            $table = is_string($from) ? Arr::last(preg_split('/\s+as\s+/i', $from) ?: []) : $users->getModel()->getTable();
            $key = $users->getQuery()->getGrammar()->wrap($table.'.'.$users->getModel()->getKeyName());
            // user_id is a string whatever the users' key is. MySQL compares bytes: no collations to mix, and "a" isn't "A".
            $type = in_array($users->getModel()->getConnection()->getDriverName(), ['mysql', 'mariadb'], true) ? 'binary' : 'text';

            $users->whereNotExists(AccountSecurity::query()->whereNotNull('locked_at')->where('user_id', new Expression("cast({$key} as {$type})"))); // @phpstan-ignore argument.type (a grammar-quoted column and one of two words)
        });
    }

    public function state(Model|Authenticatable $user): ?AccountSecurity
    {
        return AccountSecurity::query()->where('user_id', $this->key($user))->first();
    }

    /** Whether this request's session may stay signed in as `$user`. */
    public function sessionAllowed(Request $request, Authenticatable $user): bool
    {
        if ($this->isLocked($user)) {
            return false;
        }
        if (! $request->hasSession()) {
            return true;
        }

        return $this->stands($request, $user, app(Panel::class));
    }

    /** Whether this session's sign-in to the panel as `$user` still stands. */
    private function stands(Request $request, Authenticatable $user, Panel $panel): bool
    {
        $loginAt = $request->session()->get(self::loginAtKey($panel));

        return $this->signInStands($user, is_numeric($loginAt) ? (int) $loginAt : null);
    }

    /** Whether someone who signed in as `$user` at that time (a Unix time) may still be: not locked, nor signed out everywhere since. */
    public function signInStands(Authenticatable $user, ?int $loginAt): bool
    {
        if ($this->isLocked($user)) {
            return false;
        }
        $signedOutAt = $this->states()['signed_out'][$this->key($user)] ?? null;

        return $signedOutAt === null || ($loginAt !== null && $loginAt >= $signedOutAt);
    }

    /**
     * Every account that is locked or was signed out everywhere, cached
     * until one changes (lock, unlock, sign out everywhere), so panel
     * pages don't ask the database.
     *
     * @return array{locked: list<string>, signed_out: array<string, int>}
     */
    private function states(): array
    {
        if ($this->states !== null) {
            return $this->states;
        }
        try {
            $cached = Cache::get(self::CACHE);
            if (is_array($cached) && is_array($cached['locked'] ?? null) && is_array($cached['signed_out'] ?? null)) {
                /** @var array{locked: list<string>, signed_out: array<string, int>} $cached */
                return $this->states = $cached;
            }
        } catch (Throwable $e) {
            Log::warning('Sunrice: account security cache read failed; falling back to database.', ['exception' => $e::class]);
        }

        try {
            $states = ['locked' => [], 'signed_out' => []];
            foreach (AccountSecurity::query()->where(fn (EloquentBuilder $q) => $q->whereNotNull('locked_at')->orWhereNotNull('signed_out_at'))->get() as $account) {
                if ($account->locked_at !== null) {
                    $states['locked'][] = $account->user_id;
                }
                if ($account->signed_out_at !== null) {
                    $states['signed_out'][$account->user_id] = $account->signed_out_at->getTimestamp();
                }
            }
        } catch (QueryException $e) {
            try {
                if (! Schema::hasTable((new AccountSecurity)->getTable())) {
                    return $this->states = ['locked' => [], 'signed_out' => []];
                }
            } catch (Throwable) {
                // Fall through to fail closed.
            }
            Log::error('Sunrice: account security database read failed.', ['exception' => $e::class]);

            throw new HttpException(503, 'Account security state is unavailable.', $e);
        } catch (Throwable $e) {
            Log::error('Sunrice: account security database read failed.', ['exception' => $e::class]);

            throw new HttpException(503, 'Account security state is unavailable.', $e);
        }

        try {
            Cache::put(self::CACHE, $states, 3600);
        } catch (Throwable $e) {
            Log::warning('Sunrice: account security cache write failed.', ['exception' => $e::class]);
        }

        return $this->states = $states;
    }

    /** An account's state changed: read them again. */
    private function changed(): void
    {
        $this->states = null;
        Cache::forget(self::CACHE);
    }

    /**
     * End the account's sessions, "remember me" logins and AI access
     * tokens. Signing out yourself keeps this session, for the panels where
     * its sign-in still stood; where it had ended already, it's signed out.
     * How many sessions were deleted (database session driver), or null
     * with other drivers.
     */
    public function signOutEverywhere(Model $user, bool $record = true): ?int
    {
        // The panels this session is signed in to as this user.
        $signedIn = array_filter(app()->bound(Panel::class) ? Panels::all() : [], fn (Panel $panel): bool => $this->isCurrentUser($user, $panel));
        $current = array_filter($signedIn, fn (Panel $panel): bool => $user instanceof Authenticatable && $this->stands(request(), $user, $panel));
        $now = now();
        AccountSecurity::query()->updateOrCreate(['user_id' => $this->key($user)], ['signed_out_at' => $now]);
        $this->changed();
        foreach ($current as $panel) {
            request()->session()->put(self::loginAtKey($panel), $now->getTimestamp());
        }
        foreach (array_diff_key($signedIn, $current) as $panel) {
            if ($panel->isDefault() && app(Impersonation::class)->impersonator() !== null) {
                continue; // The next page ends it and gives the original user their session back (EnforceImpersonation).
            }
            request()->session()->forget(self::loginAtKey($panel));
            auth($panel->getGuard())->logout();
        }

        $deleted = null;
        if (config('session.driver') === 'database') {
            try {
                $connection = config('session.connection');
                $table = config('session.table', 'sessions');
                $deleted = DB::connection(is_string($connection) ? $connection : null)->table(is_string($table) ? $table : 'sessions')
                    ->where('user_id', $user->getKey())
                    ->when($signedIn !== [], fn (Builder $query) => $query->where('id', '!=', request()->session()->getId()))
                    ->delete();
            } catch (Throwable $e) {
                Log::warning('Sunrice: could not delete sessions: '.$e->getMessage());
            }
        }

        // A new remember token: "remember me" cookies stop working.
        if ($user instanceof Authenticatable && $user->getRememberTokenName() !== '') {
            try {
                $user->newQuery()->whereKey($user->getKey())->update([$user->getRememberTokenName() => Str::random(60)]);
            } catch (Throwable $e) {
                Log::warning('Sunrice: could not reset the remember token: '.$e->getMessage());
            }
        }

        // AI agents hold tokens, not sessions: they're revoked (a security event of its own).
        app(RevokeAiTokens::class)->all($user);

        if ($record) {
            $this->security->record('signed out everywhere', $user, null, $deleted === null ? [] : ['note' => $deleted.' '.Str::plural('session', $deleted).' ended']);
        }

        return $deleted;
    }

    /** Lock the account and sign it out everywhere. */
    public function lock(Model $user, ?string $reason = null): void
    {
        $by = auth(app(Panel::class)->getGuard())->user();
        $byName = $by === null ? null : (data_get($by, 'name') ?? data_get($by, 'email'));
        $reason = $reason === null || trim($reason) === '' ? null : Str::limit(trim($reason), 250, '');
        AccountSecurity::query()->updateOrCreate(['user_id' => $this->key($user)], [
            'locked_at' => now(),
            'locked_by' => is_string($byName) ? Str::limit($byName, 250, '') : null,
            'locked_reason' => $reason,
        ]);
        $this->changed();
        $this->signOutEverywhere($user, record: false);
        $this->security->record('account locked by admin', $user, null, $reason === null ? [] : ['note' => $reason]);
    }

    /** Unlock: also forgets a lock after too many wrong passwords. */
    public function unlock(Model $user): void
    {
        AccountSecurity::query()->where('user_id', $this->key($user))->update(['locked_at' => null, 'locked_by' => null, 'locked_reason' => null]);
        $this->changed();
        $email = $user->getAttribute('email');
        if (is_string($email)) {
            app(LoginThrottle::class)->clearAccount($email);
        }
        $this->security->record('account unlocked', $user);
    }

    private static function loginAtKey(Panel $panel): string
    {
        return $panel->isDefault() ? self::LOGIN_AT : self::LOGINS_AT.'.'.$panel->getGuard();
    }

    private function isCurrentUser(Model $user, Panel $panel): bool
    {
        $current = auth($panel->getGuard())->user();

        return $current !== null && request()->hasSession() && $this->key($current) === $this->key($user);
    }

    private function key(Model|Authenticatable $user): string
    {
        $key = $user instanceof Model ? $user->getKey() : $user->getAuthIdentifier();

        return is_scalar($key) ? (string) $key : '';
    }
}
