# Installation

## Requirements

- **PHP 8.4** or newer, with the GD or Imagick extension for image sizes (Imagick is used when it's loaded), and `fileinfo`. The `intl` extension is optional: without it, the CMS names languages by their code unless you name them.
- **Laravel 13**.
- A database Laravel supports: **MySQL** or **MariaDB**, **PostgreSQL**, or **SQLite**. (The CMS's site search uses a full-text index on MySQL, MariaDB and PostgreSQL, and a slower scan on SQLite.)
- Nothing to build: the panel and the CMS ship their admin JavaScript and CSS built. Node is only needed to build your own plugin's pages.

## Installing

The panel alone, for any Laravel app:

```bash
composer require sunrice/admin
```

Or the CMS, which brings the panel with it:

```bash
composer require sunrice/cms
```

### The install command

```bash
php artisan sunrice:install --roles
```

It sets everything up, and it's safe to run again:

- **The user model.** The panel uses [spatie/laravel-permission](https://spatie.be/docs/laravel-permission) for roles, so first it offers to add the `HasRoles` trait to your user model (`App\Models\User`), before anything loads it. If it can't (a model it doesn't recognise), it stops and says so: add `use Spatie\Permission\Traits\HasRoles;` and `use HasRoles;` to the class yourself, then run the command again.
- **The panel provider.** When the app has none, it writes `app/Providers/AdminPanelProvider.php` (the panel at `/admin`, named after `APP_NAME`, with every installed plugin, such as the CMS) and adds it to `bootstrap/providers.php`. Edit it afterwards to change the path or the name, or to add your own resources and settings: see [The panel and plugins](panel.md). An app has one panel; an existing provider is left as it is.
- **Plugins installed later.** When an installed package offers a plugin the panel doesn't have (see [below](#installing-a-plugin-later)), it lists them and offers to add them to the panel provider. `--plugins` adds them without asking; without interaction (`--no-interaction`) it only says what to add.
- **The plugins' steps.** After the permissions and roles, it runs the install steps plugins add ([The install step](plugins.md#the-install-step)). The CMS's: when the app's own `/` route answers the site's address (Laravel's `Route::get('/', function () { return view('welcome'); });` in `routes/web.php`, which a new Laravel app has), the homepage chosen in Settings → Site never shows, because the app's routes win over the CMS's. It explains this and offers to remove Laravel's welcome route from `routes/web.php` (the closure, arrow-function or `Route::view('/', 'welcome')` form). Without interaction it prints the lines to remove. A `/` route of your own is left alone, with a note. Then it offers, one question each, a Pages and a Posts collection the site doesn't have yet ([Pages and Posts to start with](../../cms/docs/collections.md#pages-and-posts-to-start-with)); without interaction it makes neither. Last, it offers to add a Sunrice section to the app's `AGENTS.md` for AI coding agents, pointing them to the guide to building the site ([for coding agents](../../cms/docs/ai.md#for-coding-agents-in-the-apps-code)); without interaction it only names `php artisan sunrice:agents`, which writes it.
- **The rest.** It publishes `config/sunrice-admin.php` (when you don't have it yet), runs the migrations, publishes the admin's assets (the panel's, and the plugins' through the `laravel-assets` tag), links `public/storage` for the media library, syncs the permissions, creates the [default roles](permissions.md#default-roles) (`--roles`), and offers to create a super admin (`--no-user` skips it; `php artisan sunrice:make-admin` does it later).

The provider it writes, for an app named Acme with the CMS:

```php
<?php

declare(strict_types=1);

namespace App\Providers;

use Sunrice\Admin\Panel;
use Sunrice\Admin\PanelProvider;
use Sunrice\Cms\CmsPlugin;

final class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->path('admin')
            ->brand('Acme')
            ->plugin(CmsPlugin::make());
    }
}
```

Sign in at `/admin`.

### Installing a plugin later

Installed the panel first and a plugin (the CMS, say) afterwards? Require it, then run the install command again:

```bash
composer require sunrice/cms
php artisan sunrice:install
```

It finds the plugins installed packages offer (each names its plugin class in its `composer.json`, see [Plugins](plugins.md#the-layout)) that the panel doesn't have, and offers to add them to your panel provider: an import for each (`use Sunrice\Cms\CmsPlugin;`, in order with the others) and a `->plugin(CmsPlugin::make())` at the end of the `return $panel->…;` chain in `panel()`, indented like the rest. Run it again and nothing is added twice. Then it carries on as usual (migrations, assets …); the plugins' permissions (and roles, with `--roles`) are synced by a fresh `php artisan sunrice:sync-permissions` (`sunrice:roles`), because the panel of the command that's running was set up before the plugins were added. If that fails, it tells you to run them yourself.

It edits the provider only when it's the app's own file and `panel()` is one `return $panel->…;` (or `return $panel;`) statement. Anything else (a provider that builds the panel another way, in a package, or a file it can't write) is left as it is, and so is the file when you answer no or run without interaction: it prints the lines to add, and where:

```
  To add them, in app/Providers/AdminPanelProvider.php, import them:
    use Sunrice\Cms\CmsPlugin;
  and add to the end of `return $panel->…;` in panel(), before the `;`:
    ->plugin(CmsPlugin::make())
  Then run php artisan sunrice:install again.
```

The CMS's config is published separately when you want to change it: `php artisan vendor:publish --tag=sunrice-cms-config`. Its starter templates for the site: `php artisan vendor:publish --tag=sunrice-cms-templates` (see [the site](../../cms/docs/site.md#starter-templates)).

### Starting from a starter site

A new CMS site is empty: no pages, no templates of its own, and `/` is a 404 until you choose a homepage in Settings → Site. To begin with a whole site instead (structure, sample content with its images, templates, CSS, a homepage), install a starter with the starter kit: `composer require sunrice/starter-kit`, then `php artisan sunrice:starter blog` for its small Blog starter, after `sunrice:install`. See [Starter sites](../../starter-kit/docs/starters.md) for the starters there are, what installing one does and how to make your own.

## On the server

### The scheduler

Run Laravel's scheduler every minute:

```
* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
```

The panel schedules `sunrice:activity-prune` (old activity log lines) and `model:prune` for kept edits, daily; the CMS schedules `sunrice:publish-scheduled` every minute (scheduled entries go live and the caches clear) and `model:prune` for old form submissions and spam, daily.

### A queue worker

Security alert emails are always queued; the CMS queues its comment and form notifications; and image sizes are made on the queue whenever the default queue connection isn't `sync`. With `QUEUE_CONNECTION=database` (or `redis` …), keep a worker running with Supervisor, systemd or your host's process manager:

```bash
php artisan queue:work
```

With `sync`, queued work runs during the request instead. See [Mail](mail.md) for the mailer itself, and send a test email from **Settings → Mail** once it's set up.

On **SQLite**, a worker and the site write to the same file. Laravel's default `sqlite` connection begins transactions `DEFERRED`, and one that reads and then writes while another connection is writing fails at once with "database is locked" (a busy timeout doesn't help there). With a worker, or more than a few editors, set it in `config/database.php` (there are no environment variables for these; `php artisan config:publish database` writes the file if the app has none):

```php
'sqlite' => [
    // …
    'busy_timeout' => 5000,
    'journal_mode' => 'wal',
    'transaction_mode' => 'IMMEDIATE',
],
```

### The storage link

The media library stores files on the `public` disk (`sunrice-admin.media.disk`), served through `public/storage`. `sunrice:install` makes the link; on a new server, run `php artisan storage:link`. Until it exists, the Media page warns uploaders. See [Media](media.md#headers-at-the-web-server) for headers to set on that folder at the web server (for Apache, `sunrice:install` writes them as an `.htaccess` there).

### Assets

`php artisan sunrice:assets` copies the panel's built assets to `public/vendor/sunrice-admin`, and the CMS's and other plugins' bundles to their folders (`public/vendor/sunrice-cms` …, every bundle with `PluginBundle::publishedFrom()`), listing each. **Run it after every update**, and in your deploy script. `php artisan vendor:publish --tag=laravel-assets --force`, which Laravel's own `composer.json` runs after every `composer update`, still publishes the plugins' bundles too. Add `sunrice:assets` to the same script, so an update never leaves old assets behind:

```json
"post-update-cmd": [
    "@php artisan vendor:publish --tag=laravel-assets --ansi --force",
    "@php artisan sunrice:assets --ansi"
]
```

Until the panel's are published, admin pages show only a notice saying so. After an update without publishing, the panel keeps running the old ones, and super admins see a warning at the top of each page saying which are older than the installed packages (the panel's and the CMS's, compared with the packages' builds) and to run `sunrice:assets`. With packages installed from a path (a symlinked `"type": "path"` repository), a change to them (a `git pull`) doesn't go through `composer update`, so its scripts don't run: run `php artisan sunrice:assets` yourself after changing them. Until then the browser keeps the published files, under the same URLs (a bundle's `?v=` comes from the file served, not the package's build); once they're published, open admin tabs load the new code on their next click. A published folder that is itself a symlink to a package's `dist/` is left alone by `sunrice:assets` (it's never emptied through the link).

#### Compression and caching

The web server serves these files, not PHP. When they're published, `sunrice:assets` (for the panel's and the plugin bundles' it copies) and `vendor:publish` (for the CMS's and other plugin bundles' that say where they're published, `PluginBundle::publishedFrom()`) write a gzip copy (`.gz`, level 9) next to every script and stylesheet, and a Brotli one (`.br`) when PHP has the `brotli` extension, so the server can send them compressed without compressing on each request: the panel's main script is 368 kB, 118 kB gzipped and 101 kB with Brotli. A copy newer than its file is left as it is. The files under `vendor/sunrice-admin/assets/` have a hash in their name that changes with their content, so browsers may keep them for a year. With nginx:

```nginx
location /vendor/ {
    gzip_static on;          # the .gz copies
    # brotli_static on;      # the .br copies, with the ngx_brotli module
    add_header Vary Accept-Encoding;
    location /vendor/sunrice-admin/assets/ {
        gzip_static on;
        add_header Vary Accept-Encoding;
        add_header Cache-Control "public, max-age=31536000, immutable";
    }
}
```

With Caddy, `file_server { precompressed br gzip }` serves them, and `header /vendor/sunrice-admin/assets/* Cache-Control "public, max-age=31536000, immutable"` adds the long cache. With Apache, `mod_deflate` compresses them on the fly (`AddOutputFilterByType DEFLATE text/javascript application/javascript text/css`) and `mod_expires` or a `Header set Cache-Control` in a `<Directory>` for `public/vendor/sunrice-admin/assets` adds the cache. Plugin bundles (the CMS's `vendor/sunrice-cms`) keep their file names between versions, so give them a short cache or none; their `.gz` and `.br` copies are served the same way.

Behind a CDN or caching proxy, the same goes: keep the hashed files (`/vendor/sunrice-admin/assets/`, and `/build/assets/` for an app's own Vite build) for a year, and never cache the panel's pages (`/admin` and everything under it), which are per user and say `Cache-Control: no-cache, private`. For a site the CMS runs, see the CMS's [CDNs and reverse proxies](../../cms/docs/caching.md#cdns-and-reverse-proxies).

### Restricted hosting

Some hosts list PHP functions in `disable_functions` (RunCloud's default PHP-FPM and most shared hosting): often `proc_open` and `fpassthru`. The panel and the CMS work there. PDF text is read in PHP when `pdftotext` can't be started ([AI access → Reading file text](ai.md#reading-file-text)), and files sent from storage (form submission attachments, for one) are streamed with `stream_copy_to_stream()`, never `fpassthru()`. Laravel's `Storage::download()` and `Storage::response()` use `fpassthru()`, so they fail on these hosts; in your own code and plugins, use `Sunrice\Admin\Support\FileStream` (`@api`) instead:

```php
use Illuminate\Support\Facades\Storage;
use Sunrice\Admin\Support\FileStream;

// Check access and that the file exists first.
return FileStream::download(Storage::disk('local'), $path, 'Invoice 42.pdf', ['X-Content-Type-Options' => 'nosniff']);
// Or shown in the browser where it can be: FileStream::response($disk, $path, $name, $headers).
```

Both return a `StreamedResponse` that reads the disk's `readStream()` into the output, so a large file is never held in memory. They set `Content-Type` (the file's, or `application/octet-stream`), `Content-Length` and `Content-Disposition` (`attachment` or `inline`, with an ASCII fallback name and slashes in the name replaced) unless you pass them, and send your other headers as given. A test in `tests/Arch` keeps `fpassthru` and `Storage` `download()`/`response()` out of the packages.

### Before going live

- `APP_ENV=production` and `APP_DEBUG=false`: with debug on, error pages show code, settings and secrets to anyone. Super admins see a warning at the top of each panel page while debug is on in production.
- `APP_URL` set to the site's `https://` address: links in emails and the sitemap are built from it ([Links in emails](security.md#links-in-emails)), and super admins see a warning while it's `http://` in production. Turn on Laravel's `TrustHosts` middleware too.
- TLS on the web server, with plain HTTP redirected to HTTPS, and `Strict-Transport-Security` (HSTS, e.g. `max-age=31536000`) once everything is served over HTTPS: at the web server, or for the site's pages in the CMS's `site.headers`.
- `SESSION_SECURE_COOKIE=true`, so the session cookie is never sent over plain HTTP.
- A real mailer (`MAIL_MAILER=smtp`, `ses`, `postmark` …, not `log` or `array`): password resets, two-factor codes and security alerts are emails. Send a test from **Settings → Mail**.
- `expose_php = Off` in `php.ini`, so responses don't announce the PHP version (`X-Powered-By`).
- Headers for the media directory at the web server ([Media](media.md#headers-at-the-web-server)).
- The scheduler and a queue worker (above).
- [Two-factor login](auth.md#two-factor-login) on (Settings → Security), recommended for any panel with administrators.
- The panel's [Content-Security-Policy](security.md#content-security-policy) is on: check the browser console after customising the panel (`SUNRICE_CSP_REPORT_ONLY=true` reports without blocking), and turn on the site's if your templates allow it (`SUNRICE_SITE_CSP_ENABLED`, the CMS's `site.csp`).

## Upgrading

After `composer update`:

```bash
php artisan migrate               # new tables and columns; also syncs the permissions
php artisan sunrice:assets        # the panel's and the plugins' (the CMS's) admin assets
php artisan sunrice:roles         # optional: give the default roles new permissions
php artisan view:clear            # compiled views of components that changed
php artisan cache:clear           # with the CMS: also its caches and pages kept with the old templates
php artisan queue:restart         # workers pick up the new code
```

In production, `migrate` needs `--force`; [Upgrading](../../../docs/upgrading.md) has the steps for a production deploy.

Then read [Upgrading](../../../docs/upgrading.md) for the changes that need something from you, and the `CHANGELOG.md` for everything else. Run `migrate` after every update: new versions add migrations, and the permission sync that follows it creates the permissions new features need.
