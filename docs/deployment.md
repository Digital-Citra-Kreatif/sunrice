# Deploying Sunrice with plugins

## Choose the stack

Start with [installation](../packages/admin/docs/installation.md) for the
panel provider, user model and first admin. Add CMS for content and Starter Kit
for starter sites. Resolve these three at the same version. Add Account
for customer sign-in and Content Restriction for membership access. Test with
a guest, a member and an expired membership before enabling a paywall.

For stores, install Commerce and the payment, shipping and location plugins
the store uses. The tested combination includes Commerce 0.6.151 and
Multi-Locations 0.2.0. Check provider mode, callback URLs, currency, storage
and the scheduler in staging. Keep mail and payments in test mode there.
For plugins on dev-main, review the exact commits in composer.lock.

## Rehearse an update

1. Back up the database, public and private media, templates and configuration.
   Keep the previous release and lock file. Test restoration in isolation.
2. In development, preview with `composer update 'sunrice/*' -W --dry-run`.
   Review transitive changes. Use `composer prohibits sunrice/commerce 0.6.151`
   to investigate a blocked target. Follow [upgrading](upgrading.md) and
   commit the tested lock file.
3. In staging, use `composer install` with that lock. Confirm versions via
   `composer show 'sunrice/*'` and run `composer check-platform-reqs`.
   Match production PHP extensions and the queue backend.
4. Run the migration, asset, cache and worker steps in the upgrade guide.
   Verify `php artisan migrate:status` and `php artisan schedule:list`.
   For Commerce, check `php artisan commerce:doctor` and
   `php artisan queue:failed`. Investigate failures before replaying jobs.
5. Check sign-in pages and an authenticated page. Verify the browser
   loads Admin JavaScript and CSS and CMS chunks without errors. Successful
   publication alone cannot confirm the files reached the web server.
   With a path checkout, rebuild missing dist files in the package first.
   Rehearse a draft save and a sandbox checkout, including stock changes.

Maintainers can also run the [Laravel integration fixture](integration.md).
It uses a disposable app and excludes custom themes and live providers.

## If a check fails

Stop the rollout. Pause writes and workers if schema or job formats changed.
Compare installed versions and migrations to the last good release.
Roll back code and assets together only if the schema and queued payloads are
compatible. Otherwise rehearse a forward repair or restore the matched backup
in isolation and reconcile any orders since the snapshot before switching.
After putting older code back, run `php artisan optimize:clear` before opening
the site, then `php artisan sunrice:assets` and `php artisan queue:restart`.
Laravel recompiles a view only when its file is newer than the compiled one, so
without it the panel can answer 500 from the newer version's compiled views.
To keep the app's default cache store, run `view:clear`, `config:clear`,
`route:clear` and `event:clear` instead.
