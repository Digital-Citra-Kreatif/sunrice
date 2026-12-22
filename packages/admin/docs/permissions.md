# Roles and permissions

The panel uses [spatie/laravel-permission](https://spatie.be/docs/laravel-permission). Its tables come with the panel's migrations (skipped if your app already has them), and your user model needs its trait (`sunrice:install` offers to add it):

```php
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasRoles;
}
```

## Installing

```bash
php artisan sunrice:install --roles
```

It publishes `config/sunrice-admin.php` (when you don't have it yet), runs the migrations, publishes the admin's assets (and the plugins', tagged `laravel-assets`), links `public/storage` for the media library, syncs the permissions, creates the [default roles](#default-roles) with `--roles`, and offers to create a super admin (`--no-user` skips it). It's safe to run again. When the app has no panel yet, it first writes the panel provider, and when the user model lacks `HasRoles` it offers to add it (see [Installation](installation.md#the-install-command)).

## The first admin

```bash
php artisan migrate
php artisan sunrice:make-admin   # asks for name, email and password
```

`sunrice:make-admin` creates the user (or takes an existing one by `--email`) and gives them the super admin role. Pass `--name`, `--email` and `--password` to skip the questions; leave out `--password` to keep it out of your shell history.

## Super admins

Users with the `super-admin` role may do everything: a `Gate::before` check grants every ability, including your app's own. Change the role's name with `super_admin_role` in `config/sunrice-admin.php`.

## Permissions come from code

The panel and its plugins register their permissions in PHP (`$panel->permissions(Permission::make('shop.orders.view', 'View orders', 'Shop'))`, see [The panel and plugins](panel.md)). `php artisan sunrice:sync-permissions` makes the database match:

- it creates the permissions that are missing;
- it deletes the ones that are gone, **only** under the panel's prefix (`sunrice.`) and the plugins' prefixes: your app's other permissions are left alone;
- it creates the super admin role.

It also runs after every `php artisan migrate`, so a deploy keeps them in step.

A resource registers `<prefix>.view`, `.create`, `.update` and `.delete`, and `<prefix>.export` when its table is exportable ([Resources](resources.md#who-may-do-what)): viewing a list doesn't let anyone carry it out as CSV.

Every admin route needs `sunrice.access` ("Open the admin panel"); give it to the roles that may sign in to the panel. Unknown permissions are denied.

### How the role editor shows them

Roles → Permissions shows each group as a table: a row per thing (the name without its action: `shop.orders`) and a column per standard action (`view`, `create`, `update`, `publish`, `moderate`, `delete`, `export`). A `-own` variant (`shop.orders.update-own`) is a box on an "Own orders only" line under the row, in its action's column. Any other action (`shop.orders.refund`) is a small choice on an "Also" line under the row (or the row itself when it has nothing in a column); give one with a long label a short label for it, the full label staying its tooltip and description for screen readers:

```php
Permission::make('shop.orders.refund', 'Refund orders paid by card or bank transfer', 'Shop')->short('Refund'),
```

The short label is English, said in the user's language like the label (put it in your `lang/*.json`). Names and what's stored don't change.

## Default roles

`php artisan sunrice:roles` (or `sunrice:install --roles`) creates roles to start from:

| Role | Permissions |
| --- | --- |
| `administrator` | Every permission, without the super admin's bypass of your app's own checks, except letting AI agents run commands (`sunrice.ai.run-commands`) or read the error log (`sunrice.ai.error-log`), and [impersonating users](users.md#impersonating-a-user) (`sunrice.users.impersonate`): those stay with super admins unless you give them on purpose. |
| `editor` (the CMS) | The panel, media, and all content: entries, terms, globals' values (`cms.globals.view`, `update`: not a set's title, handle or blueprint, `cms.globals.configure`, which templates rely on), menus' links (`cms.menus.view`, `update`: not a menu's title or handle, `cms.menus.configure`, nor creating or deleting menus, which templates rely on), comments. Not form submissions (they hold visitors' personal details, a job application's CV too: give `cms.submissions.view`, or one form's `cms.submissions.contact.view`, to those who answer them), structure, settings, users or roles. |
| `author` (the CMS) | The panel, viewing and uploading media, viewing and creating entries in **every** collection (`cms.entries.view`, `cms.entries.create`), editing and trashing their own, and seeing drafts on the site (`cms.entries.view-drafts`). Publishes nothing. For authors of some collections only, take away *View entries* and *Create entries* and tick *View* and *Create* under those collections' *Entries:* groups ([collections](../../cms/docs/collections.md)); or keep `author` as it is and make a second role. |
| `translator` (the CMS) | The panel, viewing media and entries, adding and editing entries' other languages, and translating forms, menus, listing titles and the site's description (Content → Translations). |

Every default role with `sunrice.access` also gets `sunrice.guide.view`, the in-panel [guide](panel.md#help-pages). Run it again after adding plugins or collections: it gives these roles the permissions they're missing. It only adds, and never what it gave that role before (it remembers, in `sunrice_settings`): permissions you give these roles in the panel stay, one you take away stays away, and a new one (a new collection's, a new plugin's) is added. So you can change the built-in roles in the panel; updates don't reset them. It also lists what each default role has beyond what its default gives today (left over from an older default, like an editor role's `cms.menus.create` and `delete`, or given on purpose), and leaves it: take it away in Roles if it's left over (`SeedRoles::extras()` returns the same, role => permissions). Plugins and your app add roles, or add to them, while the panel registers:

```php
$panel->defaultRole('cashier', ['sunrice.access', 'shop.orders.*', '!shop.orders.refund']);   // names or patterns ("*" for every one); "!" leaves some out
```

## Permissions from data

Some permissions depend on what's in the database, like the CMS's one per collection. Register them with a closure; the panel asks it when it needs them (the role editor, `sunrice:sync-permissions`):

```php
$panel->permissionsUsing(fn () => Shop::query()->get()->map(
    fn (Shop $shop) => Permission::make("shop.{$shop->handle}.orders", "Orders of {$shop->name}", 'Shops'))->all());
```

A permission per item usually gets a group per item too. Write the name as a placeholder so the group translates once, as the label does (`saidGroup()` says it in the user's language; the names in it stay as they are):

```php
Permission::make("shop.{$shop->handle}.refund", 'Refund orders', 'Orders: :shop', ['shop' => $shop->name]);
// in lang/id.json: "Orders: :shop": "Pesanan: :shop"
```

When the data changes, call `$panel->flushPermissions()` and `SyncPermissions::handle()` to create and delete them (the CMS does when collections, taxonomies and forms come and go).

When the data a permission is named after is **renamed**, rename the stored permissions instead, before anything syncs, so roles and people keep them:

```php
use Sunrice\Admin\Actions\Permissions\RenamePermissions;

app(RenamePermissions::class)->handle(['shop.north.orders' => 'shop.northwest.orders']);   // old => new; returns the old names renamed
$panel->flushPermissions();
```

A permission whose new name is already stored is left alone. The CMS does this when a collection's, taxonomy's or form's handle changes.

## Managing roles in the panel

The Users and Roles screens give out roles and permissions, and nobody can give out more than they have: see [Users and roles](users.md).
