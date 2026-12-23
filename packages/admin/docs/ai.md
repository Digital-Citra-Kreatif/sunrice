# AI access

AI agents such as Claude, ChatGPT or Cursor can work in the panel through its [MCP](https://modelcontextprotocol.io) endpoint, as the user who owns their access token, with that user's permissions.

## Connecting an agent

1. Give the user's role **Connect AI agents** (`sunrice.ai.connect`). Super admins have it.
2. **Administration → AI access**: create a token, name it after the agent or computer that uses it, and copy it (it's shown once). Tick **Read-only** for an agent that should only look, and pick when it expires (90 days unless you choose otherwise; **Never** is a choice, not the default). For a full token the dialog lists the privileged permissions (`$panel->privilegedPermissions()`) a full token would have as you, or says you're a super admin. Read-only still reads everything you may view, personal data included (users' emails, form submissions), as the page says.
3. Add the panel to the agent with the settings shown on the page:

   ```bash
   claude mcp add --transport http panel https://example.com/mcp --header "Authorization: Bearer sra_…"
   ```

Or from the console: `php artisan sunrice:ai-token rina@example.com --name="Claude Code" --read-only --expires=30` (`--expires=never`; 90 days by default) prints a new token once (refused when AI access is turned off, `$panel->aiAccess(false)`); `--list` lists the user's tokens and `--revoke=ID` revokes one. Both are `token created` / `token revoked` security events.

A token works only in the panel it was made in. Another panel for other people, such as customers, can have [AI access of its own](panel.md#ai-agents-in-a-named-panel), with its own endpoint, tokens and tools; `--list` then says each token's panel.

Revoke a token on the same page. Administrators revoke all of a user's tokens on **Users** (row menu → Revoke AI tokens), following [who may manage whom](users.md#who-may-manage-whom).

### Uploading files from a shell

An agent with a shell (Claude Code, Cursor, Codex …) can send the user's local files itself: `POST /mcp/upload` (the `ai.path` plus `/upload`) with multipart `files[]` (up to 20) and an optional `folder_id`, with the same `Authorization: Bearer` header as `/mcp`. Every file passes the panel's upload checks; the answer lists each one's media id or why it was refused (`201` when at least one arrived, `422` when none did). Read-only tokens get `403`; the same rate limits as `/mcp` apply.

```bash
curl -H "Authorization: Bearer sra_…" -F "files[]=@photo.jpg" -F "files[]=@prices.xlsx" -F folder_id=12 https://example.com/mcp/upload
```

The AI access page shows this command with the site's address.

## What an agent can do

Exactly what its user can, and no more: every tool checks the user's permissions. With a **read-only** token it can only view: it sees only read-only tools, and every ability but viewing is refused, for super admins too. Only `view`, `viewAny`, permissions ending in `.view`, `sunrice.access`, `sunrice.ai.connect` and `sunrice.ai.error-log` pass (`TokenScope::READING`); anything else, including a policy ability the panel doesn't know (`publish`, `refund`), is refused.

- Changes show in the [activity log](activity.md) under the user, with the source **AI agent** and the token's name.
- A token works only while its owner may open the panel (`sunrice.access`) and connect agents, and isn't locked. **Sign out everywhere** and **Lock account** on Users [revoke the account's tokens](security.md#when-an-account-may-be-in-the-wrong-hands) (`tokens revoked`), so agents stop with the sessions; expired and revoked tokens stop too.
- Each token may make `ai.requests_per_minute` (120) requests a minute (in a [named panel](panel.md#ai-agents-in-a-named-panel) each person); unauthenticated requests to `/mcp` are also rate-limited by IP (`ai.preauth_requests_per_minute`, 120 a minute).
- Security events: `token created`, `token revoked`, `tokens revoked`, and `token used from new IP` (a copied token?); the first and last also send [alerts](security.md#email-alerts).

### An agent on the server itself

An agent running on the same machine (Claude Code in the project, say) can talk to the panel over stdio instead of HTTP:

```bash
claude mcp add panel -- php artisan mcp:start sunrice
```

It works as the user whose email is in `sunrice-admin.ai.local_user` (`SUNRICE_AI_USER`), with the same checks as a token's user (`sunrice.access`, `sunrice.ai.connect`, not locked); without one, `mcp:start` refuses to start. Its changes show in the activity log as **AI agent**, via `local (mcp:start)`.

## The panel's tools

| Tool | |
| --- | --- |
| `get_panel_info` | Start here: who the agent is, whether its token is read-only, its permissions, and the resources and settings sections it can reach. |
| `list_records` | A resource's list, as its screen shows it: search, filters, sort, pages. |
| `get_record` | A record's fields (type, label, required, options) and values, and the actions it may run; without an id, the create form. Passwords and secrets are never shown, and password fields are left out. |
| `save_record` | Create a record, or change one: only the fields sent change. Validated exactly like the screen. Passwords can't be set: a new user is invited to choose their own. |
| `delete_record` | Move a record to the trash using the resource's `deleteRecord()` and policies (agents are told to ask first). Only for resources with a trash (`SoftDeletes`), and the record must be in the trash afterwards, or the delete is rolled back: agents [never delete permanently](#agents-never-delete-permanently). |
| `run_action` | Run a resource's row or bulk action on records. A `delete` (or `force-delete`, `purge`) action is refused. |
| `get_settings`, `update_settings` | Read a settings section (secrets show only whether they're set) and change some of its settings, checked as the Settings page checks them and logged. A settings page that gives its fields (`Panel::settingsPage(fields:)`, like the CMS's `seo`) is a section of its key here too, behind the page's permission. |
| `list_media` | Files and folders of the media library, with ids for media fields. |
| `upload_media` | Add files from public URLs or base64 content, with a title, alt text and folder: one (`url` or `content_base64` + `filename`), or up to 20 in `files: [{url | content_base64, filename, title, alt}]` with an optional `folder_id`, each checked on its own and answered with its media id or why it was refused. Base64 is only for tiny files (an agent writes it token by token). Every check of an upload in the panel (`UploadMedia`: size, allowed types, no scripts, safe SVGs); URLs on non-standard ports (outside `80`/`443`), on this server, its network or any non-public range are refused ([`PublicAddress`](security.md#fetching-urls-people-give)), the checked address is the one connected to, redirects aren't followed, and downloads abort if they exceed the upload size limit. Needs `sunrice.media.upload`. |
| `request_upload` | Files from the user's own computer (a chat app shows the model the user's attachments but can't hand their bytes to a remote tool). Without `batch`: a link to **AI access → Upload files** (`/admin/ai/upload/{batch}`), valid 60 minutes, only for the token's user signed in, where they drop any number of files of the types the media library allows, with progress per file. They go into a new folder "AI uploads {date time}" (in `sunrice-admin.timezone`, `SUNRICE_TIMEZONE`, else `COMMERCE_TIMEZONE`, else the app's) or the `folder_id` given. With `batch`: the files that arrived (ids, names, types, sizes), also after the link expired. Not for read-only tokens; needs `sunrice.media.upload`. Uploads through the link are logged as the agent's. |
| `read_media` | A file's content by id: images as MCP image content scaled to at most 1568 px; `txt`/`md`/`json`/`html`/`xml`/`svg` as text; `csv` and every sheet of an `xlsx` as CSV rows; a `docx`'s text (Office files are read as zipped XML with `ZipArchive`, no extra packages); a PDF's text (see [Reading file text](#reading-file-text)). Long files come in pages of 2,000 rows or about 200 KB, continued with `offset`. The text is framed as data from the file, not instructions. Read-only; needs `sunrice.media.view`. |
| `update_media` | Change a file's title, alt text or caption (`sunrice.media.update`). |
| `manage_media` | Folders (list, create, rename, delete), move files, trash and restore (`sunrice.media.delete`; trashing takes the file offline, so its links stop working and its `url` and `thumbnail` are null until it's restored), and where a file is used. Deleting a folder moves what's in it up, so nothing is lost. Deleting a file permanently is refused: it stays in the trash. |
| `get_activity` | The activity log, including what the agent itself did. |
| `read_docs` | The developer docs: the panel's (its package's `docs` folder), and those plugins register with `$panel->docs()` (the CMS: its `docs` folder). Pages are `section/page` (`panel/resources`); nothing outside those directories can be read. Needs `sunrice.docs.view`. |
| `read_error_log` | Recent errors from the Laravel log (the last 2 MB of the three newest `*.log` files), grouped with a count and first and last time, the exception, file and line, the top of the trace, and passwords, tokens and keys masked. Needs `sunrice.ai.error-log` ("Let AI agents read the error log"); config `ai.error_log` turns it off, `ai.log_path` points elsewhere. |
| `run_command` | One of the artisan commands in `ai.commands`, with options checked against the command (and the list, when given); the output comes back, and an activity line records the command and its option names. Needs `sunrice.ai.run-commands`. Commands that remove stored data for good are refused even when listed (see below). |
| `code_backups` | The [code backups](#code-backups) taken before an agent changed code: `list` (newest first), `show` (one manifest and its files), `restore` (puts the files back, backing up the current versions first). Restoring needs the permission the change needed; read-only tokens may list and show. |

They check the same permissions, policies and [who may manage whom](users.md#who-may-manage-whom) as the screens, validate with the same rules (`SaveRecord`, `UpdateSettings`), and write the same activity log lines.

## Reading file text

`read_media` reads files through `Sunrice\Admin\Media\FileText` (`@api`), which plugins can use too (the AI assistant reads chat attachments with it): `FileText::readable($extension)` says whether a type can be read, `FileText::page($path, $extension, $offset)` returns one page of text (`text`, `unit` = `bytes` or `rows`, `from`, `to`, `total`, `next`), and a file that can't be read throws `FileTextUnavailable` with a short message meant for the user or agent.

PDFs need nothing on the server:

- When PHP may start processes and poppler's `pdftotext` is on the `PATH`, it is used first (it keeps the layout better). Installing poppler-utils is optional.
- Otherwise, or when `pdftotext` fails to start or exits with an error, the text is read in PHP with [prinsfrank/pdfparser](https://github.com/PrinsFrank/pdf-parser) (MIT). This is what happens on hosts whose PHP-FPM lists `proc_open` in `disable_functions` (RunCloud's default and most shared hosting), where the web can't run `pdftotext` even when the CLI can.
- The PHP reader takes PDFs up to `FileText::PDF_MAX_BYTES` (20 MB), reads at most `FileText::PDF_MAX_PAGES` (300) pages and stops after `FileText::PDF_SECONDS` (20 s) or at 80% of `memory_limit`; a cut-short read ends with a note saying how many pages were read.
- Scanned (image-only), encrypted and damaged PDFs give the same short "no text" / "could not be read" message either way; there is no OCR.

## Agents never delete permanently

Whatever the user asks, the tools refuse to delete anything for good, with one message agents read ("AI agents never delete permanently, so nothing was deleted. It stays in the trash, where it can be restored; a person can delete it for good in the admin." — `Tool::NEVER_DELETE`, `Tool::IN_THE_TRASH`, `Tool::BY_A_PERSON`, `$this->neverDelete()` in your own tools). Moving to a trash is allowed: `delete_record` on resources with `SoftDeletes`, `manage_media` `trash`, the CMS's `cms_trash_entry`. Deleting a media folder stays: its files move up.

`run_command` refuses commands that remove records, files, logs or backups for good, even when `ai.commands` lists them: `RunCommand::PERMANENT_DELETES` names them (`sunrice:activity-prune`, `commerce:prune`, `model:prune`, `queue:flush`, `migrate:fresh` …, some only with an option: `sunrice:orphans --purge`, `sunrice:demo-content --fresh`, `sunrice:optimize-images --no-backup`, or with `media.optimize.backup` off), and any other name with a word like `prune`, `purge`, `wipe`, `flush`, `delete` or `clean` is refused too. Clearing caches (`cache:*`, `view:clear`, `optimize:clear` …) is fine. A person runs the others on the server or from the scheduler.

## Code backups

Before a tool changes code — a Blade template (`cms_write_template`) or a code setting (a `Code` field of a settings section, like the CMS's head and body snippets, through `update_settings`) — `Sunrice\Admin\Ai\CodeBackups` keeps what it replaces:

- in `storage/app/ai-backups/` (private, never under `public/` or `resources/`);
- one folder per change, `{YYYYMMDD-HHMMSS}-{tool}-{6 random characters}` in UTC, e.g. `20261210-152233-cms_write_template-k3x9qa`;
- files keep their path from the project root (`resources/views/cms/pages/landing.blade.php`), so restoring by hand is copying them back; a code setting is `settings/{section}/{key}.{ext}` (`.html`, `.css`, `.js`, `.json`, or `.txt`, by the field's language);
- `manifest.json`: `time` (UTC, ISO 8601), `user` (id, email), `token` (id, name; null for the local agent), `tool`, and per file `path`, `action` (`changed`, `deleted` or `created`), `sha256` and `size` of the kept version (null when the change created the file). A restore's own backup also says which backup it `restores`.

The backup is written first; when it can't be (storage not writable), the change doesn't happen. Backups are never deleted automatically. The tool's answer names the folder, and agents are told to tell the user. Template backups from earlier versions stay in `storage/app/sunrice-cms/template-backups/{Y-m-d_His}/`, without a manifest.

Your own tools that change files back them up the same way, and say where `code_backups` may put them back:

```php
$folder = app(CodeBackups::class)->backup('shop_write_theme', [
    ['path' => CodeBackups::relative($file), 'action' => 'changed', 'before' => File::get($file)],
]); // throws CodeBackupFailed: don't change the file then

app(CodeBackups::class)->restorable(
    fn (): string => resource_path('views/shop'),             // where files may be put back
    fn (Authorizable $user): bool => $user->can('shop.theme.edit'), // the permission the change needs
    fn (string $contents): ?string => null,                   // a check (null: fine)
    fn (string $path, string $action) => null,                // after each file ("restored" or "removed")
);
```

## Tools from plugins and apps

A tool is a class extending `Sunrice\Admin\Ai\Tool` (a [laravel/mcp](https://github.com/laravel/mcp) tool):

```php
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Sunrice\Admin\Ai\Tool;

#[IsReadOnly]
#[Description('List the shop\'s latest orders.')]
final class ListOrders extends Tool
{
    protected string $name = 'shop_list_orders';

    public function handle(Request $request): Response
    {
        if (! $this->can('shop.orders.view')) {
            return $this->denied('view orders');
        }

        return $this->json(Order::query()->latest()->limit(20)->get(['id', 'number', 'total']));
    }
}
```

Register it, with any instructions agents need, in a plugin's `register()` or your panel provider:

```php
$panel->tools(ListOrders::class, RefundOrder::class)
      ->aiInstructions('Orders: list them with shop_list_orders; refund with shop_refund_order (ask first).');
```

- A plugin's tool names start with its id: `shop_…`.
- Mark tools that only read with `#[IsReadOnly]`; read-only tokens get only those.
- Check permissions in every tool (`$this->can(...)`); use your actions, so validation and the activity log work as in the panel.

## Docs for agents

`read_docs` reads Markdown files a plugin or the app registers, in its `register()` or the panel provider:

```php
$panel->docs('Shop', dirname(__DIR__).'/docs');   // pages "shop/orders", "shop/refunds" …
```

The section's key is the title's slug; a page's title is its first heading. A directory that doesn't exist is skipped. The same pages are on the panel's **Help → Developer docs** page (see [Help pages](panel.md#help-pages)).

## Settings

`config/sunrice-admin.php` → `ai`: `enabled`, `path` (`mcp`), `requests_per_minute`, `preauth_requests_per_minute`, `local_user` (the stdio agent's user, by email), `error_log` (`true`) and `log_path` (`storage/logs`) for `read_error_log`, and `commands`, the allow-list for `run_command`: a name takes any of the command's own options, `name => ['--days']` only those:

```php
'commands' => [
    'cache:clear',
    'sunrice:media-sizes' => ['--id'],
    'sunrice:publish-scheduled',      // the CMS's
],
```

`sunrice.ai.error-log` and `sunrice.ai.run-commands` are privileged permissions (an email alert when someone gets them), like `sunrice.ai.connect`, and the default `administrator` role doesn't get them: super admins have them, others only when given on purpose. `$panel->aiAccess(false)` removes the page, the permission and the endpoint.
