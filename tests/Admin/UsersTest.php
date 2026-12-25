<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Sunrice\Admin\Actions\Users\DeleteUser;
use Sunrice\Admin\Activity\Activity;
use Sunrice\Admin\Ai\AiToken;
use Sunrice\Admin\Auth\LoginThrottle;
use Sunrice\Admin\Exceptions\PanelMisconfigured;
use Sunrice\Admin\Locks\KeptEdit;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Notifications\PanelInvitation;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Permissions\Permission as PanelPermission;
use Sunrice\Admin\Security\AccountGuard;
use Sunrice\Admin\Security\SecurityLog;
use Sunrice\Admin\Users\PermissionRank;
use Sunrice\Admin\Users\RoleResource;
use Sunrice\Admin\Users\UserResource;
use Sunrice\Tests\Admin\Fixtures\TestPlugin;
use Workbench\App\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;

const MANAGES_USERS = [Panel::ACCESS, 'sunrice.users.view', 'sunrice.users.create', 'sunrice.users.update', 'sunrice.users.delete', 'sunrice.roles.view', 'sunrice.roles.create', 'sunrice.roles.update', 'sunrice.roles.delete'];

beforeEach(function () {
    usePanel();
    app(SyncPermissions::class)->handle();
    Permission::findOrCreate('reports.export', 'web'); // the app's own, not registered with the panel

    $this->editorRole = Role::findOrCreate('editor', 'web')->givePermissionTo([Panel::ACCESS, 'sunrice.users.view']);
    $this->managerRole = Role::findOrCreate('manager', 'web')->givePermissionTo(MANAGES_USERS);
    $this->bossRole = Role::findOrCreate('boss', 'web')->givePermissionTo([...MANAGES_USERS, 'reports.export']);

    $this->super = person('Super', 'super-admin');
    $this->manager = person('Manager', 'manager');
    $this->editor = person('Editor', 'editor');
    $this->boss = person('Boss', 'boss');
});

function person(string $name, string ...$roles): User
{
    $user = User::query()->create(['name' => $name, 'email' => strtolower($name).'@example.com', 'password' => 'secret-password']);

    return $user->assignRole($roles);
}

/** The value of one field on a form page. */
function formField(Assert $page, string $name): ?array
{
    $fields = collect($page->toArray()['props']['sections'])->flatMap(fn ($section) => $section['fields']);

    return $fields->firstWhere('name', $name);
}

it('adds the Users and Roles screens with their permissions', function () {
    expect(array_keys(app(Panel::class)->getPermissions()))->toContain('sunrice.users.view', 'sunrice.users.delete', 'sunrice.roles.update')
        ->and(route('sunrice.admin.users.index', absolute: false))->toBe('/admin/users');

    actingAs($this->manager);
    get('/admin')->assertInertia(fn (Assert $page) => $page
        ->where('navigation.0.group', 'Administration')
        ->where('navigation.0.items.0.label', 'Users')
        ->where('navigation.0.items.1.label', 'Roles'));

    actingAs($this->editor);
    get('/admin')->assertInertia(fn (Assert $page) => $page->where('navigation.0.items', fn ($items) => collect($items)->pluck('label')->all() === ['Users']));
    get('/admin/roles')->assertForbidden();
});

it('can leave the screens out or use subclasses', function () {
    $panel = Panel::make()->userResource(null)->roleResource(null)->mediaLibrary(false)->aiAccess(false);
    $panel->boot();
    expect($panel->getResources())->toBe([])
        ->and(array_keys($panel->getPermissions()))->toBe([Panel::ACCESS, 'sunrice.activity.view', 'sunrice.activity.prune', 'sunrice.settings.branding', 'sunrice.settings.security', 'sunrice.settings.mail', 'sunrice.guide.view', 'sunrice.docs.view']);

    // The panel's own permissions come first, whoever registers theirs earlier.
    $panel = Panel::make()->mediaLibrary(false)->aiAccess(false)->permissions(PanelPermission::make('app.export', 'Export'));
    $panel->boot();
    expect(array_keys($panel->getPermissions()))->toBe([Panel::ACCESS, 'sunrice.activity.view', 'sunrice.activity.prune', 'sunrice.settings.branding', 'sunrice.settings.security', 'sunrice.settings.mail', 'sunrice.guide.view', 'sunrice.docs.view', 'sunrice.users.view', 'sunrice.users.create', 'sunrice.users.update', 'sunrice.users.delete', 'sunrice.users.impersonate', 'sunrice.roles.view', 'sunrice.roles.create', 'sunrice.roles.update', 'sunrice.roles.delete', 'app.export'])
        ->and(fn () => Panel::make()->permissions(PanelPermission::make('sunrice.users.view', 'Mine'))->boot())->toThrow(PanelMisconfigured::class, 'registered twice');

    expect(fn () => Panel::make()->userResource(Panel::class))->toThrow(PanelMisconfigured::class, 'extend '.UserResource::class);
});

