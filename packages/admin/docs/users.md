# Users and roles

The panel comes with two screens under **Administration**, built as [resources](resources.md):

- **Users**: the users of the panel's guard (`config/auth.php`), with name, email, a new password typed twice (hashed; leave it empty when editing to keep the current one) and roles.
- **Roles**: the roles of the panel's guard and their permissions, grouped as the panel and its plugins register them (see [Roles and permissions](permissions.md)).

Their permissions are `sunrice.users.view`, `.create`, `.update`, `.delete` and `sunrice.roles.view` … Give them to the roles that should manage people; super admins have them anyway.

## Who may manage whom

Nobody can give out as much as they have, let alone more. Roles have no levels: a user or a role is **strictly below** someone when every permission it has, they have too, and they have at least one more. Side-by-side roles (an Editor and a Shop Manager, each with permissions the other lacks) are below neither. On top of the permissions above (`Sunrice\Admin\Users\PermissionRank`):

- Super admins manage every user and role.
- Anyone else may edit, delete or change the roles of a user only if that user is strictly below them (counting roles and permissions given directly). Super admins, and anyone with the same access as theirs, are out of their reach.
- They may give out, edit or delete a role only if it is strictly below them; only those roles, and permissions they have, are offered and accepted. A role they create or edit must end up strictly below them, and so must a user: roles that are each below them but together add up to their access are refused. The super admin role is out of their reach.
- Everyone may edit their own name, email and password, on the Users screen (if they may open it) or on **Your account** (`GET admin/account`, `sunrice.admin.account.edit` / `.update`, for everyone with panel access; under their name in the sidebar), where a new email address or password needs the current one. Nobody can delete their own account or change their own roles.
- The super admin role can't be edited or deleted: it may do everything anyway.
- Renaming a role keeps its users and permissions; the form warns that code checking it by name (`hasRole('editor')`, `@role('editor')`) needs the new one, and that `sunrice:roles` creates a default role again under its old name.
- A role still given to users can't be deleted: take it away from them first.

