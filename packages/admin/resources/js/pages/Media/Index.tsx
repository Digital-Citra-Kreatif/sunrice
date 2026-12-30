import * as React from 'react';
import { Head, Link, router } from '@inertiajs/react';
import {
    ChevronLeft, ChevronRight, CircleAlert, Folder, FolderOpen, FolderPlus, Images, LoaderCircle, MoreHorizontal, RotateCcw, Trash2, Upload as UploadIcon, X,
} from 'lucide-react';
import { useBreadcrumbs } from '@/components/app/breadcrumbs';
import { PageHeader } from '@/components/app/page-header';
import { InputError } from '@/components/app/input-error';
import { SearchInput } from '@/components/app/search-input';
import { formatBytes } from '@/components/media/format';
import { FileIcon, MediaDetails } from '@/components/media/media-details';
import type { FolderInfo, MediaItem, MediaQuery, TreeFolder } from '@/components/media/types';
import { useUploads } from '@/components/media/use-uploads';
import { useConfirm } from '@/components/resources/confirm';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { adminUrl } from '@/lib/admin-url';
import { t } from '@/lib/i18n';
import { MEDIA_DRAG, parseDraggedIds } from '@/lib/media-drag';
import { cn } from '@/lib/utils';

interface Props {
    query: MediaQuery;
    folder: FolderInfo | null;
    path: FolderInfo[];
    folders: FolderInfo[];
    tree: TreeFolder[];
    media: { data: MediaItem[]; total: number; currentPage: number; lastPage: number; prevUrl: string | null; nextUrl: string | null };
    can: { upload: boolean; update: boolean; delete: boolean };
    upload: { maxKb: number; accept: string };
    /** The public disk's storage link is missing (php artisan storage:link). */
    storageLinkMissing?: boolean;
    /** The content's other languages (Panel::contentLocales()): alt text and captions in each. */
    locales?: { code: string; name: string }[];
    /** The content's main language (the file's own alt text and caption). */
    mainLocale?: { code: string; name: string } | null;
}

const ALL = '__all';
const TOP = '__top';
const types = () => [{ value: 'image', label: t('Images') }, { value: 'video', label: t('Videos') }, { value: 'audio', label: t('Audio') }, { value: 'document', label: t('Documents') }];

/** A translated sentence with :placeholders shown as code. */
function withCode(text: string, codes: Record<string, string>): React.ReactNode {
    return text.split(/(:[a-z_]+)/).map((part, i) => {
        const code = codes[part.slice(1)];
        return part.startsWith(':') && code !== undefined ? <code key={i} className="rounded bg-muted px-1">{code}</code> : part;
    });
}

