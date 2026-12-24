<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Sunrice\Admin\Actions\Permissions\SeedRoles;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Sunrice\Admin\Activity\Activity;
use Sunrice\Admin\Ai\AiToken;
use Sunrice\Admin\Auth\LoginThrottle;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Security\AccountGuard;
use Sunrice\Admin\Security\SecuritySettings;
use Sunrice\Admin\Settings\SettingsStore;
use Sunrice\Admin\Users\Impersonation;
use Workbench\App\Models\User;

use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;
use function Pest\Laravel\put;
use function Pest\Laravel\withSession;

/*
 * Impersonating: who may, as whom, what it can't do, and every way it
 * ends. Real sign-ins, and each request finds out who it is again (newRequest()),
 * as separate requests of a browser do.
 */

const IMPERSONATION_PASSWORD = 'Secret-passw0rd!';

beforeEach(function () {
    usePanel();
    app(SyncPermissions::class)->handle();
    Role::findOrCreate('member', 'web')->givePermissionTo([Panel::ACCESS, 'sunrice.settings.branding']);
    Role::findOrCreate('manager', 'web')->givePermissionTo([Panel::ACCESS, 'sunrice.settings.branding', 'sunrice.users.view', 'sunrice.users.update']);
    $this->admin = impersonationUser('Admin', 'super-admin');
    $this->rina = impersonationUser('Rina', 'member');
    $this->manager = impersonationUser('Manager', 'manager');
    Route::middleware('web')->get('/site', fn () => 'site as '.(Auth::user()?->name ?? 'nobody'));
});

function impersonationUser(string $name, string ...$roles): User
{
    $user = User::query()->create(['name' => $name, 'email' => strtolower($name).'@example.com', 'password' => IMPERSONATION_PASSWORD]);
    $user->setRememberToken("token-of-{$name}");
    $user->save();

    return $user->assignRole($roles);
}

/** What the next request of the same browser starts from: only its session. */
function newRequest(): void
{
    app('auth')->forgetGuards();
    Cookie::flushQueuedCookies();
    app()->forgetScopedInstances();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

function signInAs(string $email): void
{
    session()->flush();
    newRequest();
    post('/admin/login', ['email' => $email, 'password' => IMPERSONATION_PASSWORD])->assertRedirect('/admin');
    newRequest();
}

function impersonate(User $user): TestResponse
{
    $response = post("/admin/users/{$user->id}/actions/impersonate");
    newRequest();

    return $response;
}

/** Signed in as `$email` and impersonating. */
function impersonating(User $user, string $email = 'admin@example.com'): void
{
    signInAs($email);
    impersonate($user)->assertRedirect('/admin');
    expect(whoAmI())->toBe($user->name);
}

/** Whose session it is. */
function whoAmI(): ?string
{
    newRequest();
    $name = Auth::user()?->name;
    newRequest();

    return $name;
}

function impersonationEvents(): array
{
    return Activity::query()->where('action', 'like', 'impersonation %')->orderBy('id')->get()
        ->map(fn (Activity $line) => [$line->action, $line->user_id, $line->subject_id])->all();
}

function setImpersonation(bool $on): void
{
    $settings = app(SecuritySettings::class);
    $settings->impersonation = $on;
    app(SettingsStore::class)->save($settings);
    newRequest();
}

// Who may.

it('lets super admins impersonate by default, and no default role', function () {
    app(SeedRoles::class)->handle();

    expect(Role::query()->whereHas('permissions', fn ($query) => $query->where('name', Impersonation::PERMISSION))->pluck('name')->all())->toBe([])
        ->and(app(SecuritySettings::class)->impersonation)->toBeTrue();

    signInAs('admin@example.com');
    get('/admin/users')->assertInertia(fn (Assert $page) => $page
        ->where('impersonation', null)
        ->where('rows.data', fn ($rows) => in_array('impersonate', collect($rows)->firstWhere('title', 'Rina')['actions'], true)
            && ! in_array('impersonate', collect($rows)->firstWhere('title', 'Admin')['actions'], true)));
    newRequest();
    impersonate($this->rina)->assertRedirect('/admin');

    get('/admin')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('auth.user.name', 'Rina')
        ->where('impersonation', ['by' => 'Admin']));
});

it('stays on for a site whose security settings were saved before the setting existed', function () {
    $store = app(SettingsStore::class);
    $store->save(app(SecuritySettings::class));
    foreach (DB::table('sunrice_settings')->get() as $row) {
        $values = json_decode((string) ($row->values ?? ''), true);
        if (is_array($values) && array_key_exists('impersonation', $values)) {
            unset($values['impersonation']);
            DB::table('sunrice_settings')->where('id', $row->id)->update(['values' => json_encode($values)]);
        }
    }
    cache()->flush();
    newRequest();

    expect(app(SecuritySettings::class)->impersonation)->toBeTrue();
});