it('creates users with a hashed password and roles, and keeps the password unless a new one is given', function () {
    actingAs($this->super);

    get('/admin/users/create')->assertInertia(fn (Assert $page) => expect(formField($page, 'password'))->toMatchArray(['type' => 'password', 'required' => false])
        ->and(collect(formField($page, 'roles')['options'])->pluck('value')->all())->toBe(['boss', 'editor', 'manager', 'super-admin']));

    post('/admin/users', ['name' => 'Dewi', 'email' => 'dewi@example.com', 'password' => 'A-long-passw0rd!', 'password_confirmation' => 'A-long-passw0rd!', 'roles' => ['editor']])->assertRedirect();
    $dewi = User::query()->where('email', 'dewi@example.com')->firstOrFail();
    expect(Hash::check('A-long-passw0rd!', $dewi->password))->toBeTrue()
        ->and($dewi->getRoleNames()->all())->toBe(['editor']);

    get("/admin/users/{$dewi->id}/edit")->assertInertia(fn (Assert $page) => $page
        ->where('values.password', null)
        ->where('values.roles', ['editor'])
        ->where('sections.0.fields.2.required', false));

    put("/admin/users/{$dewi->id}", ['name' => 'Dewi S', 'email' => 'dewi@example.com', 'password' => '', 'roles' => ['editor', 'manager']])->assertSessionHasNoErrors();
    $dewi->refresh();
    expect($dewi->name)->toBe('Dewi S')
        ->and(Hash::check('A-long-passw0rd!', $dewi->password))->toBeTrue()
        ->and($dewi->getRoleNames()->sort()->values()->all())->toBe(['editor', 'manager']);

    put("/admin/users/{$dewi->id}", ['name' => 'Dewi S', 'email' => 'dewi@example.com', 'password' => 'Another-passw0rd!', 'password_confirmation' => 'Another-passw0rd!', 'roles' => []]);
    expect(Hash::check('Another-passw0rd!', $dewi->fresh()->password))->toBeTrue()
        ->and($dewi->fresh()->getRoleNames()->all())->toBe([]);

    post('/admin/users', ['name' => 'X', 'email' => 'dewi@example.com', 'password' => '', 'roles' => ['nope']])
        ->assertSessionHasErrors(['email', 'password', 'roles.0']);
});

it('lists users with their roles, filtered by role, without a query per row', function () {
    actingAs($this->super);

    get('/admin/users?filters[role]=manager')->assertInertia(fn (Assert $page) => $page
        ->where('rows.total', 1)
        ->where('rows.data.0.cells', fn ($cells) => $cells['roles.name'] === 'Manager' && $cells['email'] === 'manager@example.com'));
    get('/admin/users?filters[role]=nobody')->assertInertia(fn (Assert $page) => $page->where('rows.total', 4));
    get('/admin/users?filters[role]=manager,editor')->assertInertia(fn (Assert $page) => $page
        ->where('rows.total', User::query()->whereHas('roles', fn ($q) => $q->whereIn('name', ['manager', 'editor']))->count())
        ->where('query.filters.role', ['manager', 'editor']));

    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        get('/admin/users')->assertOk();

        return count(DB::getQueryLog());
    };
    $few = $count();
    foreach (range(1, 8) as $i) {
        person("Extra {$i}", 'editor', 'manager');
    }
    expect($count())->toBe($few);
});

it('lets users manage only users strictly below them, and edit their own account', function () {
    // Another manager with the same access: side by side, not below.
    $peer = person('Peer', 'manager');
    actingAs($this->manager);

    get('/admin/users')->assertInertia(fn (Assert $page) => $page->where('rows.data', fn ($rows) => collect($rows)->mapWithKeys(fn ($row) => [$row['title'] => $row['can']])->all() === [
        'Boss' => ['update' => false, 'delete' => false],
        'Editor' => ['update' => true, 'delete' => true],
        'Manager' => ['update' => true, 'delete' => false],
        'Peer' => ['update' => false, 'delete' => false],
        'Super' => ['update' => false, 'delete' => false],
    ]));

    foreach ([$this->super, $this->boss, $peer] as $other) {
        get("/admin/users/{$other->id}/edit")->assertForbidden();
        put("/admin/users/{$other->id}", ['name' => 'x', 'email' => 'x@example.com'])->assertForbidden();
        delete("/admin/users/{$other->id}")->assertForbidden();
    }
    post('/admin/users/bulk', ['action' => 'delete', 'ids' => [$this->editor->id, $this->boss->id]])->assertForbidden();
    expect(User::query()->count())->toBe(5);

    // Only roles strictly below their own access are offered or accepted: not their own role.
    get("/admin/users/{$this->editor->id}/edit")->assertInertia(fn (Assert $page) => expect(collect(formField($page, 'roles')['options'])->pluck('value')->all())->toBe(['editor']));
    foreach (['boss', 'manager', 'super-admin'] as $role) {
        put("/admin/users/{$this->editor->id}", ['name' => 'Editor', 'email' => 'editor@example.com', 'roles' => [$role]])->assertSessionHasErrors('roles.0');
    }
    post('/admin/users', ['name' => 'New', 'email' => 'new@example.com', 'password' => 'A-long-passw0rd!', 'roles' => ['super-admin']])->assertSessionHasErrors('roles.0');

    // Roles each below them, but together as much as they have: refused too.
    Role::findOrCreate('people', 'web')->givePermissionTo([Panel::ACCESS, 'sunrice.users.view', 'sunrice.users.create', 'sunrice.users.update', 'sunrice.users.delete']);
    Role::findOrCreate('roles', 'web')->givePermissionTo([Panel::ACCESS, 'sunrice.roles.view', 'sunrice.roles.create', 'sunrice.roles.update', 'sunrice.roles.delete']);
    put("/admin/users/{$this->editor->id}", ['name' => 'Editor', 'email' => 'editor@example.com', 'roles' => ['people', 'roles']])->assertSessionHasErrors('roles');
    expect($this->editor->fresh()->getRoleNames()->all())->toBe(['editor']);
    put("/admin/users/{$this->editor->id}", ['name' => 'Editor', 'email' => 'editor@example.com', 'roles' => ['people']])->assertSessionHasNoErrors();
    expect($this->editor->fresh()->getRoleNames()->all())->toBe(['people']);

    delete("/admin/users/{$this->editor->id}")->assertRedirect();
    expect(User::query()->whereKey($this->editor->id)->exists())->toBeFalse();
});

