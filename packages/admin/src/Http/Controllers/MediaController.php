<?php

declare(strict_types=1);

namespace Sunrice\Admin\Http\Controllers;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Sunrice\Admin\Actions\Media\DeleteMedia;
use Sunrice\Admin\Actions\Media\MoveMedia;
use Sunrice\Admin\Actions\Media\ReplaceMedia;
use Sunrice\Admin\Actions\Media\TrashMedia;
use Sunrice\Admin\Actions\Media\UpdateMedia;
use Sunrice\Admin\Actions\Media\UploadMedia;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Media\MediaConfig;
use Sunrice\Admin\Media\MediaFolder;
use Sunrice\Admin\Media\MediaUsages;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Support\Like;

/**
 * The Media page: browse, upload, edit, move, trash and restore. Each
 * action checks its "sunrice.media.*" permission.
 *
 * @internal
 */
final class MediaController
{
    public const PER_PAGE = 48;

    public function index(Request $request): Response
    {
        $user = $this->authorize($request, 'view');
        /** @var array<string, mixed> $query */
        $query = $request->validate([
            'folder' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:200'],
            'type' => ['nullable', Rule::in(Media::TYPES)],
            // The trash: ?status=trashed, as on every list.
            'status' => ['nullable', Rule::in(['trashed'])],
        ]);
        $search = is_string($query['search'] ?? null) ? trim($query['search']) : '';
        $type = is_string($query['type'] ?? null) ? $query['type'] : null;
        $trash = ($query['status'] ?? null) === 'trashed' && $user->can('sunrice.media.delete');

        // The folder tree is small: one query, the rest in memory.
        $folders = MediaFolder::query()->orderBy('name')->get(['id', 'parent_id', 'name']);
        $current = is_numeric($query['folder'] ?? null) ? $folders->firstWhere('id', (int) $query['folder']) : null;
        // Searching and the trash look through every folder.
        $everywhere = $search !== '' || $trash;

        $media = ($trash ? Media::onlyTrashed() : Media::query())
            ->when(! $everywhere, fn (Builder $q) => $q->where('folder_id', $current?->id))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->whereLike('title', '%'.Like::escape($search).'%')
                ->orWhereLike('filename', '%'.Like::escape($search).'%')))
            ->when($type !== null, fn (Builder $q) => Media::whereTypes($q, [(string) $type]))
            ->withCount('usages')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();
        $contentLocales = app(Panel::class)->getContentLocales();

        return Inertia::render('Media/Index', [
            'query' => ['folder' => $current?->id, 'search' => $search, 'type' => $type, 'trash' => $trash],
            'folder' => $current === null ? null : ['id' => $current->id, 'name' => $current->name],
            'path' => self::path($folders, $current),
            'folders' => $everywhere ? [] : $folders->where('parent_id', $current?->id)->map(fn (MediaFolder $f) => ['id' => $f->id, 'name' => $f->name])->values(),
            'tree' => self::tree($folders),
            'media' => [
                'data' => array_map(fn (Media $item) => self::describe($item), $media->items()),
                'total' => $media->total(),
                'from' => $media->firstItem(),
                'to' => $media->lastItem(),
                'currentPage' => $media->currentPage(),
                'lastPage' => $media->lastPage(),
                'prevUrl' => $media->previousPageUrl(),
                'nextUrl' => $media->nextPageUrl(),
            ],
            'can' => [
                'upload' => $user->can('sunrice.media.upload'),
                'update' => $user->can('sunrice.media.update'),
                'delete' => $user->can('sunrice.media.delete'),
            ],
            // The public disk's link (php artisan storage:link) is missing: files can't be shown.
            // The content's other languages, for alt text and captions in each (Panel::contentLocales()).
            'locales' => self::otherLocales($contentLocales),
            // The first of them, whose alt text and caption are the file's own (the language tabs' first).
            'mainLocale' => self::mainLocale($contentLocales),
            'storageLinkMissing' => $user->can('sunrice.media.upload') && MediaConfig::storageLinkMissing(),
            'upload' => [
                'maxKb' => MediaConfig::maxKilobytes(),
                'accept' => implode(',', array_map(fn (string $ext) => ".{$ext}", MediaConfig::allowedExtensions())),
            ],
        ]);
    }

    /**
     * For the media picker (JSON): the media with these `ids`, in that order;
     * or a page of a folder (or of a search everywhere), limited to `types`.
     */
    public function picker(Request $request): JsonResponse
    {
        $user = $this->authorize($request, 'view');
        /** @var array{ids?: list<int>, folder?: int|null, search?: string|null, types?: list<string>, page?: int} $input */
        $input = $request->validate([
            'ids' => ['nullable', 'array', 'max:100'],
            'ids.*' => ['integer'],
            'folder' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:200'],
            'types' => ['nullable', 'array'],
            'types.*' => [Rule::in(Media::TYPES)],
        ]);

        if (isset($input['ids'])) {
            $found = Media::query()->whereKey($input['ids'])->get()->keyBy('id');
            $items = [];
            foreach ($input['ids'] as $id) {
                $media = $found->get($id);
                if ($media instanceof Media) {
                    $items[] = self::describe($media);
                }
            }

            return response()->json(['items' => $items]);
        }

        $folders = MediaFolder::query()->orderBy('name')->get(['id', 'parent_id', 'name']);
        $current = isset($input['folder']) ? $folders->firstWhere('id', (int) $input['folder']) : null;
        $search = trim($input['search'] ?? '');
        $page = Media::query()
            ->when($search === '', fn (Builder $q) => $q->where('folder_id', $current?->id))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->whereLike('title', '%'.Like::escape($search).'%')
                ->orWhereLike('filename', '%'.Like::escape($search).'%')))
            ->tap(fn (Builder $q) => Media::whereTypes($q, $input['types'] ?? []))
            ->orderByDesc('id')
            ->paginate(30);

        return response()->json([
            'folder' => $current === null ? null : ['id' => $current->id, 'name' => $current->name],
            'path' => self::path($folders, $current),
            'folders' => $search !== '' ? [] : $folders->where('parent_id', $current?->id)->map(fn (MediaFolder $f) => ['id' => $f->id, 'name' => $f->name])->values(),
            'items' => array_map(fn (Media $media) => self::describe($media), $page->items()),
            'nextPage' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
            'canUpload' => $user->can('sunrice.media.upload'),
            'upload' => ['maxKb' => MediaConfig::maxKilobytes(), 'accept' => implode(',', array_map(fn (string $ext) => ".{$ext}", MediaConfig::allowedExtensions()))],
        ]);
    }

    public function store(Request $request, UploadMedia $upload): RedirectResponse|JsonResponse
    {
        $user = $this->authorize($request, 'upload');
        /** @var array{title?: string|null, alt?: string|null} $details */
        $details = $request->validate([
            'file' => ['required', 'file'],
            'folder_id' => ['nullable', 'integer', Rule::exists(MediaFolder::class, 'id')],
            // Optional, sent with the file: a title other than the file's name, and alternative text.
            'title' => ['nullable', 'string', 'max:250'],
            'alt' => ['nullable', 'string', 'max:250'],
        ]);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);
        $folder = $request->integer('folder_id') ?: null;
        $title = trim($details['title'] ?? '');
        $alt = trim($details['alt'] ?? '');

        $media = $upload->handle($file, [
            'folder_id' => $folder,
            'title' => $title === '' ? null : $title,
            'alt' => $alt === '' ? null : $alt,
            'uploaded_by' => self::userId($request),
        ]);

        // The media picker uploads with fetch() and wants the new media back.
        if ($request->expectsJson() && ! $request->hasHeader('X-Inertia')) {
            return response()->json(self::describe($media), 201);
        }

        // No message: the page shows each upload's progress and result.
        return back();
    }

    public function update(Request $request, int $media, UpdateMedia $update): RedirectResponse
    {
        $this->authorize($request, 'update');
        /** @var array{title?: string|null, alt?: string|null, caption?: string|null, translations?: array<string, array{alt?: string|null, caption?: string|null}>} $details */
        $details = $request->validate([
            'title' => ['nullable', 'string', 'max:250'],
            'alt' => ['nullable', 'string', 'max:250'],
            'caption' => ['nullable', 'string', 'max:2000'],
            // In the content's other languages (Panel::contentLocales()).
            'translations' => ['sometimes', 'array'],
            'translations.*' => ['array:alt,caption'],
            'translations.*.alt' => ['nullable', 'string', 'max:250'],
            'translations.*.caption' => ['nullable', 'string', 'max:2000'],
        ]);
        $update->handle(Media::query()->findOrFail($media), $details);

        return back()->with('success', 'Saved.');
    }

    public function replace(Request $request, int $media, ReplaceMedia $replace): RedirectResponse
    {
        $this->authorize($request, 'update');
        $request->validate(['file' => ['required', 'file']]);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);
        $replace->handle(Media::query()->findOrFail($media), $file);

        return back()->with('success', 'File replaced.');
    }

    public function destroy(Request $request, int $media): RedirectResponse
    {
        $this->authorize($request, 'delete');
        app(TrashMedia::class)->handle(Media::query()->findOrFail($media));

        return back()->with('success', 'Moved to the trash.');
    }

    public function restore(Request $request, int $media): RedirectResponse
    {
        $this->authorize($request, 'delete');
        app(TrashMedia::class)->restore(Media::onlyTrashed()->findOrFail($media));

        return back()->with('success', 'Restored.');
    }

    public function forceDelete(Request $request, int $media, DeleteMedia $delete): RedirectResponse
    {
        $this->authorize($request, 'delete');
        $delete->handle(Media::onlyTrashed()->findOrFail($media), $request->boolean('force'));

        return back()->with('success', 'Permanently deleted.');
    }

    /** Where a file is used (MediaUsages), for its details. */
    public function usages(Request $request, int $media, MediaUsages $usages): JsonResponse
    {
        $user = $this->authorize($request, 'view');
        $record = ($user->can('sunrice.media.delete') ? Media::withTrashed() : Media::query())->findOrFail($media);

        return response()->json(['usages' => $usages->of($record)]);
    }

    /** Move, trash, restore or delete several at once. */
    public function bulk(Request $request, MoveMedia $move, DeleteMedia $delete): RedirectResponse
    {
        /** @var array{ids: list<int>} $input */
        $input = $request->validate([
            'action' => ['required', Rule::in(['move', 'trash', 'restore', 'delete'])],
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer'],
            'folder_id' => ['nullable', 'integer', Rule::exists(MediaFolder::class, 'id')],
        ]);
        $action = $request->string('action')->toString();
        $user = $this->authorize($request, $action === 'move' ? 'update' : 'delete');
        $ids = $input['ids'];

        $count = match ($action) {
            'move' => $move->handle(($user->can('sunrice.media.delete') ? Media::withTrashed() : Media::query())->whereKey($ids)->get(), MediaFolder::query()->find($request->integer('folder_id') ?: null)),
            'trash' => Media::query()->whereKey($ids)->get()->each(fn (Media $m) => app(TrashMedia::class)->handle($m))->count(),
            'restore' => Media::onlyTrashed()->whereKey($ids)->get()->each(fn (Media $m) => app(TrashMedia::class)->restore($m))->count(),
            // Files in use stay, unless the person confirmed ("force").
            default => DB::transaction(fn () => Media::onlyTrashed()->whereKey($ids)
                ->when(! $request->boolean('force'), fn ($query) => $query->whereDoesntHave('usages'))
                ->get()->each(fn (Media $m) => $delete->handle($m, true))->count()),
        };
        $kept = $action === 'delete' ? Media::onlyTrashed()->whereKey($ids)->count() : 0;
        $done = $count === 1
            ? ['move' => __('1 file moved.'), 'trash' => __('1 file moved to the trash.'), 'restore' => __('1 file restored.'), 'delete' => __('1 file permanently deleted.')][$action]
            : ['move' => __(':count files moved.', ['count' => $count]), 'trash' => __(':count files moved to the trash.', ['count' => $count]),
                'restore' => __(':count files restored.', ['count' => $count]), 'delete' => __(':count files permanently deleted.', ['count' => $count])][$action];
        $keptNote = match (true) {
            $kept === 0 => '',
            $kept === 1 => ' '.__('1 in use was kept: open it to see where, and delete it from there.'),
            default => ' '.__(':count in use were kept: open each to see where, and delete it from there.', ['count' => $kept]),
        };

        return back()->with('success', $done.$keptNote);
    }

    /**
     * The content's main language (Panel::contentLocales()'s first), or
     * null without content languages.
     *
     * @param  array<string, string>  $locales
     * @return array{code: string, name: string}|null
     */
    private static function mainLocale(array $locales): ?array
    {
        $code = array_key_first($locales);

        return $code === null ? null : ['code' => (string) $code, 'name' => $locales[$code]];
    }

    /**
     * @param  array<string, string>  $locales  the content's languages
     * @return list<array{code: string, name: string}> those besides the first
     */
    private static function otherLocales(array $locales): array
    {
        $others = array_slice($locales, 1, null, true);

        return array_map(fn (string $code, string $name): array => ['code' => $code, 'name' => $name], array_keys($others), array_values($others));
    }

    /**
     * A file for the page and the picker. One in the trash has no URL or
     * thumbnail (its files are off the public disk: the page shows a
     * placeholder), and says what permanently deleting it does.
     *
     * @return array<string, mixed>
     */
    public static function describe(Media $media): array
    {
        $trashed = $media->deleted_at !== null;

        return [
            'id' => $media->id,
            'title' => $media->title,
            'filename' => $media->filename,
            'alt' => $media->alt,
            'caption' => $media->caption,
            'translations' => (object) ($media->translations ?? []),
            'mimeType' => $media->mime_type,
            'size' => $media->size,
            'width' => $media->width,
            'height' => $media->height,
            'folderId' => $media->folder_id,
            'url' => $trashed ? null : $media->url(),
            'thumbnail' => ! $trashed && $media->isImage() ? $media->thumbnail() : null,
            'createdAt' => $media->created_at?->toIso8601String(),
            'trashed' => $trashed,
            // With withCount('usages'): how many places use it.
            'usages' => $media->getAttribute('usages_count'),
            'deleteWarning' => $trashed ? self::deleteWarning($media) : null,
        ];
    }

    /**
     * What permanently deleting a file in the trash does: broken links
     * only when something uses it (MediaUsages).
     */
    public static function deleteWarning(Media $media): string
    {
        $count = $media->getAttribute('usages_count');
        $used = is_numeric($count) ? (int) $count > 0 : $media->usages()->exists();

        return $used
            ? __('Pages using it will show a broken link.')
            : __('Nothing uses it. This can\'t be undone.');
    }

    /**
     * The folders from the top down to `$current`.
     *
     * @param  Collection<int, MediaFolder>  $folders
     * @return list<array{id: int, name: string}>
     */
    private static function path(Collection $folders, ?MediaFolder $current): array
    {
        $path = [];
        $seen = [];
        while ($current !== null && ! isset($seen[$current->id])) {
            $seen[$current->id] = true;
            array_unshift($path, ['id' => $current->id, 'name' => $current->name]);
            $current = $current->parent_id === null ? null : $folders->firstWhere('id', $current->parent_id);
        }

        return $path;
    }

    /**
     * Every folder in tree order with its depth, for "move to".
     *
     * @param  Collection<int, MediaFolder>  $folders
     * @return list<array{id: int, name: string, depth: int}>
     */
    private static function tree(Collection $folders): array
    {
        $children = [];
        foreach ($folders as $folder) {
            $children[$folder->parent_id ?? 0][] = $folder;
        }

        $tree = [];
        self::appendTree($tree, $children, 0, 0);

        return $tree;
    }

    /**
     * @param  list<array{id: int, name: string, depth: int}>  $tree
     * @param  array<int, list<MediaFolder>>  $children
     */
    private static function appendTree(array &$tree, array $children, int $parent, int $depth): void
    {
        if ($depth > 20) {
            return;
        }
        foreach ($children[$parent] ?? [] as $folder) {
            $tree[] = ['id' => $folder->id, 'name' => $folder->name, 'depth' => $depth];
            self::appendTree($tree, $children, $folder->id, $depth + 1);
        }
    }

    private static function userId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_scalar($id) ? (string) $id : null;
    }

    private function authorize(Request $request, string $ability): Authorizable
    {
        $user = $request->user();
        abort_unless($user instanceof Authorizable && $user->can("sunrice.media.{$ability}"), 403);

        return $user;
    }
}