export default function MediaIndex({ query, folder, path, folders, tree, media, can, upload, storageLinkMissing = false, locales = [], mainLocale = null }: Props) {
    const base = adminUrl('media');
    useBreadcrumbs(path.length === 0 ? [{ label: t('Media') }] : [{ label: t('Media'), href: base }, ...path.map((f, i) => (i === path.length - 1 ? { label: f.name } : { label: f.name, href: `${base}?folder=${f.id}` }))]);
    const [confirm, confirmDialog] = useConfirm();
    const [selected, setSelected] = React.useState<number[]>([]);
    const [openId, setOpenId] = React.useState<number | null>(null);
    const [folderDialog, setFolderDialog] = React.useState<{ folder: FolderInfo | null } | null>(null);
    const [moving, setMoving] = React.useState(false);
    const [dragging, setDragging] = React.useState(false);
    const fileInput = React.useRef<HTMLInputElement>(null);
    const detailsTrigger = React.useRef<HTMLButtonElement>(null);
    const typeFilter = React.useRef<HTMLButtonElement>(null);
    const { uploads, add, clear } = useUploads(folder?.id ?? null, upload);

    React.useEffect(() => setSelected([]), [media.data]);
    const open = media.data.find((item) => item.id === openId) ?? null;
    const canUpload = can.upload && !query.trash;

    const returnDetailsFocus = (event: Event) => {
        const trigger = detailsTrigger.current;
        detailsTrigger.current = null;
        const target = trigger?.isConnected ? trigger : typeFilter.current;
        if (target) {
            event.preventDefault();
            target.focus({ preventScroll: target === trigger });
        }
    };

    const visit = (changes: Partial<MediaQuery>) => {
        const next = { ...query, ...changes };
        router.get(base, {
            ...(next.folder && !next.search && !next.trash ? { folder: next.folder } : {}),
            ...(next.search ? { search: next.search } : {}),
            ...(next.type ? { type: next.type } : {}),
            ...(next.trash ? { status: 'trashed' } : {}),
        }, { preserveState: true, preserveScroll: true });
    };
    const bulk = (action: 'move' | 'trash' | 'restore' | 'delete', extra: Record<string, unknown> = {}, ids: number[] = selected) =>
        router.post(`${base}/bulk`, { action, ids, ...extra }, { preserveScroll: true, onSuccess: () => setSelected([]) });

    // Files dragged onto a folder (a tile or a step of the path) move there.
    const canMove = can.update && !query.trash;
    const [dropTarget, setDropTarget] = React.useState<string | null>(null);
    const dragFiles = (event: React.DragEvent, id: number) => {
        const ids = selected.includes(id) ? selected : [id];
        event.dataTransfer.setData(MEDIA_DRAG, JSON.stringify(ids));
        event.dataTransfer.effectAllowed = 'move';
    };
    const dropTargetProps = (key: string, folderId: number | null) => (canMove ? {
        onDragOver: (event: React.DragEvent) => {
            if (!event.dataTransfer.types.includes(MEDIA_DRAG)) return;
            event.preventDefault();
            event.dataTransfer.dropEffect = 'move';
            setDropTarget(key);
        },
        onDragLeave: () => setDropTarget((current) => (current === key ? null : current)),
        onDrop: (event: React.DragEvent) => {
            const ids = parseDraggedIds(event.dataTransfer.getData(MEDIA_DRAG));
            setDropTarget(null);
            if (ids.length === 0) return;
            event.preventDefault();
            event.stopPropagation();
            bulk('move', { folder_id: folderId }, ids);
        },
    } : {});
    const toggle = (id: number, checked: boolean) => setSelected((ids) => (checked ? [...ids, id] : ids.filter((other) => other !== id)));

    const drop = (event: React.DragEvent) => {
        event.preventDefault();
        setDragging(false);
        if (canUpload && event.dataTransfer.files.length > 0) add(event.dataTransfer.files);
    };

    return (
        <div
            className="relative flex flex-col gap-4"
            onDragOver={(e) => { if (canUpload && e.dataTransfer.types.includes('Files') && !e.dataTransfer.types.includes(MEDIA_DRAG)) { e.preventDefault(); setDragging(true); } }}
            onDragLeave={(e) => { if (e.currentTarget === e.target) setDragging(false); }}
            onDrop={drop}
        >
            <Head title={folder ? `${folder.name} · ${t('Media')}` : t('Media')} />
            {confirmDialog}

            <PageHeader
                title={query.trash ? t('Trash') : (folder?.name ?? t('Media'))}
                primary={canUpload && (
                    <>
                        <input ref={fileInput} type="file" multiple accept={upload.accept} className="hidden" aria-label={t('Files to upload')}
                            onChange={(e) => { if (e.target.files) add(e.target.files); e.target.value = ''; }} />
                        <Button onClick={() => fileInput.current?.click()}><UploadIcon />{t('Upload')}</Button>
                    </>
                )}
                menu={can.update && !query.trash && !query.search ? [{ label: t('New folder'), icon: <FolderPlus />, onSelect: () => setFolderDialog({ folder: null }) }] : []}
            />

            {storageLinkMissing && (
                <div role="alert" className="rounded-md border border-amber-500/40 bg-amber-500/5 p-3 text-sm">
                    <p className="font-medium">{t('Files can\'t be shown: the storage link is missing.')}</p>
                    <p className="text-muted-foreground">{withCode(t('Run :command on the server, so the public disk\'s files are served from :path.'), { command: 'php artisan storage:link', path: 'public/storage' })}</p>
                </div>
            )}

            <div className="flex flex-wrap items-center gap-2">
                <SearchInput className="sm:w-72 sm:max-w-none" value={query.search} onSearch={(search) => visit({ search })}
                    aria-label={t('Search media')} placeholder={t('Search everywhere…')} />
                <Select value={query.type ?? ALL} onValueChange={(value) => visit({ type: value === ALL ? null : (value as MediaQuery['type']) })}>
                    <SelectTrigger ref={typeFilter} aria-label={t('Type')} className="w-36"><SelectValue /></SelectTrigger>
                    <SelectContent>
                        <SelectItem value={ALL}>{t('All types')}</SelectItem>
                        {types().map((type) => <SelectItem key={type.value} value={type.value}>{type.label}</SelectItem>)}
                    </SelectContent>
                </Select>
                {can.delete && (
                    <Button variant={query.trash ? 'secondary' : 'ghost'} onClick={() => visit({ trash: !query.trash, folder: null })}>
                        <Trash2 />{query.trash ? t('Back to the list') : t('Trash')}
                    </Button>
                )}
            </div>

            {!query.trash && !query.search && (
                <nav aria-label={t('Folder')} className="flex flex-wrap items-center gap-1 text-sm">
                    {[{ id: null as number | null, name: t('All media') }, ...path].map((step, i, steps) => {
                        const last = i === steps.length - 1;
                        const key = `path-${step.id ?? 'top'}`;
                        return (
                            <React.Fragment key={key}>
                                {i > 0 && <ChevronRight className="size-3.5 text-muted-foreground" aria-hidden />}
                                {last ? (
                                    <span aria-current="page" className="inline-flex items-center gap-1.5 rounded-md px-2 py-1 font-medium">
                                        {i === 0 ? <Images className="size-4 text-muted-foreground" /> : <FolderOpen className="size-4 text-muted-foreground" />}{step.name}
                                    </span>
                                ) : (
                                    <Link href={step.id === null ? base : `${base}?folder=${step.id}`} {...dropTargetProps(key, step.id)}
                                        className={cn('inline-flex items-center gap-1.5 rounded-md px-2 py-1 text-muted-foreground transition-colors hover:bg-muted hover:text-foreground', dropTarget === key && 'bg-primary/10 text-foreground ring-2 ring-primary')}>
                                        {i === 0 ? <Images className="size-4" /> : <Folder className="size-4" />}{step.name}
                                    </Link>
                                )}
                            </React.Fragment>
                        );
                    })}
                    {canMove && (media.data.length > 0 && (folders.length > 0 || path.length > 0)) && (
                        <span className="ms-auto hidden text-xs text-muted-foreground [@media(hover:hover)_and_(pointer:fine)]:inline">{t('Drag files onto a folder to move them.')}</span>
                    )}
                </nav>
            )}

            {uploads.length > 0 && (
                <div className="rounded-md border bg-card p-3 text-sm">
                    <div className="mb-2 flex items-center justify-between">
                        <span className="font-medium">{t('Uploads')}</span>
                        <Button variant="ghost" size="icon" className="size-7" aria-label={t('Clear the finished uploads')} onClick={clear}><X /></Button>
                    </div>
                    <ul className="grid gap-1.5">
                        {uploads.map((u) => (
                            <li key={u.key} className="flex items-center gap-2">
                                {u.status === 'failed' ? <CircleAlert className="size-4 shrink-0 text-destructive" /> : u.status === 'done' ? <span className="size-4 shrink-0 text-center">✓</span> : <LoaderCircle className="size-4 shrink-0 animate-spin" />}
                                <span className="min-w-0 flex-1 truncate">{u.name}</span>
                                {u.status === 'failed' ? <span className="text-destructive">{u.error}</span>
                                    : u.status === 'uploading' ? <span className="text-muted-foreground tabular-nums">{u.progress}%</span>
                                        : u.status === 'waiting' ? <span className="text-muted-foreground">{t('Waiting')}</span> : null}
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {selected.length > 0 && (
                <div className="flex flex-wrap items-center gap-2 rounded-md border bg-muted/50 px-3 py-2 text-sm">
                    <span className="mr-auto">{t(':count selected', { count: selected.length })}</span>
                    {query.trash ? (
                        <>
                            <Button size="sm" variant="outline" onClick={() => bulk('restore')}><RotateCcw />{t('Restore')}</Button>
                            <Button size="sm" variant="destructive" onClick={() => confirm(selected.length === 1 ? t('Permanently delete 1 file?') : t('Permanently delete :count files?', { count: selected.length }), () => bulk('delete'), { label: t('Permanently delete'), destructive: true })}><Trash2 />{t('Permanently delete')}</Button>
                        </>
                    ) : (
                        <>
                            {can.update && <Button size="sm" variant="outline" onClick={() => setMoving(true)}><Folder />{t('Move')}</Button>}
                            {can.delete && <Button size="sm" variant="outline" className="text-destructive" onClick={() => bulk('trash')}><Trash2 />{t('Move to trash')}</Button>}
                        </>
                    )}
                    <Button size="sm" variant="ghost" onClick={() => setSelected([])}>{t('Clear')}</Button>
                </div>
            )}

            {folders.length > 0 && (
                <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-6">
                    {folders.map((f) => (
                        <div key={f.id} {...dropTargetProps(`folder-${f.id}`, f.id)}
                            className={cn('group flex items-center gap-2 rounded-lg border bg-card px-3 py-2.5 transition-colors duration-150 ease-out-quart hover:bg-muted/40', dropTarget === `folder-${f.id}` && 'border-primary bg-primary/5 ring-2 ring-primary')}>
                            <Link href={`${base}?folder=${f.id}`} className="flex min-w-0 flex-1 items-center gap-2 text-sm font-medium">
                                <Folder className="size-4 shrink-0 text-muted-foreground" /><span className="truncate">{f.name}</span>
                            </Link>
                            {can.update && (
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <Button variant="ghost" size="icon" className="size-7" aria-label={t('Actions for :title', { title: f.name })}><MoreHorizontal /></Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="end">
                                        <DropdownMenuItem onSelect={() => setFolderDialog({ folder: f })}>{t('Rename')}</DropdownMenuItem>
                                        <DropdownMenuItem variant="destructive" onSelect={() => confirm(t('Delete the folder ":name"? What\'s in it moves up here.', { name: f.name }), () => router.delete(`${base}/folders/${f.id}`, { preserveScroll: true }), { label: t('Delete'), destructive: true })}>
                                            {t('Delete')}
                                        </DropdownMenuItem>
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            )}
                        </div>
                    ))}
                </div>
            )}

            {media.data.length === 0 ? (
                <div className="rounded-xl border border-dashed px-6 py-16 text-center text-sm text-muted-foreground">
                    {query.trash ? t('The trash is empty.') : query.search || query.type ? t('Nothing matches.') : canUpload ? t('No files here yet. Drop files on this page or use Upload.') : t('No files here yet.')}
                </div>
            ) : (
                <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6">
                    {media.data.map((item, i) => {
                        const checked = selected.includes(item.id);
                        return (
                            <div key={item.id} style={{ '--i': i } as React.CSSProperties} draggable={canMove} onDragStart={(event) => dragFiles(event, item.id)}
                                className={cn('sunrice-row-in group relative overflow-hidden rounded-lg border bg-card transition-[transform,box-shadow,border-color] duration-200 ease-out-quart hover:-translate-y-0.5 hover:border-border hover:shadow-card', checked && 'ring-2 ring-primary')}>
                                <button type="button" className="block w-full text-left" data-slot="media-tile-trigger" aria-haspopup="dialog"
                                    onClick={(event) => {
                                        detailsTrigger.current = event.currentTarget;
                                        setOpenId(item.id);
                                    }}>
                                    <div aria-hidden className="flex aspect-square items-center justify-center bg-muted">
                                        {item.thumbnail
                                            ? <img src={item.thumbnail} alt="" loading="lazy" draggable={false} className="size-full object-cover" />
                                            : <FileIcon mimeType={item.mimeType} className="size-10 text-muted-foreground" />}
                                    </div>
                                    <div className="px-2 py-1.5">
                                        <p className="truncate text-sm">{item.title || item.filename}</p>
                                        <p className="text-xs text-muted-foreground">{formatBytes(item.size)}</p>
                                    </div>
                                </button>
                                {(can.update || can.delete) && (
                                    <Checkbox checked={checked} onCheckedChange={(value) => toggle(item.id, value === true)} aria-label={t('Select :title', { title: item.title || item.filename })}
                                        className={cn(
                                            'absolute start-2 top-2 bg-background',
                                            // A 20px face inside the full 44px touch control.
                                            'pointer-coarse:size-[44px] pointer-coarse:rounded-none pointer-coarse:border-0 pointer-coarse:bg-transparent! pointer-coarse:shadow-none',
                                            'pointer-coarse:before:pointer-events-none pointer-coarse:before:absolute pointer-coarse:before:inset-[12px] pointer-coarse:before:rounded-[4px] pointer-coarse:before:border pointer-coarse:before:border-foreground/60 pointer-coarse:before:bg-background',
                                            'pointer-coarse:data-[state=checked]:before:border-primary pointer-coarse:data-[state=checked]:before:bg-primary pointer-coarse:[&_[data-slot=checkbox-indicator]]:relative',
                                            !checked && selected.length === 0 && '[@media(hover:hover)_and_(pointer:fine)]:not-group-hover:not-focus-visible:opacity-0',
                                        )} />
                                )}
                            </div>
                        );
                    })}
                </div>
            )}

            {media.lastPage > 1 && (
                <div className="flex items-center justify-end gap-2 text-sm text-muted-foreground">
                    <span>{t('Page :page of :pages · :count files', { page: media.currentPage, pages: media.lastPage, count: media.total })}</span>
                    <Button variant="outline" size="icon" className="size-8" disabled={!media.prevUrl} asChild={!!media.prevUrl} aria-label={t('Previous page')}>
                        {media.prevUrl ? <Link href={media.prevUrl} preserveScroll><ChevronLeft /></Link> : <ChevronLeft />}
                    </Button>
                    <Button variant="outline" size="icon" className="size-8" disabled={!media.nextUrl} asChild={!!media.nextUrl} aria-label={t('Next page')}>
                        {media.nextUrl ? <Link href={media.nextUrl} preserveScroll><ChevronRight /></Link> : <ChevronRight />}
                    </Button>
                </div>
            )}

            {dragging && (
                <div className="pointer-events-none absolute inset-0 z-10 flex items-center justify-center rounded-lg border-2 border-dashed border-primary bg-background/80 text-lg font-medium">
                    {folder ? t('Drop to upload to :folder', { folder: folder.name }) : t('Drop to upload')}
                </div>
            )}

            <MediaDetails item={open} can={can} accept={upload.accept} locales={locales} mainLocale={mainLocale}
                onClose={() => setOpenId(null)} onCloseAutoFocus={returnDetailsFocus} />
            <FolderDialog state={folderDialog} parentId={folder?.id ?? null} onClose={() => setFolderDialog(null)} />
            <MoveDialog open={moving} tree={tree} onClose={() => setMoving(false)} onMove={(folderId) => { bulk('move', { folder_id: folderId }); setMoving(false); }} />
        </div>
    );
}

/** Create a folder here, or rename one. */
function FolderDialog({ state, parentId, onClose }: { state: { folder: FolderInfo | null } | null; parentId: number | null; onClose: () => void }) {
    const [name, setName] = React.useState('');
    const [error, setError] = React.useState<string | undefined>();
    const [processing, setProcessing] = React.useState(false);
    React.useEffect(() => { setName(state?.folder?.name ?? ''); setError(undefined); }, [state]);

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        const options = {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
            onSuccess: onClose,
            onError: (errors: Record<string, string>) => setError(errors.name),
        };
        if (state?.folder) {
            router.put(adminUrl(`media/folders/${state.folder.id}`), { name }, options);
        } else {
            router.post(adminUrl('media/folders'), { name, parent_id: parentId }, options);
        }
    };

    return (
        <Dialog open={state !== null} onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader><DialogTitle>{state?.folder ? t('Rename folder') : t('New folder')}</DialogTitle></DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="folder-name">{t('Name')}</Label>
                        <Input id="folder-name" autoFocus required maxLength={100} value={name} onChange={(e) => setName(e.target.value)} />
                        <InputError message={error} />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>{t('Cancel')}</Button>
                        <Button type="submit" disabled={processing}>{state?.folder ? t('Rename') : t('Create')}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Pick the folder to move the selected files to. */
function MoveDialog({ open, tree, onClose, onMove }: { open: boolean; tree: TreeFolder[]; onClose: () => void; onMove: (folderId: number | null) => void }) {
    const [target, setTarget] = React.useState(TOP);
    return (
        <Dialog open={open} onOpenChange={(value) => !value && onClose()}>
            <DialogContent>
                <DialogHeader><DialogTitle>{t('Move to folder')}</DialogTitle></DialogHeader>
                <Select value={target} onValueChange={setTarget}>
                    <SelectTrigger aria-label={t('Folder')} className="w-full"><SelectValue /></SelectTrigger>
                    <SelectContent>
                        <SelectItem value={TOP}>{t('Media (top level)')}</SelectItem>
                        {tree.map((f) => <SelectItem key={f.id} value={String(f.id)}><span style={{ paddingLeft: `${f.depth}rem` }}>{f.name}</span></SelectItem>)}
                    </SelectContent>
                </Select>
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onClose}>{t('Cancel')}</Button>
                    <Button type="button" onClick={() => onMove(target === TOP ? null : Number(target))}>{t('Move')}</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
