<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Sunrice\Admin\Security\AccountGuard;
use Sunrice\Admin\Security\AccountSecurity;
use Workbench\App\Models\User;

final class StringKeyUser extends Authenticatable
{
    protected $table = 'string_key_users';

    protected $guarded = [];

    protected $keyType = 'string';

    public $incrementing = false;
}

beforeEach(function () {
    usePanel();
    $this->guard = app(AccountGuard::class);
    [$this->rina, $this->budi, $this->sari] = array_map(
        fn (string $name) => User::query()->create(['name' => $name, 'email' => strtolower($name).'@example.com', 'password' => 'Secret-passw0rd!']),
        ['Rina', 'Budi', 'Sari'],
    );
});

it('leaves out locked accounts, not those without a security row or only signed out', function () {
    $this->guard->signOutEverywhere($this->budi);
    $this->guard->lock($this->rina);
    expect($this->guard->notLocked(User::query())->orderBy('id')->pluck('name')->all())->toBe(['Budi', 'Sari']);

    $this->guard->unlock($this->rina);
    expect($this->guard->notLocked(User::query())->count())->toBe(3);
});

it('counts a lock set after the query was built, also one the cache doesn\'t know', function () {
    $this->guard->isLocked($this->rina); // cached: nobody is
    $users = $this->guard->notLocked(User::query())->orderBy('id');
    AccountSecurity::query()->create(['user_id' => (string) $this->rina->id, 'locked_at' => now()]);

    expect($this->guard->isLocked($this->rina))->toBeFalse()
        ->and($users->pluck('name')->all())->toBe(['Budi', 'Sari']);
});

it('works as a subquery, also under another name inside a query on the same table', function () {
    $this->guard->lock($this->rina);
    $names = fn ($query): array => $query->orderBy('users.id')->pluck('users.name')->all();
    $allowed = $this->guard->notLocked(User::query());

    expect($names(DB::table('users')->whereIn('id', (clone $allowed)->select('id'))))->toBe(['Budi', 'Sari'])
        ->and($names(DB::table('users')->joinSub($allowed, 'allowed', 'allowed.id', '=', 'users.id')))->toBe(['Budi', 'Sari'])
        // Whose namesake "other" isn't locked: by the outer users.id it would leave out Rina instead of nobody.
        ->and($names(User::query()->whereExists($this->guard->notLocked(User::query()->from('users as other'))->where('other.id', $this->budi->id))))->toBe(['Rina', 'Budi', 'Sari'])
        ->and($names(User::query()->whereExists($this->guard->notLocked(User::query()->from('users as other'))->where('other.id', $this->rina->id))))->toBe([]);
});

it('can\'t be got around with orWhere(), before or after', function () {
    $this->guard->lock($this->rina);

    expect($this->guard->notLocked(User::query()->where('name', 'Rina')->orWhere('name', 'Budi'))->pluck('name')->all())->toBe(['Budi'])
        ->and($this->guard->notLocked(User::query()->where('name', 'Budi'))->orWhere('name', 'Rina')->pluck('name')->all())->toBe(['Budi']);
});

it('compares keys as they are, integers and strings', function () {
    foreach (["{$this->budi->id}x", "0{$this->budi->id}", 'ab'] as $id) {
        AccountSecurity::query()->create(['user_id' => $id, 'locked_at' => now()]);
    }
    expect($this->guard->notLocked(User::query())->count())->toBe(3);

    foreach (['AB', '01jfq5x8', '550e8400-e29b-41d4-a716-446655440000'] as $id) {
        StringKeyUser::query()->create(['id' => $id]);
    }
    $this->guard->lock(StringKeyUser::query()->findOrFail('01jfq5x8'));
    expect($this->guard->notLocked(StringKeyUser::query())->pluck('id')->sort()->values()->all())->toBe(['550e8400-e29b-41d4-a716-446655440000', 'AB']);
});