it('never lets users delete themselves or change their own roles', function () {
    actingAs($this->super);
    delete("/admin/users/{$this->super->id}")->assertForbidden();

    get("/admin/users/{$this->super->id}/edit")->assertInertia(fn (Assert $page) => expect(formField($page, 'roles')['disabled'])->toBeTrue());
    put("/admin/users/{$this->super->id}", ['name' => 'Still super', 'email' => 'super@example.com', 'roles' => []])->assertSessionHasNoErrors();

    expect($this->super->fresh()->name)->toBe('Still super')
        ->and($this->super->fresh()->getRoleNames()->all())->toBe(['super-admin']);
});

it('edits roles and their permissions, within the editor\'s own', function () {
    actingAs($this->manager);

    get('/admin/roles')->assertInertia(fn (Assert $page) => $page->where('rows.data', fn ($rows) => collect($rows)->mapWithKeys(fn ($row) => [$row['title'] => [$row['can']['update'], $row['cells']['permissions_count']]])->all() === [
        'Boss' => [false, 10],
        'Editor' => [true, 2],
        'Manager' => [false, 9],
        // It may do everything: "All", not its 0 permissions of its own.
        'Super admin' => [false, 'All'],
    ]));

    get('/admin/roles/create')->assertInertia(fn (Assert $page) => expect(collect(formField($page, 'permissions')['options'])->pluck('value')->all())->toEqualCanonicalizing(MANAGES_USERS)
        ->and(collect(formField($page, 'permissions')['options'])->firstWhere('value', 'sunrice.users.view'))->toBe(['value' => 'sunrice.users.view', 'label' => 'View Users', 'group' => 'Users'])
        // Shown as a table of things by action; the names and what's stored don't change.
        ->and(formField($page, 'permissions')['matrix'])->toBeTrue()
        // Other actions show a short label, the full one describing them.
        ->and(collect(formField($page, 'permissions')['options'])->firstWhere('value', Panel::ACCESS))->toBe(['value' => Panel::ACCESS, 'label' => 'Open the admin panel', 'group' => 'Panel', 'short' => 'Open the panel']));

    post('/admin/roles', ['name' => 'helper', 'permissions' => [Panel::ACCESS, 'sunrice.users.view']])->assertRedirect();
    $helper = Role::findByName('helper', 'web');
    expect($helper->permissions->pluck('name')->sort()->values()->all())->toBe([Panel::ACCESS, 'sunrice.users.view']);
    // Renaming one warns about code that checks it by name; a new one has nothing to warn about.
    get("/admin/roles/{$helper->id}/edit")->assertInertia(fn (Assert $page) => expect(formField($page, 'name')['warnWhenChanged'])->toContain('hasRole(\':old\')'));
    get('/admin/roles/create')->assertInertia(fn (Assert $page) => expect(formField($page, 'name')['warnWhenChanged'])->toBeNull());

    // Permissions they don't have themselves are refused, the app's own too; so is a role as powerful as they are.
    put("/admin/roles/{$helper->id}", ['name' => 'helper', 'permissions' => ['reports.export']])->assertSessionHasErrors('permissions.0');
    put("/admin/roles/{$helper->id}", ['name' => 'helper', 'permissions' => MANAGES_USERS])->assertSessionHasErrors('permissions');
    post('/admin/roles', ['name' => 'twin', 'permissions' => MANAGES_USERS])->assertSessionHasErrors('permissions');
    expect($helper->fresh()->permissions->count())->toBe(2)
        ->and(Role::query()->where('name', 'twin')->exists())->toBeFalse();
    put("/admin/roles/{$helper->id}", ['name' => 'manager', 'permissions' => []])->assertSessionHasErrors('name');

    foreach ([$this->bossRole, $this->managerRole, Role::findByName('super-admin', 'web')] as $role) {
        get("/admin/roles/{$role->id}/edit")->assertForbidden();
        delete("/admin/roles/{$role->id}")->assertForbidden();
    }
});

