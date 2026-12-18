# Media

The panel has one media library, shared by your app and every plugin: files on a Laravel disk, a `Sunrice\Admin\Media\Media` record for each, in folders (`MediaFolder`), with smaller copies of images.

## The Media page

**Media** in the sidebar: folders, a grid of files (thumbnails for images), search across every folder, a filter by type, and the trash. Drop files anywhere on the page (or use Upload) to add them to the folder you're in; each file uploads on its own, with its progress and any error. Click a file for its preview and details: title, alternative text, caption (and both in each of the content's other languages, when a plugin gives them: see below), copy its link, or replace its file (the link stays the same). The path above the files (All media › Photos › …) shows where you are. Drag files onto a folder, or onto a step of the path, to move them there (dragging a selected file moves every selected one), or select them and use **Move**; select files to put them in the trash too; in the trash, restore them or delete them permanently. Deleting a folder moves what's in it up a level, so nothing is lost; a folder whose name is taken there gets a number ("Photos (2)").

| Permission | Allows |
| --- | --- |
| `sunrice.media.view` | Seeing the library |
| `sunrice.media.upload` | Uploading |
| `sunrice.media.update` | Editing details, replacing files, folders and moving |
| `sunrice.media.delete` | The trash: moving to it, restoring, permanently deleting |

### The trash

**Move to trash** takes a file offline: its original and all its sizes move off the media disk to a private disk (`media.trash_disk`, the `local` disk by default, in `storage/app/private`) under `<trash_directory>-records/<media id>/`. Records on different disks can have the same relative path without overwriting each other. The live links answer 404 at once (an annual report uploaded by mistake is gone from `/storage/media/…`, while it can still be restored). **Restore** moves them back to the same paths, so links work again; **Permanently delete** deletes them from wherever they are, the trash or the media disk. A move copies every file first and deletes the originals only once all copies are there. If one can't be moved, the page reports the failure (`MediaFilesNotMoved` from code). In the trash a file shows a placeholder instead of its preview and has no link to copy. Image sizes still being made on the queue for a file moved to the trash meanwhile are deleted again, not left on the public disk.

Older trash remains under `media.trash_directory` (`sunrice-media-trash/` by default). Keep the legacy, per-record, and recovery prefixes private and give the app access to all three if the trash disk limits access by prefix. Sunrice refuses to restore or purge a legacy entry when another record claims any of its paths or when a partial per-record directory also exists. Keep the private copies and verify ownership against a file inventory or backup before resolving it. Before downgrading to a version that reads only legacy keys, restore the new-format trash with the current version, or migrate the verified objects to unambiguous legacy paths while media writes are paused.

Moving to trash requires an original on the record's configured disk. A missing disk name or original stops the move, and restore requires its original disk binding. A blank trash disk setting uses `local`. Do not name either disk `0`, because Laravel treats it as the application's default disk. If an alias has been rebound, a different object at the same key also passes the existence check. Verify its bytes against a trusted inventory or backup before retrying.

Moves verify the SHA-256 digest of each copied file before removing it from the source disk. If a move to trash fails and a file cannot be put back, Sunrice keeps its private copy and logs its key as `recovery_path`. Copy the verified bytes back to the media disk before retrying. A retry refuses to overwrite a destination containing different bytes.

If restore fails, Sunrice removes a verified live copy when the expected bytes are safe on the private disk. It also removes a truncated restore write after verifying that its bytes are the beginning of the private original. If the original trash key cannot be recovered, it tries a new key under `<trash_directory>-recovery/<media id>/` on the private disk. The log gives both the `recovery_path` and the intended `trash_path`. Copy the verified bytes to `trash_path`, retry the restore, then remove the extra recovery object. If private storage cannot accept a verified copy, Sunrice keeps the last live copy and logs its key. Restrict access to that key, including through any CDN, then copy and verify the bytes on the private trash disk before removing the live object or retrying.

A database rollback after a trash or restore moves the files back to their prior paths, including older trash paths, while the record still owns those files. Keep `<trash_directory>/restore-transactions/` private and writable. Restore uses it for verified rollback copies that can survive a later replacement inside the same transaction. If the private write-back and alternate write both fail, Sunrice can use the verified transaction snapshot to remove the matching live copy. The log gives its `recovery_path` and intended `trash_path`. Restore the snapshot to that trash key before retrying. A live object with different bytes is retained and blocks the retry until its ownership is resolved.

