# Testing a release in a clean Laravel app

Run the same check as the release workflow from a Sunrice checkout. Supply the
proposed framework version without a leading v. For example, to try 0.8.21, run

```bash
bash tests/Integration/run.sh 0.8.21
```

This needs Bash, Git, tar, Composer 2, PHP 8.4 with SQLite and the usual
[Sunrice extensions](../packages/admin/docs/installation.md#requirements),
plus access to Packagist and GitHub. Only run it with trusted checkouts.
The installer creates a temporary Laravel 13 project with its own SQLite file,
array mailer and synchronous queue. The directory is removed on exit.
No Node build runs.

Composer copies the three packages in the framework checkout at the requested
version. Their real dependency constraints, including `self.version`, still
apply. [The plugin list](../tests/Integration/plugins.json) uses published
Account, Commerce, Biteship, Midtrans, Multi-Locations, Xendit and Content Restriction versions.
The check requires the locations plugin and its location, stock, movement and transfer tables.
AI Assistant and Visual Editor track `dev-main` until they have stable tags.
The job logs the versions resolved for each run.

The check discovers packages, installs roles and permissions, runs migrations,
publishes assets, boots the panel, checks guest redirects from /admin and
/account, and requests both sign-in pages. It checks
plugin registration, gateway providers, representative database tables and
the published Admin manifest files, CMS stylesheet, entry script and its
direct chunk imports against the framework source. The framework workflow also runs an upgrade
check with the same assertions. Keep running package tests for upgrades, checkout, permissions and
external service behavior.

## Testing plugin candidates

Pass each local plugin checkout and its proposed version. The script takes
the tracked files from the HEAD commit of each plugin, including its shipped
assets. Commit changes locally before testing. For example, to test a Multi-Locations candidate before publishing it, run

```bash
bash tests/Integration/run.sh 0.8.20 ../sunrice-commerce-multi-locations=0.2.1
```

## Release workflows

Framework PRs and pushes to main test the checkout using the latest stable
version listed in the changelog. The release workflow instead uses the proposed
version and tests the supplied main commit, defaulting to the tip of main.
The tag job takes the exact commit returned by the successful read-only job.

Plugin repositories can call [the shared release check](../.github/workflows/plugin-integration.yml)
with `version` and an optional `commit`. It checks that the commit is on the
plugin's main branch and runs the candidate against framework main. The caller's
tag job must depend on this check and use its `commit` output. Use the release
workflow to publish. Manually pushing a tag bypasses the pre-release checks.

## Testing upgrades

Run `SUNRICE_UPGRADE_TEST=1 bash tests/Integration/run.sh 0.8.20` with
the candidate framework version. The fixture installs published 0.8.20 with
Commerce 0.6.149 and the plugins above (AI Assistant and Visual Editor at a
release instead of `dev-main`, which may need a newer Admin), creates a role and active cart, and
deliberately leaves a stale CMS script. It updates the same application from
its lock file to the checkout and compatible plugins, then verifies Commerce
0.6.151 or later, both records, published assets and boot checks. Run the
clean install separately. Update the baseline when requirements change.