it('keeps permissions the form doesn\'t offer, and never edits the super admin role', function () {
    actingAs($this->super);

    put("/admin/roles/{$this->bossRole->id}", ['name' => 'boss', 'permissions' => [Panel::ACCESS]])->assertSessionHasNoErrors();
    expect($this->bossRole->fresh()->permissions->pluck('name')->sort()->values()->all())->toBe(['reports.export', Panel::ACCESS]);

    $super = Role::findByName('super-admin', 'web');
    get("/admin/roles/{$super->id}/edit")->assertForbidden();
    delete("/admin/roles/{$super->id}")->assertForbidden();

    // A role still given to someone can't be deleted, one by one or in bulk.
    delete("/admin/roles/{$this->editorRole->id}")->assertRedirect()->assertSessionHas('error', 'The role "Editor" is still given to 1 user. Take it away from them first.');
    post('/admin/roles/bulk', ['action' => 'delete', 'ids' => [$this->editorRole->id]])->assertSessionHas('error');
    expect($this->editorRole->fresh())->not->toBeNull()
        ->and($this->editor->fresh()->getRoleNames()->all())->toBe(['editor']);

    $this->editor->syncRoles([]);
    delete("/admin/roles/{$this->editorRole->id}")->assertRedirect()->assertSessionHas('success');
    expect($this->editorRole->fresh())->toBeNull();
});

it('ranks users by their permissions, strictly', function () {
    $rank = app(PermissionRank::class);
    $peer = person('Peer', 'manager');

    expect($rank->canManageUser($this->super, $this->boss))->toBeTrue()
        ->and($rank->canManageUser($this->boss, $this->manager))->toBeTrue()
        ->and($rank->canManageUser($this->manager, $this->boss))->toBeFalse()
        ->and($rank->canManageUser($this->manager, $peer))->toBeFalse()
        ->and($rank->canManageUser($this->boss, $this->super))->toBeFalse()
        ->and($rank->canManageRole($this->boss, $this->managerRole))->toBeTrue()
        ->and($rank->canManageRole($this->manager, $this->managerRole))->toBeFalse()
        ->and($rank->canManageRole($this->manager, $this->bossRole))->toBeFalse()
        ->and($rank->canGrantPermissions($this->manager, ['reports.export']))->toBeFalse()
        ->and($rank->canGrantPermissions($this->manager, MANAGES_USERS))->toBeTrue()
        ->and($rank->isStrictlyBelow($this->manager, MANAGES_USERS))->toBeFalse()
        ->and($rank->isStrictlyBelow($this->manager, [Panel::ACCESS]))->toBeTrue()
        ->and($rank->isStrictlyBelow($this->super, [...MANAGES_USERS, 'reports.export']))->toBeTrue()
        ->and($rank->permissionsOf($this->editor))->toEqualCanonicalizing([Panel::ACCESS, 'sunrice.users.view']);
});

it('deletes a user and gives their content to someone else, keeps it or deletes it', function () {
    actingAs($this->super);
    $uploads = fn (User $user) => Media::query()->where('uploaded_by', (string) $user->id)->count();
    $photo = fn (User $user) => Media::query()->create(['disk' => 'public', 'path' => uniqid().'.jpg', 'filename' => 'x.jpg', 'mime_type' => 'image/jpeg', 'size' => 1, 'sizes' => [], 'version' => 1, 'uploaded_by' => (string) $user->id]);
    $photo($this->editor);
    $photo($this->editor);
    $photo($this->manager);
    KeptEdit::query()->create(['type' => 'shop.product', 'item_id' => '1', 'locale' => '', 'user_id' => (string) $this->editor->id, 'content' => []]);

    // The row's Delete replaces the built-in one and asks what to do.
    get('/admin/users')->assertInertia(fn (Assert $page) => $page
        ->where('rowActions', fn ($actions) => collect($actions)->firstWhere('key', 'delete')['fields'][0]['name'] === 'content'
            && collect($actions)->firstWhere('key', 'delete')['fields'][0]['default'] === 'keep'
            && collect(collect($actions)->firstWhere('key', 'delete')['fields'][1]['options'])->pluck('label')->contains('Boss'))
        ->where('rows.data', fn ($rows) => collect($rows)->every(fn ($row) => $row['title'] === 'Super' ? ! in_array('delete', $row['actions'], true) : in_array('delete', $row['actions'], true))));

    post("/admin/users/{$this->editor->id}/actions/delete", ['content' => 'nope'])->assertSessionHasErrors('content');
    // Under the field, so the dialog stays open with the choices made.
    post("/admin/users/{$this->editor->id}/actions/delete", ['content' => 'reassign'])->assertSessionHasErrors(['heir' => 'Choose another user to give their content to.']);
    post("/admin/users/{$this->editor->id}/actions/delete", ['content' => 'reassign', 'heir' => $this->editor->id])->assertSessionHasErrors('heir');
    expect($this->editor->fresh())->not->toBeNull();

    post("/admin/users/{$this->editor->id}/actions/delete", ['content' => 'reassign', 'heir' => $this->boss->id])
        ->assertSessionHas('success', 'Editor deleted. Their 2 uploads went to Boss.');
    expect($this->editor->fresh())->toBeNull()
        ->and($uploads($this->boss))->toBe(2)
        ->and(KeptEdit::query()->count())->toBe(0)
        ->and(Activity::query()->where('action', 'deleted')->where('subject_type', 'users')->count())->toBe(1);

    post("/admin/users/{$this->manager->id}/actions/delete", ['content' => 'delete'])->assertSessionHas('success', 'Manager deleted. Their 1 upload got deleted, apart from uploads, which stay without an uploader.');
    expect(Media::query()->whereNull('uploaded_by')->count())->toBe(1);

    // The edit page's and bulk delete keep the content without an owner.
    $photo($this->boss);
    delete("/admin/users/{$this->boss->id}")->assertRedirect('/admin/users');
    expect($this->boss->fresh())->toBeNull()
        ->and(Media::query()->whereNull('uploaded_by')->count())->toBe(4);
    post("/admin/users/{$this->super->id}/actions/delete", ['content' => 'keep'])->assertForbidden();

    expect(fn () => app(DeleteUser::class)->handle($this->super, 'shred'))->toThrow(InvalidArgumentException::class);
});