When the media disk is a local disk served through a link in `filesystems.links` that doesn't exist (`php artisan storage:link` wasn't run), the page tells those who may upload, since files' links lead nowhere until it is.

Turn the page off with `$panel->mediaLibrary(false)`; the library still works from code.

New uploads, replacements and original restores record a JPEG's displayed width and height when its EXIF orientation swaps the axes. The original file keeps its exact bytes. GD also applies the JPEG orientation when making image sizes or optimizing an image, even if the native EXIF reader is unavailable. To rebuild older derivatives on a GD host, run `php artisan sunrice:media-sizes --id=<media id>`. Use `sunrice:media-sizes --measure` to update the stored dimensions of older originals.

## Where files are used

A file's details list where it's **used by** (with links), as the plugins using it report it: the CMS reports entries and global sets, and the panel reports what a settings section's media pickers hold whenever it's saved, changed or not (Branding's logo, browser icon and sign-in image; Settings → Site's share image and logo; your own sections' pickers; `php artisan migrate` recorded those of sections saved before). Moving a file in use to the trash asks first; deleting it permanently asks too (and warns that pages using it will show a broken link; a file nothing uses just says so), and selecting several to delete keeps those in use (open each to see where). `DeleteMedia::handle($media, force: true)` deletes one anyway.

Report your own items' files when they're saved, and forget them when they're deleted (a type starting with your plugin's id, its id, the files, a label and a link):

```php
use Sunrice\Admin\Media\MediaUsages;

app(MediaUsages::class)->sync('shop.product', (string) $product->id, [$product->image_id, ...$product->gallery], "Product: {$product->name}", route('sunrice.admin.shop.products.edit', $product));
app(MediaUsages::class)->forget('shop.product', (string) $product->id);
app(MediaUsages::class)->of($media); // [['type' => …, 'label' => …, 'url' => …], …]
```

## Optional WebP sizes

Set `media.webp.enabled` to true in `sunrice-admin.php` to generate additional WebP copies of still JPEG and PNG sizes. Set `media.webp.quality` from 1 to 100 (default 82). Deploy and run the migration before enabling the setting or restarting image workers. Existing native images and URLs are kept. GIF, animated PNG and sources already in WebP are excluded from automatic conversion. When the active GD or Imagick driver cannot encode WebP, Sunrice still generates native sizes. Intervention Image 3.7 or newer in the 3.x series is required for native encoding and EXIF correction.

Run `php artisan sunrice:media-sizes` to generate copies for existing images. Templates can use `$media->webpSrcset()` in a `<source type="image/webp">` inside a picture with the normal image as fallback. Responsive CMS rich text uses that source when available. Sites that style images as direct children of a figure should also match `figure > picture > img` when enabling this option. Turning the setting off stops WebP delivery immediately. Regenerate the images to remove former copies before rolling back the migration.

## Optimizing images

`php artisan sunrice:optimize-images` scales down images larger than `optimize.max_width` × `max_height` (2560) and compresses JPEG, WebP and AVIF at `quality` (82), in place: files keep their paths, so links don't change; the version goes up (browsers fetch them again) and their sizes are made again. GIFs (animations) and SVGs are left alone, and an image that already fits is only written when it gets smaller.

```bash
php artisan sunrice:optimize-images                      # the config's defaults
php artisan sunrice:optimize-images --max-width=1920 --quality=75 --id=12
php artisan sunrice:optimize-images --dry-run            # report only
php artisan sunrice:optimize-images --restore            # put the originals back
```

