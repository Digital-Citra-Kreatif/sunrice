<?php

declare(strict_types=1);

namespace Sunrice\Admin;

use Closure;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Sunrice\Admin\Ai\Tool;
use Sunrice\Admin\Assets\PluginBundle;
use Sunrice\Admin\Console\InstallOutput;
use Sunrice\Admin\Contracts\Plugin;
use Sunrice\Admin\Dashboard\PanelWidgets;
use Sunrice\Admin\Dashboard\Widget;
use Sunrice\Admin\Exceptions\PanelMisconfigured;
use Sunrice\Admin\Http\Controllers\DashboardController;
use Sunrice\Admin\Mail\MailBrand;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Navigation\NavigationItem;
use Sunrice\Admin\Permissions\Permission;
use Sunrice\Admin\Resources\Forms\RichTextLinkAttributes;
use Sunrice\Admin\Resources\Forms\RichTextLinkSource;
use Sunrice\Admin\Resources\RegisteredResource;
use Sunrice\Admin\Resources\Resource;
use Sunrice\Admin\Security\SecuritySettings;
use Sunrice\Admin\Settings\BrandingSettings;
use Sunrice\Admin\Settings\MailSettings;
use Sunrice\Admin\Settings\RegisteredSettings;
use Sunrice\Admin\Settings\Settings;
use Sunrice\Admin\Settings\SettingsFields;
use Sunrice\Admin\Support\Branding;
use Sunrice\Admin\Support\Say;
use Sunrice\Admin\Users\Impersonation;
use Sunrice\Admin\Users\RoleResource;
use Sunrice\Admin\Users\UserContent;
use Sunrice\Admin\Users\UserResource;
use Symfony\Component\HttpFoundation\Response;

/**
 * The admin panel: where it lives, who can sign in, and everything the
 * app and its plugins add to it. Configured once, in the app's panel
 * provider (see PanelProvider), then locked when it boots.
 *
 *     Panel::make()
 *         ->path('admin')
 *         ->brand('Acme')
 *         ->plugin(CmsPlugin::make());
 *
 * @api
 */
final class Panel
{
    /** The permission prefix of the panel itself; no plugin may use it. */
    public const CORE = 'sunrice';

    /** The permission to open the panel at all. */
    public const ACCESS = 'sunrice.access';

    /** The panel's own pages a named panel shows, which replacePages() may swap. Its error page isn't one: it must show when a bundle can't. */
    private const REPLACEABLE_PAGES = ['Dashboard', 'Resources/Index', 'Resources/Edit'];

    /** Page data keys the panel itself shares with every page. */
    private const RESERVED_SHARED = ['sunrice', 'auth', 'navigation', 'flash', 'errors'];

    /** Page folders of the panel's own React pages; plugin bundles use others. */
    private const RESERVED_PAGES = ['Auth/', 'Dashboard/', 'Users/', 'Roles/', 'Settings/', 'Media/', 'Activity/', 'Security/', 'Resources/', 'Help/', 'Account/', 'Error'];

    /** The id of the app's own panel, the staff's; every other panel is a named one (PanelProvider). */
    public const DEFAULT = 'admin';

    private string $id = self::DEFAULT;

    private string $path = 'admin';

    private string $guard = 'web';

    private string $brand = 'Admin';

    /** @var Closure|null who may open a named panel (access()) */
    private ?Closure $access = null;

    /** @var (Closure(string): Response)|null where a named panel's guests go (signIn()) */
    private ?Closure $signIn = null;

    /** @var array{signOut: string|Closure(): string, profile: string|(Closure(): string)|null}|null the app's own account pages (accountUrls()) */
    private ?array $accountUrls = null;

    /** A named panel's logo (logo()), a file in public/. */
    private ?string $logo = null;

    private bool $wideLogo = false;

    /** A named panel's stylesheet (theme()), a file in public/. */
    private ?string $theme = null;

    /** The bundle page a named panel has as its frame (layout()). */
    private ?string $layout = null;

    /** @var array<string, string> the panel's own page => the bundle page shown instead (replacePages()) */
    private array $replacedPages = [];

    /** @var list<string> */
    private array $middleware = [];

    /** @var array<string, Plugin> */
    private array $plugins = [];

    /** @var array<string, NavigationItem> */
    private array $navigation = [];

    /** @var list<Closure(): iterable<NavigationItem>> */
    private array $navigationResolvers = [];

    /** @var array<string, Permission> */
    private array $permissions = [];

    /** @var array<string, Widget> keyed by the widget's key */
    private array $widgets = [];

    /** @var array<string, true> widget keys the app hides (withoutWidgets()) */
    private array $hiddenWidgets = [];

    /** @var Closure|class-string|array{0: class-string, 1: string}|null the app's own dashboard (dashboard()) */
    private Closure|string|array|null $dashboard = null;

    /** @var array<string, list<string>> role name => permission names or patterns */
    private array $defaultRoles = ['administrator' => ['*', '!sunrice.ai.run-commands', '!sunrice.ai.error-log', '!sunrice.users.impersonate']];

    /** @var list<array{owner: string|null, resolve: Closure(): iterable<Permission>}> */
    private array $permissionResolvers = [];

    /** @var array<string, Permission>|null the resolvers' permissions, once asked */
    private ?array $resolvedPermissions = null;

    /** @var array<string, Closure(): mixed> */
    private array $shared = [];

    /** @var list<Closure(): void> */
    private array $routes = [];

    /** @var array<string, PluginBundle> */
    private array $bundles = [];

    /** @var array<string, array{url: Closure(): string, minLength: int, visible: (Closure(Authorizable): bool)|null}> command palette searches, keyed by id */
    private array $commandSearches = [];

    /** @var array<string, RichTextLinkSource> what rich text links can point at, keyed by key */
    private array $richTextLinkSources = [];

    /** @var array<string, Closure(InstallOutput): void> steps of sunrice:install, keyed by key */
    private array $installSteps = [];

    /** @var array<string, RegisteredResource> keyed by the resource's key */
    private array $resources = [];

    /** @var array<string, RegisteredSettings> keyed by the section's key */
    private array $settings = [];

    /** @var array<string, array{controller: class-string, permission: string, label: string, fields: (Closure(): SettingsFields)|null}> plugins' own pages among the settings sections, keyed by key */
    private array $settingsPages = [];

    private bool $mediaLibrary = true;

    private bool $aiAccess = true;

    /** @var list<class-string<Tool>> */
    private array $tools = [];

    /** @var list<string> */
    private array $aiInstructions = [];

    /** @var array<string, array{title: string, directory: string}> developer docs (Help → Docs, AI agents), keyed by the title's slug */
    private array $docs = [];

    /** @var array<string, array{title: string, directory: string}> end-user guides (Help → Guide), keyed by the title's slug */
    private array $guides = [];

    /** @var array<string, Closure(string, string, Authorizable): bool> */
    private array $lockables = [];

    /** @var array<string, UserContent> keyed by its key */
    private array $userContent = [];

    /** @var list<string> permission names or patterns ("sunrice.users.*") that give power worth alerting about */
    private array $privilegedPermissions = [];

    /** @var (Closure(): array<string, string>)|null the content's languages (contentLocales()) */
    private ?Closure $contentLocales = null;

    /** @var (Closure(): MailBrand)|null what the top of emails shows (mailBrandUsing()) */
    private ?Closure $mailBrand = null;

    /** @var class-string<UserResource>|null */
    private ?string $userResource = UserResource::class;

    /** @var class-string<RoleResource>|null */
    private ?string $roleResource = RoleResource::class;

    /** The navigation key of a settings page (settingsPage()) starts with this, then its key. */
    private const SETTINGS_PAGE = 'settings-page.';

    /** URL segments the panel uses itself; resources can't take them. */
    private const RESERVED_KEYS = ['login', 'logout', 'forgot-password', 'reset-password', 'assets', 'settings', 'media', 'activity', 'security', 'profile', 'ai', 'resources', 'docs', 'guide', 'impersonation'];

    /** The plugin whose register() is running, if any: it owns what is declared meanwhile. */
    private ?Plugin $registering = null;

    private bool $booted = false;

