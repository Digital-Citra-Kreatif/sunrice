# Security

The panel guards its own login (see [Signing in](auth.md)), checks every upload (see [Media](media.md#whats-refused)) and records **security events**: what matters for spotting a break-in, including attempts by people who aren't signed in yet.

## Security events

They're lines in the [activity log](activity.md) with the source **Security**, about an account (filter the log by source to see only them; click one to open that user):

| Action | When |
| --- | --- |
| `logged in`, `logged out` | Someone signed in to or out of the panel. |
| `login failed` | A wrong password, or an email with no account (then the email typed is shown), or a wrong [login code](auth.md#two-factor-login). |
| `login code not sent` | A [login code](auth.md#two-factor-login) email that failed (the note has the mailer's error); the person can ask for another with **Resend code**. |
| `login refused` | The right password for an account that may not open the panel (`sunrice.access`). |
| `login blocked` | Too many wrong passwords from one IP, or for one email from one IP: once when the limit is reached, then at most once a minute per email and IP while attempts keep coming (`tried while blocked`), so a sustained attack shows without flooding the log. Also a locked account trying to log in or open a page. |
| `account locked` | Too many wrong passwords for one account from any IPs: it's locked for `account_lock_seconds`. |
| `password reset requested`, `password reset` | The "Forgot password?" form (also for emails without an account) and a completed reset. |
| `password reset blocked` | Too many forgot or reset password requests from one IP (`password_resets_per_minute`, `password_resets_per_hour`), at most once a minute per IP. |
| `weak password at sign-in`, `weak password changed` | Someone signed in with a password that fails the [strong password rules](auth.md#weak-passwords-at-sign-in) (the note says which: `fails: length, symbols`), and later chose a stronger one on the page they're sent to. |
| `upload blocked` | A script, executable or web page, or an SVG that could run code, uploaded to the media library. |
| `exported` | A resource's CSV export (exports can carry personal data out of the panel). |
| `roles changed`, `permissions changed` | A user's roles or a role's permissions changed, with what was added and removed (`added` and `removed` lists in the properties, and a note). |
| `page refused` | A signed-in person was refused a panel page (403), at most `security.alerts.forbidden` times per account in 10 minutes. |
| `two-factor turned on`, `two-factor turned off` | [Two-factor login](auth.md#two-factor-login) was switched, in Settings → Security or from the console. |
| `token created`, `token revoked`, `tokens revoked`, `token used from new IP` | [AI access](ai.md) tokens. |
| `signed out everywhere`, `account locked by admin`, `account unlocked` | An administrator acted on an account (see below). |
| `impersonation started`, `impersonation stopped` | Someone started or stopped [using the panel as another user](users.md#impersonating-a-user): the line is the original user's, about the other one. When it ended by itself, the note says why. |
| `log pruned` | Someone deleted old activity log lines with **Prune…** on the activity log page (how many, and the days kept). |

Each line keeps the IP and, in its properties, the browser's user agent.

## When an account may be in the wrong hands

On **Users**, each row's menu has:

- **Sign out everywhere**: ends all of the user's sessions and "remember me" logins, and revokes their [AI access tokens](ai.md) (a `tokens revoked` event of its own, so the log says what stopped). Sessions that signed in before end on their next page, whatever your session driver; with the `database` driver they're deleted at once. They can log in again with their password (change it first if it may have leaked) and create new tokens. Signing out yourself keeps your current session.
- **Lock account**: signs them out everywhere, and they can't log in or open a panel page until someone unlocks the account. Its dialog asks for an optional reason (up to 250 characters), shown on the user's page. Nothing is deleted. Nobody can lock their own account.
- **Unlock account**: lets them log in again; it also lifts a lock after too many wrong passwords. From the console: `php artisan sunrice:unlock rina@example.com`.

The list's **Locked** column shows locked accounts. The user's edit page has a **Security** card beside the form: whether the account is locked (when, by whom and why) or locked for a while after wrong passwords, when it was signed out everywhere, how many AI access tokens it has, its last login and IP, its latest 8 security events (with a link to all of them in the activity log), and the **Sign out everywhere** and **Revoke AI tokens** buttons. Who may do this follows the Users screen: the `sunrice.users.update` permission and [who may manage whom](users.md#who-may-manage-whom). Each is a security event (`signed out everywhere`, `account locked by admin`, `account unlocked`), and a locked account's attempts are `login blocked`.

In code: `Sunrice\Admin\Security\AccountGuard` has `signOutEverywhere($user)`, `lock($user, $reason)`, `unlock($user)` and `isLocked($user)`. Which accounts are locked or signed out is kept in the app's default cache (an hour at most) and forgotten by each of these, so panel pages don't ask the database; with several servers, use a shared cache store.

For a query that decides who may do something, `notLocked($query)` narrows a query on users to the accounts that aren't locked. The database checks it when the query runs, not the cache, so a lock set after you built the query counts. It works as a subquery and with any type of key:

```php
$owners = app(AccountGuard::class)->notLocked(User::query())->select('id');

Project::query()->whereIn('owner_id', $owners)->get();
```

It's a global scope of that query: an `orWhere()` before or after it doesn't let a locked account in, but `withoutGlobalScopes()` and `getQuery()` drop it. The users' table must be in the same database as the panel's.

## Security headers

Every panel response (`PanelRoutes::middleware()`, so plugin routes too) carries `X-Frame-Options: DENY` (no other site can frame the panel), `Referrer-Policy: same-origin` and `X-Content-Type-Options: nosniff`. The site's own pages aren't touched (the CMS sends its own). Media files are served by your web server, not PHP: give them headers there ([Headers at the web server](media.md#headers-at-the-web-server); `sunrice:install` writes an `.htaccess` for Apache), or serve them from an origin of their own.

### Content-Security-Policy

Every panel page also sends a strict `Content-Security-Policy`, on by default. It's built for each request (`PanelSecurityHeaders`), with a new nonce each time (`Vite::useCspNonce()`):

```
default-src 'self'; script-src 'self' 'nonce-…'; style-src 'self' 'nonce-…'; style-src-attr 'unsafe-inline';
img-src 'self' data: blob:; font-src 'self' data:; media-src 'self' blob:; connect-src 'self'; frame-src 'self';
worker-src 'self' blob:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'
```

- **Scripts**: only the panel's own files (its Vite build in `/vendor/sunrice-admin`, plugin bundles, which load on demand from the same origin) and inline scripts with the nonce. The admin layout's inline scripts (the saved appearance, the panel's words), its `<style>` blocks (the [brand colour](branding.md), the old-assets warning) and Vite's tags carry it, and so does `<meta property="csp-nonce">`, which Vite's loader reads. No `'unsafe-inline'` or `'unsafe-eval'`: an injected `<script>` or `onclick=""` doesn't run.
- **Styles**: the panel's stylesheets and `<style>` elements with the nonce. The panel's libraries add `<style>` elements from script (toasts, the progress bar, dialogs' scroll lock, the editors); the layout's first script gives them the nonce, so only a script that already runs can add one, never HTML injected into a page. React and Radix set `style=""` attributes (positions, sizes, CSS variables), so `style-src-attr` allows inline attributes: that's the one `'unsafe-inline'`, and it can't run code. Browsers without `style-src-attr` (before Chrome 75, Firefox 108 and Safari 15.4) apply `style-src` to attributes too and show some menus and dialogs unstyled.
- **Images and media**: the panel, `data:` and `blob:` (upload previews), plus the origin of the media disk's URL (`filesystems.disks.{disk}.url`, or what the disk's `url()` gives, for S3 or a CDN) when it isn't the panel's own.
- **Calls** (`connect-src`): the panel's origin only; everything the panel calls is its own.
- **The app's origins**: `APP_URL` and `ASSET_URL` (a CDN for the assets), when they differ from the address the panel is opened at, and the origins of plugin bundles' scripts and stylesheets.
- **Fonts**: a web font from elsewhere (Settings → Branding's Bunny Fonts, or `sunrice-admin.font.stylesheet`) adds its origin to `style-src` and `font-src`.
- **Developing**: while the Vite dev server runs (`public/vendor/sunrice-admin/hot`), its origin and its websocket (`ws://`) are allowed.
- **No framing** (`frame-ancestors 'none'`, as `X-Frame-Options: DENY`), no plugins (`object-src 'none'`), and forms and `<base>` stay on the panel's origin.

JSON (Inertia's visits), downloads and files get no policy, nor does the framework's error page with the stack trace (a 500 with `APP_DEBUG`), whose inline scripts have no nonce. With `APP_DEBUG`, a failed Inertia visit shows that page in a dialog, which follows the panel's policy and shows unstyled: reload the address to see it whole.

Configure it in `config/sunrice-admin.php` (`security.csp`, see [configuration](configuration.md#security)):

```php
'security' => [
    'csp' => [
        'enabled' => env('SUNRICE_CSP_ENABLED', true),
        'report_only' => env('SUNRICE_CSP_REPORT_ONLY', false),   // report, don't block
        'report_uri' => env('SUNRICE_CSP_REPORT_URI'),           // where browsers send reports
        'sources' => [
            'img-src' => ['https://images.example.com'],
            'connect-src' => ['https://api.example.com'],
        ],
    ],
],
```

`sources` adds sources per directive (a list or a space-separated string; a directive the panel doesn't send, such as `upgrade-insecure-requests` with `[]`, is added). Sources with `;`, `,`, quotes in the wrong place or control characters are dropped, so a value can't end a directive. `report_only` sends `Content-Security-Policy-Report-Only` instead: browsers report what the policy would block (in the console, and to `report_uri`) and block nothing, which is how to try it on a live panel with customisations of your own. `SUNRICE_CSP_ENABLED=false` sends none.

**Your own inline code in the panel** (a published `sunrice-admin::app` view, a Blade view of your own pages, a plugin's) needs the nonce: `<script nonce="{{ Vite::cspNonce() }}">`. Inline event handlers (`onclick=""`) and `javascript:` links don't run; attach listeners from a script instead. A plugin bundle on another origin is allowed by its URL; anything else it loads needs `sources`.

A whole policy of your own replaces the panel's: `SUNRICE_CSP` (`security.headers.csp`) is sent as is, with no nonce added (inline scripts then need `'unsafe-inline'`, or set `Vite::useCspNonce()` and the header in a middleware of your own). A policy a middleware already set on the response is kept.

## The Back button

On a shared computer, Back shows nothing of a panel once someone has left it, in the staff's panel and in every [named panel](panel.md#a-second-panel):

- The panel's pages are encrypted in the browser's history (Inertia's [history encryption](https://inertiajs.com/history-encryption)), with a key that belongs to one person and one browser tab. It's thrown away at the first page that isn't theirs: after signing out, once their session has ended (expired, locked, deleted, signed out everywhere), and when [impersonating](users.md#impersonating-a-user) starts or ends. Back then asks the server for the page, as whoever is signed in now.
- A page the browser kept whole shows only after the server has said it's still the same person's (a small request, only when someone comes back from a page outside the panel). If they aren't, or the server can't be reached, the page is loaded again instead.

While someone is signed in, Back works as ever, with the scroll place, and with what they typed when the browser kept the page. That's why the panel's pages say `Cache-Control: no-cache, private` and not `no-store`, which would make browsers throw that away.

There is nothing to turn on. It needs `php artisan sunrice:assets` after updating, like every update.

**Without https** (`localhost` aside) browsers have no encryption. Back still doesn't show the pages, but they stay readable in the browser's memory until the tab is closed. Serve the panel over https.

What it can't do: a tab left open on a page keeps showing it, and the pages before it with Back, until it asks the server for something (also when they signed out in another tab), and the browser's cache files on disk aren't erased. On a computer that isn't yours, use a private window.

## Links in emails

Links in the panel's emails (password reset, security alerts) and the CMS's (moderation, submissions, replies) are built from `APP_URL`, not from the request's `Host` header, which whoever sends the request chooses: otherwise a "forgot password" request sent with `Host: evil.example` would email a reset link that hands the token to that host. So set `APP_URL` to the address people use. Plugins build their mail links the same way with `Sunrice\Admin\Support\AppUrl` (`@api`):

```php
use Sunrice\Admin\Support\AppUrl;

AppUrl::route('sunrice.admin.shop.orders.show', ['order' => $order->id]); // https://your-app.example/admin/...
AppUrl::signedRoute('sunrice.admin.shop.orders.confirm', ['order' => $order->id]); // signed route URL pinned to APP_URL
AppUrl::url($entry->url()); // an absolute link moved from the request's host to APP_URL
```

Also turn on Laravel's `TrustHosts` middleware (`$middleware->trustHosts()` in `bootstrap/app.php`) or have your web server answer only your own host names, so the rest of the app (caches keyed by URL, redirects, links in pages) never works with a made-up host. With it, a request whose `Host` isn't `APP_URL`'s host (or a subdomain of it) gets a 400; Laravel skips the check while `APP_ENV=local` and in tests. The CMS's own redirects are host-relative and its sitemap uses `APP_URL` either way ([The Host header](../../cms/docs/site.md#the-host-header)).

## Fetching URLs people give

Code that downloads a URL someone else chose (the AI tool `upload_media`, an import in your plugin) can be pointed at this server or its network: `http://127.0.0.1:6379`, the cloud metadata service at `169.254.169.254`, an admin page on `10.0.0.5`. `Sunrice\Admin\Support\PublicAddress` (`@api`) says whether a host is out on the public internet: every address it resolves to must be global unicast, so loopback, private, CGNAT (`100.64.0.0/10`), link-local, unique-local (`fc00::/7`), multicast, broadcast, `0.0.0.0/8`, documentation ranges and IPv6 forms that wrap an IPv4 address (`::ffff:127.0.0.1`, NAT64 `64:ff9b::/96`, 6to4, Teredo) are refused.

```php
use Sunrice\Admin\Support\PublicAddress;

$host = (string) parse_url($url, PHP_URL_HOST);
$ip = PublicAddress::of($host); // null: not public, or doesn't resolve
if ($ip === null) {
    abort(422, 'Only public web addresses can be fetched.');
}
$port = parse_url($url, PHP_URL_PORT) ?? (str_starts_with($url, 'https') ? 443 : 80);
Http::withOptions([
    'allow_redirects' => false, // a redirect could lead inside
    'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]], // connect to the address that was checked
])->get($url);
```

Don't follow redirects and pin the address, or a host name can resolve to a public address for the check and a private one for the fetch. `PublicAddress::isPublic($ip)` checks one IP address; in tests, `PublicAddress::resolveUsing(fn (string $host): array => ['10.0.0.5'])` replaces DNS (pass `null` to go back).

## Developer tools

Inertia's DevTools record every request's page props (the users list with emails, settings) and, with `APP_ENV=local`, serve them at `/_inertia/devtools` to anyone, signed in or not. The panel turns them off unless your app turns them on itself (`INERTIA_DEVTOOLS_ENABLED=true`, or `inertia.devtools.enabled`); do that only on a machine nobody else can reach. Never run a reachable site with `APP_ENV=local` or `APP_DEBUG=true`; super admins see a warning in the panel while debug is on in production, or while `APP_URL` is `http://` there. See [Before going live](installation.md#before-going-live).

## Elsewhere too

- **A log file:** set `SUNRICE_SECURITY_LOG_CHANNEL` (`security.log_channel` in `config/sunrice-admin.php`) to a log channel, e.g. `daily`, to also write each event there as a warning, for fail2ban or a log service.
- **Your code:** every event fires `Sunrice\Admin\Events\SecurityEventRecorded` (`action`, `account`, `label`, `properties`, `ip`, `activity`).
- **Your own events:**

```php
use Sunrice\Admin\Security\SecurityLog;

app(SecurityLog::class)->record('two-factor turned off', $user, null, ['note' => 'by an administrator']);
app(SecurityLog::class)->about('api key rotated', 'integration', $integration, 'Payment gateway');
```

## Email alerts

When something may be a break-in, the panel emails super admins, users with the roles in `security.alerts.roles`, the addresses in `security.alerts.emails` (`config/sunrice-admin.php`), and the roles and addresses chosen in Settings → Security (`SecuritySettings::$alertRoles`, `$alertEmails`). Each alert says what happened and what to do, and links to the security events:

| Alert | When |
| --- | --- |
| An account was locked after wrong passwords | `account locked` |
| One address is trying many accounts | Too many wrong passwords from one IP (password spraying). |
| A powerful account signed in from a new address | Someone with a privileged permission (or a super admin) signed in from an IP they hadn't used. |
| An account signed in after a long time | The first login in `dormant_days` (90). |
| Someone was given privileged access / A role was given privileged access | A user got the super admin role, a privileged permission or a role that has one (read from the event's `added` list). |
| One address keeps asking for password resets | `password reset blocked` |
| A dangerous upload was blocked | `upload blocked` |
| A new AI access token was created | `token created`, not in a [named panel](panel.md#ai-agents-in-a-named-panel) |
| An AI access token was used from a new address | `token used from new IP`, not in a named panel |
| Two-factor login was turned off | `two-factor turned off` |
| The activity log was pruned | `log pruned` |
| Someone keeps opening pages they may not see | `forbidden` (15) panel pages refused (`page refused`) to one signed-in account within 10 minutes. |
| Many exports in a short time | `exports` (5) CSV exports by one person within an hour. |
| Many things deleted in a short time | `mass_deletes` (20) deletes, trashes, unpublishes or purges (deleted content permanently removed, `purged`) by one person or AI agent within 10 minutes (`SecurityAlerts::DESTRUCTIVE_ACTIONS`). |

**Privileged permissions** are the panel's `sunrice.users.*`, `sunrice.roles.*`, `sunrice.settings.*`, `sunrice.ai.*` (connecting agents, letting them read the error log and run commands) and `sunrice.activity.*`, plus what plugins register with `$panel->privilegedPermissions()` (the CMS: `cms.settings.code` and creating, editing and deleting blueprints and fieldsets); `Panel::isPrivilegedPermission()` tells.

The same alert for the same account is sent at most once per `cooldown_minutes` (60), and each one sent is an `alert sent` security event. Turn them off with `SUNRICE_SECURITY_ALERTS=false`. Each recipient's mail is queued (`Mail::queue()`) after the response has gone (`defer()`), so an alert never slows the request it comes from, even with the `sync` driver, which sends it then; with a queue, set up a worker. They need your app's mail settings.

### Your own rules

The built-in rules aren't configurable classes: there's no registry of rules to add to. Your own rule is your own code that decides, then calls **`SecurityAlerts::raise()`** (`@api`): a rule name, a key (the same rule and key alert once per cooldown), a headline, what happened, what to do and optional details. The CMS does it when site code snippets change.

```php
app(\Sunrice\Admin\Security\SecurityAlerts::class)->raise('shop-payout-changed', (string) $shop->id,
    'The payout account was changed', "{$who} changed where payouts go.",
    'If nobody meant to, change it back and check who did it in the activity log.', ['Who' => $who]);
```

It goes to the same people (super admins, `security.alerts.roles`, `security.alerts.emails` and those chosen in Settings → Security), is queued, records an `alert sent` security event, does nothing when alerts are off, and never throws.

To watch the activity log or the security events the way the built-in rules do, listen to `Sunrice\Admin\Events\ActivityRecorded` (every new line, `$event->activity`) or `SecurityEventRecorded`, count what you need, and raise when a threshold is reached:

```php
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Sunrice\Admin\Events\ActivityRecorded;
use Sunrice\Admin\Security\SecurityAlerts;

// In a service provider's boot(): many refunds by one person within an hour.
Event::listen(function (ActivityRecorded $event): void {
    $line = $event->activity;
    if ($line->action !== 'refunded' || $line->user_id === null) {
        return;
    }
    $key = "shop-refunds:{$line->user_id}";
    Cache::add($key, 0, now()->addHour());
    if (Cache::increment($key) === 10) {
        app(SecurityAlerts::class)->raise('shop-many-refunds', (string) $line->user_id,
            'Many refunds in a short time', "{$line->user_name} refunded 10 orders within an hour.",
            'Check the refunds in the activity log, and lock the account if they weren\'t meant.');
    }
});
```

## Captcha

`Sunrice\Admin\Security\Captcha` gives plugins a captcha for public forms: Cloudflare Turnstile (the default), Google reCAPTCHA v2 or hCaptcha, set with `SUNRICE_CAPTCHA_PROVIDER`, `SUNRICE_CAPTCHA_SITE_KEY` and `SUNRICE_CAPTCHA_SECRET_KEY` (`sunrice-admin.captcha`). It's off until both keys are set.

```php
$captcha = app(\Sunrice\Admin\Security\Captcha::class);
$captcha->enabled();          // both keys set
$captcha->name();             // the provider, for people: "Cloudflare Turnstile"
Captcha::ENV_EXAMPLE;         // the .env lines that set it up, for a "For developers" help
$captcha->widget();           // the widget, with the provider's script once per page
$captcha->passes($request);   // the visitor's answer is right (always true when it's off)
```

When the provider can't be reached or refuses the secret key, the answer counts as wrong and a warning is logged. The CMS uses it for forms.