it('lets plugins register what users own, under their own id', function () {
    $panel = Panel::make()->plugin(new TestPlugin('shop', register: fn (Panel $p) => $p->userContent('shop.orders', 'orders', fn () => 3, fn () => null)));
    $panel->boot();
    expect(array_keys($panel->getUserContent()))->toBe(['media', 'shop.orders'])
        ->and(app(DeleteUser::class)->labels())->toBe(['uploads']);

    expect(fn () => Panel::make()->plugin(new TestPlugin('shop', register: fn (Panel $p) => $p->userContent('orders', 'orders', fn () => 0, fn () => null)))->boot())
        ->toThrow(PanelMisconfigured::class, 'start with its id');
    expect(fn () => Panel::make()->plugin(new TestPlugin('shop', register: fn (Panel $p) => $p->userContent('shop.a', 'a', fn () => 0, fn () => null)->userContent('shop.a', 'a', fn () => 0, fn () => null)))->boot())
        ->toThrow(PanelMisconfigured::class, 'twice');
});

it('shows a Security card on the user\'s page, and locks with a reason', function () {
    actingAs($this->super);
    app(SecurityLog::class)->record('logged in', $this->editor);
    Activity::query()->where('action', 'logged in')->update(['ip_address' => '203.0.113.9']);
    AiToken::query()->create(['user_id' => (string) $this->editor->id, 'name' => 'Agent', 'token_hash' => hash('sha256', 'x')]);

    post("/admin/users/{$this->editor->id}/actions/lock", ['reason' => str_repeat('x', 251)])->assertSessionHasErrors('reason');
    post("/admin/users/{$this->editor->id}/actions/lock", ['reason' => 'Password leaked'])->assertSessionHas('success', 'Account locked.');
    expect(app(AccountGuard::class)->state($this->editor))
        ->locked_reason->toBe('Password leaked')
        ->locked_by->toBe('Super');

    get("/admin/users/{$this->editor->id}/edit")->assertInertia(fn (Assert $page) => $page
        ->component('Resources/Edit', false)
        ->has('aside', 1)
        ->where('aside.0.title', 'Security')
        ->where('aside.0.blocks.0.type', 'notice')
        ->where('aside.0.blocks.0.tone', 'danger')
        ->where('aside.0.blocks.0.text', fn (string $text) => str_starts_with($text, 'Locked ') && str_ends_with($text, ' by Super'))
        ->where('aside.0.blocks.0.detail', fn (string $detail) => str_starts_with($detail, 'Password leaked · '))
        // The last login is a date the page shows in the panel's language, its IP on a line of its own.
        ->where('aside.0.blocks.1.rows', fn ($rows) => collect($rows)->pluck('value', 'label')->only(['Last login IP', 'AI access tokens'])->all() === ['Last login IP' => '203.0.113.9', 'AI access tokens' => '0']
            && collect($rows)->firstWhere('label', 'Last login')['type'] === 'datetime'
            && collect($rows)->firstWhere('label', 'Signed out everywhere')['type'] === 'datetime')
        ->where('aside.0.blocks.2.heading', 'Latest security events')
        ->where('aside.0.blocks.2.items', fn ($items) => collect($items)->firstWhere('label', 'Account locked by admin')['meta'] === 'Password leaked · by Super · IP 127.0.0.1')
        ->where('aside.0.buttons.0.url', "/admin/users/{$this->editor->id}/actions/sign-out")
        ->where('aside.0.links.0.url', "/admin/activity?type=account&subject={$this->editor->id}"));

    // Creating a user has no card; a plain resource has none.
    get('/admin/users/create')->assertInertia(fn (Assert $page) => $page->where('aside', []));
});

it('shows the wrong-password lock on the Security card', function () {
    config(['sunrice-admin.auth.throttle.per_account' => 2]);
    $throttle = app(LoginThrottle::class);
    $throttle->failed('editor@example.com', '1.1.1.1');
    $throttle->failed('editor@example.com', '1.1.1.2');

    actingAs($this->super);
    get("/admin/users/{$this->editor->id}/edit")->assertInertia(fn (Assert $page) => $page
        ->where('aside.0.blocks.0.text', 'Locked after too many wrong passwords')
        ->where('aside.0.blocks.0.tone', 'warning')
        ->where('aside.0.blocks.1.rows.0', ['label' => 'Last login', 'value' => 'No login recorded', 'type' => 'text']));
});