    /** @param  string  $id  for the panel itself: an app gives its panel's id in the provider (PanelProvider::$id) */
    public static function make(string $id = self::DEFAULT): self
    {
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $id) !== 1) {
            throw new PanelMisconfigured("Panel id \"{$id}\": use lowercase letters, numbers and dashes, like \"admin\".");
        }
        $panel = new self;
        $panel->id = $id;
        if (! $panel->isDefault()) {
            // It starts empty, and says its own path and guard.
            $panel->path = $panel->guard = '';
            $app = config('app.name');
            $panel->brand = is_string($app) && trim($app) !== '' ? $app : Str::headline($id);
            $panel->mediaLibrary = $panel->aiAccess = false;
            $panel->userResource = $panel->roleResource = null;
            $panel->defaultRoles = [];
        }

        return $panel;
    }

    // Configuration -------------------------------------------------------

    /** The URL path the panel lives under, e.g. "admin" or "backend/cms". */
    public function path(string $path): self
    {
        $this->assertConfigurable();
        $path = trim($path, '/');
        if (preg_match('#^[a-z0-9]+(?:-[a-z0-9]+)*(?:/[a-z0-9]+(?:-[a-z0-9]+)*)*$#', $path) !== 1) {
            throw new InvalidArgumentException("Panel path \"{$path}\": use lowercase letters, numbers, dashes and slashes, like \"admin\".");
        }
        $this->path = $path;

        return $this;
    }

    /** The auth guard admins sign in with. */
    public function guard(string $guard): self
    {
        $this->assertConfigurable();
        $this->guard = $guard;

        return $this;
    }

    /**
     * Who may open a named panel, asked on every request:
     * `->access(fn (User $user): bool => $user->hasVerifiedEmail())`. It
     * needs one. Staff permissions and the super admin's bypass don't count
     * in a named panel, here neither. The default panel has the permission
     * Panel::ACCESS instead.
     *
     * @param  Closure  $allows  gets the signed-in user; anything but true refuses
     */
    public function access(Closure $allows): self
    {
        $this->assertNamed('access()');
        $this->access = $allows;

        return $this;
    }

    /**
     * Where a named panel sends guests, and accounts that were locked or
     * signed out: a redirect to the app's own sign-in page. It needs one.
     * The closure gets the address to come back to, always one of this
     * panel's:
     *
     *     ->signIn(function (string $returnTo) {
     *         session()->put('url.intended', $returnTo);   // for redirect()->intended() once signed in
     *
     *         return to_route('login');
     *     })
     *
     * @param  Closure(string): Response  $redirect
     */
    public function signIn(Closure $redirect): self
    {
        $this->assertNamed('signIn()');
        $this->signIn = $redirect;

        return $this;
    }

    /**
     * Where a named panel's user menu leads, both the app's own pages. It
     * needs the first: `signOut` is posted to, as a normal form with its
     * CSRF token, so it may answer with any page of the app. `profile` is
     * "Your account"; without it the menu has no such link.
     *
     *     ->accountUrls(signOut: fn () => route('logout'), profile: '/account/profile')
     *
     * @param  string|Closure(): string  $signOut  an address on this site, or a closure that gives one (route()); also asked when the app boots, with nobody signed in
     * @param  string|(Closure(): string)|null  $profile
     */
    public function accountUrls(string|Closure $signOut, string|Closure|null $profile = null): self
    {
        $this->assertNamed('accountUrls()');
        $this->accountUrls = ['signOut' => $signOut, 'profile' => $profile];

        return $this;
    }

    /**
     * A named panel's logo, a file in public/: `->logo('images/logo.svg')`.
     * A square one stands beside the name and is the browser's icon too; a
     * wide one holds the name itself, so it stands alone. Without a logo
     * it's the name's first letter. The default panel has Settings → Branding.
     */
    public function logo(string $path, bool $wide = false): self
    {
        $this->assertNamed('logo()');
        $this->logo = $path;
        $this->wideLogo = $wide;

        return $this;
    }

    /**
     * A named panel's stylesheet, a file in public/, after the panel's own:
     * `->theme('css/customer.css')`. Set the colours, radius and font there
     * (docs/frontend.md, "Design language"). The default panel has the
     * config `sunrice-admin.theme.stylesheet` and Settings → Branding.
     */
    public function theme(string $path): self
    {
        $this->assertNamed('theme()');
        $this->theme = $path;

        return $this;
    }

    /**
     * The frame around a named panel's pages in place of the sidebar and
     * header: a page of one of its bundles that shows its `children`.
     * Messages, the errors of a refused form, "Leave without saving?" and
     * Cmd/Ctrl+K stay outside it.
     *
     *     ->bundle(PluginBundle::make('customer')->…->pages('Customer/'))->layout('Customer/Layout')
     */
    public function layout(string $page): self
    {
        $this->assertNamed('layout()');
        $this->layout = $page;

        return $this;
    }

    /**
     * Pages of the panel's own that a bundle's take the place of, with the
     * same page data: "Dashboard", "Resources/Index" (a list) and
     * "Resources/Edit" (a form, also for a new record).
     *
     *     ->replacePages(['Resources/Index' => 'Customer/List'])
     *
     * @param  array<string, string>  $pages
     */
    public function replacePages(array $pages): self
    {
        $this->assertNamed('replacePages()');
        foreach (array_keys($pages) as $page) {
            if (! in_array($page, self::REPLACEABLE_PAGES, true)) {
                throw new PanelMisconfigured("replacePages(): the panel \"{$this->id}\" has no page \"{$page}\" to replace. It has ".implode(', ', self::REPLACEABLE_PAGES).'.');
            }
        }
        $this->replacedPages = [...$this->replacedPages, ...$pages];

        return $this;
    }

    /**
     * The panel's own name: the default for Settings → Branding's name. A
     * named panel shows it as it is, or the app's name (`app.name`) without
     * one. Read the name people see with brandName().
     */
    public function brand(string $brand): self
    {
        $this->assertConfigurable();
        $this->brand = $brand;

        return $this;
    }

    /**
     * Extra middleware for every panel route, after the panel's own.
     *
     * @param  list<string>  $middleware
     */
    public function middleware(array $middleware): self
    {
        $this->assertConfigurable();
        $this->middleware = [...$this->middleware, ...$middleware];

        return $this;
    }

    /**
     * The Users screen: the panel's own, yours (a subclass), or null for
     * none. Its permissions are "sunrice.users.view" … either way.
     *
     * @param  string|null  $resource  a UserResource class
     */
    public function userResource(?string $resource): self
    {
        $this->assertConfigurable();
        if ($resource !== null && ! is_a($resource, UserResource::class, true)) {
            throw new PanelMisconfigured("{$resource} isn't a user resource: extend ".UserResource::class.'.');
        }
        $this->userResource = $resource;

        return $this;
    }

    /**
     * The Roles screen: the panel's own, yours (a subclass), or null for
     * none. Its permissions are "sunrice.roles.view" … either way.
     *
     * @param  string|null  $resource  a RoleResource class
     */
    public function roleResource(?string $resource): self
    {
        $this->assertConfigurable();
        if ($resource !== null && ! is_a($resource, RoleResource::class, true)) {
            throw new PanelMisconfigured("{$resource} isn't a role resource: extend ".RoleResource::class.'.');
        }
        $this->roleResource = $resource;

        return $this;
    }

    /**
     * The Media page (on by default), with its permissions
     * "sunrice.media.view", ".upload", ".update" and ".delete". Without it,
     * the media library still works from code.
     */
    public function mediaLibrary(bool $enabled = true): self
    {
        $this->assertConfigurable();
        $this->mediaLibrary = $enabled;

        return $this;
    }

    /**
     * AI access (on by default): the AI access page, where users with
     * "sunrice.ai.connect" create tokens, and the MCP endpoint
     * (`sunrice-admin.ai.path`) AI agents connect to.
     *
     * A named panel has neither until its provider asks for them here. Its
     * endpoint is `{path}/mcp`, for everyone access() lets in, with only the
     * tools it lists (tools()); its tokens work there and nowhere else.
     */
    public function aiAccess(bool $enabled = true): self
    {
        $this->assertConfigurable();
        if (! $this->isDefault()) {
            $this->assertApp('aiAccess()');
        }
        $this->aiAccess = $enabled;

        return $this;
    }

    public function plugin(Plugin $plugin): self
    {
        $this->assertConfigurable();
        $id = $plugin->id();
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $id) !== 1) {
            throw new PanelMisconfigured('Plugin '.$plugin::class." has the id \"{$id}\": use lowercase letters, numbers and dashes.");
        }
        if ($id === self::CORE) {
            throw new PanelMisconfigured('Plugin '.$plugin::class.' may not use the id "'.self::CORE.'": it belongs to the panel.');
        }
        if (isset($this->plugins[$id])) {
            throw new PanelMisconfigured("Two plugins have the id \"{$id}\": ".$this->plugins[$id]::class.' and '.$plugin::class.'.');
        }
        $this->plugins[$id] = $plugin;

        return $this;
    }

    // Registries (called by plugins in register(), or by the app) --------

    public function navigation(NavigationItem ...$items): self
    {
        $this->assertRegistering();
        foreach ($items as $item) {
            if (isset($this->navigation[$item->key])) {
                throw new PanelMisconfigured("Two navigation items have the key \"{$item->key}\"{$this->owner()}.");
            }
            $this->navigation[$item->key] = $item;
        }

        return $this;
    }

    /**
     * Navigation items made from data, worked out on each page instead of
     * at boot, e.g. one item per record:
     *
     *     $panel->navigationUsing(fn () => Shop::query()->get()->map(
     *         fn ($shop) => NavigationItem::make("shop-{$shop->handle}")->label($shop->name)
     *             ->url("shops/{$shop->handle}")->group('Shops')->permission('shop.orders.view')));
     *
     * Each item still says who sees it. Keys must not clash with other
     * items'; a submenu's parent may be a registered item or one of these.
     *
     * @param  Closure(): iterable<NavigationItem>  $resolve
     */
    public function navigationUsing(Closure $resolve): self
    {
        $this->assertRegistering();
        $this->navigationResolvers[] = $resolve;

        return $this;
    }

    /**
     * Tiles on the dashboard (see Sunrice\Admin\Dashboard\Widget). A
     * plugin's keys start with its id and a dot ("shop.orders"); the app's
     * may not use a plugin's id.
     */
    public function widgets(Widget ...$widgets): self
    {
        $this->assertRegistering();
        $owner = $this->registering?->id();
        foreach ($widgets as $widget) {
            $prefix = explode('.', $widget->key)[0];
            if ($owner !== null && ! str_starts_with($widget->key, $owner.'.')) {
                throw new PanelMisconfigured("The plugin \"{$owner}\" registered the widget \"{$widget->key}\": a plugin's widget keys start with its id (\"{$owner}.…\").");
            }
            if ($owner === null && isset($this->plugins[$prefix])) {
                throw new PanelMisconfigured("The widget \"{$widget->key}\" uses the prefix of the plugin \"{$prefix}\".");
            }
            if (isset($this->widgets[$widget->key])) {
                throw new PanelMisconfigured("Two widgets have the key \"{$widget->key}\"{$this->owner()}.");
            }
            if (! $widget->hasData()) {
                throw new PanelMisconfigured("The widget \"{$widget->key}\" has no data: give it ->data(fn (Authorizable \$user) => [...]).");
            }
            if (! $widget->isGuarded()) {
                throw new PanelMisconfigured("The widget \"{$widget->key}\" doesn't say who may see it: give it ->permission(), ->visible(), or ->everyone() if it's meant for everyone who opens the panel.");
            }
            $this->widgets[$widget->key] = $widget->inGroup($owner === null ? 'widgets' : "widgets-{$owner}");
        }

        return $this;
    }

    /**
     * Hides widgets from the dashboard by key, the panel's own
     * (`sunrice.activity`, `sunrice.media`) or a plugin's (`cms.recent-edits`),
     * whenever they're registered: `$panel->withoutWidgets('sunrice.activity', 'cms.setup')`.
     * Keys nothing registers are ignored (a plugin that isn't installed).
     * For the app's panel provider; plugins can't hide each other's.
     */
    public function withoutWidgets(string ...$keys): self
    {
        $this->assertConfigurable();
        $this->assertApp('withoutWidgets()');
        foreach ($keys as $key) {
            $this->hiddenWidgets[$key] = true;
        }

        return $this;
    }

    /**
     * Replaces the dashboard (the panel's home, `/admin`) with the app's own
     * page. It takes what a route takes: an invokable controller's class,
     * `[Controller::class, 'method']` or a closure, and stays the route
     * `sunrice.admin.dashboard`, behind sign-in and panel access:
     *
     *     $panel->dashboard(fn () => Inertia::render('App/Dashboard', [...]));   // a React page of the app's bundle
     *     $panel->dashboard(HomeController::class);
     *     $panel->dashboard(fn () => to_route('sunrice.admin.shop.orders.index'));
     *
     * For the app's panel provider; a plugin can't take the dashboard over.
     *
     * @param  Closure|class-string|array{0: class-string, 1: string}  $action
     */
    public function dashboard(Closure|string|array $action): self
    {
        $this->assertConfigurable();
        $this->assertApp('dashboard()');
        $controller = is_array($action) ? $action[0] : $action;
        if (is_string($controller) && ! class_exists($controller)) {
            throw new PanelMisconfigured("The dashboard \"{$controller}\" isn't a class: give dashboard() a controller class, [Controller::class, 'method'] or a closure.");
        }
        $this->dashboard = $action;

        return $this;
    }

    /**
     * Permissions roles can be given. A plugin's permissions start with its
     * id ("shop.orders.view"); the app's may use any other prefix.
     */
    public function permissions(Permission ...$permissions): self
    {
        $this->assertRegistering();
        foreach ($permissions as $permission) {
            $this->assertOwnsPrefix($permission);
            if (isset($this->permissions[$permission->name])) {
                throw new PanelMisconfigured("The permission \"{$permission->name}\" is registered twice{$this->owner()}.");
            }
            $this->permissions[$permission->name] = $permission;
        }

        return $this;
    }

    /**
     * Permissions that depend on data, like one per collection of a CMS,
     * resolved when they're needed (by the role editor, permission syncs)
     * and again after flushPermissions():
     *
     *     $panel->permissionsUsing(fn () => Shop::query()->get()->map(
     *         fn ($shop) => Permission::make("shop.{$shop->handle}.orders", 'Orders of :shop', 'Shops', ['shop' => $shop->name])));
     *
     * Their names start with the plugin's id, like its other permissions.
     * Run SyncPermissions after the data changes to create and delete them.
     *
     * @param  Closure(): iterable<Permission>  $resolve
     */
    public function permissionsUsing(Closure $resolve): self
    {
        $this->assertRegistering();
        $this->permissionResolvers[] = ['owner' => $this->registering?->id(), 'resolve' => $resolve];

        return $this;
    }

    /**
     * The languages content is written in, the main one first (code =>
     * name), when a plugin has several (a CMS): media files then take
     * their alternative text and caption in each of the others
     * (Media::altIn(), captionIn()). Resolved when needed.
     *
     *     $panel->contentLocales(fn (): array => ['en' => 'English', 'id' => 'Indonesian']);
     *
     * @param  Closure(): array<string, string>  $resolve
     */
    public function contentLocales(Closure $resolve): self
    {
        $this->assertRegistering();
        if ($this->contentLocales !== null) {
            throw new PanelMisconfigured("The content's languages are given twice{$this->owner()}.");
        }
        $this->contentLocales = $resolve;

        return $this;
    }

    /** @return array<string, string> the content's languages, the main one first (none: no plugin gives them) */
    public function getContentLocales(): array
    {
        if ($this->contentLocales === null) {
            return [];
        }

        return array_filter(($this->contentLocales)(), fn (string $code): bool => $code !== '', ARRAY_FILTER_USE_KEY);
    }

    /**
     * What the top of every email the panel and its plugins send shows
     * (mailBrand()), in place of the panel's own: Settings → Branding's
     * name and logo. One plugin may give it (the CMS: the site's name and
     * logo); resolved each time an email is drawn.
     *
     *     $panel->mailBrandUsing(fn (): MailBrand => MailBrand::image('Acme', $pngUrl, 192, 96));
     *
     * @param  Closure(): MailBrand  $resolve
     */
    public function mailBrandUsing(Closure $resolve): self
    {
        $this->assertRegistering();
        if ($this->mailBrand !== null) {
            throw new PanelMisconfigured("The emails' brand is given twice{$this->owner()}.");
        }
        $this->mailBrand = $resolve;

        return $this;
    }

    /**
     * The name and logo at the top of emails: mailBrandUsing()'s, else
     * Settings → Branding's name and its logo when it's a PNG, JPEG or
     * other image an email can show (never an SVG), else the name alone.
     */
    public function mailBrand(): MailBrand
    {
        if ($this->mailBrand !== null) {
            return ($this->mailBrand)();
        }

        return Branding::of($this)->mailBrand();
    }

    /** Forget the permissions permissionsUsing() resolved, after their data changed. */
    public function flushPermissions(): void
    {
        $this->resolvedPermissions = null;
    }

    /**
     * A role `sunrice:roles` creates (or adds permissions to) with these
     * permissions: names, or patterns with `*` ("cms.entries.*"; "*" for
     * every one), and "!" before one to leave those out. Plugins add to
     * the same role by naming it again:
     *
     *     $panel->defaultRole('editor', ['sunrice.access', 'shop.orders.*', '!shop.orders.refund']);
     *
     * The panel has "administrator" (every permission, without the super
     * admin's bypass, but not letting AI agents run commands or read the
     * error log: those stay with super admins unless given on purpose).
     *
     * @param  list<string>  $permissions
     */
    public function defaultRole(string $name, array $permissions): self
    {
        $this->assertRegistering();
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $name) !== 1) {
            throw new PanelMisconfigured("Role \"{$name}\": use a lowercase name like \"editor\".");
        }
        $this->defaultRoles[$name] = array_values(array_unique([...($this->defaultRoles[$name] ?? []), ...$permissions]));

        return $this;
    }

    /**
     * Data every admin page receives, resolved lazily per request:
     * `$panel->share('shop', fn () => ['currency' => 'IDR'])`.
     *
     * @param  Closure(): mixed  $value
     */
    public function share(string $key, Closure $value): self
    {
        $this->assertRegistering();
        if (in_array($key, self::RESERVED_SHARED, true)) {
            throw new PanelMisconfigured("The shared page data key \"{$key}\" belongs to the panel{$this->owner()}.");
        }
        if (isset($this->shared[$key])) {
            throw new PanelMisconfigured("The shared page data \"{$key}\" is registered twice{$this->owner()}.");
        }
        $this->shared[$key] = $value;

        return $this;
    }

    /**
     * Routes for signed-in users who can open the panel, under the panel's
     * path, named "sunrice.admin.…": `$panel->routes(fn () => Route::get('shop/orders', ...)->name('shop.orders.index'))`.
     * Protect each route further with the permission or policy it needs.
     *
     * @param  Closure(): void  $routes
     */
    public function routes(Closure $routes): self
    {
        $this->assertRegistering();
        $this->routes[] = $routes;

        return $this;
    }

    /**
     * Admin screens for models (see Resource). Each gets a sidebar item,
     * routes under the panel ("/admin/products") and four permissions (a
     * fifth, ".export", when its table is exportable), prefixed with the
     * registering plugin's id ("shop.products.view") or, when the app
     * registers it, the resource's key ("products.view"). A named panel's
     * have no permissions: their can() and query() decide (Resource).
     *
     * @param  class-string<Resources\Resource>  ...$classes
     */
    public function resources(string ...$classes): self
    {
        $this->assertRegistering();
        foreach ($classes as $class) {
            if (! is_subclass_of($class, Resource::class)) {
                throw new PanelMisconfigured("{$class} isn't a resource: extend ".Resource::class.'.');
            }
            $this->registerResource($class, $this->registering === null ? $class::key() : $this->registering->id().'.'.$class::key(),
                ($this->registering === null ? '' : $this->registering->id().'/').$class::path());
        }

        return $this;
    }

    /**
     * Settings sections (see Settings), edited on the panel's Settings page.
     * Each gets a permission to edit it, prefixed like resources:
     * "shop.settings.payments" from a plugin, "settings.general" from the app.
     *
     * @param  class-string<Settings>  ...$classes
     */
    public function settings(string ...$classes): self
    {
        $this->assertRegistering();
        foreach ($classes as $class) {
            if (! is_subclass_of($class, Settings::class)) {
                throw new PanelMisconfigured("{$class} isn't a settings section: extend ".Settings::class.'.');
            }
            $key = $class::key();
            if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $key) !== 1) {
                throw new PanelMisconfigured("The settings section {$class} has the key \"{$key}\": use lowercase letters, numbers and dashes.");
            }
            if (isset($this->settings[$key])) {
                throw new PanelMisconfigured("Two settings sections have the key \"{$key}\": {$this->settings[$key]->class} and {$class}{$this->owner()}.");
            }

            $permission = ($this->registering === null ? '' : $this->registering->id().'.')."settings.{$key}";
            $this->permissions(Permission::make($permission, 'Edit :label settings', 'Settings', ['label' => $class::label()]));
            $this->settings[$key] = new RegisteredSettings($class, $permission);
        }

        return $this;
    }

    /**
     * A page of its own among the settings sections, for what a Settings
     * class's form can't show (Settings → SEO): at settings/{key} like the
     * sections ("/admin/settings/seo"), listed in the Settings menu after
     * the section `$after` (else at the end) for users with `$permission`,
     * with the sidebar's Settings item current on it.
     *
     *     $panel->settingsPage('seo', 'SEO', SeoController::class, 'cms.settings.site', after: 'site');
     *
     * `$controller` answers GET settings/{key} with edit() and PUT with
     * update(), routes "sunrice.admin.settings.{key}.edit" and ".update",
     * both behind `$permission`. Its page shows the Settings menu
     * (settingsNavigation(), `SettingsLayout` with `current` = the key).
     * The key can't be a settings section's: that's an error at boot.
     *
     * `$fields` gives the settings fields the page edits (SettingsFields),
     * for AI agents: get_settings and update_settings then offer them as
     * the section `$key`, checked as the page checks them, behind
     * `$permission`. Only settings: what the page saves elsewhere isn't.
     *
     * @param  class-string  $controller
     * @param  (Closure(): SettingsFields)|null  $fields
     */
    public function settingsPage(string $key, string $label, string $controller, string $permission, ?string $after = null, ?Closure $fields = null): self
    {
        $this->assertRegistering();
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $key) !== 1) {
            throw new PanelMisconfigured("The settings page \"{$key}\": use lowercase letters, numbers and dashes for its key.");
        }
        if (isset($this->settingsPages[$key])) {
            throw new PanelMisconfigured("Two settings pages have the key \"{$key}\"{$this->owner()}.");
        }
        if (! class_exists($controller) || ! method_exists($controller, 'edit') || ! method_exists($controller, 'update')) {
            throw new PanelMisconfigured("The settings page \"{$key}\" needs a controller with edit() and update(): {$controller}.");
        }
        if ($permission === '') {
            throw new PanelMisconfigured("The settings page \"{$key}\" needs the permission that guards it.");
        }
        $this->settingsPages[$key] = ['controller' => $controller, 'permission' => $permission, 'label' => $label, 'fields' => $fields];
        $this->navigation(NavigationItem::make(self::SETTINGS_PAGE.$key)->label($label)->url('settings/'.$key)->icon('settings')
            ->inSettings($after)->permission($permission));

        return $this;
    }

    /**
     * Tools for AI agents (see Sunrice\Admin\Ai\Tool). A plugin's tool names
     * start with its id and an underscore ("shop_list_orders").
     *
     * @param  class-string<Tool>  ...$tools
     */
    public function tools(string ...$tools): self
    {
        $this->assertRegistering();
        foreach ($tools as $tool) {
            if (! is_subclass_of($tool, Tool::class)) {
                throw new PanelMisconfigured("{$tool} isn't a tool for AI agents: extend ".Tool::class.'.');
            }
            $name = (new \ReflectionClass($tool))->newInstanceWithoutConstructor()->name();
            $owner = $this->registering?->id();
            if ($owner !== null && ! str_starts_with($name, str_replace('-', '_', $owner).'_')) {
                throw new PanelMisconfigured("The plugin \"{$owner}\" registered the tool \"{$name}\": a plugin's tool names start with its id (\"".str_replace('-', '_', $owner).'_…").');
            }
            if (in_array($tool, $this->tools, true)) {
                throw new PanelMisconfigured("The tool {$tool} is registered twice{$this->owner()}.");
            }
            $this->tools[] = $tool;
        }

        return $this;
    }

    /**
     * Something editors open that should have an edit lock (see
     * Sunrice\Admin\Locks\EditLocks): a type name, and who may edit an
     * item of it, by id and language ('' when it has none). A plugin's
     * types start with its id and a dot ("shop.product").
     *
     *     $panel->lockable('shop.product', fn (string $id, string $locale, Authorizable $user) => $user->can('shop.products.update'));
     *
     * @param  Closure(string, string, Authorizable): bool  $mayEdit
     */
    public function lockable(string $type, Closure $mayEdit): self
    {
        $this->assertRegistering();
        if (preg_match('/^[a-z0-9]+(?:[.-][a-z0-9]+)*$/', $type) !== 1) {
            throw new PanelMisconfigured("The lockable type \"{$type}\": use lowercase letters, numbers, dots and dashes.");
        }
        $owner = $this->registering?->id();
        if ($owner !== null && ! str_starts_with($type, $owner.'.')) {
            throw new PanelMisconfigured("The plugin \"{$owner}\" registered the lockable type \"{$type}\": a plugin's types start with its id (\"{$owner}.…\").");
        }
        if (isset($this->lockables[$type])) {
            throw new PanelMisconfigured("The lockable type \"{$type}\" is registered twice{$this->owner()}.");
        }
        $this->lockables[$type] = $mayEdit;

        return $this;
    }

    /**
     * Something users own, so deleting a user (Sunrice\Admin\Actions\Users\DeleteUser)
     * can give it to someone else, keep it without an owner or delete it:
     * a key (a plugin's start with its id), a label for the dialog
     * ("orders"), how to count a user's, and what to do with it. `$mode`
     * is "reassign" (with `$heir`), "keep" or "delete".
     *
     *     $panel->userContent('shop.orders', 'orders',
     *         fn (Model $user): int => Order::query()->where('user_id', $user->getKey())->count(),
     *         fn (Model $user, string $mode, ?Model $heir) => Order::query()->where('user_id', $user->getKey())
     *             ->update(['user_id' => $heir?->getKey()]));
     *
     * @param  Closure(Model): int  $count
     * @param  Closure(Model, string, ?Model): void  $handle
     */
    public function userContent(string $key, string $label, Closure $count, Closure $handle): self
    {
        $this->assertRegistering();
        if (preg_match('/^[a-z0-9]+(?:[.-][a-z0-9]+)*$/', $key) !== 1) {
            throw new PanelMisconfigured("The user content key \"{$key}\": use lowercase letters, numbers, dots and dashes.");
        }
        $owner = $this->registering?->id();
        if ($owner !== null && ! str_starts_with($key, $owner.'.')) {
            throw new PanelMisconfigured("The plugin \"{$owner}\" registered the user content \"{$key}\": a plugin's keys start with its id (\"{$owner}.…\").");
        }
        if (isset($this->userContent[$key])) {
            throw new PanelMisconfigured("The user content \"{$key}\" is registered twice{$this->owner()}.");
        }
        $this->userContent[$key] = new UserContent($key, $label, $count, $handle);

        return $this;
    }

    /**
     * Permissions that give power worth an email alert when someone gets
     * them (see Sunrice\Admin\Security\SecurityAlerts): names, or patterns
     * with `*`. The panel's own are managing users, roles and settings,
     * connecting AI agents and reading the activity log. A plugin's start
     * with its id.
     *
     *     $panel->privilegedPermissions('shop.settings.*', 'shop.payouts.manage');
     */
    public function privilegedPermissions(string ...$names): self
    {
        $this->assertRegistering();
        $owner = $this->registering?->id();
        foreach ($names as $name) {
            if ($owner !== null && ! str_starts_with($name, $owner.'.')) {
                throw new PanelMisconfigured("The plugin \"{$owner}\" marked the permission \"{$name}\" as privileged: a plugin's permissions start with its id (\"{$owner}.…\").");
            }
            if (! in_array($name, $this->privilegedPermissions, true)) {
                $this->privilegedPermissions[] = $name;
            }
        }

        return $this;
    }

    /** More instructions for AI agents: how to work with what you added. */
    public function aiInstructions(string $markdown): self
    {
        $this->assertRegistering();
        $this->aiInstructions[] = trim($markdown);

        return $this;
    }

    /**
     * Developer documentation: the Markdown files (`*.md`) of a directory,
     * under a title, shown on Help → Docs ("sunrice.docs.view") and read by
     * AI agents with read_docs. Pages are named "{slug of the title}/{file
     * name}" ("cms/collections"). The panel registers its own as "Panel";
     * a missing directory is skipped.
     *
     *     $panel->docs('Shop', dirname(__DIR__).'/docs');
     */
    public function docs(string $title, string $directory): self
    {
        $this->assertRegistering();
        $key = Str::slug($title);
        if ($key === '') {
            throw new PanelMisconfigured("The docs \"{$title}\" need a title with letters or numbers.");
        }
        if (isset($this->docs[$key])) {
            throw new PanelMisconfigured("Two docs are called \"{$title}\"{$this->owner()}.");
        }
        $this->docs[$key] = ['title' => $title, 'directory' => rtrim($directory, '/')];

        return $this;
    }

    /**
     * A user guide for the people who work in the panel, shown on Help →
     * Guide ("sunrice.guide.view"): a directory with a folder of Markdown
     * files per language ("en/entries.md", "id/entries.md") and an
     * "images" folder they share (`![Menu](images/menu.webp)`). Pages are
     * named "{slug of the title}/{file name}"; a leading number orders them
     * ("01-welcome.md" is "welcome"), and "{panel}" reads as the panel's
     * name. The panel registers its own as "Panel"; a missing directory
     * is skipped.
     *
     *     $panel->guide('Shop', dirname(__DIR__).'/guide');
     */
    public function guide(string $title, string $directory): self
    {
        $this->assertRegistering();
        $key = Str::slug($title);
        if ($key === '') {
            throw new PanelMisconfigured("The guide \"{$title}\" needs a title with letters or numbers.");
        }
        if (isset($this->guides[$key])) {
            throw new PanelMisconfigured("Two guides are called \"{$title}\"{$this->owner()}.");
        }
        $this->guides[$key] = ['title' => $title, 'directory' => rtrim($directory, '/')];

        return $this;
    }

    /**
     * A step of `php artisan sunrice:install`, for what a plugin needs the
     * app to have that the panel can't know about. It runs after the
     * panel's own steps (migrations, assets, permissions, roles) and before
     * the super admin, every time the command runs, so keep it safe to run
     * again: check first, ask before changing the app's files ($output->confirm()
     * answers no without interaction: then say what to change). A plugin's
     * keys start with its id.
     *
     *     $panel->installStep('shop.currency', fn (InstallOutput $output) => app(CheckCurrency::class)($output));
     *
     * @param  Closure(InstallOutput): void  $step
     */
    public function installStep(string $key, Closure $step): self
    {
        $this->assertRegistering();
        $owner = $this->registering?->id();
        if ($owner !== null && ! str_starts_with($key, "{$owner}.")) {
            throw new PanelMisconfigured("The plugin \"{$owner}\" registered the install step \"{$key}\": a plugin's keys start with its id (\"{$owner}.…\").");
        }
        if (isset($this->installSteps[$key])) {
            throw new PanelMisconfigured("Two install steps have the key \"{$key}\"{$this->owner()}.");
        }
        $this->installSteps[$key] = $step;

        return $this;
    }

    /** @return array<string, Closure(InstallOutput): void> the steps of sunrice:install, in the order they were added */
    public function getInstallSteps(): array
    {
        return $this->installSteps;
    }

    /** A plugin's admin JavaScript, loaded when one of its pages opens. */
    public function bundle(PluginBundle $bundle): self
    {
        $this->assertRegistering();
        if (isset($this->bundles[$bundle->id])) {
            throw new PanelMisconfigured("Two bundles have the id \"{$bundle->id}\"{$this->owner()}.");
        }
        // Only what it was given: its files are looked at when a page needs their URLs.
        if (($problem = $bundle->misconfiguration()) !== null) {
            throw new PanelMisconfigured($problem);
        }
        foreach ($bundle->getPages() as $prefix) {
            foreach (self::RESERVED_PAGES as $reserved) {
                if (str_starts_with($prefix, $reserved) || str_starts_with($reserved, $prefix)) {
                    throw new PanelMisconfigured("The bundle \"{$bundle->id}\" claims the pages \"{$prefix}\", which belong to the panel.");
                }
            }
            foreach ($this->bundles as $other) {
                foreach ($other->getPages() as $taken) {
                    if (str_starts_with($prefix, $taken) || str_starts_with($taken, $prefix)) {
                        throw new PanelMisconfigured("The bundles \"{$other->id}\" and \"{$bundle->id}\" both claim the pages \"{$prefix}\".");
                    }
                }
            }
        }
        $this->bundles[$bundle->id] = $bundle;

        return $this;
    }

    /**
     * A search the command palette (Cmd/Ctrl+K) asks on every panel page,
     * without loading the plugin's JavaScript: the panel requests
     * "<url>?q=<what was typed>" once at least $minLength letters are
     * typed and lists the "items" of the JSON answer (id, label, and
     * optional description, group, icon, url). The route behind the URL
     * guards itself; an error answer (403) lists nothing.
     *
     * $visible says who the search is for: someone it returns false for is
     * not given the search, so their palette never asks the route (and
     * never logs its 403). Make it say what the route's guard says.
     *
     *     $panel->commandSearch('shop.orders', fn () => route('sunrice.admin.shop.orders.search'),
     *         visible: fn (Authorizable $user) => $user->can('shop.orders.view'));
     *
     * @param  Closure(): string  $url  resolved when a page is rendered, so it can use route()
     * @param  (Closure(Authorizable): bool)|null  $visible  asked for each signed-in user, on each page; null: everyone signed in
     */
    public function commandSearch(string $id, Closure $url, int $minLength = 2, ?Closure $visible = null): self
    {
        $this->assertRegistering();
        if (isset($this->commandSearches[$id])) {
            throw new PanelMisconfigured("Two command searches have the id \"{$id}\"{$this->owner()}.");
        }
        $this->commandSearches[$id] = ['url' => $url, 'minLength' => max(1, $minLength), 'visible' => $visible];

        return $this;
    }

    /**
     * The command palette's searches, with their URLs: those for $user,
     * when given (see commandSearch()'s $visible), else every one.
     *
     * @return list<array{id: string, url: string, minLength: int}>
     */
    public function getCommandSearches(?Authorizable $user = null): array
    {
        $searches = array_filter(
            $this->commandSearches,
            fn (array $search): bool => $user === null || $search['visible'] === null || ($search['visible'])($user) === true,
        );

        return array_map(
            fn (string $id, array $search): array => ['id' => $id, 'url' => ($search['url'])(), 'minLength' => $search['minLength']],
            array_keys($searches),
            $searches,
        );
    }

    /**
     * Something rich text links can point at, such as a CMS's entries: the
     * editor's link menu searches it when what's typed isn't an address,
     * and a chosen item's link gets its URL as `href` and
     * `data-link="<key>:<id>"` (RichTextLinkAttributes keeps it), so the
     * plugin can give the link the item's current URL when pages show it.
     *
     * $search gets what was typed (2 characters or more when every source
     * is searched; anything, '' for a few to start with, when one is) and the signed-in
     * user, and returns items `{id, title, hint?, url}`: only what that
     * user may view, a few (the first RichTextLinkSource::LIMIT are listed),
     * `url` a path on the site or an http(s) address. $find, optional,
     * gets ids and the user and returns the same, for the menu to name a
     * saved link's item ("→ About us · Entries").
     *
     *     $panel->richTextLinkSource('product', 'Products',
     *         fn (string $query, Authorizable $user) => $user->can('shop.products.view')
     *             ? Product::query()->whereLike('name', "%{$query}%")->limit(8)->get()
     *                 ->map(fn (Product $p) => ['id' => $p->id, 'title' => $p->name, 'hint' => $p->sku, 'url' => $p->path()])
     *             : [],
     *         fn (array $ids, Authorizable $user) => …);
     *
     * Keys are lowercase letters, numbers, `_` and `-`, starting with a
     * letter (RichTextLinkAttributes::LINK_PATTERN), and unique.
     *
     * @param  Closure(string, Authorizable): iterable<mixed>  $search
     * @param  (Closure(list<int>, Authorizable): iterable<mixed>)|null  $find
     */
    public function richTextLinkSource(string $key, string $label, Closure $search, ?Closure $find = null): self
    {
        $this->assertRegistering();
        if (RichTextLinkAttributes::link($key.':1') !== $key.':1') {
            throw new PanelMisconfigured("The rich text link source \"{$key}\": use lowercase letters, numbers, _ and -, starting with a letter.");
        }
        if (isset($this->richTextLinkSources[$key])) {
            throw new PanelMisconfigured("The rich text link source \"{$key}\" is registered twice{$this->owner()}.");
        }
        $this->richTextLinkSources[$key] = new RichTextLinkSource($key, $label, $search, $find);

        return $this;
    }

    /** @return array<string, RichTextLinkSource> what rich text links can point at (richTextLinkSource()), by key */
    public function getRichTextLinkSources(): array
    {
        return $this->richTextLinkSources;
    }

    // Boot ----------------------------------------------------------------

    /**
     * Register and boot the plugins, dependencies first, and check what
     * they declared. Called once by PanelProvider; the panel can't be
     * changed afterwards.
     */
    public function boot(): void
    {
        if ($this->booted) {
            throw new PanelMisconfigured('The panel has already booted.');
        }

        if ($this->isDefault()) {
            $this->addOwnScreens();
        } elseif ($this->hasAiAccess()) {
            $this->navigation(NavigationItem::make('ai')->label('AI access')->url('ai')->icon('bot')->sort(970)->visible(fn (): bool => true));
        }
        $ordered = $this->pluginsInDependencyOrder();
        foreach ($ordered as $plugin) {
            $this->registering = $plugin;
            try {
                $plugin->register($this);
            } finally {
                $this->registering = null;
            }
        }
        if ($this->isDefault()) {
            $this->addSettingsAndHelp();
        } else {
            $this->assertSafeBesideDefault();
        }
        $this->validate();

        $this->booted = true;
        foreach ($ordered as $plugin) {
            $plugin->boot($this);
        }
    }

    /** What the default panel has before its plugins add theirs. */
    private function addOwnScreens(): void
    {
        // The panel's own permissions first, before the app's and the plugins'.
        $declared = $this->permissions;
        $this->permissions = [];
        $this->permissions(Permission::make(self::ACCESS, 'Open the admin panel', 'Panel')->short('Open the panel'));
        $this->permissions(
            Permission::make('sunrice.activity.view', 'View the activity log', 'Panel'),
            Permission::make('sunrice.activity.prune', 'Delete old activity log lines', 'Panel')->short('Delete old lines'),
        );
        // Settings → Branding, Security (two-factor login) and Mail (how mail goes, a test email), in every panel.
        foreach ([BrandingSettings::class, SecuritySettings::class, MailSettings::class] as $own) {
            if (isset($this->settings[$own::key()])) {
                throw new PanelMisconfigured("The settings key \"{$own::key()}\" belongs to the panel: give {$this->settings[$own::key()]->class} another key.");
            }
        }
        $this->permissions(
            Permission::make('sunrice.settings.branding', 'Edit branding settings', 'Settings'),
            Permission::make('sunrice.settings.security', 'Edit security settings', 'Settings'),
            Permission::make('sunrice.settings.mail', 'See mail settings and send test emails', 'Settings'),
        );
        $this->settings = [
            BrandingSettings::key() => new RegisteredSettings(BrandingSettings::class, 'sunrice.settings.branding'),
            SecuritySettings::key() => new RegisteredSettings(SecuritySettings::class, 'sunrice.settings.security'),
            MailSettings::key() => new RegisteredSettings(MailSettings::class, 'sunrice.settings.mail'),
            ...$this->settings,
        ];
        $this->commandSearch('sunrice.settings', fn (): string => route('sunrice.admin.settings.search'));
        $this->navigation(NavigationItem::make('activity')->label('Activity log')->url('activity')->icon('history')
            ->group('Administration')->sort(960)->permission('sunrice.activity.view'));
        $this->widgets(PanelWidgets::activity());
        if ($this->aiAccess) {
            $this->permissions(
                Permission::make('sunrice.ai.connect', 'Connect AI agents', 'AI access'),
                Permission::make('sunrice.ai.error-log', 'Let AI agents read the error log', 'AI access'),
                Permission::make('sunrice.ai.run-commands', 'Let AI agents run allowed commands', 'AI access'),
            );
            $this->navigation(NavigationItem::make('ai')->label('AI access')->url('ai')->icon('bot')
                ->group('Administration')->sort(970)->permission('sunrice.ai.connect'));
        }
        // Help: the developer docs and the user guide, shipped with the package (docs/, guide/).
        $this->permissions(
            Permission::make('sunrice.guide.view', 'Read the user guide', 'Help'),
            Permission::make('sunrice.docs.view', 'Read the developer docs', 'Help'),
        );
        $this->docs('Panel', dirname(__DIR__).'/docs');
        $this->guide('Panel', dirname(__DIR__).'/guide');
        if ($this->mediaLibrary) {
            $this->permissions(
                Permission::make('sunrice.media.view', 'View media', 'Media'),
                Permission::make('sunrice.media.upload', 'Upload media', 'Media')->short('Upload'),
                Permission::make('sunrice.media.update', 'Edit and organise media', 'Media'),
                Permission::make('sunrice.media.delete', 'Delete media', 'Media'),
            );
            $this->navigation(NavigationItem::make('media')->label('Media')->url('media')->icon('image')->sort(5)->permission('sunrice.media.view'));
            $this->widgets(PanelWidgets::media());
            // Deleting a user: their uploads move to the heir or stay without an uploader (other content may use them).
            $this->userContent('media', 'uploads',
                fn (Model $user): int => Media::query()->where('uploaded_by', self::id($user))->count(),
                function (Model $user, string $mode, ?Model $heir): void {
                    Media::withTrashed()->where('uploaded_by', self::id($user))->update(['uploaded_by' => $heir === null ? null : self::id($heir)]);
                });
        }
        // Getting one of these is an email alert (SecurityAlerts); plugins add theirs.
        $this->privilegedPermissions('sunrice.users.*', 'sunrice.roles.*', 'sunrice.settings.*', 'sunrice.ai.*', 'sunrice.activity.*');
        if ($this->userResource !== null) {
            $this->registerResource($this->userResource, self::CORE.'.users');
            // Super admins only, unless a role is given it on purpose (Impersonation).
            $this->permissions(Permission::make(Impersonation::PERMISSION, 'Impersonate users', 'Users')->short('Impersonate'));
        }
        if ($this->roleResource !== null) {
            $this->registerResource($this->roleResource, self::CORE.'.roles');
        }
        foreach ($declared as $name => $permission) {
            if (isset($this->permissions[$name])) {
                throw new PanelMisconfigured("The permission \"{$name}\" is registered twice.");
            }
            $this->permissions[$name] = $permission;
        }
    }

    /** The default panel's Settings and Help menus, once its plugins have added to them. */
    private function addSettingsAndHelp(): void
    {
        foreach (array_keys($this->settingsPages) as $key) {
            if (isset($this->settings[$key])) {
                throw new PanelMisconfigured("The settings page \"{$key}\" has the key of the settings section {$this->settings[$key]->class}: give one of them another key.");
            }
        }
        $inSettings = array_filter($this->navigation, fn (NavigationItem $item): bool => $item->isInSettings());
        if ($this->settings !== [] || $inSettings !== []) {
            $sections = $this->settings;
            $this->navigation(NavigationItem::make('settings')->label('Settings')->url('settings')->icon('settings')
                ->group('Administration')->sort(950)
                ->visible(function (Authorizable $user) use ($sections, $inSettings): bool {
                    foreach ($sections as $section) {
                        if ($section->allows($user)) {
                            return true;
                        }
                    }
                    foreach ($inSettings as $item) {
                        if ($item->isVisibleTo($user)) {
                            return true;
                        }
                    }

                    return false;
                }));
        }
        $guides = $this->guides;
        $docs = $this->docs;
        $this->navigation(
            NavigationItem::make('help-guide')->label('Guide')->url('guide')->icon('life-buoy')->group('Help')->sort(990)
                ->permission('sunrice.guide.view')->visible(fn (): bool => self::hasPages($guides, localized: true)),
            NavigationItem::make('help-docs')->label('Developer docs')->url('docs')->icon('book-open')->group('Help')->sort(995)
                ->permission('sunrice.docs.view')->visible(fn (): bool => self::hasPages($docs)),
        );
    }

    /**
     * A named panel says who opens it and where they sign in, and has
     * nothing of the staff's: what needs a permission, a staff screen or
     * the media library to work is for the default panel only.
     */
    private function assertSafeBesideDefault(): void
    {
        if ($this->access === null || $this->signIn === null) {
            throw new PanelMisconfigured("The panel \"{$this->id}\" doesn't say who may open it and where they sign in: give it ->access(fn (User \$user): bool => ...) and ->signIn(fn (string \$returnTo) => redirect(...)).");
        }
        if ($this->accountUrls === null) {
            throw new PanelMisconfigured("The panel \"{$this->id}\" doesn't say how people sign out: give it ->accountUrls(signOut: fn () => route(...)), and profile: for a link to their account.");
        }
        $staff = array_keys(array_filter([
            'permissions()' => [...$this->permissions, ...$this->permissionResolvers],
            'defaultRole()' => $this->defaultRoles,
            'privilegedPermissions()' => $this->privilegedPermissions,
            'settings()' => $this->settings,
            'settingsPage()' => $this->settingsPages,
            'userResource()' => $this->userResource,
            'roleResource()' => $this->roleResource,
            'userContent()' => $this->userContent,
            'mediaLibrary()' => $this->mediaLibrary,
            'docs()' => $this->docs,
            'guide()' => $this->guides,
            'lockable()' => $this->lockables,
            'richTextLinkSource()' => $this->richTextLinkSources,
            'contentLocales()' => $this->contentLocales,
            'mailBrandUsing()' => $this->mailBrand,
            'installStep()' => $this->installSteps,
        ]));
        if ($staff !== []) {
            throw new PanelMisconfigured("The panel \"{$this->id}\" can't have ".implode(', ', $staff).': only the app\'s default panel can. Check its provider and its plugins.');
        }
        if (! $this->aiAccess && [...$this->tools, ...$this->aiInstructions] !== []) {
            throw new PanelMisconfigured("The panel \"{$this->id}\" has tools() or aiInstructions() for AI agents, but no agent can connect to it: give it ->aiAccess().");
        }
    }

    // Reading ---------------------------------------------------------------

    public function getId(): string
    {
        return $this->id;
    }

    /** Whether it's the app's own panel, the staff's, and not a named one beside it (PanelProvider::$id). */
    public function isDefault(): bool
    {
        return $this->id === self::DEFAULT;
    }

    /** @internal Whether this signed-in user may open the panel. */
    public function allows(Authorizable $user): bool
    {
        return $this->isDefault() ? $user->can(self::ACCESS) : $this->access !== null && ($this->access)($user) === true;
    }

    /** @internal A named panel's answer to a guest who asked for this address (signIn()). */
    public function signInResponse(string $returnTo): Response
    {
        return $this->signIn === null ? throw new PanelMisconfigured("The panel \"{$this->id}\" has no signIn().") : ($this->signIn)($returnTo);
    }

    /**
     * @internal Where a named panel's user menu leads (accountUrls()).
     *
     * @return array{signOut: string, profile: string|null}
     */
    public function getAccountUrls(): array
    {
        ['signOut' => $signOut, 'profile' => $profile] = $this->accountUrls ?? throw new PanelMisconfigured("The panel \"{$this->id}\" has no accountUrls().");
        $signOut = $signOut instanceof Closure ? $signOut() : $signOut;
        $profile = $profile instanceof Closure ? $profile() : $profile;

        return ['signOut' => url()->to($signOut), 'profile' => $profile === null ? null : url()->to($profile)];
    }

    /** @internal A named panel's logo() */
    public function getLogo(): ?string
    {
        return $this->logo;
    }

    /** @internal */
    public function hasWideLogo(): bool
    {
        return $this->wideLogo;
    }

    /** @internal A named panel's theme() */
    public function getTheme(): ?string
    {
        return $this->theme;
    }

    /** @internal A named panel's layout() */
    public function getLayout(): ?string
    {
        return $this->layout;
    }

    /** @internal The page shown for one of the panel's own: a bundle's (replacePages()), else itself. */
    public function page(string $page): string
    {
        return $this->replacedPages[$page] ?? $page;
    }

    /**
     * @internal The bundle pages the panel's look needs, by the method that names them.
     *
     * @return array<string, string>
     */
    public function lookPages(): array
    {
        return array_filter(['layout()' => $this->layout, ...array_combine(
            array_map(fn (string $page): string => "replacePages() for {$page}", array_keys($this->replacedPages)), $this->replacedPages,
        )]);
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getGuard(): string
    {
        return $this->guard;
    }

    /**
     * The user model of the panel's guard (config/auth.php).
     *
     * @return class-string<Model>
     */
    public function getUserModel(): string
    {
        $provider = config("auth.guards.{$this->guard}.provider");
        $model = is_string($provider) ? config("auth.providers.{$provider}.model") : null;
        if (! is_string($model) || ! is_a($model, Model::class, true)) {
            throw new PanelMisconfigured("The panel's guard \"{$this->guard}\" has no Eloquent user model in config/auth.php.");
        }

        return $model;
    }

    /** The name given with brand(); what people see is brandName(). */
    public function getBrand(): string
    {
        return $this->brand;
    }

    /**
     * The name people see in the sidebar, browser tabs, emails and the AI
     * server: Settings → Branding's name, else brand(). Reads the settings
     * (one cached query per request for all sections). A named panel's is
     * always brand().
     */
    public function brandName(): string
    {
        return Branding::of($this)->name();
    }

    /** @return list<string> */
    public function getMiddleware(): array
    {
        return $this->middleware;
    }

    public function hasAiAccess(): bool
    {
        // The default panel keeps its page where the config turns its endpoint off, a named one has nothing then.
        return $this->aiAccess && ($this->isDefault() || config('sunrice-admin.ai.enabled', true) !== false);
    }

    /** @return list<class-string<Tool>> */
    public function getTools(): array
    {
        return $this->tools;
    }

    /** @return array<string, Closure(string, string, Authorizable): bool> */
    public function getLockables(): array
    {
        return $this->lockables;
    }

    /** @return array<string, UserContent> keyed by its key */
    public function getUserContent(): array
    {
        return $this->userContent;
    }

    /** @return list<string> names or patterns */
    public function getPrivilegedPermissions(): array
    {
        return $this->privilegedPermissions;
    }

    /** Whether getting this permission is worth an alert (see privilegedPermissions()). */
    public function isPrivilegedPermission(string $name): bool
    {
        foreach ($this->privilegedPermissions as $pattern) {
            if (Str::is($pattern, $name)) {
                return true;
            }
        }

        return false;
    }

    /** A user's key as it is stored in the panel's tables. */
    private static function id(Model $user): string
    {
        $key = $user->getKey();

        return is_scalar($key) ? (string) $key : '';
    }

    /** @return array<string, array{title: string, directory: string}> keyed by the title's slug */
    public function getDocs(): array
    {
        return $this->docs;
    }

    /** @return array<string, array{title: string, directory: string}> keyed by the title's slug */
    public function getGuides(): array
    {
        return $this->guides;
    }

    /** @return list<string> */
    public function getAiInstructions(): array
    {
        return $this->aiInstructions;
    }

    public function hasMediaLibrary(): bool
    {
        return $this->mediaLibrary;
    }

    public function isBooted(): bool
    {
        return $this->booted;
    }

    public function hasPlugin(string $id): bool
    {
        return isset($this->plugins[$id]);
    }

    public function getPlugin(string $id): Plugin
    {
        return $this->plugins[$id] ?? throw new InvalidArgumentException("The panel has no plugin \"{$id}\".");
    }

    /** @return array<string, Plugin> keyed by id */
    public function getPlugins(): array
    {
        return $this->plugins;
    }

    /** @return array<string, Permission> keyed by name */
    public function getPermissions(): array
    {
        if ($this->permissionResolvers === []) {
            return $this->permissions;
        }
        if ($this->resolvedPermissions === null) {
            $resolved = [];
            foreach ($this->permissionResolvers as ['owner' => $owner, 'resolve' => $resolve]) {
                foreach ($resolve() as $permission) {
                    if ($owner !== null && $permission->prefix() !== $owner) {
                        throw new PanelMisconfigured("The plugin \"{$owner}\" resolved the permission \"{$permission->name}\": a plugin's permissions start with its id (\"{$owner}.…\").");
                    }
                    if (! isset($this->permissions[$permission->name])) {
                        $resolved[$permission->name] = $permission;
                    }
                }
            }
            $this->resolvedPermissions = $resolved;
        }

        return [...$this->permissions, ...$this->resolvedPermissions];
    }

    /**
     * Every role that opens the panel may read the guide too.
     *
     * @return array<string, list<string>> role name => permission names or patterns
     */
    public function getDefaultRoles(): array
    {
        return array_map(fn (array $patterns): array => Str::is($patterns, self::ACCESS) && ! Str::is($patterns, 'sunrice.guide.view')
            ? [...$patterns, 'sunrice.guide.view'] : $patterns, $this->defaultRoles);
    }

    /** @return array<string, Closure(): mixed> */
    public function getSharedData(): array
    {
        return $this->shared;
    }

    /** @return list<Closure(): void> */
    public function getRoutes(): array
    {
        return $this->routes;
    }

    /** @return array<string, RegisteredResource> keyed by the resource's key */
    public function getResources(): array
    {
        return $this->resources;
    }

    /** @return array<string, RegisteredSettings> keyed by the section's key */
    public function getSettings(): array
    {
        return $this->settings;
    }

    /** @return array<string, array{controller: class-string, permission: string, label: string, fields: (Closure(): SettingsFields)|null}> the pages among the settings sections (settingsPage()), keyed by key */
    public function getSettingsPages(): array
    {
        return $this->settingsPages;
    }

    /**
     * What AI agents read and change as settings sections (get_settings,
     * update_settings): the sections, then the settings pages that give
     * their fields (settingsPage(fields:)), keyed by key. Built on each
     * call: the pages' forms only when an agent asks.
     *
     * @return array<string, RegisteredSettings>
     */
    public function settingsForAgents(): array
    {
        $sections = $this->settings;
        foreach ($this->settingsPages as $key => $page) {
            if ($page['fields'] !== null) {
                $fields = ($page['fields'])();
                $sections[$key] = new RegisteredSettings($fields->class, $page['permission'], $fields->form, $key, $page['label']);
            }
        }

        return $sections;
    }

    /** @return array<string, PluginBundle> keyed by id */
    public function getBundles(): array
    {
        return $this->bundles;
    }

    /**
     * The sidebar for this user: groups in order of their first item,
     * items by sort then label, submenus under their parent. Items the
     * user may not see are left out, with their submenus.
     *
     * @return list<array{group: string|null, items: list<array{key: string, label: string, url: string, icon: string, children: list<array{key: string, label: string, url: string, icon: string}>, matches?: list<string>}>}>
     */
    public function navigationFor(Authorizable $user): array
    {
        $items = $this->navigation;
        foreach ($this->navigationResolvers as $resolve) {
            foreach ($resolve() as $item) {
                if (isset($items[$item->key])) {
                    throw new PanelMisconfigured("Two navigation items have the key \"{$item->key}\" (one from navigationUsing()).");
                }
                $items[$item->key] = $item;
            }
        }
        $visible = array_filter($items, fn (NavigationItem $item): bool => $item->isVisibleTo($user));
        uasort($visible, fn (NavigationItem $a, NavigationItem $b) => [$a->getSort(), $a->getLabel()] <=> [$b->getSort(), $b->getLabel()]);
        // Pages among the Settings sections aren't in the sidebar: Settings is current on them.
        $settingsPages = array_values(array_map(fn (NavigationItem $item): string => $item->getUrl(), array_filter($visible, fn (NavigationItem $item): bool => $item->isInSettings())));
        $visible = array_filter($visible, fn (NavigationItem $item): bool => ! $item->isInSettings());

        $children = [];
        foreach ($visible as $item) {
            if ($item->getParent() !== null) {
                $children[$item->getParent()][] = self::link($item);
            }
        }

        $groups = [];
        foreach ($visible as $item) {
            if ($item->getParent() !== null) {
                continue;
            }
            $group = $item->getGroup();
            $groups[$group ?? ''] ??= ['group' => Say::it($group), 'items' => []];
            $groups[$group ?? '']['items'][] = [...self::link($item), 'children' => $children[$item->key] ?? []]
                + ($item->key === 'settings' && $settingsPages !== [] ? ['matches' => $settingsPages] : []);
        }

        return array_values($groups);
    }

    /**
     * The Settings menu for this user: the settings sections they may edit,
     * in the order registered, with the pages put among them
     * (NavigationItem::inSettings(), settingsPage()) after the section each names. For a
     * page of a plugin's own to show the same menu as the Settings pages
     * (with `SettingsNav` from `@imajiner/admin-sdk/ui`).
     *
     * @return list<array{key: string, label: string, url: string}>
     */
    public function settingsNavigation(Authorizable $user): array
    {
        $entries = [];
        foreach ($this->settings as $section) {
            if ($section->allows($user)) {
                $entries[] = ['key' => $section->key(), 'label' => Say::it($section->class::label()), 'url' => 'settings/'.$section->key()];
            }
        }
        $pages = array_filter($this->navigation, fn (NavigationItem $item): bool => $item->isInSettings() && $item->isVisibleTo($user));
        uasort($pages, fn (NavigationItem $a, NavigationItem $b) => [$a->getSort(), $a->getLabel()] <=> [$b->getSort(), $b->getLabel()]);
        $placed = []; // pages already put after each section, to keep their order
        foreach ($pages as $item) {
            $page = str_starts_with($item->key, self::SETTINGS_PAGE) ? substr($item->key, strlen(self::SETTINGS_PAGE)) : null;
            $entry = ['key' => $page !== null && isset($this->settingsPages[$page]) ? $page : $item->key, 'label' => $item->isVerbatim() ? $item->getLabel() : Say::it($item->getLabel()), 'url' => $item->getUrl()];
            $after = $item->getSettingsAfter();
            $index = $after === null ? false : array_search($after, array_column($entries, 'key'), true);
            // (A found index means $after names a section.)
            if (is_int($index)) {
                $placed[$after] = ($placed[$after] ?? 0) + 1;
                array_splice($entries, $index + $placed[$after], 0, [$entry]);
            } else {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * What the dashboard route runs: the app's own (dashboard()) or the
     * panel's widgets page.
     *
     * @return Closure|class-string|array{0: class-string, 1: string}
     */
    public function getDashboard(): Closure|string|array
    {
        return $this->dashboard ?? DashboardController::class;
    }

    /** Whether the app replaced the dashboard with its own page. */
    public function hasOwnDashboard(): bool
    {
        return $this->dashboard !== null;
    }

    /** @return list<string> the widget keys the app hides (withoutWidgets()) */
    public function getHiddenWidgets(): array
    {
        return array_keys($this->hiddenWidgets);
    }

    /** @return array<string, Widget> every registered widget, keyed by key, hidden ones included */
    public function getWidgets(): array
    {
        return $this->widgets;
    }

    /**
     * The dashboard's widgets this user may see, by sort, then in the
     * order they were registered, without the ones the app hides. Their
     * data isn't resolved.
     *
     * @return list<Widget>
     */
    public function widgetsFor(Authorizable $user): array
    {
        $visible = array_values(array_filter($this->widgets,
            fn (Widget $widget): bool => ! isset($this->hiddenWidgets[$widget->key]) && $widget->isVisibleTo($user)));
        usort($visible, fn (Widget $a, Widget $b): int => $a->getSort() <=> $b->getSort());

        return $visible;
    }

    // Internals -------------------------------------------------------------

    /**
     * Whether any of these directories holds a page (in a language folder for guides).
     *
     * @param  array<string, array{title: string, directory: string}>  $directories
     */
    private static function hasPages(array $directories, bool $localized = false): bool
    {
        foreach ($directories as ['directory' => $directory]) {
            if ((glob($directory.($localized ? '/*/*.md' : '/*.md')) ?: []) !== []) {
                return true;
            }
        }

        return false;
    }

    /** @return array{key: string, label: string, url: string, icon: string} */
    private static function link(NavigationItem $item): array
    {
        return ['key' => $item->key, 'label' => $item->isVerbatim() ? $item->getLabel() : Say::it($item->getLabel()), 'url' => $item->getUrl(), 'icon' => $item->getIcon()];
    }

    /**
     * Plugins sorted so each comes after the plugins it requires; the
     * order they were added is kept otherwise.
     *
     * @return list<Plugin>
     */
    private function pluginsInDependencyOrder(): array
    {
        $ordered = [];
        $state = [];
        foreach ($this->plugins as $plugin) {
            $this->visit($plugin, [], $ordered, $state);
        }

        return $ordered;
    }

    /**
     * Depth-first visit for pluginsInDependencyOrder().
     *
     * @param  list<string>  $path  the plugins requiring this one, for the error message
     * @param  list<Plugin>  $ordered
     * @param  array<string, 'visiting'|'done'>  $state
     */
    private function visit(Plugin $plugin, array $path, array &$ordered, array &$state): void
    {
        $id = $plugin->id();
        if (($state[$id] ?? null) === 'done') {
            return;
        }
        if (($state[$id] ?? null) === 'visiting') {
            throw new PanelMisconfigured('Plugins require each other in a circle: '.implode(' → ', [...$path, $id]).'.');
        }
        $state[$id] = 'visiting';
        foreach ($plugin->requires() as $required) {
            if (! isset($this->plugins[$required])) {
                throw new PanelMisconfigured("The plugin \"{$id}\" requires the plugin \"{$required}\": add it to the panel with ->plugin(...).");
            }
            $this->visit($this->plugins[$required], [...$path, $id], $ordered, $state);
        }
        $state[$id] = 'done';
        $ordered[] = $plugin;
    }

    /** @param class-string<resource> $class */
    private function registerResource(string $class, string $prefix, ?string $path = null): void
    {
        $key = $class::key();
        // "mcp" is a named panel's endpoint, also reserved while it has none.
        $reserved = $this->isDefault() ? self::RESERVED_KEYS : [...self::RESERVED_KEYS, 'mcp'];
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $key) !== 1 || in_array($key, $reserved, true)
            || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $class::path()) !== 1 || in_array($class::path(), $reserved, true)) {
            throw new PanelMisconfigured("The resource {$class} has the key \"{$key}\" and the path \"{$class::path()}\": use lowercase letters, numbers and dashes, and not one of the panel's own paths.");
        }
        if (isset($this->resources[$key])) {
            throw new PanelMisconfigured("Two resources have the key \"{$key}\": {$this->resources[$key]->class} and {$class}{$this->owner()}.");
        }

        $resource = new RegisteredResource($class, $this->isDefault() ? $prefix : null, $path, $this->id);
        $this->resources[$key] = $resource;
        $this->navigation(
            NavigationItem::make("resources.{$key}")->label($class::navigationLabel())->url($resource->path())->icon($class::navigationIcon())
                ->group($class::navigationGroup())->parent($class::navigationParent())
                ->sort($class::navigationSort())->visible($resource->visibleTo()),
        );
        if (! $this->isDefault()) {
            return;
        }

        $label = $class::label();
        $this->permissions(
            Permission::make("{$prefix}.view", 'View :label', $label, ['label' => $label]),
            Permission::make("{$prefix}.create", 'Create :label', $label, ['label' => $label]),
            Permission::make("{$prefix}.update", 'Edit :label', $label, ['label' => $label]),
            Permission::make("{$prefix}.delete", 'Delete :label', $label, ['label' => $label]),
        );
        // "<prefix>.export" for a resource whose table is ->exportable(); worked out when
        // permissions are needed, so the table isn't built at boot.
        $this->permissionResolvers[] = ['owner' => $this->registering?->id(), 'resolve' => fn (): array => $resource->table()->isExportable()
            ? [Permission::make("{$prefix}.export", 'Export :label', $label, ['label' => $label])]
            : []];
    }

    private function validate(): void
    {
        foreach ($this->navigation as $item) {
            $parent = $item->getParent();
            if ($parent !== null && ! isset($this->navigation[$parent])) {
                throw new PanelMisconfigured("The navigation item \"{$item->key}\" is under \"{$parent}\", which doesn't exist.");
            }
            if ($parent !== null && $this->navigation[$parent]->getParent() !== null) {
                throw new PanelMisconfigured("The navigation item \"{$item->key}\" is nested two levels deep; submenus have one level.");
            }
        }
    }

    private function assertOwnsPrefix(Permission $permission): void
    {
        $prefix = $permission->prefix();
        $owner = $this->registering?->id();

        if ($owner !== null && $prefix !== $owner) {
            throw new PanelMisconfigured("The plugin \"{$owner}\" registered the permission \"{$permission->name}\": a plugin's permissions start with its id (\"{$owner}.…\").");
        }
        if ($owner === null && $prefix !== self::CORE && isset($this->plugins[$prefix])) {
            throw new PanelMisconfigured("The permission \"{$permission->name}\" uses the prefix of the plugin \"{$prefix}\".");
        }
    }

    private function assertConfigurable(): void
    {
        if ($this->booted) {
            throw new PanelMisconfigured('The panel has booted and can no longer be changed: configure it in your panel provider.');
        }
    }

    private function assertNamed(string $method): void
    {
        $this->assertConfigurable();
        if ($this->isDefault()) {
            throw new PanelMisconfigured("{$method} is for a named panel (PanelProvider::\$id). The default one has its own sign-in and account pages, the permission \"".self::ACCESS.'" and Settings → Branding.');
        }
    }

    private function assertRegistering(): void
    {
        if ($this->booted) {
            throw new PanelMisconfigured('The panel has booted: add navigation, permissions and shared data in a plugin\'s register() or your panel provider.');
        }
    }

    private function assertApp(string $method): void
    {
        if ($this->registering !== null) {
            throw new PanelMisconfigured("The plugin \"{$this->registering->id()}\" called {$method}: that's for the app's panel provider.");
        }
    }

    private function owner(): string
    {
        return $this->registering === null ? '' : " (by the plugin \"{$this->registering->id()}\")";
    }
}
