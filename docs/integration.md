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
Account, Commerce, Biteship, Midtrans, Xendit and Content Restriction versions.
AI Assistant and Visual Editor track `dev-main` until they have stable tags.
The job logs the versions resolved for each run.

The check discovers packages, installs roles and permissions, runs migrations,
publishes assets, boots the panel, checks guest redirects from /admin and
/account, and requests both sign-in pages. It checks
plugin registration, gateway providers, representative database tables and
the published Admin manifest files, CMS stylesheet, entry script and its
direct chunk imports against the framework source. This is a fresh install
check. Keep running package tests for upgrades, checkout, permissions and
external service behavior.

## Testing plugin candidates

Pass each local plugin checkout and its proposed version. The script takes
the tracked files from the HEAD commit of each plugin, including its shipped
assets. Commit changes locally before testing. For example, before publishing
the two Commerce 0.6 plugins together, run

```bash
bash tests/Integration/run.sh 0.8.20 \
  ../sunrice-commerce-multi-locations=0.2.0 \
  ../sunrice-commerce-rental=0.2.0
```

Multi-Locations 0.2 must be available on Packagist before releasing Rental
0.2 on its own. Add their constraints to the plugin list once both versions
are published. The older releases require Commerce 0.4.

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
