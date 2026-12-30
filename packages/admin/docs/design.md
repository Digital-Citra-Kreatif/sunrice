# Design standard

How every screen in a Sunrice panel looks, behaves and speaks. The panel (`sunrice/admin`) and the CMS (`sunrice/cms`) are the standard; plugins follow it. Use it to build a screen without guessing, and to check one: the [audit checklist](#15-audit-checklist) turns every rule into a yes/no question with a stable id.

Paths starting `admin:` are under `packages/admin/resources/js/`, `cms:` under `packages/cms/resources/js/`. "The SDK" is `@imajiner/admin-sdk`. Class names are shown without a prefix; a plugin writes them with its own (`shop:flex`). How to build and register a bundle is in [Admin pages in React](frontend.md), and is not repeated here.

**Three rules come before the rest:**

1. If the screen lists and edits one Eloquent model, make it a [Resource](resources.md). If it edits options, make it a [settings section](settings.md). You get this standard without writing any React.
2. Otherwise build it from the SDK's components. Do not copy or restyle them.
3. When a rule here and an existing screen disagree, the rule wins.

## 1. Principles

| Principle | In practice |
| --- | --- |
| Calm | Neutral surfaces, one filled button per page, colour only where it means something. |
| Same place, same thing | The title, its actions, the search, the filters and Save are where they are on every other screen. |
| Say what happens | A button names its result, a question names the thing and the consequence, an error says what to do. |
| Nothing lost | Unsaved changes are guarded, deleting goes through the trash where there is one, and is always asked first. |
| For staff, not developers | No raw keys, ids or class names. Help for developers is marked as such. |
| For everyone | Works at 390px, by keyboard, in dark mode, in every panel language, and with reduced motion. |

## 2. Foundations

### Colour

Colours are CSS variables on `:root` and `.dark` (`packages/admin/resources/css/admin.css`), used through Tailwind (`bg-card`, `text-muted-foreground`). Never write a hex, `rgb()`, `oklch()` or a Tailwind palette colour (`gray-500`, `blue-600`), except for the two status tints below.

| Token | Meaning | Used for |
| --- | --- | --- |
| `background`, `foreground` | The page and its text | The shell sets both; pages don't repeat them. |
| `card`, `card-foreground` | A raised surface | `Card`, inputs, rows being dragged. |
| `popover`, `popover-foreground` | A floating surface | Menus, popovers, select lists. |
| `primary`, `primary-foreground` | The one main action, and the brand colour | The filled button, ticked checkboxes, switches that are on. |
| `secondary`, `secondary-foreground` | Neutral fill | Neutral badges, chips. |
| `muted`, `muted-foreground` | Quiet fill; second-rank text | Table headers (`bg-muted/60`), help text, dates, empty states. |
| `accent`, `accent-foreground` | Pointer over a control | Hovered menu items and ghost buttons. |
| `accent-tint` | A faint wash of the primary | Selected rows. |
| `destructive` | Harm or refusal | Delete, errors, over a limit. Nothing else. |
| `border`, `input` | Lines; control outlines | Often softened: `border-border/70` on cards. |
| `ring`, `ring-glow` | Keyboard focus | `focus-visible:ring-4 focus-visible:ring-ring-glow`. |
| `surface-glass` | Translucent chrome | The header, the sidebar, toasts. Not for page content. |

**Status colours.** One meaning each, the same on every screen. Always with words: colour never stands alone.

| Meaning | `Badge` variant | Examples |
| --- | --- | --- |
| Good, live, done | `success` | Live, Approved, Paid |
| Needs someone's attention | `warning` | Changes pending, Pending, Waiting for payment |
| Neutral, off, not started, set for later, ended | `secondary` | Draft, Scheduled, Cancelled, Refunded, Expired |
| Harmful or in the trash | `destructive` | Trash, Failed |
| A label, not a status | `outline` | A language, a type |

A state in the middle of something (Awaiting confirmation, Processing, Partially shipped, Quoted) is `warning` only when staff must act now; while someone else must, or time does, it is `secondary`. When staff meant it to end that way (Refunded, Cancelled), it is `secondary` too: `destructive` is for what went wrong.

Outside a badge, a warning note is `border-amber-500/40 bg-amber-500/10`, and amber text is `text-amber-700 dark:text-amber-400` (`cms:components/EntryStatus.tsx`). A good-status dot is `bg-emerald-500`. These have no token; use exactly these classes and nothing else from the palette. On an amber or muted background that text is too pale: use `text-amber-900 dark:text-amber-200` there.

### Dark mode and branding

- Tokens change by themselves. `dark:` is needed only for amber and emerald text.
- Never assume the primary is dark, the background is white, or the font is Instrument Sans: Settings → Branding changes the primary, its foreground and `--sunrice-font`, and an app may set `--radius` ([Branding](branding.md)). Text on `bg-primary` is always `text-primary-foreground`.
- Logos and illustrations of your own need to work on both backgrounds.

### Type

| Role | Class | Size, weight |
| --- | --- | --- |
| Page title | `PageHeader` (`sunrice-page-title`) | 24–30px, 500 |
| Dialog title | `DialogTitle` | 18px, 600 |
| Card title | `CardTitle` | 15px, 600 |
| Form card title | `CollapsibleCard` with `titleClassName="text-base"` | 16px, 600 |
| Heading above a group of cards | `text-base font-medium` | 16px, 500 |
| Body, table cells, buttons | `text-sm` | 14px, 400 (buttons 500) |
| Input text | the components' own | 16px under 768px, 14px above |
| Field label, help text | `Label`; `text-[0.8125rem] text-muted-foreground` | 13px |
| Table header, badge, small print | `text-xs` | 12px |
| Code, handles, slugs | `font-mono` | as the text around it |

12px is the smallest. Weights are 400, 500 and 600. Numbers in columns use `tabular-nums` (`TableCell` has it).

### Space, shape, depth

| What | Value |
| --- | --- |
| Between a page's blocks | `gap-6` (24px) |
| Between a toolbar's controls | `gap-2` (8px) |
| Between fields | `gap-5` (20px) |
| Label to input | `gap-2` (8px), help 4px under the input |
| Inside a card | the `Card` components' own: 24px |
| Radius | `rounded-md` controls, `rounded-lg` cards and notices, `rounded-xl` dialogs and tab lists, `rounded-full` badges and dots |
| Lines | 1px `border`; inside a card `border-border/60` |
| Shadow | `shadow-card` for cards, `shadow-pop` for what floats. No other shadows. |

One card deep: never put a `Card` inside a `Card`. Inside a card use a heading and a divider; only repeated rows get a box.

### Control sizes

| Control | Size |
| --- | --- |
| Button, input, select, date picker | 40px high |
| Button `size="sm"`, `SelectTrigger size="sm"` | 32px: inside rows, cards, notices and pagination |
| Icon button | `size="icon"` 40px in a toolbar or header; with `size-8` (32px) in a row, in pagination and for Back |
| Checkbox, switch | 16px; 18 × 32px, each with a clickable label |

### Icons

Lucide, at the size the component gives (16px in buttons and menus). An icon goes before the word. Use the same icon for the same thing:

| Icon | Means | Icon | Means |
| --- | --- | --- | --- |
| `Plus` | New, add | `MoreHorizontal` | A row's menu |
| `Trash2` | Trash, delete | `MoreVertical` | A page's menu (`PageHeader` draws it) |
| `RotateCcw` | Restore | `Columns3` | Choose columns |
| `Download` | Export | `Settings2` | Settings of this thing |
| `ExternalLink` | Opens another tab | `X` | Clear, remove a chip |
| `ArrowLeft` | Back | `LoaderCircle` + `animate-spin` | Working |

Navigation icons are names from a fixed list, `admin:components/app/nav-icon.tsx`. An unknown name shows a dot.

### Motion

150–300ms with `ease-out-quart`; `ease-spring` only for something arriving. Movement tells where something came from or went; nothing loops except a spinner and `Skeleton`. The SDK's components already respect `prefers-reduced-motion`; motion of your own goes behind it (`motion-safe:`).

### Breakpoints and widths

Tailwind's defaults: `sm` 640, `md` 768, `lg` 1024, `xl` 1280. Design for 390px and 1400px, and check nothing scrolls sideways at 390px.

| Page | Width |
| --- | --- |
| Shell | capped at `max-w-screen-2xl`, padding 20 / 32 / 40px (base / `md` / `lg`). The page adds none. |
| List | full width of the shell |
| Form | `max-w-5xl` (1024px) |
| Form with a side column | full width: `minmax(0,1fr)` and an 18rem column from `lg` |
| Text | `max-w-2xl` for a paragraph |

## 3. Page anatomy

```
Breadcrumbs                                         Go to… (the shell's)
[←] Title  [status]                    [⋮] [other] [Primary]
    Description, when the title isn't enough
[notice]
[toolbar]                 or  [language tabs]
[card] …                  or  [cards]            [side column]
```

The page's root is `<div className="flex flex-col gap-6">` (a `<form>` on an edit page), with `<Head title>` first.

| Part | Rule |
| --- | --- |
| Breadcrumbs | `useBreadcrumbs([{ label, href }, …, { label }])`. From the list to this page; the last one has no `href`. |
| Title | `PageHeader`, once a page. A list: the plural noun ("Orders"). An edit page: the record's name. A create page: "New order". |
| Description | One sentence, only when the title doesn't explain the page. Lists of ordinary things have none. |
| Back | `back={{ href, label }}` on every page under a list. `label` names the list: "Back to orders". |
| Status | `children`: a badge, and nothing longer than a few words. |
| Primary | `primary`: the page's one filled button. Lists: **New …**. Forms: **Save** or **Create …**. |
| Other buttons | `actions`: one or two that are used daily, `variant="outline"` (**Save draft**). |
| Everything else | `menu`: export, related pages, settings, duplicate, delete. Group related items with `group`. Delete is last, `destructive: true`, in a group of its own when there are others. |

Table controls (search, filters, Trash, Columns) belong in the toolbar, never in the header.

**A page with many actions**, such as an order: `primary` is the one next step for its state (**Confirm payment**, then **Create shipment**) and changes with it; when there is none, there is no filled button. One or two daily ones stand beside it, the rest are in the menu, grouped. What acts on one part (one payment, one shipment) is an outline `size="sm"` button in that part's card.

- **Settings pages** use `SettingsLayout` with the panel's items, so the Settings menu stays beside them (`cms:pages/Seo/Edit.tsx`, [a settings page of your own](settings.md#a-settings-page-of-your-own)).
- **A package with many settings pages** may keep them in its own navigation group when they are daily work there; otherwise they go in Settings. Every one of them then uses `SettingsLayout` with the package's own pages as `items`, has a plain title ("Tax", not "Store settings: Tax") and the same trail: group, settings, page. On a phone that menu is the same scrolling row as in Settings; don't build another.
- **Cards** hold everything under the header except tabs, notices and the toolbar. A form has one `CollapsibleCard` per subject, with `storageKey`, `hasErrors`, and a `summary` when a folded card should still say what it holds. Wrap them in `CollapsibleCardGroup`.
- **The side column** holds what is *about* the record: status, dates, where it is used. Fields people fill in every time stay in the main column. A resource adds cards there with [`aside()`](resources.md#cards-beside-the-form).
- **What sticks:** the shell's header (64px). A page whose list of inputs is much longer than the screen may stick one bar with its Save at `sticky top-16` (`cms:pages/Translations/Edit.tsx`). Nothing else sticks.
- **On a phone** the header wraps, the side column goes under the main one, fields go to one column, and tables stack ([Lists](#5-lists)). Nothing is left out: what doesn't fit moves under something, into a menu or behind a button that names it. `hidden` on a small screen is only for what is also shown elsewhere.

### Full-screen tools

An editor or canvas that needs the whole window (a visual editor, a flow builder) may leave the shell. It still belongs to the panel: tokens, words, dialogs, focus and SDK controls stay the same. What it replaces:

| Part | Rule |
| --- | --- |
| Bar | One, at the top, 64px like the shell's header, `border-b`, on `bg-background`. Left: Back (`ArrowLeft`, naming where it goes), the name as the page's `h1`, its status, the [saving state](#saving). Middle: what changes the view (device, zoom). Right: the ⋮ menu, outline buttons, one primary button: the entry editor's order. |
| Panels | At the sides, `bg-card` with a 1px `border`, 18rem, each with a title and its own scrolling. What is chosen on the canvas is edited in the right one. Every panel can be closed. |
| Controls | 40px in the bar, 32px in panels, never smaller. Only handles on the canvas may be, when a panel or menu does the same. |
| Dark mode | Bars, panels, menus and dialogs follow it. Only the drawing area may stay light, and only when it shows the website or a document as visitors see it. |
| Colours on the canvas | Selection and drop marks use `primary` or `ring`, so they follow the brand. The content keeps its own colours. |
| Keyboard | Everything done by dragging has a button or menu too. Undo and redo with Ctrl/Cmd+Z and Shift+Ctrl/Cmd+Z, and as buttons. |
| Under 1024px | The canvas fills the screen and one panel opens over it at a time. If editing isn't possible there, say so and offer to look; never an empty screen. |

Anything that doesn't need the whole window is an ordinary page.

### Figures and reports

- A figure card has the name, the number (`text-3xl font-semibold tracking-tight tabular-nums`, `text-2xl` for long amounts), and one muted `text-xs` line: the period or the comparison, as the dashboard's (`admin:pages/Dashboard.tsx`). A card has 20px inside and no chart; the list behind it is a link in its header.
- Two per row on a phone, four from `lg`, 16px apart. An amount never leaves its card: give a long one the whole row.
- Up and down always have a sign or an arrow and what it is compared with: "+12% against last month". `text-emerald-700 dark:text-emerald-400` means better and `text-rose-700 dark:text-rose-400` worse, not up and down: more refunds is worse. These are the only place for rose. No change, or nothing to compare with, is muted.
- A report page: the title, the period as a `Select` in the toolbar and in the address, the figures, then tables as [lists](#5-lists). **Export CSV** is in the menu. Kinds of report are pages of their own or `Tabs`, not both.
- **A usage bar** always has its numbers in words above or beside it: "8 of 10 GB used". It is `bg-primary` on `bg-muted`, `bg-amber-500` from about 80% of the limit and `bg-destructive` at the limit, where a line says what stops working and what to do. For screen readers it is `role="meter"` with a name, `aria-valuenow`, `aria-valuemin`, `aria-valuemax`, and the same words in `aria-valuetext`. Without a limit there is no bar, only the number.
- **Plan cards** stand side by side from `lg` and under each other on a phone. One has a filled button: the recommended plan, or the next one up for someone who has a plan. The others' are `outline`. The current plan says "Current plan" in a badge and has no button.

### Calendars and timelines

- It opens on today. The toolbar has previous, **Today**, next, then the range (week, month) as a `Select` or tabs, then the filters. The range and the date are in the address.
- Today is semibold with a `primary` dot under it and `aria-current="date"`, and the chosen day is filled `primary`, as in `DatePicker`; days that can't be used are muted, with the reason. Bookings use the [status colours](#colour) and always hold a word.
- Columns get narrower to fit the range, down to what a word needs; past that the grid scrolls inside its card with the first column fixed, never the page.
- Under 1024px it is a list per day or per unit, not a smaller grid, with the same actions.
- With the keyboard: the arrows move by day, Page Up and Page Down by range, Enter opens. Each day and booking has a full name ("12 October, Room 2, booked by Sari"). Anything dragged can also be done in a dialog.

### Chats

For a conversation inside the panel, such as an assistant or a customer's messages:

- The text is at most `max-w-3xl` wide. A page that also has fields beside the conversation, such as a ticket, has the usual widths of a form page.
- From `lg` the list of chats stands beside the open one. On a phone the list is the page and a chat opens from it, with Back; or a **Chats** button opens the list. Never only the open chat.
- Messages scroll, the input stays at the bottom. Enter sends, Shift+Enter starts a line, and a button does the same. New messages are announced (`role="log"`).
- Who said it is written or announced, not only shown by side or colour. The time follows the panel's [dates](#8-showing-data).
- An internal note says so in words as well as by colour: an "Internal note" label on the note, `border-amber-500/40 bg-amber-500/10` around it, and the input and its button change with it (**Add note**, not **Send**), so nobody sends a customer what was meant for staff.
- While an answer is coming, say so in words and offer **Stop**. A failed one stays in its place with **Try again**, and what was typed is kept.
- A card that asks before doing something follows [Confirming](#confirming): what will happen, to which thing, **Cancel** and the action by name. Once answered, the buttons give way to the result. Say "You can undo this" only when it is true for that action.

## 4. Choosing a pattern

| You need to | Use | Not |
| --- | --- | --- |
| Show many records of one model | A Resource; a list page when it can't be one | Cards, unless pictures matter most (Media) |
| Create or edit a record | A page with its own address | A dialog or sheet |
| Change options of the plugin | A settings section | A page of its own in the sidebar |
| Ask one question, or for one to three values | Dialog | A page |
| Confirm something | [Confirm dialog](#confirming) | The browser's `confirm()` |
| Look at something small and read-only without leaving the list | Dialog (`cms:pages/Submissions/Index.tsx`) | A page nobody would bookmark |
| Edit details beside what they belong to | The panel's own side sheet does this in Media. It isn't in the SDK: plugins use a page or dialog | A sheet of your own |
| Offer a few choices or help next to a button | `Popover` | A dialog |
| Offer actions | `DropdownMenu` | A popover with buttons |
| Switch content language | `LanguageTabs` | A select |
| Work through a queue by status | `Tabs` with counts (`cms:pages/Comments/Index.tsx`) | A filter |
| Split a long form | `CollapsibleCard`s on one page | Tabs, which hide errors and unsaved fields |
| Show help for one word | `Tooltip` on a button with an info icon | A tooltip holding something people need |

Every page, and every filter, search, tab and page number of a list, is in the address: reload, Back and a copied link show the same thing.

## 5. Lists

The standard is `admin:pages/Resources/Index.tsx`.

**Toolbar**, in this order, wrapping: `SearchInput`; the filters; then at the right the ghost **Trash** button and the outline **Columns** menu; then, when rows are ticked, ":count selected" and the bulk buttons.

| Part | Rule |
| --- | --- |
| Search | `SearchInput`, never an `Input` of your own. Say what it searches when that isn't obvious ("Search titles, slugs or #id"). |
| Filters | `Select` with "Status: all" as its first item, so the closed box still says what it filters. Its trigger has an `aria-label`. More than two besides the status: those in one **Filters** popover (`cms:pages/Entries/Index.tsx`). Changing one goes back to page 1. |
| Table | `Card className="gap-0 overflow-hidden py-0"` around `Table`; header row `bg-muted/60`. |
| First column | The record's name, linked to its page: `font-medium underline-offset-4 hover:underline`. Always shown. The whole row is not a link. |
| Other columns | At most six shown at first; the rest off, in **Columns**. Text left; money and quantities right. |
| Sorting | A button in the header cell with an arrow, `aria-sort` on the cell. Newest first, or by name, to begin with. |
| Row menu | Last column: ghost 32px `MoreHorizontal`, `aria-label` "Actions for :title". Open, Edit, other actions, separator, delete (`variant="destructive"`). Words only, or an icon on every item. |
| Row buttons | Only in the trash (**Restore**, **Permanently delete**) and in queues where each row needs a decision. |
| Bulk actions | A checkbox column with "Select all rows" and "Select :title". Buttons are outline, destructive ones `destructive`. They say what they do to the selection and ask first when they delete. |
| Status | A `Badge` ([status colours](#colour)). |
| Yes/no | A check mark or a dash, with a word for screen readers. |
| Pagination | In the card's foot, `border-t px-6 py-3 text-sm text-muted-foreground`: ":from–:to of :total" and the page size at the left; "Page :page of :pages" and two 32px chevrons at the right, only with more than one page. |
| Loading | `Skeleton` rows after 150ms, so a quick answer never flashes. |
| Preferences | Columns and page size are kept per person with `useTablePreferences('table.{plugin}.{list}')` ([Preferences](preferences.md)). |

**Nothing to show.** Inside the card, centred, muted, never an empty table or a blank page:

| State | Says | Offers |
| --- | --- | --- |
| Nothing yet | "No orders yet." | The **New …** button (`size="sm"`), when it isn't clear from the header |
| Nothing found | "Nothing matches." | **Clear filters** (`variant="outline" size="sm"`) |
| Empty trash | "The trash is empty." | |
| Empty, but the trash isn't | The first line, then `TrashHint` | |

**Trash.** The same list with `?status=trashed`: `TrashTitle` in the header, `TrashBanner` under it, no **New …**, **Restore** and **Permanently delete** on each row and for ticked rows. The **Trash** button is hidden while in it.

**Phones.** Under 1024px a table becomes stacked rows, not a sideways scroll. Add the panel's class `sunrice-resource-table` to `Table`, and to its parts:

| Part | Attributes |
| --- | --- |
| `Table`, `TableHeader` and `TableBody`, `TableRow`, `TableHead`, `TableCell` | `role`: `table`, `rowgroup`, `row`, `columnheader`, `cell` (the layout change would drop them) |
| Header cells | `data-col="select"` or `"sort"`; the others are hidden |
| The name's cell | `data-col="title"` |
| Other cells | `data-col="field" data-label="Customer"` |
| Checkbox, menu, trash buttons, empty row | `data-col="select"`, `"actions"`, `"trash-actions"`, `"empty"` |
| A row with a checkbox | `data-selectable=""` on `TableRow` |

## 6. Forms

The standards are `admin:pages/Resources/Edit.tsx` and `admin:components/resources/fields.tsx`; for content, `cms:components/FieldInput.tsx`.

### A field

Always in this order, top to bottom: **label, input, help, error**.

| Part | Rule |
| --- | --- |
| Label | `Label` tied to the input. A noun, sentence case, no colon. Never only a placeholder. |
| Required | A red `*` after the label (`aria-hidden`), and `aria-required` on the input. Don't mark optional ones. |
| Help | 13px, muted, under the input. What it does or what empty means, in a sentence. Only when the label isn't enough. |
| Placeholder | An example, or what is used when empty. Never the only instruction. |
| Error | Under the help, `text-sm text-destructive`, `role="alert"`. The input gets `aria-invalid` and `aria-describedby`. |
| Prefix, unit | In or beside the input ("Rp", "kg"), not in the label. |

**The errors are the panel's, not the browser's.** A form has `noValidate`, the server checks everything, and its answers stand under the fields. New screens don't rely on the browser's bubbles for `required`, `min` or `type="email"`: they look different in every browser, are in the browser's language and show one at a time.

Fields run from what identifies the record (name, title) through what it is, to the rarely changed. Short fields sit side by side from `sm` (`grid gap-5 sm:grid-cols-2`); texts, media and lists take the full width.

### Which control

| For | Use |
| --- | --- |
| On or off, one thing | `Switch`, at the left of its label |
| Agreeing, or ticking several | `Checkbox` |
| One of 2 to about 10 | `Select`; when optional, its first item is "—" or "None" |
| One of many, or records | A searchable picker: `BelongsToSelect` in a resource, `Popover` + `Command` in React |
| Several of many | Chips with an × each and **Add…** (`cms:components/TermsPicker.tsx`) |
| Several, in an order that matters | `SortableList` rows with `SortableHandle` |
| A date, a date and time | `DatePicker`, `withTime` |
| A file or image | `MediaPickerInput` |
| Formatted text | `RichTextEditor` |
| Code | `CodeEditor` |
| A secret | A resource or settings `Secret`: never sent back to the page, "Saved. Leave empty to keep it." |

Never a native `<select>`, `<input type="checkbox">`, `<input type="date">` or `<input type="file">` in a page.

**Conditional fields** appear directly under the choice that brings them, and disappear with it; what was typed is kept until saving. A switch that is unavailable stays, disabled, with the reason under it.

**Content in several languages:** `LanguageTabs` above the fields it changes. A field shared by all languages is shown disabled in the others with where to edit it. One short text beside other fields gets one labelled input per language instead.

### Saving

- **Save** is in the header, as `primary`, `type="submit"`. While saving it is disabled and shows the spinner; its words don't change. It is not disabled because nothing changed or something is missing.
- The page stays where it is after saving and the toast says "Saved." Creating opens the new record's edit page.
- `useUnsavedChanges(form.isDirty, save)` on every form: it asks before leaving, and Ctrl/Cmd+S saves.
- No saving behind the person's back, except a list's order, dragged and saved at once (with the old order back when it fails), a single choice as below, and autosave in a [full-screen tool](#full-screen-tools).
- **Autosave** saves a draft only, never what visitors see: that takes **Publish**. Its state stands beside the title, in muted 14px text and not a badge or a toast, with its space kept so nothing moves (`cms:components/UnsavedNote.tsx`): "Unsaved changes", "Saving…", "Saved". When it fails: "Not saved. Try again." in `text-destructive` with `role="alert"` and a **Try again** button; the work stays on the screen, and leaving asks. Ctrl/Cmd+S saves at once.
- **A single choice that saves at once** is allowed on a detail page when it is easy to change back, such as who handles a ticket or its priority. It says "Saved.", and goes back to the old choice when it fails. Never for something customers are told about: that takes a button that names it.
- **Sending is not saving.** A message, and anything else that can't be undone, is never sent by Ctrl/Cmd+S. Call `useUnsavedChanges(dirty)` without a function to save: leaving still asks, and the shortcut does nothing of the panel's.
- When the server refuses: the errors are under their fields, the card holding one opens (`hasErrors`), what was typed stays.
- When someone else saved first: a notice (`rounded-lg border border-destructive p-3 text-sm text-destructive`, `role="alert"`) that keeps this person's edits, with **Load theirs** and **Save mine anyway** where both are possible (`cms:components/VersionConflict.tsx`).
- Records two people may open at once use `useEditLock`, `ViewingNotice` and `KeptEditsNotice` ([Edit locks](locks.md)).
- **A secret the panel makes** (a token, a signing key) is shown once, right after it is made: a card with a `border-primary`, the value in a read-only `font-mono` input with **Copy**, and "Copy it now: it won't be shown again." (`admin:pages/Ai/Index.tsx`). Afterwards show its name, when it was made and last used, and at most its last four characters. **Renew** asks first and says what stops working. The server never sends it again.
- **Read-only** is the same page in a `<fieldset disabled>`, without Save, and with a line saying why when it isn't obvious.

## 7. Feedback

| What happened | Show |
| --- | --- |
| It worked | A toast: `->with('success', 'Saved.')`. With an **Undo** when it can be undone (`success_action`, [flash messages](frontend.md#1-the-route)). |
| It failed, for one field | The error under the field |
| It failed as a whole | A toast (`->with('error', …)`), or a notice on the page when the person must do something |
| Something to know before starting | A notice under the header: `rounded-lg border bg-muted/40 p-3 text-sm`, amber for a warning. Not a toast. |
| Under a second | Nothing, or the button's spinner |
| Longer, part of a page | `Skeleton` in the shape of what comes |
| Longer, a job with steps | Text that counts ("12 of 40"), in an `aria-live="polite"` element |
| Not allowed | Leave the control out. A page: the server's 403, which the panel shows with its own page |
| A part couldn't load | A sentence in its place and **Try again**; the rest of the page works |

One toast per action. Never a toast for something the person can see happened, such as a filter applied.

**Notices about a technical problem** (a queue that isn't running, a key that is missing) say in plain words what it means for customers, then who can fix it: "Emails to customers are not being sent. Ask your developer to fix this." The command, the setting's name and the error go behind **For developers** ([Showing data](#8-showing-data)), never in the notice itself.

### Dialogs with fields

- The focus starts in the first field. In a plain question it starts on **Cancel** ([Confirming](#confirming)).
- When something has been typed, Esc or a click outside asks before throwing it away; without anything typed, the dialog just closes. **Cancel** is a choice, so it doesn't ask.
- After a refused save the dialog stays open, with the errors under their fields and everything typed still there.

In React, `onEscapeKeyDown` and `onInteractOutside` on `DialogContent` get the event: `preventDefault()` it and ask ("Discard what you typed?", **Discard**).

### Confirming

Ask before deleting, before anything that can't be undone, before what visitors or customers will notice, and before replacing someone's work. Don't ask before saving, or before what **Undo** covers.

| Part | Rule |
| --- | --- |
| Title | "Are you sure?" |
| Text | The question with the thing's name, then the consequence: "Delete ORD-1024? This can't be undone." For the trash: "Move Blog to the trash? You can restore it." |
| Buttons | **Cancel**, then the action by its name: **Delete**, **Move to trash**, **Publish**. Never "Yes", "OK" or "Continue". |
| Colour | `destructive` only when it destroys; otherwise the default button. |
| Focus | On **Cancel**. Esc cancels. |

Resources and their [actions](resources.md#actions) have this built in. In React, build it from `Dialog` as in the [edit page example](#deletedialogtsx).

## 8. Showing data

| Data | Rule | Example |
| --- | --- | --- |
| Date | Day, short month, year, in the panel's language | 19 Oct 2026 · 19 Okt 2026 |
| Date and time | The same, with the 24-hour clock | 19 Oct 2026, 14:30 · 19 Okt 2026, 14.30 |
| Time zone | None after a time. When a screen's times aren't in the person's own zone, say it once, under the title or the toolbar: "Times are in Jakarta time (WIB)." | |
| Recent moments, in feeds only | Relative, with the full date in `title` | 5 minutes ago |
| Number | Grouped in the panel's language | 1,250 · 1.250 |
| Money | Currency, amount, grouped as the currency's country does; right-aligned in tables | Rp 532.000 |
| Nothing | "—", never blank, "null", "N/A" or "0" for unknown | — |
| Technical name | Its label: `pending` → "Waiting for payment", `super-admin` → "Super admin". Handles and slugs show only where people set them, in `font-mono`. | |
| Id | Only when people use it to talk about the record; "#1024" | |
| For developers | Payloads, keys, code and raw answers have one place. For a field: `DeveloperHelp` under its help. For a record or a page: a `CollapsibleCard` **For developers**, last in the main column, `defaultOpen={false}`, its content in `font-mono` and scrolling in itself. Leave it out for people who can't use it, and never put a secret in it. | |
| Long text | One line cut with `truncate` in tables, all of it on the record's page. Never cut a number, a status or an error. | |
| Address, email | A link when it goes somewhere; a new tab only for other sites, with `ExternalLink` and `rel="noopener noreferrer"` | |

In English, format with `en-GB`, so the day comes first everywhere: `date.toLocaleString(lang === 'en' ? 'en-GB' : lang, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })`, with `lang` from `document.documentElement.lang`. In a resource, `->date()` gives the date.

## 9. Words

Write English in the code and its Indonesian in the plugin's `lang/id.json` ([Panel languages](languages.md)); every word on the screen goes through `t()` or `__()`, `aria-label`s and errors included.

| | English | Indonesian |
| --- | --- | --- |
| Case | Sentence case everywhere: "Export CSV", "Payment methods" | The same: "Metode pembayaran" |
| Person | "you", "your" | "Anda", never "kamu" or "user" |
| Buttons | A verb, with its object when unclear: **Save**, **Create order** | **Simpan**, **Buat pesanan** |
| New | **New order** as button and title | **Pesanan baru** |
| Titles | A noun, no full stop | The same |
| Help | A sentence with a full stop: "Only staff see this." | "Hanya terlihat oleh staf." |
| Done | Past tense, full stop: "Saved.", "ORD-1024 deleted." | "Disimpan.", "ORD-1024 dihapus." |
| Errors | What is wrong and what to do; no blame, no codes: "That file could not be loaded. Try again, or choose another." | "File itu tidak bisa dimuat. Coba lagi, atau pilih yang lain." |
| Can't | "can't", "couldn't" | "tidak bisa" |
| More follows | "…" (one character), when a button opens a dialog to complete: **Prune…** | The same |

Indonesian is written, not translated word for word: read it aloud, drop words English needs and Indonesian doesn't, and prefer the everyday word. Keep an English term when staff really use it (*blueprint*, *slug*, *SEO*, *template*).

**Glossary.** Use these words, not synonyms.

| English | Indonesian | English | Indonesian |
| --- | --- | --- | --- |
| Save | Simpan | Settings | Pengaturan |
| Save draft | Simpan draf | Users, role | Pengguna, peran |
| Create | Buat | Permission | Izin |
| Add | Tambah | Password | Kata sandi |
| Edit | Ubah | Log in, log out | Masuk, keluar |
| Open, view | Buka, lihat | Dashboard | Dasbor |
| Duplicate | Duplikat | Activity log | Log aktivitas |
| Delete | Hapus | Help, guide | Bantuan, panduan |
| Move to trash | Pindahkan ke tempat sampah | Site | Situs |
| Trash | Tempat sampah | Page | Halaman |
| Restore | Pulihkan | Content | Konten |
| Permanently delete | Hapus permanen | Entry, entries | Entri |
| Remove (from a list) | Hapus | Collection | Koleksi |
| Cancel | Batal | Taxonomy, term | Taksonomi, term |
| Close | Tutup | Menu, global | Menu, global |
| Publish | Terbitkan | Form | Formulir |
| Unpublish | Batalkan terbit | Submission | Kiriman |
| Schedule | Jadwalkan | Comment | Komentar |
| Preview | Pratinjau | Redirect | Pengalihan |
| Draft | Draf | Translation | Terjemahan |
| Live | Tayang | Revision | Revisi |
| Scheduled | Terjadwal | File, folder | File, folder |
| Changes pending | Ada perubahan | Upload | Unggah |
| Pending | Menunggu | Image, caption | Gambar, keterangan |
| Approve, approved | Setujui, disetujui | Field, blueprint | Field, blueprint |
| Columns | Kolom | Search | Cari |
| Filters, clear filters | Filter, bersihkan filter | Export CSV | Ekspor CSV |
| Nothing matches. | Tidak ada yang cocok. | No :resource yet. | Belum ada :resource. |
| Try again | Coba lagi | Are you sure? | Anda yakin? |

**Remove** takes something out of a list and leaves it existing; **delete** ends it; **trash** keeps it for a while. Don't swap them in English.

## 10. Accessibility

| | Rule |
| --- | --- |
| Keyboard | Everything works with Tab, Enter, Space, Esc and the arrows. Dragging has a keyboard way (`SortableList` has). Focus order is reading order. |
| Focus | Always visible: the components' 4px glow. Never `outline-none` without a replacement. After a dialog closes, focus returns to what opened it. |
| Names | An icon-only button has an `aria-label` that names the thing: "Delete Blog", not "Delete". Its icon has no name of its own. |
| Contrast | 4.5:1 for text. `muted-foreground` has 5.0 or more on every surface; don't fade it (`text-muted-foreground/60`) or put it on a tint. |
| Targets | 32px or more for a button. A smaller one is allowed inside a chip or text. A checkbox's label is part of its target. |
| Announcements | Errors `role="alert"`; results that change without a page load `aria-live="polite"` or `role="status"`. |
| Structure | One `h1` (`PageHeader`); card titles and groups in order. Tables are tables. |
| Colour | Never the only sign of a state. |
| Language | Text in another language than the panel's has `lang`; content inputs have `dir="auto"`. |

## 11. CMS patterns

For the CMS and for plugins that add to it. The words are its own: see the glossary.

| Screen | Pattern | File |
| --- | --- | --- |
| Entries list | The standard list. Title with its address under it; status badge, then one outline badge per other language that isn't up to date. When people may see several collections, a `Select` beside the title switches. | `cms:pages/Entries/Index.tsx` |
| Entry editor | Header: menu, **Save draft**, **Publish** with a split menu. Then the status bar, `LanguageTabs`, two columns. | `cms:pages/Entries/Edit.tsx` |
| Its main column | Title and slug in the first card, the blueprint's fields in the next, a card per group, then SEO. | `cms:components/FieldSections.tsx` |
| Its side column | Status, Used by, Page settings, plugins' cards, Taxonomies, Comments, Revisions, in that order. | `cms:pages/Entries/Edit.tsx` |
| Term editor, listing and index pages | The same layout; saved live, so **Save** and no draft. | `cms:components/PageValuesForm.tsx` |
| Global values | One column, `LanguageTabs`, **Save**. | `cms:pages/Globals/Edit.tsx` |
| Terms, menu links | One `SortableList` per level, children indented under their parent. Terms save their order at once; a menu is saved with **Save**. | `cms:pages/Terms/Index.tsx`, `cms:pages/Menus/Edit.tsx` |
| Collections, taxonomies, forms, redirects | Resources. | `packages/cms/src/Admin` |
| Blueprints, fieldsets | A table; the builder is one folding row per field, its type as a badge. | `cms:components/StructureList.tsx`, `cms:components/FieldBuilder.tsx` |
| Submissions | A table per form; a row opens a read-only dialog. | `cms:pages/Submissions/Index.tsx` |
| Comments | Status tabs with counts, one block per comment with its actions as buttons, since each needs a decision. | `cms:pages/Comments/Index.tsx` |
| Revisions | Newest first: date, author, **Compare**. Restoring puts the version in the draft; it never changes the live page. | `cms:pages/Entries/Edit.tsx` |
| Translations | The main language at the left, the input at the right; a sticky bar with progress and Save. | `cms:pages/Translations/Edit.tsx` |

**An entry's states**, the same words and colours everywhere:

| State | Badge | In the editor's status bar |
| --- | --- | --- |
| Draft | `secondary` | Grey dot |
| Scheduled | `secondary` | Sky dot, and when it goes live |
| Live | `success` | Emerald dot, **View live page** |
| Live with a newer draft | `success` + `warning` "Changes pending" | Amber dot, and what visitors see now |
| Waiting for review | `warning` | Who sent it, and when |

A plugin's field type registers an input that takes the same props as the built-in ones ([An input of its own](../../cms/docs/fields.md#an-input-of-its-own)); the CMS draws the label, help and error, so the input draws none of them.

## 12. Plugins

**Navigation.** One group for a plugin, named after what it does for staff, with at most about seven items. An icon from the list, not one a neighbour uses. Settings go in Settings, except as in [Page anatomy](#3-page-anatomy) for a package with many. Every item has the permission its page checks ([Navigation](panel.md#navigation)).

An add-on to another plugin has no group of its own: its screens stand in that plugin's group, beside the screen they extend (stock per location after Inventory), and its settings among that plugin's settings.

**Addresses.** Lists `shop/orders`, new `shop/orders/create`, one `shop/orders/{order}/edit`. Nothing important exists only as a dialog's state.

**Permissions.** Hide what a person can't do, in React from a `can` prop the server worked out, and check it again on the server ([Roles and permissions](permissions.md)).

**CSS.** Only for layout. Allowed: utilities with the plugin's prefix, reading the panel's tokens, set up as in [Styles](frontend.md#styles). Not allowed: unprefixed utilities, a second Tailwind base, colours or fonts of your own, overriding the panel's classes, `!important`, restyling an SDK component beyond its width and place. The prefix comes first: `shop:hover:underline`.

**When a component is missing.** In this order: a resource or settings field that does it; a composition of SDK components; a small component of your own from the panel's tokens, kept in one file of the plugin and named after what it is. Then ask for it to be added to the SDK. Never copy a file from the panel, and never add another UI library.

| Not in the SDK | Do this |
| --- | --- |
| Confirm dialog | `Dialog`, as in [`DeleteDialog`](#deletedialogtsx) |
| Error text under a field | The `Field` in the [edit example](#editing) |
| Searchable or multiple select | `Popover` + `Command` |
| Side sheet | A page or a dialog |
| Avatar, chart, accordion, stepper | Do without; if it's essential, ask |

**Versions.** Use the SDK with the panel's own version.

| Since | In `@imajiner/admin-sdk/ui` |
| --- | --- |
| 0.2.0 | Everything not named below |
| 0.4.0 | `LinkAttributes`, `LinkSourcePicker` |
| 0.7.0 | `CollapsibleCardGroup`, `cardSummary` |
| 0.8.11 | `SearchInput` |

## 13. Do and don't

| Don't | Do |
| --- | --- |
| `<select>…</select>` | `<Select>` with `<SelectTrigger aria-label={t('Status')}>` |
| `if (confirm('Delete?')) …` | A dialog that names the thing and what happens |
| `<Button>Yes</Button>` | `<Button variant="destructive">{t('Delete')}</Button>` |
| `<h1 className="shop:text-3xl">Orders</h1>` | `<PageHeader title={t('Orders')} />` |
| `<Button><Trash2 /></Button>` | `<Button size="icon" aria-label={t('Delete :title', { title })}><Trash2 /></Button>` |
| `<span className="shop:text-green-600">paid</span>` | `<Badge variant="success">{t('Paid')}</Badge>` |
| `{order.customer}` | `{order.customer ?? '—'}` |
| `shop:bg-white shop:text-gray-500` | `shop:bg-card shop:text-muted-foreground` |
| `t('Orders') + ' ' + t('deleted')` | `t(':title deleted.', { title })` |
| `{status}` → `awaiting_payment` | `{statuses()[status].label}` → "Waiting for payment" |
| `<div onClick={open}>` | `<button type="button">` or `<Link>` |
| `<Button disabled={!form.isDirty}>Save</Button>` | `<Button type="submit" disabled={form.processing}>` |
| Two filled buttons in a header | One `primary`; the rest `actions` or `menu` |
| "Successfully saved!" | "Saved." |

## 14. Two complete examples

Both use only the SDK, and React, Inertia and Lucide. The plugin's prefix is `shop`; its words are in its `lang/id.json`. The server sends the props typed at the top.

### A list

```tsx
// resources/js/pages/Orders/Index.tsx
import * as React from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, MoreHorizontal, Plus, X } from 'lucide-react';
import { adminUrl, t } from '@imajiner/admin-sdk';
import {
    Badge, Button, Card, DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger, PageHeader, SearchInput,
    Select, SelectContent, SelectItem, SelectTrigger, SelectValue, Table, TableBody, TableCell, TableHead, TableHeader, TableRow, useBreadcrumbs,
} from '@imajiner/admin-sdk/ui';
import { DeleteDialog } from './DeleteDialog';

type Status = 'pending' | 'paid' | 'cancelled';
interface Order { id: number; number: string; customer: string | null; status: Status; total: string; url: string }
interface Props {
    orders: { data: Order[]; from: number | null; to: number | null; total: number; current_page: number; last_page: number; prev_page_url: string | null; next_page_url: string | null };
    query: { search: string; status: Status | '' };
    can: { create: boolean; update: boolean; delete: boolean };
}

const ALL = 'all';
// Every status in one place: its words and its colour.
const statuses = (): Record<Status, { label: string; variant: 'success' | 'warning' | 'secondary' }> => ({
    pending: { label: t('Waiting for payment'), variant: 'warning' },
    paid: { label: t('Paid'), variant: 'success' },
    cancelled: { label: t('Cancelled'), variant: 'secondary' },
});

export default function OrdersIndex({ orders, query, can }: Props) {
    useBreadcrumbs([{ label: t('Orders') }]);
    const base = adminUrl('shop/orders');
    const [deleting, setDeleting] = React.useState<Order | null>(null);
    const filtered = query.search !== '' || query.status !== '';
    const visit = (changes: Partial<Props['query']>) => {
        const next = Object.entries({ ...query, ...changes }).filter(([, value]) => value !== '');
        router.get(base, Object.fromEntries(next), { preserveState: true, preserveScroll: true, replace: true });
    };

    return (
        <div className="shop:flex shop:flex-col shop:gap-6">
            <Head title={t('Orders')} />
            <DeleteDialog order={deleting} onClose={() => setDeleting(null)} />
            <PageHeader title={t('Orders')} primary={can.create && <Button asChild><Link href={`${base}/create`}><Plus /> {t('New order')}</Link></Button>} />

            <div className="shop:flex shop:flex-wrap shop:items-center shop:gap-2">
                <SearchInput value={query.search} onSearch={(search: string) => visit({ search })} />
                <Select value={query.status || ALL} onValueChange={(value: string) => visit({ status: value === ALL ? '' : value as Status })}>
                    <SelectTrigger className="shop:w-48" aria-label={t('Status')}><SelectValue /></SelectTrigger>
                    <SelectContent>
                        <SelectItem value={ALL}>{t(':filter: all', { filter: t('Status') })}</SelectItem>
                        {Object.entries(statuses()).map(([value, status]) => <SelectItem key={value} value={value}>{status.label}</SelectItem>)}
                    </SelectContent>
                </Select>
            </div>

            <Card className="shop:gap-0 shop:overflow-hidden shop:py-0">
                <Table className="sunrice-resource-table" role="table">
                    <TableHeader className="shop:bg-muted/60" role="rowgroup">
                        <TableRow className="shop:hover:bg-transparent" role="row">
                            <TableHead role="columnheader">{t('Number')}</TableHead>
                            <TableHead role="columnheader">{t('Customer')}</TableHead>
                            <TableHead role="columnheader">{t('Status')}</TableHead>
                            <TableHead role="columnheader" className="shop:text-right">{t('Total')}</TableHead>
                            <TableHead role="columnheader" className="shop:w-px"><span className="shop:sr-only">{t('Actions')}</span></TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody role="rowgroup">
                        {orders.data.map((order) => (
                            <TableRow key={order.id} role="row">
                                <TableCell role="cell" data-col="title">
                                    <Link href={`${order.url}/edit`} className="shop:font-medium shop:underline-offset-4 shop:hover:underline">{order.number}</Link>
                                </TableCell>
                                <TableCell role="cell" data-col="field" data-label={t('Customer')}>{order.customer ?? '—'}</TableCell>
                                <TableCell role="cell" data-col="field" data-label={t('Status')}><Badge variant={statuses()[order.status].variant}>{statuses()[order.status].label}</Badge></TableCell>
                                <TableCell role="cell" data-col="field" data-label={t('Total')} className="shop:text-right">{order.total}</TableCell>
                                <TableCell role="cell" data-col="actions" className="shop:w-px shop:text-right">
                                    {(can.update || can.delete) && (
                                        <DropdownMenu>
                                            <DropdownMenuTrigger asChild>
                                                <Button variant="ghost" size="icon" className="shop:size-8" aria-label={t('Actions for :title', { title: order.number })}><MoreHorizontal /></Button>
                                            </DropdownMenuTrigger>
                                            <DropdownMenuContent align="end">
                                                {can.update && <DropdownMenuItem asChild><Link href={`${order.url}/edit`}>{t('Edit')}</Link></DropdownMenuItem>}
                                                {can.update && can.delete && <DropdownMenuSeparator />}
                                                {can.delete && <DropdownMenuItem variant="destructive" onSelect={() => setDeleting(order)}>{t('Delete')}</DropdownMenuItem>}
                                            </DropdownMenuContent>
                                        </DropdownMenu>
                                    )}
                                </TableCell>
                            </TableRow>
                        ))}
                        {orders.data.length === 0 && (
                            <TableRow role="row">
                                <TableCell role="cell" data-col="empty" colSpan={5} className="shop:h-24 shop:text-center shop:text-muted-foreground">
                                    <span className="shop:flex shop:flex-col shop:items-center shop:gap-2">
                                        {filtered ? t('Nothing matches.') : t('No :resource yet.', { resource: t('Orders').toLowerCase() })}
                                        {filtered && <Button variant="outline" size="sm" onClick={() => visit({ search: '', status: '' })}><X /> {t('Clear filters')}</Button>}
                                    </span>
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
                <div className="shop:flex shop:flex-wrap shop:items-center shop:justify-between shop:gap-4 shop:border-t shop:px-6 shop:py-3 shop:text-sm shop:text-muted-foreground">
                    <span>{orders.total === 0 ? t('No rows') : t(':from–:to of :total', { from: orders.from ?? 0, to: orders.to ?? 0, total: orders.total })}</span>
                    {orders.last_page > 1 && (
                        <div className="shop:flex shop:items-center shop:gap-2">
                            <span>{t('Page :page of :pages', { page: orders.current_page, pages: orders.last_page })}</span>
                            <PageButton url={orders.prev_page_url} label={t('Previous page')}><ChevronLeft /></PageButton>
                            <PageButton url={orders.next_page_url} label={t('Next page')}><ChevronRight /></PageButton>
                        </div>
                    )}
                </div>
            </Card>
        </div>
    );
}

function PageButton({ url, label, children }: { url: string | null; label: string; children: React.ReactNode }) {
    return url === null
        ? <Button variant="outline" size="icon" className="shop:size-8" disabled aria-label={label}>{children}</Button>
        : <Button variant="outline" size="icon" className="shop:size-8" asChild><Link href={url} preserveScroll aria-label={label}>{children}</Link></Button>;
}
```

### Editing

One page creates (`order` is `null`) and edits.

```tsx
// resources/js/pages/Orders/Edit.tsx
import * as React from 'react';
import { Head, useForm } from '@inertiajs/react';
import { LoaderCircle, Trash2 } from 'lucide-react';
import { adminUrl, t } from '@imajiner/admin-sdk';
import {
    Button, CollapsibleCard, CollapsibleCardGroup, DatePicker, Input, Label, PageHeader, Select, SelectContent, SelectItem, SelectTrigger, SelectValue,
    Switch, Textarea, useBreadcrumbs, useUnsavedChanges,
} from '@imajiner/admin-sdk/ui';
import { DeleteDialog } from './DeleteDialog';

interface OrderForm { customer: string; status: string; due_on: string | null; notify: boolean; note: string }
interface Props { order: (OrderForm & { number: string; url: string }) | null; can: { delete: boolean } }

export default function OrderEdit({ order, can }: Props) {
    const base = adminUrl('shop/orders');
    const title = order?.number ?? t('New order');
    useBreadcrumbs([{ label: t('Orders'), href: base }, { label: title }]);
    const [deleting, setDeleting] = React.useState(false);
    const form = useForm<OrderForm>({
        customer: order?.customer ?? '', status: order?.status ?? 'pending', due_on: order?.due_on ?? null, notify: order?.notify ?? false, note: order?.note ?? '',
    });
    const { data, setData, errors, processing } = form;
    const save = () => {
        if (processing) return;
        // Saved: what's on the screen is the new starting point, so nothing is unsaved.
        const options = { preserveScroll: true, onSuccess: () => form.setDefaults() };
        if (order) form.put(order.url, options);
        else form.post(base, options);
    };
    useUnsavedChanges(form.isDirty, save);

    return (
        <form noValidate onSubmit={(event) => { event.preventDefault(); save(); }} className="shop:flex shop:max-w-5xl shop:flex-col shop:gap-6">
            <Head title={title} />
            <DeleteDialog order={deleting ? order : null} onClose={() => setDeleting(false)} />
            <PageHeader
                title={title}
                back={{ href: base, label: t('Back to :resource', { resource: t('Orders').toLowerCase() }) }}
                menu={order && can.delete ? [{ label: t('Delete'), icon: <Trash2 />, destructive: true, onSelect: () => setDeleting(true) }] : []}
                primary={
                    <Button type="submit" disabled={processing}>
                        {processing && <LoaderCircle className="shop:animate-spin" />} {order ? t('Save') : t('Create :resource', { resource: t('Order').toLowerCase() })}
                    </Button>
                }
            />

            <CollapsibleCardGroup className="shop:gap-6">
                <CollapsibleCard title={t('Details')} titleClassName="shop:text-base" storageKey="shop:order:details" hasErrors={!!(errors.customer || errors.status || errors.due_on)}
                    contentClassName="shop:grid shop:gap-5 shop:sm:grid-cols-2">
                    <Field id="customer" label={t('Customer')} required error={errors.customer}>
                        <Input id="customer" value={data.customer} aria-required aria-invalid={!!errors.customer} aria-describedby={errors.customer ? 'customer-error' : undefined}
                            onChange={(event: React.ChangeEvent<HTMLInputElement>) => setData('customer', event.target.value)} />
                    </Field>
                    <Field id="status" label={t('Status')} required error={errors.status}>
                        <Select value={data.status} onValueChange={(value: string) => setData('status', value)}>
                            <SelectTrigger id="status" className="shop:w-full" aria-invalid={!!errors.status}><SelectValue /></SelectTrigger>
                            <SelectContent>
                                <SelectItem value="pending">{t('Waiting for payment')}</SelectItem>
                                <SelectItem value="paid">{t('Paid')}</SelectItem>
                                <SelectItem value="cancelled">{t('Cancelled')}</SelectItem>
                            </SelectContent>
                        </Select>
                    </Field>
                    <Field id="due_on" label={t('Pay before')} help={t('Unpaid orders are cancelled after this day.')} error={errors.due_on}>
                        <DatePicker id="due_on" value={data.due_on} invalid={!!errors.due_on} onChange={(value: string | null) => setData('due_on', value)} />
                    </Field>
                </CollapsibleCard>
                <CollapsibleCard title={t('For the team')} titleClassName="shop:text-base" storageKey="shop:order:team" hasErrors={!!errors.note} contentClassName="shop:flex shop:flex-col shop:gap-5">
                    <div className="shop:flex shop:items-center shop:gap-3">
                        <Switch id="notify" checked={data.notify} onCheckedChange={(on: boolean) => setData('notify', on)} />
                        <Label htmlFor="notify">{t('Email me when it is paid')}</Label>
                    </div>
                    <Field id="note" label={t('Note')} help={t('Only staff see this.')} error={errors.note}>
                        <Textarea id="note" value={data.note} aria-invalid={!!errors.note} aria-describedby="note-help"
                            onChange={(event: React.ChangeEvent<HTMLTextAreaElement>) => setData('note', event.target.value)} />
                    </Field>
                </CollapsibleCard>
            </CollapsibleCardGroup>
        </form>
    );
}

/** Label, input, help, error: always in this order. */
function Field({ id, label, required = false, help, error, children }: { id: string; label: string; required?: boolean; help?: string; error?: string; children: React.ReactNode }) {
    return (
        <div className="shop:flex shop:min-w-0 shop:flex-col shop:gap-2">
            <Label htmlFor={id}>{label}{required && <span className="shop:text-destructive" aria-hidden="true">*</span>}</Label>
            {children}
            {help && <p id={`${id}-help`} className="shop:-mt-1 shop:text-[0.8125rem] shop:text-muted-foreground">{help}</p>}
            {error && <p id={`${id}-error`} role="alert" className="shop:-mt-1 shop:text-sm shop:text-destructive">{error}</p>}
        </div>
    );
}
```

### DeleteDialog.tsx

```tsx
// resources/js/pages/Orders/DeleteDialog.tsx
import { router } from '@inertiajs/react';
import { t } from '@imajiner/admin-sdk';
import { Button, Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@imajiner/admin-sdk/ui';

/** Asks before deleting: says what goes, that it can't be undone, and names the button by what it does. */
export function DeleteDialog({ order, onClose }: { order: { number: string; url: string } | null; onClose: () => void }) {
    return (
        <Dialog open={order !== null} onOpenChange={(open: boolean) => { if (!open) onClose(); }}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('Are you sure?')}</DialogTitle>
                    <DialogDescription>{t('Delete :title? This can\'t be undone.', { title: order?.number ?? '' })}</DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>{t('Cancel')}</Button>
                    <Button variant="destructive" onClick={() => order && router.delete(order.url, { preserveScroll: true, onFinish: onClose })}>{t('Delete')}</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
```

## 15. Audit checklist

Open each screen at 1400px and 390px, light and dark, in English and Indonesian, with data, without data, and with a refused save. Answer yes, no, or not applicable. A **no** is a finding; report its id, the screen, the file and the fix.

Severity: **blocks** = someone can't do their work, or loses it; **inconsistent** = works, but differently from the rest of the panel; **polish** = small.

**How** is where to look first: *look* on the screen, *use* it with the pointer or keyboard, *read* the code.

### Foundations

| Id | Question | How | Severity |
| --- | --- | --- | --- |
| FND-01 | Are all colours tokens, apart from the amber and emerald classes of section 2? | Read: search for `#`, `rgb(`, `oklch(`, `-gray-`, `-blue-`, `-red-` | inconsistent |
| FND-02 | Is everything readable in dark mode, with no white or black patches? | Look, dark | blocks |
| FND-03 | Does the screen still work with another brand colour, light or dark? | Set one in Settings → Branding, look | inconsistent |
| FND-04 | Does each status colour have its meaning from the table, always with a word? | Look | inconsistent |
| FND-05 | Is red used only for deleting, errors and limits? | Look | inconsistent |
| FND-06 | Do text sizes come from the type table, none under 12px? | Read: `text-[` | polish |
| FND-07 | Are the page's blocks 24px apart, and the toolbar's controls 8px? | Read: root `gap-6`, toolbar `gap-2` | polish |
| FND-08 | Is no card inside another card? | Look | inconsistent |
| FND-09 | Are main controls 40px high, and those in rows 32px? | Look | polish |
| FND-10 | Are the icons Lucide's, each with its meaning from the table? | Look | polish |
| FND-11 | Do only `shadow-card` and `shadow-pop` appear? | Read: `shadow-` | polish |
| FND-12 | Does nothing move with reduced motion on, apart from spinners? | Use, with the system setting | inconsistent |
| FND-13 | Is nothing cut off or scrolling the page sideways at 390px? | Look, 390px | blocks |
| FND-14 | Can everything on the wide screen be found at 390px too? | Compare 1400px and 390px; read: `hidden`, `max-` | blocks |
| FND-15 | Is a state in progress amber only when staff must act, and red only when something failed? | Look | inconsistent |

### Pages

| Id | Question | How | Severity |
| --- | --- | --- | --- |
| PAGE-01 | Is the title in `PageHeader`, once? | Read | inconsistent |
| PAGE-02 | Is there at most one filled button in the header, given as `primary`? | Look | inconsistent |
| PAGE-03 | Are export, settings, related pages and delete in the ⋮ menu, delete last? | Look | inconsistent |
| PAGE-04 | Do pages under a list have Back, and breadcrumbs from the list to here? | Look | inconsistent |
| PAGE-05 | Is the description one useful sentence, or absent? | Look | polish |
| PAGE-06 | Are lists full width and forms `max-w-5xl` (or two columns)? | Look, 1400px | inconsistent |
| PAGE-07 | Is the root without padding or a width of its own beyond that? | Read | polish |
| PAGE-08 | Do settings pages keep the Settings menu beside them? | Look | inconsistent |
| PAGE-09 | Is the pattern (page, dialog, popover, tabs) the one in section 4? | Look | inconsistent |
| PAGE-10 | Do reload, Back and a copied link show the same thing, filters and tab included? | Use | inconsistent |
| PAGE-11 | Does the browser tab name the page? | Look | polish |
| PAGE-12 | Does a page with many actions have one next step as `primary`, and the rest in the menu? | Look, in each state | inconsistent |
| PAGE-13 | Do a package's own settings pages use `SettingsLayout`, plain titles and one breadcrumb trail? | Look | inconsistent |
| PAGE-14 | Do plan cards have one filled button, on the recommended or next plan? | Look | inconsistent |

### Lists

| Id | Question | How | Severity |
| --- | --- | --- | --- |
| LIST-01 | If it lists one model, is it a Resource, or is there a reason it can't be? | Read | inconsistent |
| LIST-02 | Is the search `SearchInput`? | Read | inconsistent |
| LIST-03 | Is the toolbar's order search, filters, Trash, Columns, selection? | Look | inconsistent |
| LIST-04 | Does each closed filter say what it filters? | Look | polish |
| LIST-05 | Is the first column the name, linked, and is it always shown? | Look | inconsistent |
| LIST-06 | Do row actions sit in one "…" menu, delete last and red? | Look | inconsistent |
| LIST-07 | Is the pagination in the card's foot, in the standard words? | Look | inconsistent |
| LIST-08 | Does a filtered list with no result say "Nothing matches." and offer **Clear filters**? | Search for nonsense | inconsistent |
| LIST-09 | Does an empty list say "No … yet." inside the card? | Look, without data | inconsistent |
| LIST-10 | Do rows stack under 1024px, each value with its label? | Look, 390px | inconsistent |
| LIST-11 | Does the trash have its title, banner, **Restore** and **Permanently delete**? | Open it | inconsistent |
| LIST-12 | Do sortable headers show and announce their direction? | Read: `aria-sort` | inconsistent |
| LIST-13 | Are columns and page size remembered, where there is a Columns menu? | Use, reload | polish |
| LIST-14 | Do bulk actions show how many are selected, and ask before deleting? | Use | blocks |
| LIST-15 | Do slow loads show skeleton rows? | Use, throttled | polish |
| LIST-16 | Are money and quantities right-aligned? | Look | polish |

### Forms

| Id | Question | How | Severity |
| --- | --- | --- | --- |
| FORM-01 | Does every input have a visible label tied to it? | Click the label | blocks |
| FORM-02 | Is the order label, input, help, error? | Look | inconsistent |
| FORM-03 | Are required fields marked with a red `*`? | Look | inconsistent |
| FORM-04 | Are selects, checkboxes, dates and files the SDK's, with no native ones? | Read: `<select`, `type="checkbox"`, `type="date"`, `type="file"` | inconsistent |
| FORM-05 | Is each control the one the table names for its kind of value? | Look | inconsistent |
| FORM-06 | Is Save in the header, with a spinner while it saves? | Use | inconsistent |
| FORM-07 | After a refused save, are the errors under their fields, visible, and nothing typed lost? | Save it empty | blocks |
| FORM-08 | Does leaving with unsaved changes ask, and does Ctrl/Cmd+S save? | Use | blocks |
| FORM-09 | Does saving keep the place and say "Saved."? | Use | inconsistent |
| FORM-10 | Do conditional fields appear directly under what brings them? | Use | polish |
| FORM-11 | Does content per language use `LanguageTabs`? | Look | inconsistent |
| FORM-12 | If two people save the same record, is the second told, with their edits kept? | Use two browsers | blocks |
| FORM-13 | Is a read-only form visibly disabled, without Save? | Open without the permission | inconsistent |
| FORM-14 | Is a stored secret never shown or sent back? | Read the page's props | blocks |
| FORM-15 | Do fields go to one column on a phone? | Look, 390px | inconsistent |
| FORM-16 | If it saves by itself, does it say "Saving…", "Saved" or "Not saved", and never change what visitors see? | Use, also offline | blocks |
| FORM-17 | Is a secret the panel made shown once, with **Copy**, and renewed only after asking? | Use; read the page's props | blocks |
| FORM-18 | Does Ctrl/Cmd+S never send a message or do something that can't be undone, while leaving still asks? | Use | blocks |
| FORM-19 | Is a choice that saves at once easy to change back, followed by "Saved.", and never something customers are told about? | Use | blocks |
| FORM-20 | Are errors the panel's own, under the fields, with no browser bubbles? | Save it empty; read: `noValidate` | inconsistent |

### Feedback

| Id | Question | How | Severity |
| --- | --- | --- | --- |
| FEED-01 | Does every action that changes something say so, once? | Use | inconsistent |
| FEED-02 | Is deleting always asked first, naming the thing and the consequence? | Use | blocks |
| FEED-03 | Does the confirm button name the action, in red only when it destroys? | Look | inconsistent |
| FEED-04 | Is `window.confirm`, `alert` or `prompt` nowhere? | Read | inconsistent |
| FEED-05 | Does a failure say what to do, with no code or stack trace? | Make it fail | blocks |
| FEED-06 | Are controls a person can't use left out, and refused by the server? | Sign in with fewer permissions | blocks |
| FEED-07 | Do slow parts show a skeleton or progress, not a blank? | Use, throttled | inconsistent |
| FEED-08 | Are notices in the standard box, amber for warnings? | Look | polish |
| FEED-09 | Does a dialog with typed text ask before Esc or a click outside throws it away? | Type, then press Esc | blocks |
| FEED-10 | Does the focus start in the first field of a dialog with fields, and on **Cancel** in a plain question? | Use | inconsistent |
| FEED-11 | Does a notice about a technical problem say what it means for customers, with the command behind **For developers**? | Look | inconsistent |

### Data shown

| Id | Question | How | Severity |
| --- | --- | --- | --- |
| DATA-01 | Are dates "19 Oct 2026", with a 24-hour time, in both languages? | Look | inconsistent |
| DATA-02 | Are missing values "—"? | Look | polish |
| DATA-03 | Are raw keys, ids, class names and JSON nowhere staff can see? | Look | inconsistent |
| DATA-04 | Are numbers grouped and money written with its currency? | Look | inconsistent |
| DATA-05 | Is long text cut only in tables, and complete on the record's page? | Look | polish |
| DATA-06 | Do links to other sites open a new tab and show it? | Use | polish |
| DATA-07 | Is technical data only in its **For developers** place, closed at first? | Look | inconsistent |
| DATA-08 | Is there no time zone after times, and one note when they aren't in the person's own? | Look | polish |
| DATA-09 | Do figures stand two per row on a phone, inside their cards? | Look, 390px | inconsistent |
| DATA-10 | Does every rise or fall have a sign or word, coloured by better or worse? | Look | inconsistent |
| DATA-11 | Does a usage bar have its numbers, amber near the limit and red only at it? | Look | inconsistent |

### Words

| Id | Question | How | Severity |
| --- | --- | --- | --- |
| TEXT-01 | Is every word translated, `aria-label`s, toasts and errors included? | Look in Indonesian for English | inconsistent |
| TEXT-02 | Is it sentence case everywhere? | Look | polish |
| TEXT-03 | Do buttons start with a verb, or "New …"? | Look | polish |
| TEXT-04 | Are the glossary's words used, in both languages? | Look | inconsistent |
| TEXT-05 | Does the Indonesian read naturally, with "Anda"? | Read aloud | inconsistent |
| TEXT-06 | Is no sentence built from separately translated pieces? | Read: `t(` next to `+` | inconsistent |
| TEXT-07 | Do longer Indonesian words still fit their buttons and columns? | Look, Indonesian, 390px | polish |

### Accessibility

| Id | Question | How | Severity |
| --- | --- | --- | --- |
| A11Y-01 | Can the whole task be done by keyboard alone? | Use | blocks |
| A11Y-02 | Is the focus always visible, and back in place after a dialog? | Use | blocks |
| A11Y-03 | Does every icon-only button have a name that says which thing? | Read: `size="icon"` without `aria-label` | blocks |
| A11Y-04 | Does all text have 4.5:1 contrast, light and dark? | Measure | inconsistent |
| A11Y-05 | Are buttons at least 32px? | Measure | inconsistent |
| A11Y-06 | Are errors and live results announced? | Read: `role="alert"`, `aria-live` | inconsistent |
| A11Y-07 | Is anything clickable a button or a link? | Read: `onClick` on `div`, `span`, `tr` | blocks |
| A11Y-08 | Is each error tied to its input? | Read: `aria-invalid`, `aria-describedby` | inconsistent |

### Full-screen tools

For editors and canvases outside the shell. The list and form questions don't apply to them; all others do.

| Id | Question | How | Severity |
| --- | --- | --- | --- |
| TOOL-01 | Is there one bar at the top, with Back, the name, the state and one primary button? | Look | inconsistent |
| TOOL-02 | Do bars, panels and dialogs follow dark mode and the brand colour, with only the drawing area light? | Look, dark | blocks |
| TOOL-03 | Are controls 40px in the bar and 32px in panels? | Measure | inconsistent |
| TOOL-04 | Can what is dragged also be done with a button or the keyboard? | Use | blocks |
| TOOL-05 | Can the last change be undone, with a button and Ctrl/Cmd+Z? | Use | inconsistent |
| TOOL-06 | Does it work, or say clearly what doesn't, under 1024px? | Look, 390px | inconsistent |

### Calendars and timelines

| Id | Question | How | Severity |
| --- | --- | --- | --- |
| CAL-01 | Does it open on today, with **Today** to come back, and the date in the address? | Use | inconsistent |
| CAL-02 | Is today marked, and does each colour have a word? | Look | inconsistent |
| CAL-03 | Is it a list on a phone, with the same actions? | Look, 390px | blocks |
| CAL-04 | Can days and bookings be reached and opened with the keyboard? | Use | blocks |

### Chats

| Id | Question | How | Severity |
| --- | --- | --- | --- |
| CHAT-01 | Can every chat be reached on a phone? | Use, 390px | blocks |
| CHAT-02 | Does a card that asks say what will happen, with the action's name on its button? | Look | inconsistent |
| CHAT-03 | Is Undo promised only where it exists? | Use | blocks |
| CHAT-04 | Is a failed message kept, with **Try again**? | Make it fail | blocks |
| CHAT-05 | Is an internal note marked in words as well as colour, in its input and button too? | Look | blocks |
| CHAT-06 | Is the text of a conversation at most `max-w-3xl` wide? | Look, 1400px | polish |

### CMS

| Id | Question | How | Severity |
| --- | --- | --- | --- |
| CMS-01 | Do entries' states use the CMS's words and colours? | Look | inconsistent |
| CMS-02 | Is content editing two columns, with fields left and facts right? | Look | inconsistent |
| CMS-03 | Do shared fields say where to edit them in other languages? | Open a translation | inconsistent |
| CMS-04 | Does it always say what visitors see now, when that differs from the form? | Save a draft | blocks |
| CMS-05 | Does a plugin's field input leave label, help and error to the CMS? | Look | inconsistent |

### Plugins

| Id | Question | How | Severity |
| --- | --- | --- | --- |
| PLUG-01 | Are all controls from the SDK, with no copies and no other UI library? | Read: imports, `package.json` | inconsistent |
| PLUG-02 | Does the CSS have the plugin's prefix, no base styles and no `!important`? | Read the built CSS | blocks |
| PLUG-03 | Is there one navigation group, with icons from the list? | Look for dots | inconsistent |
| PLUG-04 | Does every page and navigation item have a permission? | Read | blocks |
| PLUG-05 | Are the plugin's options in Settings? | Look | inconsistent |
| PLUG-06 | Does every record have its own address? | Use | inconsistent |
| PLUG-07 | Does `composer.json` require the panel version that has the components used? | Read, with section 12 | blocks |
| PLUG-08 | Are missing components handled as in section 12? | Read | inconsistent |
| PLUG-09 | Are an add-on's screens in the parent plugin's group, beside what they extend? | Look | inconsistent |