it('asks what happens to a user\'s content on the edit page and in bulk too', function () {
    actingAs($this->super);
    $photo = fn (User $user) => Media::query()->create(['disk' => 'public', 'path' => uniqid().'.jpg', 'filename' => 'x.jpg', 'mime_type' => 'image/jpeg', 'size' => 1, 'sizes' => [], 'version' => 1, 'uploaded_by' => (string) $user->id]);
    $photo($this->editor);
    $photo($this->manager);
    $photo($this->manager);

    // The edit page's Delete is the row's, with its questions.
    get("/admin/users/{$this->editor->id}/edit")->assertInertia(fn (Assert $page) => $page
        ->where('deleteAction.key', 'delete')
        ->where('deleteAction.fields.0.name', 'content')
        ->where('deleteAction.fields.1.name', 'heir')
        // The users being deleted aren't offered as heirs (the dialog leaves them out), and it says what they own.
        ->where('deleteAction.fields.1.withoutTargets', true)
        ->where('deleteAction.confirm', fn (string $question) => str_ends_with($question, 'They own 1 upload.')));
    get("/admin/users/{$this->boss->id}/edit")->assertInertia(fn (Assert $page) => $page->where('deleteAction.confirm', fn (string $question) => ! str_contains($question, 'They own')));
    get("/admin/users/{$this->super->id}/edit")->assertInertia(fn (Assert $page) => $page->where('deleteAction', null));

    // Run from the edit page, it goes back to the list: the page is gone.
    post("/admin/users/{$this->editor->id}/actions/delete", ['content' => 'reassign', 'heir' => $this->boss->id], ['Referer' => url("/admin/users/{$this->editor->id}/edit")])
        ->assertRedirect('/admin/users')->assertSessionHas('success', 'Editor deleted. Their 1 upload went to Boss.');
    expect(Media::query()->where('uploaded_by', (string) $this->boss->id)->count())->toBe(1);

    // Bulk: the resource's own Delete replaces the built-in one.
    get('/admin/users')->assertInertia(fn (Assert $page) => $page
        ->where('bulkActions', fn ($actions) => collect($actions)->where('key', 'delete')->count() === 1
            && collect($actions)->firstWhere('key', 'delete')['fields'][0]['name'] === 'content'));
    $other = person('Other', 'editor');
    post('/admin/users/bulk', ['action' => 'delete', 'ids' => [$this->manager->id, $other->id], 'content' => 'reassign', 'heir' => $this->boss->id])
        ->assertSessionHas('success', '2 users deleted. Their 2 uploads went to Boss.');
    expect(User::query()->whereKey([$this->manager->id, $other->id])->count())->toBe(0)
        ->and(Media::query()->where('uploaded_by', (string) $this->boss->id)->count())->toBe(3);
    post('/admin/users/bulk', ['action' => 'delete', 'ids' => [$this->boss->id], 'content' => 'reassign', 'heir' => $this->boss->id])->assertSessionHasErrors('heir');
    post('/admin/users/bulk', ['action' => 'delete', 'ids' => [$this->super->id], 'content' => 'keep'])->assertForbidden();
    expect($this->boss->fresh())->not->toBeNull();
});

it('offers a deleted user\'s content to everyone who may open the panel, and to nobody else', function () {
    // More than a thousand customers, all before the staff by name.
    $customers = array_map(fn (int $i) => ['name' => "A customer {$i}", 'email' => "customer{$i}@example.com", 'password' => 'x'], range(1, 1001));
    foreach (array_chunk($customers, 250) as $some) {
        User::query()->insert($some);
    }
    $direct = person('Direct')->givePermissionTo(Panel::ACCESS);
    $elsewhere = person('Elsewhere', Role::findOrCreate('buyer', 'web')->givePermissionTo('reports.export')->name);
    actingAs($this->super);

    $asked = [];
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        if (str_contains($query->sql, 'role_has_permissions') && str_contains($query->sql, 'exists')) {
            $asked[] = $query->sql;
        }
    });
    $offered = fn ($actions) => array_column(collect($actions)->firstWhere('key', 'delete')['fields'][1]['options'], 'label', 'value');
    $staff = collect([$this->boss, $direct, $this->editor, $this->manager, $this->super])->pluck('name', 'id')->all();
    get('/admin/users')->assertInertia(fn (Assert $page) => $page
        ->where('bulkActions', fn ($actions) => $offered($actions) === $staff)
        ->where('rowActions', fn ($actions) => $offered($actions) === $staff));
    expect($asked)->toHaveCount(1)->and(strstr($asked[0], ' from ', true))->toContain('name')->not->toContain('*')->not->toContain('password');

    post("/admin/users/{$this->editor->id}/actions/delete", ['content' => 'reassign', 'heir' => $elsewhere->id])->assertSessionHasErrors('heir');
    post("/admin/users/{$this->editor->id}/actions/delete", ['content' => 'reassign', 'heir' => $direct->id])->assertSessionHasNoErrors();
    expect($this->editor->fresh())->toBeNull();
});

