# Admin pages in React

The panel's frontend is React 19 with Inertia. A plugin (or your app) adds its own admin pages: a Laravel route renders an Inertia page, and a small JavaScript bundle provides the React component.

## 1. The route

```php
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

public function register(Panel $panel): void
{
    $panel->routes(function () {
        Route::get('shop/orders', fn () => Inertia::render('Shop/Orders/Index', [
            'orders' => Order::query()->latest()->paginate(),
        ]))->name('shop.orders.index')->middleware('can:shop.orders.view');
    });
}
```

Your app does the same in its panel provider's `panel()` (`$panel->routes(...)`, `$panel->bundle(...)`), with page names under a folder of its own (`App/Reports`) and a sidebar link from `$panel->navigation()`: see [Customising the panel in your app](panel.md#customising-the-panel-in-your-app). The app's own dashboard is such a page too ([Your own dashboard](panel.md#your-own-dashboard)).

Routes added with `$panel->routes()` live under the panel's path (`/admin/shop/orders`), are named `sunrice.admin.…`, and are only reachable for signed-in users who may open the panel. Add the permission each route needs, as above.

## 2. The bundle

Build the page with `@imajiner/admin-sdk`. Its Vite plugin makes your bundle use the panel's React, Inertia and UI components instead of its own copies (a second React would break hooks, and the bundle stays a few kilobytes):

```bash
npm install --save-dev @imajiner/admin-sdk vite @vitejs/plugin-react react @types/react
```

The SDK is released with the panel, at the same version: use the one matching your `sunrice/admin` (`@imajiner/admin-sdk@0.7` with `sunrice/admin` 0.7).

```ts
// vite.config.ts
import react from '@vitejs/plugin-react';
import { defineConfig } from 'vite';
import { sunrice } from '@imajiner/admin-sdk/vite';

export default defineConfig({
    plugins: [react(), sunrice({ entry: 'resources/js/admin.tsx' })], // → dist/admin.js
});
```

```tsx
// resources/js/admin.tsx
import { usePage } from '@inertiajs/react';
import { definePlugin, adminUrl } from '@imajiner/admin-sdk';
import { Button, Card, CardContent, useBreadcrumbs } from '@imajiner/admin-sdk/ui';

function OrdersIndex({ orders }: { orders: { data: { id: number; number: string }[] } }) {
    useBreadcrumbs([{ label: 'Orders' }]);

    return (
        <Card>
            <CardContent>{orders.data.map((order) => <div key={order.id}>{order.number}</div>)}</CardContent>
        </Card>
    );
}

definePlugin({ pages: { 'Shop/Orders/Index': OrdersIndex } });
```

Pages get the admin layout (sidebar and header). Set `Component.bare = true` for a page without it.

The header's breadcrumbs are what the page declares with `useBreadcrumbs()`; a page that declares none gets the navigation item whose address is the longest prefix of the page's (with its parent, for a submenu link), so `/admin/shop/orders/12` under an *Orders* item shows *Orders*.

Messages flashed as `success` or `error` (`back()->with('success', 'Saved.')`) become toasts. Each one shown carries an `id` in the page's `flash` data (`{ id, success, error }`, `id` null without a message), so the same text twice shows twice. A success message can carry a button, flashed as `success_action` with a `label`, a `url`, an optional `method` (`post`, the default, or `get`) and `data`: `->with('success', 'Moved to the trash.')->with('success_action', ['label' => 'Undo', 'url' => route('…restore', $entry)])`. The toast then stays eight seconds, and the button visits the URL (the route guards itself as usual).

## 3. Registering the bundle

Tell the panel where the built files are, where they're served from, and which pages they provide:

```php
use Sunrice\Admin\Assets\PluginBundle;

$panel->bundle(
    PluginBundle::make('shop')
        ->named('Acme Shop')
        ->publishedFrom(dirname(__DIR__).'/dist', public_path('vendor/shop'))
        ->module('admin.js')
        ->style('admin.css')
        ->pages('Shop/'),
);
```

`publishedFrom($source, $published)` names the package's build and the folder under `public/` it's copied to. Then:

- **`php artisan sunrice:assets` publishes it**: it copies the build over the published folder (an old file there goes), with the panel's own assets, and lists each one it published. A published folder that is a link to the build (a symlinked `public/vendor/shop`) is left as it is, with a note: nothing is deleted through it, and no compressed copies are written into the build.
- **Files named in the folder (`module('admin.js')`, `style('admin.css')`, `chunks/…`) are versioned by the panel**: their URL is `asset('vendor/shop/admin.js')` with a `?v=` taken from the file the browser downloads, the published copy (the build only while there's none). So a build that changed but isn't published yet (a `git pull` of a package symlinked from a path) doesn't change the URL, and publishing it does: the browser never keeps an old file under a new URL. Don't hash files yourself. A folder outside `public/` needs its URL as a third argument (`publishedFrom($dist, '/srv/cdn/shop', 'https://cdn.example.com/shop')`). A full URL (`module(asset('vendor/shop/admin.js'))`, a CDN's) is used as given, without a version of the panel's.
- **Open tabs reload after an update**: the panel's Inertia version includes every bundle's URLs, so publishing a new build of only your bundle makes the next visit in an open tab load the page in full, with the new code.
- **Super admins are warned when it's stale**: when a published file is missing, or of another size, or older than the build and different (an update that didn't publish it), they see a warning at the top of the pages they load in full, naming the bundle by `named()` ("Acme Shop"; its id without it), saying to run `php artisan sunrice:assets`. The warning is part of the page (the sidebar and header start below it), and it's plain Blade, since the panel's React code may be the stale one.

The version is the md5 of the file's content. Each file is stat'ed when a page needs its URL (never at boot), once per request, and read again only when its modification time, size or inode changed, so a long-lived worker (Octane, a queue worker) picks up a published file on its next request, and republishing the same build keeps the version (no needless reload). A file replaced within the same second by one of the same size and inode keeps its old version until it's touched; publishing a build always writes new files, so this is no concern in practice.

Publish it with `vendor:publish` too, under the `laravel-assets` tag (`$this->publishes([dirname(__DIR__).'/dist' => public_path('vendor/shop')], ['shop-assets', 'laravel-assets'])`), which Laravel apps publish after every `composer update`.

### Styles

The panel's stylesheet already holds Tailwind's base styles and theme. Build only the utilities your pages use, **with a prefix of your own**, the theme's values written in and the panel's colours read from its CSS variables. Your pages then follow the panel's colours, dark mode and branding, without a second copy of Tailwind:

```css
/* resources/css/admin.css, imported by the bundle's entry */
@layer theme, base, components, utilities;
@import 'tailwindcss/theme.css' layer(theme) theme(reference inline) prefix(shop);
@import 'tailwindcss/utilities.css' layer(utilities) source('../js');

@custom-variant dark (&:is(.dark *));

@theme inline reference {
    --color-primary: var(--primary);
    --color-muted-foreground: var(--muted-foreground);
    /* … the panel's other colours: see packages/cms/resources/css/admin.css */
}
```

```tsx
<div className="shop:flex shop:gap-4 shop:md:grid-cols-2">…</div>
```

The prefix matters: your stylesheet loads after the panel's, so an unprefixed utility it happens to contain (Tailwind makes `.hidden` from any word "hidden" in your code) would override the panel's own responsive classes, hiding its sidebar for one. Prefixed utilities never meet the panel's.

The CMS's own bundle (`packages/cms`) is a complete example.

Scope any custom selectors to an element your plugin renders, for example `[data-shop-page] .shop-summary`. A registered stylesheet can remain in the document after Inertia navigation, so use the panel's shared variables as inputs and keep plugin-specific overrides inside that scope. For an app stylesheet shared by all panel pages, see [App theme stylesheet](branding.md#app-theme-stylesheet).

### Adding to another plugin's pages

A bundle can add to pages another bundle provides: `->extends('Cms/')` loads it on those pages too, right after the bundle that provides them and before the page shows, without claiming any of them (several bundles may extend the same pages). The CMS uses it for plugins' field types: their inputs show in its entry editor once their bundle registers them (see the CMS's [field types](../../cms/docs/fields.md#an-input-of-its-own)).

```php
PluginBundle::make('shop')->publishedFrom(dirname(__DIR__).'/dist', public_path('vendor/shop'))
    ->module('admin.js')->style('admin.css')->pages('Shop/')->extends('Cms/');
```

The panel loads the bundle the first time a page under `Shop/` opens, not on every admin page. Page prefixes are folders ending in `/`; two bundles can't claim the same pages, and the panel's own folders (`Auth/`, `Users/`, `Settings/`…) are reserved.

### Loading pages on demand

A bundle with many pages shouldn't make each of them download all the others. Register them with `lazyPages` instead of `pages`, each as a function that imports it:

```tsx
// resources/js/admin.tsx
import { definePlugin } from '@imajiner/admin-sdk';

definePlugin({
    lazyPages: {
        'Shop/Orders/Index': () => import('./pages/Orders/Index'), // the module's default export
        'Shop/Orders/Show': () => import('./pages/Orders/Show').then((module) => module.OrderShow), // or the component itself
    },
});
```

Each page becomes a chunk with what it alone uses, and the panel waits for it before showing the page (once; a page that failed to load, offline say, is tried again on the next visit), so it gets its layout as any other. `pages` and `lazyPages` can be mixed. Other dynamic `import()`s and `React.lazy` split too.

What the Vite plugin builds then:

- `dist/admin.js`: two or three lines importing the main chunk. Keep registering this file (`->module(asset('vendor/shop/admin.js'))`, with a version query if you like): chunks import the main chunk by its own name, so it runs once whatever query admin.js was loaded with.
- `dist/chunks/*.js`: the main chunk and the pages' and shared code's, named by their content, so they can be cached for good. Each chunk that loads others puts `<link rel="modulepreload">` in for what they import as it loads them, so a page's pieces download together. The panel's shared modules (React, Inertia, `@imajiner/admin-sdk/ui`) stay out of every chunk, as out of the single file.
- `dist/admin.css`: still one stylesheet, for every page.

A bundle without dynamic imports is one file, `dist/admin.js`, as before. Publish the whole build folder (`$this->publishes([dirname(__DIR__).'/dist' => public_path('vendor/shop')], …)` copies `chunks/` with it). `publishedFrom()`'s outdated warning and the compressed copies written at publish time cover the chunks too. Chunks of older builds stay in the published folder until you remove them; nothing loads them.

`lazyPages` needs the panel version that brings it (the panel's runtime gained `registerPageLoader()`); require it in your `composer.json`. The CMS's bundle (`packages/cms/resources/js/admin.tsx`) loads all its pages this way.

## UI components

`@imajiner/admin-sdk/ui` gives the panel's own components: `PageHeader` (the title block at the top of every page: `title`, `description`, `back={{ href, label }}`, children beside the title, and its actions in the panel's one pattern: `primary`, the page's one prominent button ("New entry"), and `menu`, the secondary actions and links in a "⋮" menu before it (first on the right, as in the entry editor), `[{ label, href | onSelect, icon?, external?, download?, group?, destructive? }]` (Export CSV, settings, the blueprint…; items with a `group` sit together under it); `actions` puts other buttons between the menu and the primary button; table controls such as Columns, filters and the trash belong in the table's toolbar, not the header), buttons, cards, dialogs (with `dirty` on `Dialog`, one with fields asks before Esc, a click outside, the × or a **Cancel** in a `DialogClose` throws away what was typed: [Dialogs with fields](design.md#dialogs-with-fields); needs `sunrice/admin` ^0.8.32), dropdown menus, inputs, selects, switches, tables, tabs, language tabs (`LanguageTabs`, below), tooltips, popovers (`Popover`, `PopoverTrigger`, `PopoverContent`: a small panel a button opens, for help or a few choices; `PopoverAnchor` places it against another element than the button, such as a whole field, with `var(--radix-popper-anchor-width)` for its width), toasts, `useBreadcrumbs`, `useConfirm()` (asks before deleting and the like, in the panel's dialog: `const [confirm, confirmDialog] = useConfirm()`, then `confirm(question, run, { label, destructive })` with `label` naming what the button does, and render `confirmDialog`), `formatDate(iso)`, `formatDateTime(iso)` and `formatTime(iso)` ("19 Oct 2026, 14:30", in the panel's language, "—" for nothing), `useUnsavedChanges(dirty, onSave)` (asks before leaving a form with unsaved edits, in the panel's own *Leave without saving?* dialog for links and the browser's Back and Forward, and in the browser's for closing the tab or going back to before the panel was opened, and saves on Ctrl/Cmd+S, as the panel's own forms do), `useEditLock`, `KeptEditsNotice` and `ViewingNotice` ([edit locks](locks.md)), `useTablePreferences(key, initial)` (a table's saved columns and page size, per user: see [preferences](preferences.md)), `DropdownMenuCheckboxItem` (for a Columns menu), `TrashTitle` and `TrashBanner` (a list showing its trash: the name with a red Trash badge, and a banner saying its `items` are deleted and show nowhere until restored, with a button back), `TrashHint` (an empty list's "1 is in the trash." with a button to it), `ListFooter` (the foot of a list's card: `from`, `to`, `total`, `page`, `pages`, `prevUrl`, `nextUrl`, `perPage={{ value, options, onChange }}` when one chooses the page size, and `empty` instead of "No rows") and `NothingMatches` ("Nothing matches." with **Clear filters**: `onClear`), `ColorInput` (a colour as `#1e66f5`, the panel's own in **Settings → Branding**: a picker, the code to type or paste and a sample of text on it; `id` for its `Label`, `value` (empty for none), `onChange(value)` with what was typed so far, `disabled`, `invalid`, `required`, `placeholder`, `aria-describedby`; check it on the server with `'regex:/^#[0-9a-f]{6}$/i'`; needs `sunrice/admin` ^0.8.32), `MediaPickerInput` (the media library picker of the panel's `MediaPicker` field: one id or an ordered list, limited to kinds of file), `LinkAttributes` (a link's **Open in a new tab** box and `nofollow`, `sponsored` and `ugc` toggles with their tooltips and the note that new tabs open safely, as the rich text link menu shows them: `newTab`, `onNewTabChange`, `rel`, `onRelChange(tokens)`, `label`) and `LinkSourcePicker` (choose one item of a [rich text link source](panel.md#rich-text-link-sources): `source`, `value` (an id), `onChange(item | null)`, `label`; a few on focus, a search as one types, the chosen one a chip with ✕), `RichTextEditor` (the editor of the panel's `RichText` field: `id`, `value`, `onChange(html | null)`, `invalid`, `labelledBy`, `images`, `imageStyles` (the configured [image styles](resources.md#rich-text), `[{class, label}]`: pass the field's, or `RichTextImageClasses::options()` from your page's props), `disabled`; TipTap loads in its own chunk when the first editor shows, so neither the panel's main script nor a plugin bundle carries it; sanitise the HTML on the server, as `RichText::sanitize()` does) and `CodeEditor` (the editor of the panel's `Code` field, CodeMirror 6: `id`, `value`, `onChange(code)`, `language` (`html`, `css`, `javascript`, `json` or `plain`), `invalid`, `disabled`, `readOnly`, `minLines` and `maxLines` (it grows from 4 to 20 lines by default, then scrolls), `placeholder`, `aria-labelledby`, `aria-describedby`; line numbers, highlighting in the panel's colours in light and dark mode, bracket matching and indentation; Tab indents, and Esc then Tab, or Ctrl+M then Tab, moves on to the next control, so the keyboard never gets stuck; CodeMirror's core loads in its own chunk when the first editor shows, each language's grammar in another, with a plain textarea meanwhile, so neither the panel's main script nor a plugin bundle carries it).

## Design language

The tokens and components are below; when to use which, and how a screen is put together, is in the [Design standard](design.md).

The panel is calm: neutral grey surfaces, one accent used sparingly, soft radii, two-layer shadows, and motion that is quick, eased out and purposeful. Plugin pages get the same look by reading the panel's tokens, which are CSS variables on `:root` (and `.dark`):

| Token | Use |
| --- | --- |
| `--background`, `--foreground`, `--card`, `--popover`, `--muted`, `--accent`, `--border`, `--input`, `--ring` … | The shadcn colour set; `--color-*` in your prefixed theme (see above). |
| `--accent-tint` (`bg-accent-tint`) | A faint wash of the primary colour: selected rows, the current nav item. |
| `--surface-glass` (`bg-surface-glass`) | Translucent chrome over `backdrop-blur`: the header, the sidebar, toasts. |
| `--ring-glow` (`ring-ring-glow`) | The soft 4 px focus glow: `focus-visible:ring-4 focus-visible:ring-ring-glow`, as inputs do. |
| `--radius` (0.5rem) | At a 16px root font size, `rounded-md` is 6px for standard controls, `rounded-lg` is 8px for cards, and `rounded-xl` is 12px for dialogs and toasts. |
| `--shadow-card` (`shadow-card`) | A hairline and a soft spread: cards, tiles on hover, the content panel. |
| `--shadow-pop` (`shadow-pop`) | Deeper: dialogs, menus, popovers, tooltips, toasts. |
| `--ease-out-quart` (`ease-out-quart`) | `cubic-bezier(0.22, 1, 0.36, 1)`: nearly everything that moves (150–300 ms). |
| `--ease-spring` (`ease-spring`) | A `linear()` spring with a touch of overshoot: dialogs entering, the switch thumb, the checkbox tick. |
| `--sunrice-font` | The typeface (Instrument Sans unless Settings → Branding or `sunrice-admin.font` sets another; see [Branding](branding.md)). |
| `--primary`, `--primary-foreground`, `--sidebar-primary` | The brand colour when one is set in Settings → Branding, with black or white text on it. |

Add the ones you use to your `@theme inline reference` block, as the CMS does (`--shadow-card: var(--shadow-card)`, `--ease-spring: var(--ease-spring)`, `--color-ring-glow: var(--ring-glow)`), and they become `shop:shadow-card`, `shop:ease-spring` and `shop:ring-ring-glow`.

Admin and CMS pages inherit a centered shell capped at `max-w-screen-2xl`. Its content padding is 20px by default (`p-5`), 32px from `md` (`md:p-8`), and 40px from `lg` (`lg:p-10`). Use the shared shell and `PageHeader` for plugin pages so these defaults apply automatically.

`PageHeader` uses the shared `sunrice-page-title` utility. Its title size is `clamp(1.5rem, 2vw, 1.875rem)` with a weight of 500 and a line height of 1.25. The title scales from 24px to 30px at a 16px root font size.

Standard text inputs and select triggers are 40px high. Their text is 16px below the `md` breakpoint and 14px from `md` up at the default root font size. A compact select trigger uses 32px height and 14px text.

Standard form actions use 40px buttons. The page header back action and compact icon buttons use 32px where space is limited. A centered dialog groups a short task with 24px content padding and an 18px title. A sheet opens from an edge for details or editing and uses 16px header and footer padding. Choose the overlay that fits the task and let shared controls keep their own spacing inside it. Dialogs and sheets never grow taller than the screen (they scroll inside), and give the focus back to what opened them, or to the page's `<main>` when that is gone: neither needs code of yours.

The panel's stylesheet also ships a few plain classes, usable unprefixed from any bundle:

- `sunrice-page-title`: the display style of page titles (`PageHeader` uses it).
- `sunrice-page-enter`: a page's entrance, a short fade and rise; the layout puts it on every page.
- `sunrice-row-in`: rows and tiles arriving one after another. Give each `style={{ '--i': index }}`; the delay is 28 ms a row, capped at twelve.
- `sunrice-shimmer`: the gradient sweep of `Skeleton`.
- `sunrice-card-content`: a collapsible card body (`data-state="open|closed"`).
- `sunrice-atmosphere`, `sunrice-orb`, `sunrice-orbit`: the sign-in page's decoration.

Rows answer the pointer with `hover:bg-muted/40`; buttons press with `active:scale-[0.98]`. Page to page, the panel runs a view transition (`::view-transition-old/new(root)`) when the browser supports it. Under `prefers-reduced-motion: reduce` nothing travels: pages, rows and overlays appear in place, placeholders stop sweeping, and colour and opacity transitions survive, so keep your own travel animations on those classes or behind the same media query.

It also has these interaction components, the ones the panel's own pages use:

- **`DeveloperHelp`**: the **For developers** disclosure of a field's `developerHelp()`: `text` and `code` (shown as code, with a copy button), for help on a page of your own.
- **`SettingsLayout`** / **`SettingsNav`**: the Settings menu beside a page put among the settings sections (`Panel::settingsPage()`, `NavigationItem::inSettings()`): `items` from `Panel::settingsNavigation($user)`, `current` the page's key (a settings page's) or navigation key. `SettingsLayout` wraps the page in the same two columns as the settings sections (the menu as a scrolling row on phones).
- **`FormSections`**: settings fields drawn as the Settings page draws them, every field type, sections as cards: `sections` from `SettingsFields::props()` (PHP, [Settings](settings.md#a-settings-page-of-your-own)), `data` (start from its `values`), `errors` by field name, `onChange(name, value)`, `storageKey` to remember folded sections. Its code loads the first time it shows. The CMS's Settings → SEO draws its Structured data card with it.
- **`CollapsibleCard`**: a card whose header folds its content away, animated. `storageKey` remembers the choice in the browser, `hasErrors` opens the card so a validation error is never hidden, `headerAction` sits in the header outside the toggle, and `summary` replaces the description while the card is folded, so a folded card still says what it holds (`cardSummary(values)` builds one: up to three filled values joined with " · ", HTML stripped, lists counted, long text cut short; leave secrets out of it). Folded fields stay in the form (still submitted) but are inert and hidden from assistive technology.

  ```tsx
  <CollapsibleCard title="Shipping" storageKey="shop:order:shipping" hasErrors={'address' in errors} summary={cardSummary([data.city, data.country])}>…</CollapsibleCard>
  ```

- **`CollapsibleCardGroup`**: wraps a form's cards and, once it holds two or more `CollapsibleCard`s, shows one **Collapse all** / **Expand all** button above them. A card with errors stays open whatever the button says. `FormSections` and the CMS entry editor use it.

  Lay forms out the way the panel does: each top-level group of fields is its own `CollapsibleCard` (its label the title, its help the description, a summary when folded), groups inside it get a small heading and a divider rather than another box, short fields sit side by side, repeater rows are the only boxed items (folded with a summary), and content per language goes in `LanguageTabs`.

- **`LanguageTabs`**: the panel's one way to choose which language's content is shown or edited, used by every editor with content per language (entries, terms, globals, listing pages, translations, a file's alternative text, a field's words in other languages): a row of tabs on the panel's `Tabs`, one per language by its code (`languages`: `{ code, name?, main?, missing?, status?, description? }`; the name, and "(main)" for the main one, in the tooltip and to screen readers), missing ones muted with a dashed outline and a **+**, and an optional status dot (`status: { tone: 'success' | 'warning', label }`, green or amber, its `label` said in the tooltip and to screen readers, as is `description`); `actions` sit at the end of the row. With fewer than two languages there are no tabs. Two uses:
  - switching pages (`?locale=id`): no children, `onValueChange` visits the other language, keeping what the page did before (Inertia visits, the unsaved-changes prompt of `useUnsavedChanges`); the tabs then activate on Enter or Space, not on arrow keys, so moving along the row loads nothing. `onAdd(code)`, when given, is called for a missing language instead (to create it, as the entry editor does); without it a missing one opens like the others.
  - switching in place: `children(code)` renders each language's panel (all stay mounted, so their inputs stay in the form).

  ```tsx
  <LanguageTabs value={locale} onValueChange={(code) => router.get(url, { locale: code })}
      languages={[{ code: 'en', name: 'English', main: true, status: { tone: 'success', label: 'Live' } }, { code: 'id', name: 'Bahasa Indonesia', missing: true }]}
      onAdd={(code) => router.post(`${url}/translations`, { locale: code })} />
  ```

  One text per language beside other inputs (a menu link's label, a collection's title in each language in a resource form) stays a labelled input per language: tabs are for choosing a language whose texts fill the page or a group of fields.

- **`SortableList`** and **`SortableHandle`**: a vertical list reordered by dragging a handle or with the keyboard (focus the handle, space, arrows, space). The dragged item follows the pointer as a lifted ghost; with reduced motion nothing travels. `onReorder` gets the reordered list, and `moveItem(items, from, to)` is the pure helper behind it. Give `getLabel` the item's name so screen readers hear "Home moved above About" while it moves (without it, items are named by position).

  ```tsx
  <SortableList items={rows} getId={(row) => row.id} getLabel={(row) => row.title} onReorder={setRows}>
      {(row, { handle }) => <div className="shop:flex shop:gap-2"><SortableHandle {...handle} />{row.title}</div>}
  </SortableList>
  ```

- **`DatePicker`**: a calendar in a popover, with a time input when `withTime`. Its value is what a native date input gives (`"2026-10-19"`, or `"2026-10-19T14:30"`), so it drops in where a date input was. It opens with focus on the selected day (else today, marked with a dot). The calendar is a keyboard grid: arrows move by a day or a week, PageUp/PageDown by a month (a year with Shift), Home/End to the ends of the week, Enter or Space picks the day. Give it the ids of its help and error with `aria-describedby` (since 0.8.33).

- **`RichTextEditor`**: the panel's rich text editor. `images={false}` leaves out the media library's images; `hideTools` leaves out other buttons, for a text whose server doesn't keep what they make (since 0.8.33). It hides buttons only: clean the HTML on the server as always.

  ```tsx
  <RichTextEditor id="body" labelledBy="body-label" value={data.body} images={false} hideTools={['link', 'divider']} onChange={(html) => setData('body', html ?? '')} />
  ```

  The buttons are `bold`, `italic`, `underline`, `strike`, `code`, `h2`, `h3`, `bulletList`, `orderedList`, `quote`, `divider` and `link`.

- **`TabsList`**: one row that scrolls when it's wider than the page. For tabs that wrap onto more rows instead, give it `h-auto flex-wrap` with your prefix (`shop:h-auto shop:flex-wrap`).

- **`Command`**, `CommandInput`, `CommandList`, `CommandGroup`, `CommandItem`, `CommandEmpty`, `CommandSeparator`: a filterable list with a search box, for comboboxes and pickers. Items match on their `value` (their text when none is given) and `keywords` with the command palette's ranking, best first; `<Command shouldFilter={false}>` shows them as given (when a server already searched). The input is a combobox: Up/Down (wrapping round; `loop={false}` stops at the ends), Home/End move the active item, Enter or a click runs its `onSelect(value)`, hovering makes it active; `disabled` items are skipped. `CommandInput` takes `value`/`onValueChange`, `CommandGroup` a `heading`, and `CommandEmpty` shows when nothing matches.

- **`registerCommandSource(source, { minLength })`**: adds results to the command palette (Cmd/Ctrl+K, which lists the navigation out of the box). The source gets the query and an `AbortSignal` and returns items (`id`, `label`, `group`, optional `description`, `icon` (a navigation icon name), `url` (a full href from `adminUrl()`) or `onSelect`). It's asked after `minLength` letters (2 by default), debounced; one that throws or is aborted contributes nothing. It returns a function that removes the source. A bundle runs when one of its pages first opens, so a source registered at its top level is there from then on, but not on pages opened before. To search from every page (the Dashboard included), declare the search on the server instead with [`$panel->commandSearch()`](panel.md#command-palette-searches); the CMS does that for entries.

  ```ts
  registerCommandSource(async (query, signal) => {
      const response = await fetch(`${adminUrl('shop/orders/search')}?q=${encodeURIComponent(query)}`, { signal, headers: { Accept: 'application/json' } });
      return (await response.json()).map((order) => ({ id: String(order.id), label: order.number, group: 'Orders', url: adminUrl(`shop/orders/${order.id}`) }));
  });
  ```

Checking pages in a browser: the repository's `tests/Browser/smoke.mjs` visits every page of the workbench at phone and desktop sizes, light and dark, and fails on console errors, failed requests and horizontal overflow (see the README's "Developing this repository"). Plugin authors can copy it and swap in their own page list.

## Compatibility

`definePlugin()` checks the panel's runtime version and refuses to load a bundle built for another major version, with an error that says to rebuild it. The modules shared with plugins are listed in `@imajiner/admin-sdk/shared`.

## The panel's own assets

The panel ships its built JavaScript and CSS in `vendor/sunrice/admin/dist`. Publish them after installing or updating:

```bash
php artisan sunrice:assets
```

Until they are published, admin pages show a notice saying so. When the published copy differs from the package's build (an update that didn't publish them), super admins see a warning at the top of every page they load naming what's stale (`Sunrice`, and the plugins whose bundles say where they're published from), until `sunrice:assets` has run (it publishes the plugin bundles that say where they're published from too).

Pass `triggerLabelId` to `MediaPickerInput` with the ID of the field label. The trigger has ID `<id>-trigger` so the label can target it with `htmlFor`. Its accessible name includes its Choose or Change action and that label.

The panel's main script carries only what every page needs. Its own pages, the admin layout, and the runtime plugins use (`window.Sunrice`, installed before the first plugin bundle loads) are chunks loaded when needed; `DatePicker`, `MediaPickerInput`, `FormSections`, `SortableList` and `SortableHandle` load their code (date-fns, the media library, dnd-kit) the first time one shows, with a placeholder for a moment, so a plugin page uses them as always. The fonts are built in too ([Branding](branding.md#fonts)), and publishing writes compressed copies of the scripts and stylesheets for the web server ([Installation](installation.md#compression-and-caching)).