it('lets a role with the permission impersonate people with less access only', function () {
    $peer = impersonationUser('Peer', 'manager');
    $other = impersonationUser('Other', 'member');
    $other->givePermissionTo('sunrice.settings.mail'); // something the manager doesn't have

    signInAs('manager@example.com');
    impersonate($this->rina)->assertForbidden();
    expect(whoAmI())->toBe('Manager');

    Role::findByName('manager', 'web')->givePermissionTo(Impersonation::PERMISSION);
    newRequest();
    foreach ([$this->admin, $peer, $other, $this->manager] as $refused) {
        impersonate($refused)->assertForbidden();
        expect(whoAmI())->toBe('Manager');
    }
    get('/admin/users')->assertInertia(fn (Assert $page) => $page->where('rows.data', fn ($rows) => collect($rows)
        ->filter(fn ($row) => in_array('impersonate', $row['actions'], true))->pluck('title')->all() === ['Rina']));
    newRequest();

    impersonate($this->rina)->assertRedirect('/admin');
    expect(whoAmI())->toBe('Rina');
    // Exactly her permissions: the manager's screens are closed.
    get('/admin/users')->assertForbidden();
});

it('refuses yourself, a locked account and someone who may not open the panel', function () {
    $customer = User::query()->create(['name' => 'Customer', 'email' => 'customer@example.com', 'password' => IMPERSONATION_PASSWORD]);
    app(AccountGuard::class)->lock($this->rina);

    signInAs('admin@example.com');
    foreach ([$this->admin, $customer, $this->rina] as $refused) {
        impersonate($refused)->assertForbidden();
        expect(whoAmI())->toBe('Admin');
    }
    expect(impersonationEvents())->toBe([]);
});

it('refuses an account that is locked for a while after wrong passwords', function () {
    foreach (range(1, 60) as $i) {
        if (app(LoginThrottle::class)->accountLockedFor('rina@example.com') > 0) {
            break;
        }
        post('/admin/login', ['email' => 'rina@example.com', 'password' => 'wrong'], ['REMOTE_ADDR' => "10.0.0.{$i}"]);
        newRequest();
    }
    expect(app(LoginThrottle::class)->accountLockedFor('rina@example.com'))->toBeGreaterThan(0);
    signInAs('admin@example.com');

    impersonate($this->rina)->assertSessionHas('error', 'This account is locked.');
    expect(whoAmI())->toBe('Admin');
});

it('doesn\'t nest', function () {
    $boss = impersonationUser('Boss', 'manager');
    Role::findByName('manager', 'web')->givePermissionTo(Impersonation::PERMISSION);
    impersonating($boss);

    get('/admin/users')->assertInertia(fn (Assert $page) => $page->where('rows.data', fn ($rows) => collect($rows)
        ->every(fn ($row) => ! in_array('impersonate', $row['actions'], true))));
    newRequest();
    impersonate($this->rina)->assertForbidden();

    expect(whoAmI())->toBe('Boss')->and(session(Impersonation::SESSION)['id'])->toBe((string) $this->admin->id);
});

it('starts and stops with CSRF-protected POST requests only', function () {
    signInAs('admin@example.com');
    get("/admin/users/{$this->rina->id}/actions/impersonate")->assertNotFound();
    get('/admin/impersonation/stop')->assertNotFound();
    expect(whoAmI())->toBe('Admin');

    $stop = Route::getRoutes()->getByName('sunrice.admin.impersonation.stop');
    expect($stop->methods())->toBe(['POST'])->and($stop->gatherMiddleware())->toContain('web');

    // Without impersonating there is nothing to stop; signed out, it asks to sign in.
    post('/admin/impersonation/stop')->assertRedirect('/admin');
    expect(whoAmI())->toBe('Admin');
    session()->flush();
    newRequest();
    post('/admin/impersonation/stop')->assertRedirect('/admin/login');
});

it('can\'t be started by an AI access token', function () {
    [, $plain] = AiToken::issue((string) $this->admin->id, 'Claude');
    $response = postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'run_action', 'arguments' => [
        'resource' => 'users', 'action' => 'impersonate', 'ids' => [(string) $this->rina->id],
    ]]], ['Authorization' => "Bearer {$plain}"]);

    expect($response->json('result.content.0.text'))->toBe('You don\'t have permission to run "impersonate" on Rina.')
        ->and(impersonationEvents())->toBe([])
        ->and(session()->has(Impersonation::SESSION))->toBeFalse();
});