it('shows on the Security card what the user owns', function () {
    actingAs($this->super);
    Media::query()->create(['disk' => 'public', 'path' => 'a.jpg', 'filename' => 'a.jpg', 'mime_type' => 'image/jpeg', 'size' => 1, 'sizes' => [], 'version' => 1, 'uploaded_by' => (string) $this->editor->id]);

    get("/admin/users/{$this->editor->id}/edit")->assertInertia(fn (Assert $page) => $page
        ->where('aside.0.blocks', fn ($blocks) => collect(collect($blocks)->firstWhere('type', 'rows')['rows'])->firstWhere('label', 'Owns')['value'] === '1 upload'));
    get("/admin/users/{$this->manager->id}/edit")->assertInertia(fn (Assert $page) => $page
        ->where('aside.0.blocks', fn ($blocks) => collect(collect($blocks)->firstWhere('type', 'rows')['rows'])->firstWhere('label', 'Owns')['value'] === 'Nothing'));
});

it('says the Security card in the panel\'s language: events, their notes and what the user owns', function () {
    actingAs($this->super);
    config(['sunrice-admin.locale' => 'id']);
    app(SecurityLog::class)->record('weak password at sign-in', $this->manager, null, ['note' => 'fails: length, mixed', 'problems' => ['length', 'mixed']]);
    app(SecurityLog::class)->record('weak password changed', $this->manager);

    get("/admin/users/{$this->manager->id}/edit")->assertInertia(fn (Assert $page) => $page
        ->where('aside.0.blocks', function ($blocks) {
            $rows = collect(collect($blocks)->firstWhere('type', 'rows')['rows']);
            $items = collect(collect($blocks)->firstWhere('type', 'list')['items']);

            return $rows->firstWhere('label', 'Miliknya')['value'] === 'Tidak ada'
                && $items->pluck('label')->all() === ['Kata sandi lemah diganti', 'Kata sandi lemah saat masuk']
                && str_starts_with((string) $items->firstWhere('label', 'Kata sandi lemah saat masuk')['meta'], 'tidak memenuhi: panjang, huruf besar dan kecil');
        }));
});

it('asks for a new password twice, unless it is left empty when editing', function () {
    actingAs($this->super);
    get('/admin/users/create')->assertInertia(fn (Assert $page) => expect(formField($page, 'password'))->toMatchArray(['confirmed' => true]));

    post('/admin/users', ['name' => 'Dewi', 'email' => 'dewi@example.com', 'password' => 'A-long-passw0rd!', 'password_confirmation' => 'a-long-passw0rd', 'roles' => []])
        ->assertSessionHasErrors('password');
    post('/admin/users', ['name' => 'Dewi', 'email' => 'dewi@example.com', 'password' => 'A-long-passw0rd!', 'password_confirmation' => 'A-long-passw0rd!', 'roles' => []])
        ->assertSessionHasNoErrors();
    $dewi = User::query()->where('email', 'dewi@example.com')->firstOrFail();

    put("/admin/users/{$dewi->id}", ['name' => 'Dewi', 'email' => 'dewi@example.com', 'password' => '', 'roles' => []])->assertSessionHasNoErrors();
    put("/admin/users/{$dewi->id}", ['name' => 'Dewi', 'email' => 'dewi@example.com', 'password' => 'New-long-passw0rd!', 'roles' => []])->assertSessionHasErrors('password');
    expect(Hash::check('A-long-passw0rd!', $dewi->fresh()->password))->toBeTrue();
});

it('creates a user with an invitation to choose their own password, and sends a fresh link later', function () {
    Notification::fake();
    actingAs($this->super);

    post('/admin/users', ['name' => 'Dewi', 'email' => 'dewi@example.com', 'password' => '', 'invite' => false, 'roles' => []])
        ->assertSessionHasErrors(['password' => 'Type a password, or turn on Email an invitation.']); // NEW-admin-3
    post('/admin/users', ['name' => 'Dewi', 'email' => 'dewi@example.com', 'roles' => []])->assertSessionHasErrors(['password' => 'Type a password, or turn on Email an invitation.']);
    post('/admin/users', ['name' => 'Dewi', 'email' => 'dewi@example.com', 'password' => '', 'invite' => true, 'roles' => []])->assertSessionHasNoErrors();
    $dewi = User::query()->where('email', 'dewi@example.com')->firstOrFail();
    expect($dewi->password)->not->toBe('')->and(Hash::isHashed($dewi->password))->toBeTrue(); // unguessable until she chooses one

    $link = null;
    Notification::assertSentOnDemand(PanelInvitation::class, function ($notification, $channels, $notifiable) use (&$link) {
        $mail = $notification->toMail($notifiable);
        $link = $mail->actionUrl;

        return $notifiable->routes['mail'] === 'dewi@example.com' && $mail->subject === 'You\'re invited to Admin' && str_contains($mail->introLines[0], 'Super made you an account');
    });
    expect(Activity::query()->where('action', 'invitation sent')->where('subject_id', (string) $dewi->id)->exists())->toBeTrue();

    // The link is the panel's reset page: Dewi chooses a password and can log in.
    $token = Str::between($link, 'reset-password/', '?');
    auth()->logout();
    // It's her first password: the page and the message say so.
    expect($link)->toContain('invited=1');
    get($link)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Auth/ResetPassword', false)->where('invited', true));
    post('/admin/reset-password', ['token' => $token, 'email' => 'dewi@example.com', 'password' => 'Dewis-own-passw0rd!', 'password_confirmation' => 'Dewis-own-passw0rd!', 'invited' => true])
        ->assertRedirect('/admin/login')->assertSessionHas('success', 'Your password is set. You can log in now.');
    expect(Hash::check('Dewis-own-passw0rd!', $dewi->fresh()->password))->toBeTrue();

    // Later: the row's "Email a password link".
    actingAs($this->super);
    post("/admin/users/{$this->editor->id}/actions/invite")->assertSessionHas('success', 'A password link is on its way to Editor.');
    Notification::assertSentOnDemandTimes(PanelInvitation::class, 2);
    get('/admin/users/create')->assertInertia(fn (Assert $page) => expect(formField($page, 'invite'))->toMatchArray(['type' => 'toggle']));
    get("/admin/users/{$dewi->id}/edit")->assertInertia(fn (Assert $page) => expect(formField($page, 'invite'))->toBeNull());
});

