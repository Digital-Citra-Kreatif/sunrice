# The panel and plugins

## Setting up the panel

Create a panel provider in your app and register it in `bootstrap/providers.php`:

```php
use Sunrice\Admin\Panel;
use Sunrice\Admin\PanelProvider;
use Sunrice\Cms\CmsPlugin;

final class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->path('admin')          // https://example.com/admin
            ->guard('web')           // the auth guard admins sign in with
            ->brand('Acme')
            ->plugin(CmsPlugin::make());
    }
}
```

This is the app's own panel, for its staff. Once it boots, it is locked: changing it later throws `PanelMisconfigured`. Other people, such as customers, can have [a panel of their own](#a-second-panel) beside it.

`brand()` is the panel's own name. Admins can give it another name, a logo, a font, a colour and their own sign-in page in Settings → Branding: see [Branding](branding.md). The name people see (in the sidebar, on the sign-in page, in emails and to AI agents) is `$panel->brandName()`.

## Customising the panel in your app

Everything a plugin adds, your app can add too, from the panel provider's `panel()` (the app's permissions and widget keys may use any prefix but a plugin's id):

| You want | Use | See |
| --- | --- | --- |
| Links in the sidebar, in a group, with an icon, for those with a permission | `$panel->navigation(NavigationItem::make(...))` | [Navigation](#navigation) |
| Admin screens to list, create and edit a model | `$panel->resources(ProductResource::class)` | [Resources](resources.md) |
| A settings page (a form on Settings) | `$panel->settings(ShopSettings::class)` | [Settings](settings.md) |
| A page of your own, in React | `$panel->routes(...)` with a permission, an Inertia page, and `$panel->bundle(...)` for its JavaScript | [Routes and pages](#routes-and-pages), [Admin pages in React](frontend.md) |
| Tiles on the dashboard | `$panel->widgets(Widget::stat(...))` | [Dashboard widgets](#dashboard-widgets) |
| Fewer tiles on the dashboard (the panel's or a plugin's) | `$panel->withoutWidgets('sunrice.activity', 'cms.setup')` | [Dashboard widgets](#dashboard-widgets) |
| Without some of the panel's own parts (AI access, Media, Users, Roles, Help) | `$panel->aiAccess(false)`, `->mediaLibrary(false)`, … | [Turning built-in parts off](#turning-built-in-parts-off) |
| A dashboard of your own | `$panel->dashboard(...)` | [Your own dashboard](#your-own-dashboard) |
| Permissions and roles for your screens | `$panel->permissions(...)`, `$panel->defaultRole(...)` | [Permissions](permissions.md) |
| The panel's name, logo and colours | Settings → Branding | [Branding](branding.md) |

A small app needs no plugin class: a sidebar link to a page of its own is

```php
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Sunrice\Admin\Assets\PluginBundle;
use Sunrice\Admin\Navigation\NavigationItem;
use Sunrice\Admin\Permissions\Permission;

public function panel(Panel $panel): Panel
{
    return $panel
        ->plugin(CmsPlugin::make())
        ->permissions(Permission::make('reports.view', 'View reports', 'Reports'))
        ->navigation(NavigationItem::make('reports')->label('Reports')->url('reports')
            ->icon('chart-column')->group('Insights')->sort(20)->permission('reports.view'))
        ->routes(fn () => Route::get('reports', fn () => Inertia::render('App/Reports', [
            'totals' => Report::totals(),
        ]))->name('reports.index')->middleware('can:reports.view'))      // sunrice.admin.reports.index
        ->bundle(PluginBundle::make('app')->module(asset('vendor/app/admin.js'))->pages('App/'));
}
```

with the page `App/Reports` in the app's own bundle, built with `@imajiner/admin-sdk` as [Admin pages in React](frontend.md) shows.

### Turning built-in parts off

Everything the panel adds is on by default. The panel provider (or the config file, where it says so) turns parts off for everyone:

| Part | Turn it off with | What goes | See |
| --- | --- | --- | --- |
| AI access | `$panel->aiAccess(false)` | The **AI access** page, its `sunrice.ai.*` permissions, the MCP endpoint and `sunrice:ai-token` | [AI access](ai.md) |
| The MCP endpoint only | `ai.enabled => false` in `config/sunrice-admin.php` | The endpoint stops answering; the **AI access** page stays | [Configuration](configuration.md#ai-access) |
| Media | `$panel->mediaLibrary(false)` | The **Media** page and its `sunrice.media.*` permissions; the library still works from code and in media fields | [Media](media.md#the-media-page) |
| Users, Roles | `$panel->userResource(null)`, `$panel->roleResource(null)` | That screen and its permissions | [Users](users.md#changing-the-screens) |
| Dashboard tiles | `$panel->withoutWidgets(...)`, or `$panel->dashboard(...)` for a dashboard of your own | Those tiles | [Hiding widgets](#hiding-widgets) |
| Recording activity | `activity.enabled => false` in `config/sunrice-admin.php` | New lines in the activity log and security events (the **Activity log** page stays) | [Configuration](configuration.md#edit-locks-and-the-activity-log) |

```php
public function panel(Panel $panel): Panel
{
    return $panel
        ->plugin(CmsPlugin::make())
        ->aiAccess(false)
        ->mediaLibrary(false)
        ->withoutWidgets('cms.setup');
}
```

Other pages are hidden from people by their permissions, not switched off: take `sunrice.docs.view` (**Developer docs**), `sunrice.guide.view` (**Guide**) or `sunrice.activity.view` (**Activity log**) off a role in Roles, and its users no longer see the page in the sidebar or open it. Super admins have every permission, so they always see them. See [Help pages](#help-pages) and [Roles and permissions](permissions.md).

## A second panel

A panel for people who aren't staff, such as an app's customers, is a second panel provider with an id: a **named panel**. Register it in `bootstrap/providers.php` beside the first one, in any order.

```php
use App\Models\User;
use Sunrice\Admin\Panel;
use Sunrice\Admin\PanelProvider;

final class CustomerPanelProvider extends PanelProvider
{
    protected string $id = 'customer';           // its routes are sunrice.customer.*

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->path('app')                        // https://example.com/app
            ->guard('customer')                  // a guard of its own, in config/auth.php
            ->access(fn (User $user): bool => $user->hasVerifiedEmail())
            ->signIn(function (string $returnTo) {
                session()->put('url.intended', $returnTo);

                return to_route('login');        // the app's own page, which ends with redirect()->intended()
            })
            ->accountUrls(                       // the app's own pages, in the user menu
                signOut: fn (): string => route('logout'),
                profile: fn (): string => route('profile'),
            );
    }
}
```

| It needs | Which |
| --- | --- |
| `$id` | Lowercase letters, numbers and dashes. Not `ai`, nor a word other routes are named with (`sunrice.{id}.*`). |
| `path()` | Not the same as another panel's, inside it or around it. |
| `guard()` | Not the default panel's, but with the same user model: locks and preferences know a user by id. |
| `access()` | Who may open it, asked on every request. Only `true` lets someone in; others see "Not allowed". |
| `signIn()` | Where guests go, and accounts that were locked or signed out everywhere. It gets the address to come back to: the page they asked for or, from a form, the page it was on, and always one of this panel's. |
| `accountUrls()` | Where **Log out** leads: a POST route of the app's that signs out of this panel's guard, posted as an ordinary form with its CSRF token. `profile:` is where **Your account** leads; without it the menu doesn't have that. |

Without one of them the app doesn't boot (`PanelMisconfigured`).

It starts empty: a dashboard, a 404 page, and the signed-in user's own language and table preferences. Add to it with `resources()` ([below](#resources-in-a-named-panel)), `dashboard()`, `widgets()`, `navigation()`, `routes()`, `share()`, `bundle()`, `commandSearch()` and plugins that use only those, and let AI agents in with `aiAccess()` ([below](#ai-agents-in-a-named-panel)). Everything of the staff's stays out, and the app doesn't boot with it there: permissions and roles, users, settings, media, docs and guides, and edit locks.

- **Rights.** Nobody has the default panel's permissions in a named panel, whatever their roles, and super admins have no bypass there: `$user->can('shop.orders.view')` is false. Policies and gates of your own work as everywhere. Guard each page with what it shows: query the signed-in user's own records.
- **Sign-ins are separate.** Signing in to one panel never opens another, also for someone who is both staff and customer. Logging out of the staff's panel ends the whole session, so both.
- **Which panel is `app(Panel::class)`?** On a named panel's pages, that one. Everywhere else, also in queued jobs, commands and the site's own pages, the default one.
- **Preferences** (columns, page size, language) are kept for each panel, also for the same person and the same key.
- **The activity log** has what people change there, with the panel's id in `via`. The staff's activity page says it in words: **Customer panel** for `customer`.

After removing a named panel, run `php artisan route:clear` or `route:cache`. Its addresses left in an old route cache answer 404.

### The look of a named panel

It looks finished with nothing set: the app's name (`app.name`), its first letter as the icon, and the panel's own typeface and colours. Settings → Branding, `sunrice-admin.font` and `sunrice-admin.theme` are the staff's panel's and never reach it, nor does its look reach theirs.

```php
$panel
    ->brand('Example Hosting')                // the sidebar, browser tabs and emails
    ->logo('images/customer-logo.svg')        // a file in public/; add wide: true for one with the name in it
    ->theme('css/customer.css')               // a stylesheet in public/, after the panel's own
    ->bundle(PluginBundle::make('customer')
        ->publishedFrom(base_path('customer-ui/dist'), public_path('vendor/customer'))
        ->module('admin.js')->style('admin.css')->pages('Customer/'))
    ->layout('Customer/Layout')               // a frame of its own in place of the sidebar and header
    ->replacePages(['Dashboard' => 'Customer/Home']);
```

A square logo is the browser's icon too. The theme sets [the panel's tokens](frontend.md#design-language):

```css
:root { --primary: #0f766e; --primary-foreground: #fff; }
.dark { --primary: #5eead4; --primary-foreground: #042f2e; }
```

`replacePages()` takes the place of a page of the panel's own, with the same page data: `Dashboard`, `Resources/Index` (a list) and `Resources/Edit` (a form, also for a new record). The error page stays the panel's, so that it shows when a bundle can't.

`layout()` names a page of a bundle that shows its `children`. Messages, the errors of a refused form, **Leave without saving?** and Ctrl/Cmd+K stay outside it, so a frame can't lose them. It has the page data every page has; menu addresses are relative to the panel:

```tsx
import type { ReactNode } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { adminUrl, definePlugin } from '@imajiner/admin-sdk';

function Layout({ children }: { children: ReactNode }) {
    const { sunrice, navigation } = usePage<any>().props;
    const { signOut, profile, token } = sunrice.accountUrls;

    return (
        <>
            <header>
                {sunrice.brand}
                {navigation.flatMap((group: any) => group.items).map((item: any) => <Link key={item.url} href={adminUrl(item.url)}>{item.label}</Link>)}
                {profile && <a href={profile}>Your account</a>}
                <form method="post" action={signOut}>
                    <input type="hidden" name="_token" value={token} />
                    <button>Sign out</button>
                </form>
            </header>
            <main>{children}</main>
        </>
    );
}

definePlugin({ pages: { 'Customer/Layout': Layout } });
```

The app doesn't boot with a page to replace that the panel doesn't have, or a page none of its bundles has (`->pages('Customer/')`). In the console, so also as you deploy, and with `APP_DEBUG` on, it also looks the page up in the bundle's built files (write its name whole in `definePlugin()`), and checks that a route answers each of `accountUrls()`: a misspelled one is a message then, not a blank page or a 404 for your customers. Their closures run then too, with nobody signed in.

### Resources in a named panel

A [resource](resources.md) there has no permissions and no policy: its own `can()` and `query()` are the whole rule, and it needs both.

```php
final class SiteResource extends Resource
{
    protected static string $model = Site::class;

    // Which records there are for the person signed in: the list, its search, filters and counts, the export and every address.
    public static function query(): Builder
    {
        return parent::query()->where('user_id', auth()->id());
    }

    // What they may do: view, create, update, delete, export, or an action's ability. Only true allows it.
    public static function can(Authorizable $user, string $ability, ?Model $record = null): bool
    {
        return in_array($ability, ['view', 'create', 'update'], true);
    }

    public static function newRecord(): Model
    {
        return new Site(['user_id' => auth()->id()]);
    }

    // form() and table() as in any resource
}
```

A record outside `query()`, or one `can()` refuses to "view", answers like one that doesn't exist: 404. What they may see but not do is 403. Say which records there are in `query()`, not only in `can()`: totals are counted from it, so a record that only `can()` hides is left out of the rows but not out of "1 of 2".

The app doesn't boot with a resource there that:

- has no `can()` or `query()` of its own, or is in the default panel too. Write one for each panel; they may have the same key and model;
- has a `MediaPicker`, or a `RichText` without `->images(false)`: the media library is the staff's;
- has a relation field without `->query()`. Give it the records the person may choose; one outside them that the staff chose isn't shown, and stays when the person saves;
- has a field with `->unique()`, or with a `unique` or `exists` rule in `->rules()`, also a narrowed one: it would tell that someone else has the value. Check it in `validateRecord()`, among the person's own records;
- has a column that reads a relation (`Column::make('site.name')`). Give it a `->state()` that checks the related record; the relation is still loaded for the whole page at once, and the column isn't searched:

  ```php
  Column::make('site.name')->state(fn (Deploy $deploy) => $deploy->site?->user_id === auth()->id() ? $deploy->site->name : null)
  ```

- has another field than a relation field with a relation's name and no `->loadUsing()`, or a filter or default sort with a dot in its name. A filter may have one with its own `->query()`.

To check them, `form()` and `table()` are also made once when the app boots, with nobody signed in: put what depends on the person in closures. The rules a closure gives, as in `Rule::when(…, fn () => [...])`, and those of a field you wrote are checked when the form is sent: a `unique` or `exists` among them is an error page, whatever was typed.

The rest of what you write is yours to narrow, because the panel can't see into it: a filter's or a `Select`'s own options and queries, a column's `->state()`, an attribute of the model that reads a relation, actions, cards and links, fields you wrote yourself, and what a validation closure or a rule class of your own looks up. In a query put `orWhere()` inside a group, `->where(fn (Builder $query) => $query->where(...)->orWhere(...))`; one beside the person's own condition would undo it, so the page answers with an error instead. `whereRaw('a or b')` isn't noticed: give it its own brackets.

### AI agents in a named panel

A named panel has no AI access until its provider asks for it, and then only the tools it lists:

```php
return $panel
    // …
    ->aiAccess()
    ->tools(ListSites::class, RenameSite::class)
    ->aiInstructions('A site belongs to one person. Ask before renaming one.');
```

This adds its MCP endpoint, `{path}/mcp` (`https://example.com/app/mcp`), and the page **AI access** in its menu, where people create, see and revoke their own tokens for this panel. `sunrice-admin.ai.enabled` turns both off, with the staff's endpoint.

- **A token belongs to the panel it was made in** and works only at that panel's endpoint. Everywhere else it's an unknown token, whoever's it is. `AiToken::issue()` and `CreateAiToken` make one for the current panel.
- **Every call asks again** whether `access()` lets the person in, their account isn't locked or signed out everywhere since, and the token stands. If not, the very next call is refused. Every refusal is the same `401`, so it doesn't tell why.
- **Nothing of the staff's is there**: none of their tools, instructions, docs or uploads, and no tools for the panel's resources. The app doesn't boot with a tool the default panel also has. An agent on the server itself (`mcp:start`) works in the staff's panel only.
- **Your tools are the guard**, as `can()` and `query()` are for a resource: find records through the signed-in person's own query, and answer the same for one that isn't theirs as for one that doesn't exist. `$this->can('sunrice.…')` is false for everyone. Mark a tool that only reads with `#[IsReadOnly]`: a read-only token gets only those.
- **The activity log** has the token's name in `via`, and the panel in the line's properties (`Activity::panelId()`). The staff's activity page shows both. The person's page on Users says how many tokens they have in each panel, and **Revoke AI tokens**, **Sign out everywhere** and **Lock account** end them all.
- **Limits** are for each person in each panel, across their tokens there (`ai.requests_per_minute`). A person can make 10 tokens a minute. Refused calls count for the address they come from (`ai.preauth_requests_per_minute`), for each panel.
- **No emails to the staff** about a token that was created or used from a new address: both are only in the activity log. The other [security alerts](security.md#email-alerts) stay.

See [Tools from plugins and apps](ai.md#tools-from-plugins-and-apps) for writing one.

## Writing a plugin

A plugin implements `Sunrice\Admin\Contracts\Plugin`, or extends `Sunrice\Admin\BasePlugin`:

```php
use Sunrice\Admin\BasePlugin;
use Sunrice\Admin\Navigation\NavigationItem;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Permissions\Permission;

final class ShopPlugin extends BasePlugin
{
    public function id(): string
    {
        return 'shop';
    }

    public function requires(): array
    {
        return ['cms']; // products are CMS entries
    }

    public function register(Panel $panel): void
    {
        $panel
            ->permissions(Permission::make('shop.orders.view', 'View orders', 'Shop'))
            ->navigation(
                NavigationItem::make('shop.orders')->label('Orders')->url('shop/orders')
                    ->icon('receipt')->group('Shop')->permission('shop.orders.view'),
            )
            ->share('shop', fn () => ['currency' => 'IDR']);
    }
}
```

A complete example (a resource, settings, a React page, a widget, an AI tool, docs and a guide) and how to test it with Testbench are in [Writing a plugin: the Shop example](plugins.md).

When the panel boots it calls `register()` on every plugin, each plugin's requirements before the plugin itself, checks what they declared, then calls `boot()` in the same order.

| Rule | When it's broken |
| --- | --- |
| Plugin ids are unique, lowercase, and not `sunrice` (the panel's own prefix). | `PanelMisconfigured` when the plugin is added. |
| Every plugin in `requires()` is on the panel, with no circular requirements. | `PanelMisconfigured` at boot, naming the missing plugin or the circle. |
| A plugin's permissions start with its id (`shop.…`); the app may not use a plugin's prefix. | `PanelMisconfigured` at boot. |
| A plugin's widget keys start with its id (`shop.…`); the app's may not use a plugin's id; every widget has `data` and says who sees it (`permission()`, `visible()` or `everyone()`). | `PanelMisconfigured` when it's registered. |
| Navigation keys, widget keys, permission names, shared data keys and bundle ids are unique; the panel's own shared data keys (`sunrice`, `auth`, `navigation`, `flash`, `errors`) are reserved. | `PanelMisconfigured`, naming the plugin that registered the duplicate. |
| Submenu items point to an existing parent, one level deep. | `PanelMisconfigured` at boot. |
| A settings page's key (`settingsPage()`) is no settings section's and no other page's. | `PanelMisconfigured` at boot. |

## Navigation

`NavigationItem::make($key)` takes a label, a `url` relative to the panel path, an `icon` (one of the names below), a `group`, a `parent` (another item's key, for a submenu), a `sort` (lower first, 100 by default) and a `permission`. An item without a permission is shown to everyone who can open the panel. Hiding a parent hides its submenu. Labels and groups are said in the panel's language ([panel languages](languages.md)); `->verbatim()` shows a label that is data (a collection's title) as written.

**Icons.** Navigation items and widgets name one of these Lucide icons; any other name shows a dot: `blocks`, `book-open`, `bot`, `boxes`, `briefcase`, `calendar`, `calendar-check`, `calendar-days`, `calendar-x`, `chart-column`, `clipboard-list`, `coins`, `contact`, `credit-card`, `database`, `external-link`, `file-text`, `folder`, `globe`, `history`, `home`, `image`, `inbox`, `layout-grid`, `layout-template`, `library`, `life-buoy`, `link`, `list-tree`, `mail`, `map-pin`, `megaphone`, `message-square`, `newspaper`, `package`, `receipt`, `search`, `settings`, `shield`, `shirt`, `shopping-bag`, `shopping-cart`, `star`, `tag`, `tags`, `truck`, `users`, `warehouse`, `wrench`.

A page that belongs with the settings (a plugin's own React page, not a `Settings` class) is best registered with `$panel->settingsPage($key, $label, $controller, $permission, after: 'site')` ([Settings](settings.md#a-settings-page-of-your-own)): it gets the address `settings/{key}` like the sections, its routes (`sunrice.admin.settings.{key}.edit` and `.update`, behind the permission) and its place in the Settings menu. A page with an address of its own goes in the **Settings menu** instead of the sidebar with `->inSettings($after)`: it's listed among the settings sections, right after the section whose key is `$after` (`'site'`), or at the end without one, for users who pass its `permission()`/`visible()`. Either way, the sidebar's **Settings** item shows (and opens the first entry) even when that page is all a user may open, and it's marked current on the page. `$panel->settingsNavigation($user)` gives the menu, `[['key', 'label', 'url'], …]`: pass it to the page and render it with `SettingsLayout` (or `SettingsNav`) from `@imajiner/admin-sdk/ui` ([frontend](frontend.md)), so the page shows the same menu as the settings sections. The CMS's Settings → SEO is one:

```php
$panel->settingsPage('seo', 'SEO', SeoController::class, 'cms.settings.site', after: 'site');
// In its controller: Inertia::render('Cms/Seo/Edit', ['settingsNav' => $panel->settingsNavigation($request->user()), …])
// In its page: <SettingsLayout items={settingsNav} current="seo">…</SettingsLayout>
```

Your app adds its own items the same way, in the panel provider: `$panel->navigation(NavigationItem::make('reports')->label('Reports')->url('reports')->icon('chart-column')->group('Insights')->permission('reports.view'))`. A `group` the panel or a plugin already uses (`Content`, `Administration`) puts the item among theirs; a new name makes a new group in the sidebar, which people can fold away (remembered in their browser). Give the page behind the link a route ([Routes and pages](#routes-and-pages)) that checks the same permission.

Items made from data (one per record) come from `navigationUsing()`, worked out on each page rather than at boot, so new and renamed records show at once. Keep the closure cheap (it runs on every page; cache what it reads), and give each item its own `permission()` or `visible()`. The CMS lists its collections and taxonomies this way.

```php
$panel->navigationUsing(fn () => Shop::query()->get()->map(
    fn (Shop $shop) => NavigationItem::make("shop-{$shop->handle}")->label($shop->name)
        ->url("shops/{$shop->handle}")->group('Shops')->permission("shop.{$shop->handle}.view")));
```

## Dashboard widgets

The dashboard shows the widgets the panel and its plugins register, the ones the user may see, in a grid of three columns (one on phones). The panel draws them from data alone, so a plugin adds one without JavaScript (plugin bundles load only on their own pages). There are three kinds of tile, made with `Sunrice\Admin\Dashboard\Widget`, and [notices](#notices), alerts above them:

```php
use Illuminate\Contracts\Auth\Access\Authorizable;
use Sunrice\Admin\Dashboard\Widget;

$panel->widgets(
    Widget::stat('shop.revenue')->title('Revenue today')->icon('receipt')->link('shop/orders')
        ->permission('shop.orders.view')->sort(15)
        ->data(fn (Authorizable $user): array => [
            'value' => Order::query()->whereDate('created_at', today())->sum('total'),
            'delta' => '+12% on yesterday', 'trend' => 'up',
        ]),
    Widget::list('shop.orders')->title('Latest orders')->span(2)->link('shop/orders', 'All orders')->empty('No orders yet.')
        ->permission('shop.orders.view')
        ->data(fn (Authorizable $user): array => ['rows' => Order::query()->latest()->limit(8)->get()->map(fn (Order $order) => [
            'title' => $order->number, 'meta' => $order->customer_name, 'url' => "shop/orders/{$order->id}",
            'badge' => $order->status_label, 'tone' => $order->paid ? 'success' : 'warning',
            'at' => $order->created_at?->toIso8601String(),
        ])->all()]),
    Widget::cards('shop.help')->title('Getting started')->everyone()
        ->data(fn (): array => ['cards' => [['title' => 'Add a product', 'text' => 'Name, price and photos.', 'url' => 'shop/products/create', 'icon' => 'package']]]),
);
```

Each takes a `title`, a `description` (a line under it), an `icon` (a lucide name, as navigation takes), a `link` (the stat itself, or a list's "See all", with an optional label), `empty` (what a list or cards widget says with nothing in it), `sort` (lower first, 100 by default), `span` (1, 2 or 3 columns on wide screens), and `permission` and/or `visible(fn (Authorizable $user): bool)`, as navigation items do. Every widget must say who sees it: one with neither is refused when it's registered (`PanelMisconfigured`), and `everyone()` shows one to everybody who opens the panel on purpose. A plugin's keys start with its id and a dot.

`data` returns, by kind:

| Kind | Data |
| --- | --- |
| `stat` | `value` (a number or short text), optional `delta` ("+3 this week"), `trend` (`up` or `down`), `description`. |
| `list` | `rows`, each a `title` with optional `meta`, `url`, `badge`, `tone` (`neutral`, `success`, `warning`, `danger`) and `at` (an ISO 8601 time, shown as "5 minutes ago"); optional `count`, shown beside the title. |
| `cards` | `cards`, each a `title` with optional `text`, `url` and `icon`. |
| `notice` | `text`, optional `tone` (`warning`, the default, or `danger`), `url` and `label`; or `null` (see [Notices](#notices)). |

URLs are relative to the panel's path (`shop/orders`), or start with `/` or `http(s)://`; anything else is dropped. Lists and cards show at most 20 items.

The page arrives with the widgets' definitions and paints at once; `data` runs afterwards, in a deferred request (`Inertia::defer`), one request per plugin and one for the panel's and the app's widgets, with placeholders meanwhile. It runs only for users who may see the widget, so it may query what it needs, but keep it to a query or two (no queries per row). A widget whose `data` throws, or returns something of the wrong shape, is reported (`report()`, so it's logged) and shown as unavailable; the rest of the dashboard is unaffected.

`$panel->widgetsFor($user)` gives the widgets a user sees, in order, and `$widget->resolve($user)` runs and checks one's data, for tests. The panel's own widgets are `sunrice.media` (the media library's size, with `sunrice.media.view`) and `sunrice.activity` (the last eight lines of the activity log, with `sunrice.activity.view`). The CMS adds its own (see [Collections](../../cms/docs/collections.md#the-dashboard)).

Each card has a fold button in its header (*Collapse* / *Expand*): a folded card shows just its header (title, icon and a list's count) and its body folds away with a short animation (none for people who asked their system for reduced motion). What each user folded is a [preference](preferences.md), `dashboard.collapsed` (the widgets' keys), so it follows them to every browser; a widget they can no longer see drops out of it. A folded widget's `data` still loads with the others (its count shows in the header), so opening it is instant.

### Notices

`Widget::notice($key)` is no tile: it's a full-width alert at the top of the dashboard, above the greeting and the tiles, for something the user should know about now, such as a setting that may be a mistake. It shows its `title` (optional) in bold, the `text` its data gives, and a link button (`link($url, $label)`, or the data's own `url` and `label`, "Open" without one):

```php
Widget::notice('shop.test-mode')->title('Payments are in test mode')->link('settings/shop', 'Open shop settings')
    ->permission('shop.settings')
    ->data(fn (Authorizable $user): ?array => app(ShopSettings::class)->testMode
        ? ['text' => 'Orders placed now aren\'t charged. Turn test mode off before the shop opens.', 'tone' => 'warning']
        : null);
```

Its `data` decides whether there's anything to say: return `null` and nothing shows (no empty box, no placeholder). So it runs with the page instead of deferred, and only for users who may see the notice (its `permission()` or `visible()`, as any widget's; one without either is refused): keep it to a cheap check, such as a setting or a config value, not a query that takes time. The `tone` is `warning` (amber, the default) or `danger` (red); anything else is `warning`. `text` is required (a notice with something to show must say it), and the data's `'url' => null` leaves out the widget's link, for a case where it doesn't help. Links follow the same rules as other widgets' (unsafe ones are dropped). Notices come in their `sort` order, can't be folded, and are hidden with `withoutWidgets()` like the rest; one whose `data` throws is reported and left out. The page gets them as `notices` (key, title, text, tone, link), and `$widget->resolve($user)` gives the same, or null, for tests.

The CMS adds one, `cms.seo.noindex`, when the site asks search engines not to index it (see [Collections](../../cms/docs/collections.md#the-dashboard)).

### Hiding widgets

`$panel->withoutWidgets(...$keys)`, in your panel provider, takes widgets off the dashboard for everyone, the panel's own or a plugin's, however late the plugin registers them:

```php
$panel->withoutWidgets('sunrice.activity', 'cms.setup', 'cms.submissions');
```

Their `data` never runs. A key nothing registers is ignored (a plugin you don't install), and only the app may hide widgets (a plugin that calls it is refused). The keys are the panel's `sunrice.media` and `sunrice.activity`, and the CMS's `cms.seo.noindex`, `cms.setup`, `cms.collections`, `cms.review`, `cms.recent-edits`, `cms.comments`, `cms.scheduled` and `cms.submissions`; `$panel->getWidgets()` lists every registered one, and `$panel->getHiddenWidgets()` the hidden keys. To hide a widget from some people only, it's their permissions that decide (each widget names the one it needs).

### Your own dashboard

`$panel->dashboard($action)` replaces the panel's home page (`/admin`, the logo and *Dashboard* links, where people land after signing in) with your own. It takes what a route takes: a closure, an invokable controller's class or `[Controller::class, 'method']`. The route keeps its name, `sunrice.admin.dashboard`, and stays behind sign-in and panel access; check any further permission yourself.

```php
// A React page of your app's bundle (see Admin pages in React):
$panel->dashboard(fn () => Inertia::render('App/Dashboard', [
    'orders' => Order::query()->latest()->limit(5)->get(['id', 'number', 'total']),
]));

// A controller of yours:
$panel->dashboard(HomeController::class);

// Or straight to another admin page:
$panel->dashboard(fn () => to_route('sunrice.admin.shop.orders.index'));
```

Only the app can replace the dashboard (a plugin that calls it is refused); `$panel->hasOwnDashboard()` says whether it did. Without it, the dashboard is the panel's widgets page.

## Routes and pages

`$panel->routes(fn () => ...)`, from a plugin's `register()` or your panel provider, adds routes for signed-in users who may open the panel (the `sunrice.access` permission), under the panel's path and named `sunrice.admin.…`. Give each one its own permission as well (`->middleware('can:shop.orders.view')`, or a middleware of yours that decides): the panel's tests assert that every `sunrice.admin.*` route is behind sign-in and panel access, and the CMS's that each of its routes names a permission or content check. Plugin pages in React are explained in [Admin pages in React](frontend.md).

### Error pages

Under the panel's path, a 403, 404, 419 (the page expired) or 500 is the panel's own **Error** page, inside the admin layout for someone signed in, and the right status code. That covers `abort(403)`, a refused policy, a record that isn't found and an address the panel doesn't know (the panel's fallback route `sunrice.admin.missing`, after every other route; guests go to the login page). Requests that want JSON still get JSON, a 500 with `APP_DEBUG=true` keeps the framework's page with the stack trace, and pages outside the panel's path are left to the app. A refused page is still a `page refused` security event. The page name `Error` belongs to the panel.

### Command palette searches

The command palette (Cmd/Ctrl+K) lists the navigation on every page. `$panel->commandSearch($id, fn () => url, $minLength = 2, $visible = null)` adds a search it asks on every page too, without loading the plugin's JavaScript: once `$minLength` letters are typed (debounced) it requests `<url>?q=…` and lists the answer's `items`, each with an `id`, a `label` and optional `description`, `group` (the heading), `icon` (a navigation icon name) and `url` (the page it opens). The route guards itself like any other (an error answer lists nothing), and should answer quickly with a handful of items. The CMS searches entries this way (`cms.entries`, `GET admin/cms/entries/search?q=`, titles in every language).

`$visible`, `fn (Authorizable $user): bool`, says who the search is for: a signed-in user it returns false for isn't given the search (it's left out of the page props' `sunrice.commandSearches`), so their palette never asks a route that would refuse them, and the browser logs no 403 at each search. Make it say what the route's guard says. Without it, every signed-in user is given the search. It's asked once per page for each search, so keep it cheap: a permission check, not a query. The CMS gives its entry search to those who may view some collection's entries.

```php
$panel->routes(fn () => Route::get('shop/orders/search', OrderSearch::class)->name('shop.orders.search')->middleware('can:shop.orders.view'));
$panel->commandSearch('shop.orders', fn () => route('sunrice.admin.shop.orders.search'),
    visible: fn (Authorizable $user) => $user->can('shop.orders.view'));
```

`$panel->getCommandSearches($user)` gives the searches for that user, as the pages share them; without a user, every one.

Search results that need the browser (an action rather than a page) use [`registerCommandSource()`](frontend.md) in the plugin's bundle.

### Rich text link sources

The rich text editor's link menu links to an address, or to something on the site a plugin offers: `$panel->richTextLinkSource($key, $label, $search, $find = null)` adds a kind of link target. The menu's **Link to** dropdown offers each source's label beside **Link** (an address); choosing one turns the address input into a search of that source (`LinkSourcePicker`, debounced: a few on focus, then titles as one types). A chosen item's link gets the item's `url` as its `href` and `data-link="<key>:<id>"`, so the plugin can give it the item's current URL where it's shown; the menu shows the item as a chip ("About us · Pages") with ✕ to choose another, and **Link** makes it a plain address again.

- `$key`: lowercase letters, numbers, `_` and `-`, starting with a letter (`entry`, `product`), unique (a second one is an error when the panel boots). Not prefixed with the plugin's id: it's part of the stored HTML.
- `$label`: the kind, singular ("Product"), translated when shown.
- `$search(string $query, Authorizable $user)`: what was typed (2 characters or more when every source is searched; when only this one is, as the CMS's Link field's picker does, anything, `''` for a few to start with) and the signed-in user; returns items `['id' => 4, 'title' => 'Blue mug', 'hint' => 'In stock', 'url' => '/shop/blue-mug']`. **Only what that user may view**: the route checks sign-in and `sunrice.access`, nothing more. The first 8 are listed; an item without an id above 0 or a title, or whose `url` isn't a path on the site or an `http(s)` address, is left out.
- `$find(array $ids, Authorizable $user)`, optional: the same items by id, for the chip of a saved link. Without it the chip names the kind only.

```php
$panel->richTextLinkSource('product', 'Product',
    fn (string $query, Authorizable $user) => $user->can('shop.products.view')
        ? Product::query()->whereLike('name', '%'.$query.'%')->limit(8)->get()
            ->map(fn (Product $product) => ['id' => $product->id, 'title' => $product->name, 'hint' => $product->sku, 'url' => $product->path()])
        : [],
    fn (array $ids, Authorizable $user) => $user->can('shop.products.view')
        ? Product::query()->whereKey($ids)->get()->map(fn (Product $product) => ['id' => $product->id, 'title' => $product->name, 'url' => $product->path()])
        : []);
```

The menu asks `GET admin/rich-text-links?q=…` (`&source=product` for one kind, where `q` may also be empty), answered as `{groups: [{key, label, items: [{link, id, title, hint, url}]}]}`, and `GET admin/rich-text-links/product:4` for a chip (`{item: {…, source}}`, or null), both behind sign-in and `sunrice.access` (`sunrice.admin.rich-text-links.search` and `.show`, 120 a minute). The editor gets the sources as the shared page data `sunrice.richTextLinks` (`[{key, label}]`). The panel stores the link as chosen; showing it with the item's current URL is the plugin's to do (the CMS does it for entries, terms and listing pages: [rich text links](../../cms/docs/fields.md#rich-text-links)). `RichTextLinkAttributes` (`Sunrice\Admin\Resources\Forms`) is the sanitiser rule that keeps `data-link` and the link's `rel` choices: see [rich text](resources.md#rich-text).

`$panel->installStep($key, fn (InstallOutput $output) => …)` adds a step to `php artisan sunrice:install`, for what a plugin needs the app to have: see [The install step](plugins.md#the-install-step).

## Help pages

The sidebar's **Help** group has two reading pages, each shown when there is something to read:

- **Guide** (`GET admin/guide/{page?}`, route `sunrice.admin.guide.show`, permission `sunrice.guide.view`): how to work in the panel, for editors and site managers, in their language.
- **Developer docs** (`GET admin/docs/{page?}`, route `sunrice.admin.docs.show`, permission `sunrice.docs.view`): how the panel and its plugins work, for developers.

Each is Markdown files from directories the panel and its plugins register, one sidebar section per directory, rendered on the server to HTML that is sanitised before it's sent (GitHub-flavoured Markdown; raw HTML is shown as text, scripts and unsafe links never pass). Pages get an **On this page** list of their `##` and `###` headings and links to the previous and next page.

```php
$panel->docs('Shop', dirname(__DIR__).'/docs');     // docs/orders.md → "shop/orders"
$panel->guide('Shop', dirname(__DIR__).'/guide');   // guide/en/orders.md, guide/id/orders.md → "shop/orders"
```

- A page is named `{slug of the title}/{file name}` and titled by its first `# ` heading. The panel registers its own as "Panel" (its package's `docs` and `guide` folders, so they ship with it), the CMS as "CMS" (`docs`) and "Website" (`guide`). A directory that doesn't exist is skipped; two registrations with one title are a `PanelMisconfigured`.
- **Guides** hold a folder per language (`en`, `id`, …). The reader picks the language with the switch at the top (`?lang=id`), and the choice is kept in the session; before that it's the app's locale or the browser's. A page missing in that language is shown in English, with a note. A leading number orders the files (`01-welcome.md` is the page `welcome`). `{panel}` reads as the panel's branded name (Settings → Branding).
- **Links** between pages are written as relative Markdown links (`[Menus](menus.md#links)`, `../admin/panel.md`) and open the page in the panel; `docs:cms/site` and `guide:website/entries` link the other set, shown as links only to readers who may open it. Links to files that aren't help pages keep only their text.
- **Images** for a guide go in its `images` folder, shared by the languages (`![The menu editor](images/menus.webp)`), and are served by `GET admin/guide/images/{section}/{file}` (`sunrice.admin.guide.image`, `sunrice.guide.view`): only `webp`, `png`, `jpg`, `gif` and `avif` files directly in that folder. Other images are left out.
- **Callouts**: a blockquote starting `[!TIP]`, `[!NOTE]`, `[!IMPORTANT]`, `[!WARNING]`, `[!CAUTION]` or `[!TECHNICAL]` (labelled "For developers") is a labelled box.

Every [default role](permissions.md#default-roles) that opens the panel (`sunrice.access`) also gets `sunrice.guide.view`; give `sunrice.docs.view` to whoever builds the site (the `administrator` role has it). The developer docs are also what AI agents read with `read_docs` ([AI access](ai.md#docs-for-agents)). The URL segments `docs` and `guide`, and the page folder `Help/`, belong to the panel.

## Shared page data

`$panel->share($key, fn () => ...)` adds data every admin page receives. The closure runs per request, only when a page is rendered, so it can be expensive without slowing anything else.

## What users own

When a user is [deleted](users.md#deleting-a-user), whoever deletes them chooses what happens to what they own. Register each kind with a key (a plugin's start with its id), a label for the dialog, how to count a user's, and what to do with it: `$mode` is `reassign` (with `$heir`), `keep` or `delete`.

```php
use Illuminate\Database\Eloquent\Model;

$panel->userContent('shop.orders', 'orders',
    fn (Model $user): int => Order::query()->where('user_id', $user->getKey())->count(),
    function (Model $user, string $mode, ?Model $heir): void {
        Order::query()->where('user_id', $user->getKey())->update(['user_id' => $heir?->getKey()]);
    });
```

It runs inside the delete's transaction, before the user row goes. `delete` means whatever fits the kind: trash it, delete it, or keep it when it can't go.

## Privileged permissions

Some permissions are worth an [email alert](security.md#email-alerts) when someone gets them, directly or through a role. The panel's own are `sunrice.users.*`, `sunrice.roles.*`, `sunrice.settings.*`, `sunrice.ai.*` (connecting agents, letting them read the error log and run commands) and `sunrice.activity.*`; a plugin adds names or patterns of its own (starting with its id):

```php
$panel->privilegedPermissions('shop.settings.*', 'shop.payouts.manage');
```