Saving a user or a role leaves alone what the form doesn't offer: roles of other guards and permissions the panel doesn't register (your app's own) stay as they are.

`PermissionRank` is public, for your own screens:

```php
use Sunrice\Admin\Users\PermissionRank;

app(PermissionRank::class)->canManageUser($admin, $user);          // strictly below $admin
app(PermissionRank::class)->canManageRole($admin, $role);          // strictly below $admin
app(PermissionRank::class)->canGrantPermissions($admin, ['shop.orders.refund']); // $admin has them all
app(PermissionRank::class)->isStrictlyBelow($admin, $permissions); // all theirs, and not all of theirs
```

## Invitations

**New user** may leave the password empty and turn on **Email an invitation**: the new user gets an email with a link to the panel's reset page to choose their own password (until then the account has an unguessable random one); the link carries `invited=1`, so the page reads **Choose your password** and ends with "Your password is set" instead of a reset's wording. The row's **Email a password link** sends a fresh link to anyone. Both go through `Sunrice\Admin\Actions\Users\InviteUser` (`handle($user, $inviter = null)`), which uses the panel's password broker (`sunrice-admin.auth.passwords`), so the link lasts as long as its reset links (`auth.passwords.*.expire`, 60 minutes by default: raise it if invitations should last longer), and records the security event `invitation sent`.

## Impersonating a user

**Impersonate** (in a row's menu on the Users screen, and on the user's Security card) opens the panel as that user, to see what they see or help them. A notice at the foot of every page names them, with **Return to …** to go back to your own account.

Who may:

- Super admins, without any setup. Any other role needs `sunrice.users.impersonate` ("Impersonate users", under Users in the role editor), and `sunrice.users.view` to reach the screen. No default role has it, `administrator` included. A [default role](permissions.md#default-roles) of your own given `sunrice.users.*` does get it: add `!sunrice.users.impersonate` to leave it out.
- Only someone [strictly below them](#who-may-manage-whom), so nobody gains a permission by it. Super admins may impersonate everyone.
- Never themselves, a locked account, someone who may not open the panel, or another user while already impersonating. AI agents can't: it takes a browser session.

**Settings → Security → Allow impersonation** (`SecuritySettings::$impersonation`, on by default) turns it off for everyone, super admins included. Whoever is impersonating at that moment is back in their own account on their next request.

While impersonating:

- The signed-in user is the impersonated one everywhere (`Auth::user()`, policies, the site too), so permissions are exactly theirs. Who is really there is kept only in the server's session.
- How either user signs in can't be changed: email, password, Fortify's two-factor columns, AI access tokens and **Sign out everywhere** are refused, also when a page of your app saves the user model. A save that skips model events (`User::query()->update()`, `saveQuietly()`) isn't seen. Their name can be changed.
- Every [activity](activity.md) line also keeps who really did it. Starting and stopping are [security events](security.md#security-events).
- Every request checks it again: the setting, the original user's permission and rank, that neither account is locked or gone, and that the original user wasn't signed out everywhere and has the same password. If the original account is no longer good, the session is signed out instead of returned. The request that ends it isn't run.

Starting and returning give the session a new id and empty it, so what your app keeps there (a cart, say) is lost. No `Login` event is fired and no "remember me" cookie or token changes. Logging out while impersonating signs out completely.

A plugin that lets people change credentials of its own (passkeys, API keys) should refuse it too:

```php
use Sunrice\Admin\Users\Impersonation;

app(Impersonation::class)->refuseCredentialChange();          // back with the reason (JSON: 403) while impersonating
app(Impersonation::class)->refuseCredentialField('email');    // the same, as a form field's error
app(Impersonation::class)->active();                          // someone is impersonating the signed-in user
app(Impersonation::class)->impersonator();                    // ['id' => '1', 'name' => 'Admin'], or null
```

## Deleting a user

What a user made shouldn't point at someone who is gone. **Delete…** on the Users screen (in the row's menu, on the edit page and for the selected users) asks what happens to it:

- **Transfer to another user**: their content moves to the user you pick. Offered are the users who may open the panel, through a role or directly, except the ones being deleted. Override `UserResource::heirs()` to offer others.
- **Keep it, without an owner** (the default): it stays, with no author or uploader.
- **Delete it**: each kind decides what that means. Uploads stay without an uploader, since other content may use them; the CMS moves their entries and comments to the trash.

The user's Security card says what they own ("Owns: 3 uploads and 12 entries"), and so does the edit page's **Delete…** ("They own 3 uploads and 12 entries."). Either way the user's AI access tokens, lock state and kept edits go with them, and roles are detached.

In code, `Sunrice\Admin\Actions\Users\DeleteUser` does the same (`REASSIGN`, `KEEP` and `DELETE`); it throws `ActionFailed` when reassigning without another user:

```php
app(DeleteUser::class)->counts($user);                            // ['entries' => 12, 'uploads' => 3]
app(DeleteUser::class)->handle($user, DeleteUser::REASSIGN, $heir);
```

Plugins and apps say what users own with `$panel->userContent()` (see [The panel and plugins](panel.md#what-users-own)). The panel registers uploads (`uploaded_by`); the CMS registers entries and comments.

## Changing the screens

Extend the resources and register yours in your panel provider, or leave either screen out with `null`:

```php
use Sunrice\Admin\Resources\Forms\{Form, Section, TextInput};
use Sunrice\Admin\Users\UserResource;

final class AdminUserResource extends UserResource
{
    public static function form(Form $form): Form
    {
        return $form->schema([
            ...parent::form(new Form)->getSchema(),
            Section::make('Profile')->schema([TextInput::make('phone')]),
        ]);
    }
}

$panel->userResource(AdminUserResource::class)->roleResource(null);
```

`roleResource(null)` (or `userResource(null)`) leaves that screen out of the panel. The permission names stay `sunrice.users.*` and `sunrice.roles.*` whichever class you use. Your user model needs Spatie's `HasRoles` trait (see [Roles and permissions](permissions.md)), and the users table the `name`, `email` and `password` columns the default form writes.