// The session.

it('gives a new session on start and stop, and leaves "remember me" alone', function () {
    session()->flush();
    newRequest();
    post('/admin/login', ['email' => 'admin@example.com', 'password' => IMPERSONATION_PASSWORD, 'remember' => true])->assertRedirect('/admin');
    newRequest();
    withSession(['auth.password_confirmed_at' => time()]);
    $recaller = Auth::guard('web')->getRecallerName();
    [$id, $csrf, $loginAt] = [session()->getId(), session()->token(), session(AccountGuard::LOGIN_AT)];

    impersonate($this->rina)->assertCookieMissing($recaller);
    expect(session()->getId())->not->toBe($id)->and(session()->token())->not->toBe($csrf)
        // A password the original user confirmed doesn't count for the other one.
        ->and(session()->has('auth.password_confirmed_at'))->toBeFalse()
        // The original user is kept in the session, without their password hash.
        ->and(json_encode(session()->all()))->not->toContain($this->admin->fresh()->password);
    [$id, $csrf] = [session()->getId(), session()->token()];

    post('/admin/impersonation/stop')->assertRedirect('/admin/users')->assertSessionHas('success')->assertCookieMissing($recaller);
    expect(session()->getId())->not->toBe($id)->and(session()->token())->not->toBe($csrf)
        ->and(session()->has(Impersonation::SESSION))->toBeFalse()
        ->and(session(AccountGuard::LOGIN_AT))->toBe($loginAt)
        ->and(whoAmI())->toBe('Admin')
        ->and($this->rina->fresh()->getRememberToken())->toBe('token-of-Rina')
        ->and($this->admin->fresh()->getRememberToken())->toBe('token-of-Admin');
    get('/admin/users')->assertOk()->assertInertia(fn (Assert $page) => $page->where('impersonation', null)->where('auth.user.name', 'Admin'));
});

it('returns to the dashboard for someone who may not see the users', function () {
    impersonating($this->rina);
    // Their access to the list went, not the right to impersonate.
    $this->admin->syncRoles([]);
    $this->admin->givePermissionTo([Panel::ACCESS, Impersonation::PERMISSION, 'sunrice.settings.branding']);
    newRequest();

    post('/admin/impersonation/stop')->assertRedirect('/admin');
    expect(whoAmI())->toBe('Admin');
});

it('signs out completely when logging out while impersonating', function () {
    impersonating($this->rina);
    post('/admin/logout')->assertRedirect();

    expect(whoAmI())->toBeNull()
        ->and(session()->has(Impersonation::SESSION))->toBeFalse()
        ->and($this->rina->fresh()->getRememberToken())->toBe('token-of-Rina')
        ->and($this->admin->fresh()->getRememberToken())->toBe('token-of-Admin')
        ->and(impersonationEvents())->toHaveCount(2);
    get('/admin')->assertRedirect('/admin/login');
});

it('forgets the original user when the app logs someone in or out itself', function (string $how) {
    impersonating($this->rina);
    $how === 'login' ? Auth::guard('web')->login($this->manager) : Auth::guard('web')->logout();

    expect(session()->has(Impersonation::SESSION))->toBeFalse()
        ->and(whoAmI())->toBe($how === 'login' ? 'Manager' : null)
        ->and(array_column(impersonationEvents(), 0))->toBe(['impersonation started', 'impersonation stopped'])
        ->and($this->rina->fresh()->getRememberToken())->toBe('token-of-Rina');
})->with(['login', 'logout']);

// Every way it ends by itself.

it('offers and starts nothing when it is turned off, for super admins too', function () {
    setImpersonation(false);
    signInAs('admin@example.com');

    get('/admin/users')->assertInertia(fn (Assert $page) => $page->where('rows.data', fn ($rows) => collect($rows)
        ->every(fn ($row) => ! in_array('impersonate', $row['actions'], true))));
    newRequest();
    expect(get("/admin/users/{$this->rina->id}/edit")->assertOk()->getContent())->not->toContain('actions\/impersonate');
    newRequest();
    impersonate($this->rina)->assertForbidden();

    expect(whoAmI())->toBe('Admin')->and(impersonationEvents())->toBe([]);
});

