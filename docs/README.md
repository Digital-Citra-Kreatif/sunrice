# Sunrice documentation

Developer documentation for `sunrice/admin` (the panel), `sunrice/cms` (the CMS, a plugin for the panel) and `sunrice/starter-kit` (starter sites for the CMS). Each package ships its own pages in its `docs` folder (`packages/admin/docs`, `packages/cms/docs`, `packages/starter-kit/docs`); this folder holds the index and what spans both. Inside the panel, the same pages are on **Help → Developer docs**; the user guide for editors is on **Help → Guide** (its files are in `packages/admin/guide` and `packages/cms/guide`).

## Start here

- [Installation](../packages/admin/docs/installation.md): requirements, installing, the panel provider, the scheduler, the queue worker, assets, upgrading.
- [Upgrading](upgrading.md): how to upgrade, and the changes that need something from you.
- [Deployment checklist](deployment.md) covers plugin selection, staging, asset checks and recovery.
- [Architecture](architecture.md): how the panel, the CMS and other plugins fit together.
- [Building a site](../packages/cms/docs/building-a-site.md): the task-ordered guide for AI agents (and people) building or converting a website with the panel and the CMS: the content model, settings, templates, a static site turned into Sunrice, the final checklist.

## The panel (`sunrice/admin`)

| Page | |
| --- | --- |
| [The panel and plugins](../packages/admin/docs/panel.md) | The panel provider, plugins, navigation, dashboard widgets, routes, error pages, shared data, Help pages, what users own, privileged permissions. |
| [Writing a plugin: the Shop example](../packages/admin/docs/plugins.md) | A complete plugin, and testing it with Testbench. |
| [Configuration](../packages/admin/docs/configuration.md) | Every key of `config/sunrice-admin.php`. |
| [Commands](../packages/admin/docs/commands.md) | Every panel Artisan command. |
| [Signing in](../packages/admin/docs/auth.md) | Login, two-factor login, brute-force protection, password reset. |
| [Roles and permissions](../packages/admin/docs/permissions.md) | spatie/laravel-permission, the first admin, super admins, permissions from code and data, default roles. |
| [Users and roles](../packages/admin/docs/users.md) | The Users and Roles screens, who may manage whom, deleting a user. |
| [Resources](../packages/admin/docs/resources.md) | Admin screens for Eloquent models: forms, tables, actions, export. |
| [Settings](../packages/admin/docs/settings.md) | Typed settings sections. |
| [Branding](../packages/admin/docs/branding.md) | Settings → Branding: name, logo, font, colour, sign-in page. |
| [Admin pages in React](../packages/admin/docs/frontend.md) | Plugin pages with `@imajiner/admin-sdk`, styles, UI components, the design language. |
| [Design standard](../packages/admin/docs/design.md) | How every panel screen looks, behaves and speaks, in English and Indonesian: patterns, components, two complete examples, and an audit checklist. |
| [Preferences](../packages/admin/docs/preferences.md) | Per-user preferences (table columns and page size). |
| [Panel languages](../packages/admin/docs/languages.md) | Each user's panel language, apart from the site's; translations for the panel and plugins. |
| [Edit locks](../packages/admin/docs/locks.md) | One editor at a time, kept edits. |
| [Media](../packages/admin/docs/media.md) | The media library, usage, optimizing images, picking media. |
| [Mail](../packages/admin/docs/mail.md) | What the panel sends, the mailer, the queue worker, Settings → Mail. |
| [Activity log](../packages/admin/docs/activity.md) | Who changed what; recording your own; pruning. |
| [Events and hooks](../packages/admin/docs/events.md) | The panel's events (media, settings, activity, security, signing in) and hooks. |
| [Security](../packages/admin/docs/security.md) | Security events, accounts in the wrong hands, headers, email alerts and your own rules, captcha. |
| [AI access](../packages/admin/docs/ai.md) | Tokens, the MCP endpoint, the panel's tools, tools from plugins, docs for agents. |

## The CMS (`sunrice/cms`)

| Page | |
| --- | --- |
| [Building a site](../packages/cms/docs/building-a-site.md) | Start here: the content model, setting up, templates, converting a static site, rules and a final checklist, task by task. |
| [Collections and entries](../packages/cms/docs/collections.md) | Collections, editing entries, the entries list, languages, drafts and publishing, revisions, the dashboard. |
| [Fields, blueprints and fieldsets](../packages/cms/docs/fields.md) | Field types, the builder, your own field types. |
| [Taxonomies and terms](../packages/cms/docs/taxonomies.md) | Taxonomies, terms, term pages. |
| [Globals](../packages/cms/docs/globals.md) | Global sets. |
| [Menus](../packages/cms/docs/menus.md) | Menus and their links. |
| [Forms](../packages/cms/docs/forms.md) | Forms, submissions, the form component. |
| [Comments](../packages/cms/docs/comments.md) | Comments, moderation, Settings → Comments. |
| [The site](../packages/cms/docs/site.md) | URLs, templates, SEO, site code, layout helpers, redirects, listing pages, querying entries, components, search, previews. |
| [Site search](../packages/cms/docs/search.md) | Matching, synonyms, Did you mean, the search page, the search box with live results and the results components. |
| [Helpers and the `Cms` facade](../packages/cms/docs/helpers.md) | `Cms::…`, the `cms_*` functions, `@bodyClass`, the `EntryQuery` reference. |
| [Caching and scheduled publishing](../packages/cms/docs/caching.md) | The site's cache, the whole-page cache, Settings → Cache and clearing the caches, scheduled publishing. |
| [Events and hooks](../packages/cms/docs/events.md) | Every content event (before a save: change or refuse it; after it: notify), who did it, imports and AI agents, listening and queued listeners, examples, and every other hook. |
| [Machine translation](../packages/cms/docs/translation.md) | Translators, `sunrice:translate`. |
| [Structure tooling](../packages/cms/docs/structure.md) | References, renaming fields, export and import, leftovers, demo content. |
| [AI tools for content](../packages/cms/docs/ai.md) | The CMS's tools for AI agents; `AGENTS.md` and Laravel Boost for coding agents. |
| [Configuration](../packages/cms/docs/configuration.md) | Every key of `config/sunrice-cms.php`. |
| [Commands](../packages/cms/docs/commands.md) | Every CMS Artisan command. |

## Starter sites (`sunrice/starter-kit`)

| Page | |
| --- | --- |
| [Starter sites](../packages/starter-kit/docs/starters.md) | What a starter is, installing one, making one from a site, writing a good one, shipping and testing it. |
