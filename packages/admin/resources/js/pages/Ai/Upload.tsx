import * as React from 'react';
import { Head, Link } from '@inertiajs/react';
import { CircleAlert, Clock, FolderOpen, LoaderCircle, Upload as UploadIcon, X } from 'lucide-react';
import { useBreadcrumbs } from '@/components/app/breadcrumbs';
import { PageHeader } from '@/components/app/page-header';
import { formatBytes } from '@/components/media/format';
import { FileIcon } from '@/components/media/media-details';
import type { MediaItem } from '@/components/media/types';
import { useUploads } from '@/components/media/use-uploads';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { adminUrl } from '@/lib/admin-url';
import { panelLocale, t } from '@/lib/i18n';
import { cn } from '@/lib/utils';

interface Props {
    batch: string;
    /** The access token's name of the agent that asked. */
    agent: string | null;
    expired: boolean;
    expiresAt: string;
    folder: { id: number; name: string } | null;
    files: MediaItem[];
    upload: { maxKb: number; accept: string };
}

/** The page an AI agent's upload link opens: drop any number of files for it. */
export default function AiUpload({ batch, agent, expired, expiresAt, folder, files, upload }: Props) {
    useBreadcrumbs([{ label: t('AI access'), href: adminUrl('ai') }, { label: t('Upload files') }]);
    const { uploads, add, clear } = useUploads(folder?.id ?? null, upload, adminUrl(`ai/upload/${batch}`));
    const [dragging, setDragging] = React.useState(false);
    const fileInput = React.useRef<HTMLInputElement>(null);
    const busy = uploads.some((u) => u.status === 'waiting' || u.status === 'uploading');
    const until = new Date(expiresAt).toLocaleTimeString(panelLocale(), { hour: '2-digit', minute: '2-digit' });

    const drop = (event: React.DragEvent) => {
        event.preventDefault();
        setDragging(false);
        if (!expired && event.dataTransfer.files.length > 0) add(event.dataTransfer.files);
    };

    return (
        <div className="flex max-w-3xl flex-col gap-6">
            <Head title={t('Upload files')} />
            <PageHeader
                title={t('Upload files for your AI agent')}
                description={agent
                    ? t('“:agent” asked for files. Drop them here, any number and any type the media library accepts; then tell the agent in your chat that you are done.', { agent })
                    : t('Your AI agent asked for files. Drop them here, any number and any type the media library accepts; then tell the agent in your chat that you are done.')}
            />

            {expired ? (
                <div role="alert" className="flex items-start gap-2 rounded-md border border-destructive/40 bg-destructive/5 p-3 text-sm">
                    <CircleAlert className="mt-0.5 size-4 shrink-0 text-destructive" />
                    <p>{t('This upload link has expired. Ask the AI agent for a new one.')}</p>
                </div>
            ) : (
                <>
                    <input ref={fileInput} type="file" multiple accept={upload.accept} className="hidden" aria-label={t('Files to upload')}
                        onChange={(e) => { if (e.target.files) add(e.target.files); e.target.value = ''; }} />
                    <div
                        onDragOver={(e) => { if (e.dataTransfer.types.includes('Files')) { e.preventDefault(); setDragging(true); } }}
                        onDragLeave={(e) => { if (e.currentTarget === e.target) setDragging(false); }}
                        onDrop={drop}
                        className={cn('flex flex-col items-center gap-3 rounded-lg border-2 border-dashed px-4 py-10 text-center transition-colors sm:py-14',
                            dragging ? 'border-primary bg-primary/5' : 'border-border bg-card')}
                    >
                        <UploadIcon className="size-8 text-muted-foreground" aria-hidden />
                        <p className="text-sm font-medium">{t('Drop files here')}</p>
                        <Button onClick={() => fileInput.current?.click()}>{t('Choose files')}</Button>
                        <p className="max-w-md text-xs text-muted-foreground">
                            {t('Images, video, audio and documents (PDF, Word, Excel, CSV …), up to :size each.', { size: formatBytes(upload.maxKb * 1024) })}
                        </p>
                    </div>
                    <p className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted-foreground">
                        <span className="inline-flex items-center gap-1.5"><Clock className="size-3.5" aria-hidden />{t('The link works until :time.', { time: until })}</span>
                        <span className="inline-flex items-center gap-1.5"><FolderOpen className="size-3.5" aria-hidden />
                            {folder ? <Link href={`${adminUrl('media')}?folder=${folder.id}`} className="underline underline-offset-2">{folder.name}</Link> : t('A new folder “AI uploads” with the date and time')}
                        </span>
                    </p>
                </>
            )}

            {uploads.length > 0 && (
                <div className="rounded-md border bg-card p-3 text-sm">
                    <div className="mb-2 flex items-center justify-between">
                        <span className="font-medium">{busy ? t('Uploading…') : t('Uploads')}</span>
                        <Button variant="ghost" size="icon" className="size-7" aria-label={t('Clear the finished uploads')} onClick={clear}><X /></Button>
                    </div>
                    <ul className="grid gap-1.5">
                        {uploads.map((u) => (
                            <li key={u.key} className="flex flex-wrap items-center gap-x-2">
                                {u.status === 'failed' ? <CircleAlert className="size-4 shrink-0 text-destructive" /> : u.status === 'done' ? <span className="size-4 shrink-0 text-center">✓</span> : <LoaderCircle className="size-4 shrink-0 animate-spin" />}
                                <span className="min-w-0 flex-1 truncate">{u.name}</span>
                                {u.status === 'failed' ? <span className="basis-full pl-6 text-destructive sm:basis-auto sm:pl-0">{u.error}</span>
                                    : u.status === 'uploading' ? <span className="text-muted-foreground tabular-nums">{u.progress}%</span>
                                        : u.status === 'waiting' ? <span className="text-muted-foreground">{t('Waiting')}</span> : null}
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            <Card>
                <CardHeader>
                    <CardTitle>{t('Sent to the agent')}</CardTitle>
                    <CardDescription>
                        {files.length === 0 ? t('Nothing yet.') : t(':count files. The agent sees them when you tell it you are done.', { count: String(files.length) })}
                    </CardDescription>
                </CardHeader>
                {files.length > 0 && (
                    <CardContent>
                        <ul className="divide-y">
                            {files.map((file) => (
                                <li key={file.id} className="flex items-center gap-3 py-2 text-sm">
                                    {file.thumbnail
                                        ? <img src={file.thumbnail} alt="" className="size-10 shrink-0 rounded object-cover" />
                                        : <span className="flex size-10 shrink-0 items-center justify-center rounded bg-muted"><FileIcon mimeType={file.mimeType} className="size-5 text-muted-foreground" /></span>}
                                    <span className="min-w-0 flex-1 truncate">{file.filename}</span>
                                    <span className="shrink-0 text-xs text-muted-foreground tabular-nums">{formatBytes(file.size)}</span>
                                </li>
                            ))}
                        </ul>
                    </CardContent>
                )}
            </Card>
        </div>
    );
}