The first original of each image is kept on `optimize.backup_disk` (the private `local` disk, so it's not reachable by URL) under `backup_directory`; later runs never overwrite it, `--restore` puts it back, and replacing or deleting the file deletes it. `--no-backup` (or `backup => false`) keeps no originals. In code: `OptimizeImage` and `RestoreOriginalImage`.

Optimization verifies a new backup before changing the live image, and verifies the optimized bytes before saving its dimensions and version. If you replace and then optimize a file in the same transaction, the backup contains the replacement's bytes. Optimization uses the private trash disk for a temporary recovery copy, including with `--no-backup`. A failed optimization or database rollback restores the previous bytes. If that recovery write also fails, the verified copy stays available at the path recorded in the application log.

An interrupted optimization can be retried with `php artisan sunrice:optimize-images --id=<media id>`. Before writing the live file, Sunrice stores a verified recovery copy and a checksum record under `<trash_directory>/optimization-intents/<media id>/` on the private trash disk. Keep this prefix private and writable even when `--no-backup` is set. A retry reconciles a verified interrupted write or queues sizes for a committed write. Sunrice clears the files owned by that recovery when it finishes. If the live bytes or disk binding cannot be verified, it stops and preserves the recovery copy. Older unlinked recovery files need an inventory or backup to establish ownership before removal.

Restoring verifies the bytes on the media disk and keeps the original backup until the database commits. When the optimized file exists, the private trash disk holds a temporary copy so a failed restore or database rollback can put its bytes back. When a restore recreates a missing file, rollback removes the new copy. If the media disk also rejects a recovery write, both private copies remain available and the application log records the recovery path.

## Events

Uploading, changing, replacing, trashing and deleting a file fire `MediaUploaded`, `MediaUpdated`, `MediaDeleting` (which can refuse) and `MediaDeleted`, from the actions, so the Media page, AI agents and your code fire them alike. See [Events and hooks](events.md).

## Picking media in forms

`MediaPicker` lets people choose files from the library, or upload new ones, in [resource](resources.md) and [settings](settings.md) forms:

```php
use Sunrice\Admin\Resources\Forms\MediaPicker;

MediaPicker::make('image_id')->images();                   // stores a media id (or null)
MediaPicker::make('gallery')->images()->multiple(8);       // stores a list of ids, in order
MediaPicker::make('brochure')->types(['document']);
```

- One file stores its id; `->multiple()` stores a list (cast the attribute to `array`, or use an `array` settings property). `->multiple(8)` allows at most 8.
- `->images()` or `->types([...])` (image, video, audio, document) limit what can be chosen. The server accepts only existing media of those types, never something in the trash.
- Choosing needs `sunrice.media.view`; uploading from the picker needs `sunrice.media.upload`.

Read it back with the model: `Media::find($product->image_id)?->url('medium')`.

## Uploading from code

The page and the picker post each file to `POST /admin/media` (`file`, an optional `folder_id`, and optionally a `title` and `alt` to set with the file; empty ones mean the file's name and no alternative text). In PHP:

```php
use Sunrice\Admin\Actions\Media\{UploadMedia, ReplaceMedia, TrashMedia, DeleteMedia, MoveMedia, UpdateMedia, SaveMediaFolder, DeleteMediaFolder};

$media = app(UploadMedia::class)->handle($request->file('photo'), ['folder_id' => $folder->id, 'alt' => 'The shop front']);

$media->url();               // the original
$media->url('thumbnail');    // a size (the original when it has none)
$media->thumbnail();         // the "thumbnail" size, else the smallest size it has, else the original
$media->srcset();            // "…-medium.jpg?v=1 800w, …-large.jpg?v=1 1600w, ….jpg?v=1 2400w"
$media->srcset('thumbnail', 'medium');   // only these sizes (and the original)

app(ReplaceMedia::class)->handle($media, $newFile);   // same path for the same extension, new version
app(TrashMedia::class)->handle($media);                // to the trash: its files go off the public disk ($media->delete() too, not a query's ->delete())
app(TrashMedia::class)->restore($media);               // back, files and all
app(DeleteMedia::class)->handle($media);               // gone, with its files, wherever they are

app(UpdateMedia::class)->handle($media, ['alt' => 'The shop front', 'caption' => null]);
app(UpdateMedia::class)->handle($media, ['translations' => ['id' => ['alt' => 'Bagian depan toko']]]);
$folder = app(SaveMediaFolder::class)->handle('Products');          // or (name, parent), or rename: (name, folder: $folder)
app(MoveMedia::class)->handle([$media], $folder);                    // null: the top level
app(DeleteMediaFolder::class)->handle($folder);                      // its contents move up
```

URLs include `v=<version>` so browsers fetch a replacement. Generated sizes also include the committed `size_revision` so regeneration invalidates their browser cache without changing the stored paths or the original URL. A CDN serving these files must include both query parameters in its cache key.

`UploadMedia` verifies the file on the configured disk before saving the record. When a caller wraps an upload in a database transaction, image sizes start after commit and a rollback removes the uploaded file.

`ReplaceMedia` verifies the new bytes before updating the record and keeps the old sizes and optimization backup until the database commits. Replacing in place uses a writable private trash disk for a temporary recovery copy when the previous file exists. A missing file can be replaced at the same path, and rolling back that repair removes the new file. If a replacement rolls back and the media disk still prevents writing, its recovery copy remains on the trash disk. The application log records its recovery path and the original disk and path.

Cropped sizes keep their configured aspect ratio. When the original is smaller than the configured crop box, the generated size uses a smaller box without enlarging the pixels. Regenerate older sizes to replace upscaled crops.

`srcset()` gives an `<img srcset>` value from the stored width of each measured size and the original. Without names it uses proportional sizes. Equal-width candidates are listed once, and files that cannot have sizes give `''`. For measured records, editing `image_sizes` affects widths only after the stored files change. Older rows with null measurements continue to use their previous estimates from the configured sizes and recorded original dimensions. These estimates may be inaccurate if those settings changed or the original dimensions were recorded before EXIF handling.

`php artisan sunrice:media-sizes --measure --id=12` records the actual dimensions of the original and its existing variants, including the displayed dimensions of EXIF JPEGs. It keeps file bytes, names, URLs and known crop flags for matching paths. Remove `--id` to measure all active images. The command reports unreadable files and keeps existing measurements when any file in that record cannot be measured. To change the generated sizes, run `sunrice:media-sizes` without `--measure`.

Pause image workers during deployment, install the update and run `php artisan migrate` before resuming them. The migration adds a nullable column without rewriting existing images. Run `--measure` after migration to replace legacy estimates, starting with sites that changed their size configuration or have older oriented JPEGs. To roll back, pause workers again, revert the application code and roll back the migration before restarting workers. This removes the measurements and keeps the image files.

```blade
<img src="{{ $media->url('medium') }}" srcset="{{ $media->srcset() }}" sizes="(min-width: 50rem) 50rem, 100vw" alt="{{ $media->altIn() }}">
```

**As data for a script** (a gallery, a lightbox) or a JSON route: `$media->toData()` (`@api`) gives a plain array with the same URLs as `url()` and `srcset()`, and the alt text and caption in a language (`toData('id')`; default: the app's, as `altIn()`):

```json
{"id": 12, "url": "/storage/media/2026/10/ab12-shop.jpg?v=1", "alt": "The shop front", "title": "Shop", "caption": null,
 "mime": "image/jpeg", "type": "image", "width": 2400, "height": 1200,
 "sizes": {"thumbnail": {"url": "…-thumbnail.jpg?v=1", "width": 300, "height": 300}, "medium": {"url": "…-medium.jpg?v=1", "width": 800, "height": 400}},
 "srcset": "…-medium.jpg?v=1 800w, …-large.jpg?v=1 1600w, ….jpg?v=1 2400w"}
```

`type` is image, video, audio or document (as `->types()` counts them); `width` and `height` are an image's (null for other files and for images whose size isn't known); `sizes` are the sizes it has (a queued image has none until its job ran), each one's width and height worked out as for `srcset()` (null when unknown). A file in the trash has `url: null`, no sizes and an empty `srcset`, since its files are offline. Only these keys: never its disk, path, who uploaded it or its other languages' text. `toArray()` and `toJson()` are Eloquent's own, with all of those; don't print them on a page. The CMS gives its entries' media fields this way ([Data for JavaScript](../../cms/docs/site.md#data-for-javascript)).

**Alternative text and captions per language.** A plugin with content in several languages (the CMS) gives the panel its languages, main first: `$panel->contentLocales(fn (): array => ['en' => 'English', 'id' => 'Indonesian'])` (`@api`; `getContentLocales()` reads them). Each file then takes its alt text and caption in the others (`Media::$translations`, `{"id": {"alt": "…", "caption": "…"}}`), a language tab each in its details (the first, the main language's, holds the file's own). `$media->altIn($locale)` and `captionIn($locale)` give them in a language (default: the app's locale, which the CMS sets to the page's), else the file's own: write `alt="{{ $media->altIn() }}"` in templates.

## Settings

In `config/sunrice-admin.php` under `media`:

| Key | Default | |
| --- | --- | --- |
| `disk` / `directory` | `public` / `media` | Where files go: `{directory}/{Y}/{m}/{random}-{name}.{ext}`. The `public` disk needs `php artisan storage:link`. |
| `trash_disk` / `trash_directory` | `local` / `sunrice-media-trash` | Private disk and base directory for legacy trash and the new per-record storage (see [The trash](#the-trash)). |
| `trusted_origins` | `[]` | Additional HTTP(S) origins allowed by the admin and CMS site content security policies for images, video and audio. Use exact origins such as `https://media.example.com`. |
| `max_upload_kb` | `20480` | The largest upload; PHP's `upload_max_filesize` and `post_max_size` cap it too. |
| `allowed_extensions` | images, documents, audio, video, fonts | What may be uploaded. |
| `image_sizes` | `thumbnail` 300×300 crop, `medium` 800 wide, `large` 1600 wide | `name => [width, height, 'crop' or 'fit']`. `fit` scales down only; `null` leaves a side free. |
| `queue` | `null` | Make sizes on the queue instead of during the upload: `true`, `false`, or `null` to queue them whenever the default queue connection isn't `sync` (or `null`). A queued image keeps only its original until the job ran: `url('thumbnail')` and the library's thumbnails show the original meanwhile. An upload inside a database transaction queues its job once that commits. |
| `max_pixels` | 40 million | Larger images keep only their original (decoding them could run out of memory). |
| `optimize` | 2560 × 2560, quality 82, backups on `local` | Defaults of `sunrice:optimize-images` (see above). |

After changing `image_sizes`, run `php artisan sunrice:media-sizes` (or `--id=12 --id=15` for some): it makes the new sizes and deletes ones that are gone. Sizes need PHP's GD or Imagick extension (Imagick is used when present); without one, or for a file it can't read, media keeps only its original.

Changing the upload disk leaves existing records on their original disks. If those files use a different public host, keep its origin in `sunrice-admin.media.trusted_origins` so previews still load after the switch. The current upload disk's public origin is included automatically. These sources allow the browser to request media that the configured host already serves.

Image size generation verifies stored bytes before publishing the new sizes. A storage failure rolls back that generation, leaving the original and previously generated sizes available. Queued jobs make up to three attempts when storage cannot supply the original or write a size. Synchronous uploads keep their original if generation fails. Manual regeneration reports these failures and exits with a failure status after trying the remaining images.

When upgrading to the version that adds `sunrice_media.size_revision`, pause the media queue workers, deploy the updated code, run `php artisan migrate`, then restart the workers with the new code. The migration leaves existing revisions empty and keeps existing rows, sizes and URLs. Each successful size generation sets its own revision. To roll back, pause the workers, restore the previous code and roll back the revision migration before restarting the previous workers. Dropping the revision column leaves the files and size paths in place.

## What's refused

Media is served from your app's own domain, so a file that runs code there could act as the people signed in to it. Every upload is checked:

- the extension must be allowed, and scripts, executables and web pages (`.php`, `.html`, `.js`, `.svgz`, `.xml` …) are refused whatever the list says;
- the content is checked too: a web page or script named `notes.txt` is refused; a file named as an image (`.jpg`, `.png`, `.gif`, `.webp`, `.avif`, `.bmp`) must be a readable image ("This isn't a valid image"), and one with PHP code in it (an image followed by `<?php …`, by the short echo tag `<?= … ?>` (whatever bytes its comments or strings hold; the code is read with PHP's tokenizer, so those bytes in a photo's data don't count), or, where `short_open_tag` is on, by `<? …`) is refused and logged. Other code can check files the same way with `Sunrice\Admin\Media\FileContent` (`@api`): `matchesExtension($file)`, `containsPhp($file)`;
- SVGs are checked against an allowlist of static SVG elements, attributes and CSS: no scripts, event handlers, `javascript:` links, embedded documents, entities, external images, fonts or stylesheets. They're refused rather than cleaned, so nothing is changed silently. What design tools export passes: Illustrator's, Inkscape's, Sketch's and Affinity's editor data (in namespaces browsers ignore), `data-*` attributes, embedded PNG, JPEG, GIF and WebP images, `@media` and `@keyframes` rules and SMIL animations of shapes and transforms. An SVG with active content is refused as dangerous and recorded as a security event (`upload blocked`); one that only uses something the allowlist can't vouch for, such as an external image, is refused with a plain validation message and no event;
- files over the size limit are refused with a clear message.

Stored names are new and random, never the uploader's.

### Headers at the web server

The `allowed_extensions` list includes files that aren't images, such as `json`, `txt`, `csv` and `zip`, and a file's content is checked only as far as its type can be: an image can carry text a browser might read as something else if it guessed, and an SVG opened by itself (not in an `<img>`) is a document on your domain. The public disk is served by your web server, not by PHP, so the panel can't add headers to it: set these there for the media directory (`storage/media` with the defaults):

- `X-Content-Type-Options: nosniff` on everything, so browsers use the declared type and never guess;
- for `.svg`, `Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:` and `Content-Disposition: inline`, so an SVG opened by itself can't run a script or load anything, even if one got past the upload check;
- `Content-Disposition: attachment` for everything but images (and video and audio, if you embed them), so documents and archives are downloaded rather than opened on your domain.

**nginx** (in the `server` block; `add_header` in a nested `location` replaces the outer ones, hence the repeats):

```nginx
location ^~ /storage/media/ {
    add_header X-Content-Type-Options "nosniff" always;

    location ~* \.svg$ {
        add_header X-Content-Type-Options "nosniff" always;
        add_header Content-Security-Policy "default-src 'none'; style-src 'unsafe-inline'; img-src data:" always;
        add_header Content-Disposition "inline" always;
    }
    location ~* \.(json|txt|csv|zip|pdf|docx?|xlsx?|pptx?|odt|ods|odp|rtf)$ {
        add_header X-Content-Type-Options "nosniff" always;
        add_header Content-Disposition "attachment" always;
    }
}
```

**Apache**: `php artisan sunrice:install` writes this as `.htaccess` in the media directory when the media disk is a local one and the file isn't there yet (it's never overwritten, so change it as you like; other web servers ignore it). It needs `mod_headers` and `AllowOverride FileInfo`, as Laravel's own `public/.htaccess` does. In a virtual host instead, put it in `<Directory "/path/to/app/storage/app/public/media">`:

```apache
<IfModule mod_headers.c>
    Header always set X-Content-Type-Options "nosniff"
    <FilesMatch "(?i)\.svg$">
        Header always set Content-Security-Policy "default-src 'none'; style-src 'unsafe-inline'; img-src data:"
        Header always set Content-Disposition "inline"
    </FilesMatch>
    <FilesMatch "(?i)\.(json|txt|csv|zip|pdf|docx?|xlsx?|pptx?|odt|ods|odp|rtf)$">
        Header always set Content-Disposition "attachment"
    </FilesMatch>
</IfModule>
```

Check with `curl -I https://your-app.example/storage/media/…/logo.svg`. **Stronger still:** serve media from an origin of its own (`media.your-app.example`, a CDN, or an S3 bucket's domain: set the disk's `url`), so a file there can never act on your app's domain, whatever its headers. The panel serves no media through PHP; the Help pages' images it does serve are PNG, JPEG, GIF, WebP or AVIF only, with `nosniff`.

If a worker stops while writing new sizes, the private trash disk keeps a small ownership record under `variant-intents`. Regeneration, replacement and trash reconcile it under the media lock. If an object has changed independently, or the storage binding has changed, the operation reports the mismatch and retains the intent. Verify the applicable disk, recorded path and SHA-256 before moving the file or retiring that record. Uploads and unpublished sizes created before these records existed require manual inventory. When regenerating a published size, Sunrice records its verified prior bytes under `variant-overwrites`. A retry restores the previous bytes if the publishing transaction rolled back, then regenerates the sizes. If the transaction committed, recovery clears the private copies without rewriting the published files. If a live object or snapshot no longer matches its recorded checksum, recovery retains the evidence for manual inspection.