it('ends on the next request after it is turned off, back in the original account', function (string $url, string $to) {
    impersonating($this->rina);
    get($url)->assertOk();
    setImpersonation(false);

    get($url)->assertRedirect($to)->assertSessionHas('error', 'Impersonating ended: you\'re back in your own account.');
    expect(whoAmI())->toBe('Admin')
        ->and(session()->has(Impersonation::SESSION))->toBeFalse()
        ->and(Activity::query()->where('action', 'impersonation stopped')->sole()->properties['note'])->toBe('impersonation was turned off');
    get('/admin/users')->assertOk();
})->with(['the panel' => ['/admin', '/admin'], 'the site' => ['/site', '/site']]);

it('doesn\'t run the request it ends on', function () {
    impersonating($this->rina);
    setImpersonation(false);

    put('/admin/account', ['name' => 'Changed', 'email' => 'rina@example.com'])->assertRedirect('/admin');
    expect($this->rina->fresh()->name)->toBe('Rina')->and($this->admin->fresh()->name)->toBe('Admin');

    setImpersonation(true);
    impersonating($this->rina);
    setImpersonation(false);
    getJson('/site')->assertStatus(409);
    expect(whoAmI())->toBe('Admin');
});

it('ends when the original user may no longer impersonate this user', function (Closure $change) {
    Role::findByName('manager', 'web')->givePermissionTo(Impersonation::PERMISSION);
    impersonating($this->rina, 'manager@example.com');
    $change($this);
    newRequest();

    get('/admin')->assertRedirect('/admin');
    expect(whoAmI())->toBe('Manager')->and(session()->has(Impersonation::SESSION))->toBeFalse();
})->with([
    'the permission was taken away' => [fn ($test) => Role::findByName('manager', 'web')->revokePermissionTo(Impersonation::PERMISSION)],
    'the user got more access' => [fn ($test) => $test->rina->assignRole('super-admin')],
    'the user was locked' => [fn ($test) => app(AccountGuard::class)->lock($test->rina)],
    'the user may not open the panel' => [fn ($test) => $test->rina->syncRoles([])],
    'the user was deleted' => [fn ($test) => $test->rina->delete()],
]);

it('signs out when the original user\'s own session would have ended', function (Closure $change) {
    impersonating($this->rina);
    $change($this);
    newRequest();

    get('/admin')->assertRedirect('/admin/login');
    expect(whoAmI())->toBeNull()
        ->and(session()->has(Impersonation::SESSION))->toBeFalse()
        ->and(array_column(impersonationEvents(), 0))->toBe(['impersonation started', 'impersonation stopped']);
})->with([
    'deleted' => [fn ($test) => $test->admin->delete()],
    'locked' => [fn ($test) => app(AccountGuard::class)->lock($test->admin)],
    'a new password' => [fn ($test) => DB::table('users')->where('id', $test->admin->id)->update(['password' => Hash::make('Another-passw0rd!')])],
]);

it('signs out, rather than returning, when the original account was locked', function () {
    impersonating($this->rina);
    app(AccountGuard::class)->lock($this->admin);
    newRequest();

    post('/admin/impersonation/stop')->assertRedirect('/admin/login');
    expect(whoAmI())->toBeNull();
});

// What it can't do.

it('changes nothing about how the impersonated user signs in', function () {
    Role::findByName('member', 'web')->givePermissionTo(['sunrice.users.view', 'sunrice.users.update', 'sunrice.ai.connect']);
    impersonating($this->rina);
    [$token] = AiToken::issue((string) $this->rina->id, 'Hers');
    $before = DB::table('users')->where('id', $this->rina->id)->first();

    foreach ([
        ['/admin/account', ['name' => 'Rina', 'email' => 'new@example.com', 'current_password' => IMPERSONATION_PASSWORD], 'email'],
        ['/admin/account', ['name' => 'Rina', 'email' => 'rina@example.com', 'password' => 'Another-passw0rd!', 'password_confirmation' => 'Another-passw0rd!', 'current_password' => IMPERSONATION_PASSWORD], 'password'],
        ["/admin/users/{$this->rina->id}", ['name' => 'Rina', 'email' => 'new@example.com', 'current_password' => IMPERSONATION_PASSWORD], 'email'],
        ["/admin/users/{$this->rina->id}", ['name' => 'Rina', 'email' => 'rina@example.com', 'password' => 'Another-passw0rd!', 'password_confirmation' => 'Another-passw0rd!', 'current_password' => IMPERSONATION_PASSWORD], 'password'],
    ] as [$url, $input, $field]) {
        put($url, $input)->assertSessionHasErrors([$field => 'You can\'t change how someone signs in while impersonating. Return to your own account first.']);
        newRequest();
    }
    post('/admin/ai/tokens', ['name' => 'Mine', 'expires_in_days' => '90']);
    newRequest();
    $this->delete("/admin/ai/tokens/{$token->id}");
    newRequest();
    post("/admin/users/{$this->rina->id}/actions/sign-out");
    newRequest();
    post("/admin/users/{$this->rina->id}/actions/revoke-tokens");
    newRequest();

    expect(DB::table('users')->where('id', $this->rina->id)->first())->toEqual($before)
        ->and(AiToken::query()->pluck('name')->all())->toBe(['Hers'])
        ->and($token->fresh()->revoked_at ?? null)->toBeNull()
        ->and(whoAmI())->toBe('Rina');

    // Their name isn't a credential.
    put('/admin/account', ['name' => 'Rina Dewi', 'email' => 'rina@example.com'])->assertSessionHasNoErrors();
    expect($this->rina->fresh()->name)->toBe('Rina Dewi');
});