it('builds the invitation and password links from APP_URL, never from the request\'s Host (NEW-security-1)', function () {
    config(['app.url' => 'https://cms.example']);
    Notification::fake();
    actingAs($this->super);

    post('http://evil.example/admin/users', ['name' => 'Dewi', 'email' => 'dewi@example.com', 'password' => '', 'invite' => true, 'roles' => []])->assertSessionHasNoErrors();
    post("http://evil.example/admin/users/{$this->editor->id}/actions/invite")->assertSessionHas('success');

    $links = [];
    Notification::assertSentOnDemand(PanelInvitation::class, function ($notification, $channels, $notifiable) use (&$links) {
        $links[] = $notification->toMail($notifiable)->actionUrl;

        return true;
    });
    expect($links)->toHaveCount(2);
    foreach ($links as $link) {
        expect($link)->toStartWith('https://cms.example/admin/reset-password/')->not->toContain('evil.example');
    }
});

it('lets everyone change their own name, email and password on Your account', function () {
    $author = User::query()->create(['name' => 'Author', 'email' => 'author@example.com', 'password' => 'old-long-password']);
    $author->givePermissionTo(Panel::ACCESS);
    actingAs($author);

    get('/admin/account')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Account/Edit', false)
        ->where('values', ['name' => 'Author', 'email' => 'author@example.com']));
    get('/admin/users')->assertForbidden();

    put('/admin/account', ['name' => 'Ayu', 'email' => 'author@example.com'])->assertSessionHasNoErrors();
    expect($author->fresh()->name)->toBe('Ayu');

    // The email address or password: only with the current password, and the new one twice.
    put('/admin/account', ['name' => 'Ayu', 'email' => 'ayu@example.com'])->assertSessionHasErrors('current_password');
    put('/admin/account', ['name' => 'Ayu', 'email' => 'ayu@example.com', 'current_password' => 'wrong'])->assertSessionHasErrors('current_password');
    get('/admin/account')->assertInertia(fn (Assert $page) => $page
        ->has('errors.current_password')
        ->has('passwordRules.min')
        ->where('values.email', 'author@example.com'));
    put('/admin/account', ['name' => 'Ayu', 'email' => 'editor@example.com', 'current_password' => 'old-long-password'])->assertSessionHasErrors('email');
    put('/admin/account', ['name' => 'Ayu', 'email' => 'author@example.com', 'current_password' => 'old-long-password', 'password' => 'New-long-passw0rd!', 'password_confirmation' => 'other'])->assertSessionHasErrors('password');
    put('/admin/account', ['name' => 'Ayu', 'email' => 'ayu@example.com', 'current_password' => 'old-long-password', 'password' => 'New-long-passw0rd!', 'password_confirmation' => 'New-long-passw0rd!'])
        ->assertSessionHasNoErrors()->assertSessionHas('success', 'Your account is saved.');
    get('/admin/account')->assertInertia(fn (Assert $page) => $page
        ->missing('errors.current_password')
        ->missing('errors.password')
        ->has('passwordRules.min'));
    expect($author->fresh()->email)->toBe('ayu@example.com')
        ->and(Hash::check('New-long-passw0rd!', $author->fresh()->password))->toBeTrue()
        ->and(Activity::query()->where('source', 'security')->whereIn('action', ['email changed', 'password changed'])->pluck('action')->sort()->values()->all())->toBe(['email changed', 'password changed']);

    // Only their own: no other user's id is taken.
    put('/admin/account', ['id' => $this->editor->id, 'name' => 'Hacked', 'email' => 'ayu@example.com']);
    expect($this->editor->fresh()->name)->toBe('Editor');
});

it('shows role names as people read them', function () {
    expect(RoleResource::displayName('super-admin'))->toBe('Super admin')
        ->and(RoleResource::displayName('content_editor'))->toBe('Content editor')
        ->and(RoleResource::displayName('Listings manager'))->toBe('Listings manager');

    actingAs($this->super);
    get("/admin/users/{$this->editor->id}/edit")->assertInertia(fn (Assert $page) => expect(collect(formField($page, 'roles')['options'])->firstWhere('value', 'super-admin')['label'])->toBe('Super admin'));
});

it('lists users without hashing a password for each row', function () {
    foreach (range(1, 5) as $i) {
        person("Extra{$i}", 'editor');
    }
    actingAs($this->manager);
    Hash::spy();

    get('/admin/users')->assertOk()->assertInertia(fn (Assert $page) => $page->has('rows.data', 9));

    Hash::shouldNotHaveReceived('make');
});