it('refuses credentials saved by the app\'s own pages too, for both users', function () {
    Route::middleware('web')->post('/profile', function () {
        User::query()->findOrFail(request('id'))->forceFill(request()->only('email', 'password', 'name'))->save();
    });
    impersonating($this->rina);

    foreach ([$this->rina, $this->admin] as $user) {
        foreach ([['email' => 'new@example.com'], ['password' => 'Another-passw0rd!']] as $input) {
            postJson('/profile', ['id' => $user->id, ...$input])->assertForbidden();
            newRequest();
        }
    }
    expect($this->rina->fresh()->email)->toBe('rina@example.com')
        ->and($this->admin->fresh()->email)->toBe('admin@example.com');
    postJson('/profile', ['id' => $this->rina->id, 'name' => 'Rina D'])->assertOk();
    newRequest();
    postJson('/profile', ['id' => $this->manager->id, 'email' => 'm@example.com'])->assertOk();
    expect($this->rina->fresh()->name)->toBe('Rina D')->and($this->manager->fresh()->email)->toBe('m@example.com');
});

// The activity log.

it('records start and stop with both users, and who really did what in between', function () {
    impersonating($this->manager);
    put("/admin/users/{$this->rina->id}", ['name' => 'Rina D', 'email' => 'rina@example.com'])->assertSessionHasNoErrors();
    newRequest();
    post('/admin/impersonation/stop')->assertRedirect();
    newRequest();
    put("/admin/users/{$this->rina->id}", ['name' => 'Rina', 'email' => 'rina@example.com'])->assertSessionHasNoErrors();

    [$admin, $manager] = [(string) $this->admin->id, (string) $this->manager->id];
    expect(impersonationEvents())->toEqual([['impersonation started', $admin, $manager], ['impersonation stopped', $admin, $manager]]);
    $updates = Activity::query()->where('action', 'updated')->orderBy('id')->get();
    expect($updates)->toHaveCount(2)
        ->and((string) $updates[0]->user_id)->toBe($manager)
        ->and($updates[0]->properties['impersonator'])->toEqual(['id' => $admin, 'name' => 'Admin'])
        ->and($updates[0]->impersonator())->toBe('Admin')
        ->and((string) $updates[1]->user_id)->toBe($admin)
        ->and($updates[1]->impersonator())->toBeNull();

    newRequest();
    get('/admin/activity')->assertInertia(fn (Assert $page) => $page->where('rows.data', fn ($rows) => collect($rows)
        ->where('impersonator', 'Admin')->pluck('user')->unique()->values()->all() === ['Manager']));
});

it('looks up no more for more users in the list', function () {
    signInAs('admin@example.com');
    $count = function (): int {
        newRequest();
        DB::flushQueryLog();
        DB::enableQueryLog();
        get('/admin/users')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $few = $count();
    foreach (range(1, 8) as $i) {
        impersonationUser("User{$i}", 'member');
    }

    expect($count())->toBeLessThanOrEqual($few);
});

it('says whose panel it is, and who is really there, to a page the browser kept', function () {
    signInAs('admin@example.com');
    getJson('/admin/preferences/signed-in')->assertOk()->assertJson(['user' => $this->admin->id, 'by' => null]);
    newRequest();
    impersonate($this->rina);
    getJson('/admin/preferences/signed-in')->assertOk()->assertJson(['user' => $this->rina->id, 'by' => 'Admin']);
    newRequest();
    post('/admin/impersonation/stop');
    newRequest();
    getJson('/admin/preferences/signed-in')->assertOk()->assertJson(['user' => $this->admin->id, 'by' => null]);
    newRequest();
    post('/admin/logout');
    newRequest();
    getJson('/admin/preferences/signed-in')->assertUnauthorized();
});
