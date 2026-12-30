import * as React from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { Columns3, Trash2, X } from 'lucide-react';
import { useBreadcrumbs } from '@/components/app/breadcrumbs';
import { DatePicker } from '@/components/app/date-picker';
import { MultiSelectFilter } from '@/components/app/multi-select-filter';
import { ListFooter, NothingMatches } from '@/components/app/list-parts';
import { PageHeader } from '@/components/app/page-header';
import { SearchInput } from '@/components/app/search-input';
import { useConfirm } from '@/components/resources/confirm';
import type { FieldInfo } from '@/components/resources/types';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { DropdownMenu, DropdownMenuCheckboxItem, DropdownMenuContent, DropdownMenuLabel, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { adminUrl } from '@/lib/admin-url';
import { showsSourceBadge } from '@/lib/activity';
import { formatDateTime } from '@/lib/format';
import { t } from '@/lib/i18n';
import { queryParams } from '@/lib/query-params';
import { toggleColumn, type TablePreferences } from '@/lib/table-preferences';
import { useTablePreferences } from '@/lib/use-table-preferences';
import { cn } from '@/lib/utils';

interface Row {
    id: number;
    at: string | null;
    source: string;
    via: string | null;
    /** The named panel it came from, in words; only sent when there is one. */
    panel?: string | null;
    userId: string | null;
    user: string | null;
    /** Who really did it, while impersonating the user. */
    impersonator: string | null;
    action: string;
    /** The action as the sentence's verb, in the panel's language. */
    actionLabel: string;
    type: string;
    typeLabel: string;
    subjectId: string | null;
    subject: string | null;
    /** About their own account ("Rina logged in"): the subject isn't named again. */
    self: boolean;
    url: string | null;
    changed: string[];
    note: string | null;
    ip: string | null;
}

interface Query {
    search: string;
    /** Source, type, action and who: none (everything), one or several. */
    source: string[];
    type: string[];
    action: string[];
    perPage: number;
    subject: string | null;
    user: string[];
    from: string | null;
    to: string | null;
    /** An address, or the start of one ("192.168."). */
    ip: string | null;
}

interface Props {
    query: Query;
    types: { value: string; label: string }[];
    actions: { value: string; label: string }[];
    /** Who: everyone in the log, by name. */
    people: { value: string; label: string }[];
    sources: string[];
    perPageOptions: number[];
    defaultPerPage: number;
    /** Set when the user may prune (sunrice.activity.prune): the configured days to keep. */
    prune: { keepDays: number | null } | null;
    rows: { data: Row[]; total: number; from: number | null; to: number | null; currentPage: number; lastPage: number; prevUrl: string | null; nextUrl: string | null };
    /** The user's shown columns. */
    preferences?: TablePreferences & { key: string };
}

/** The columns one may hide (When always shows). */
const COLUMNS = ['who', 'what', 'details', 'ip'] as const;

/** A source's name in the user's language; an unknown one as it is. */
function sourceLabel(source: string): string {
    switch (source) {
        case 'admin': return t('Admin');
        case 'ai': return t('AI agent');
        case 'system': return t('System');
        case 'security': return t('Security');
        default: return source;
    }
}

/** Who changed what, newest first. */
export default function ActivityIndex({ query, types, actions, people = [], sources, perPageOptions, defaultPerPage, prune, rows, preferences: initialPreferences }: Props) {
    useBreadcrumbs([{ label: t('Activity log') }]);
    const [confirm, confirmDialog] = useConfirm();
    const base = adminUrl('activity');
    const { preferences, setColumns } = useTablePreferences(initialPreferences?.key ?? 'table.activity', initialPreferences ?? null);
    const shown = preferences.columns ?? [...COLUMNS];
    const show = (column: (typeof COLUMNS)[number]) => shown.includes(column);
    const columnLabel: Record<(typeof COLUMNS)[number], string> = { who: t('Who'), what: t('What'), details: t('Details'), ip: t('IP address') };
    const filtered = Boolean(query.search || query.source.length || query.type.length || query.action.length || query.from || query.to || query.ip || query.user.length);
    // Showing one item's history: which one, from its lines.
    const first = rows.data[0];
    const historyOf = query.subject && first ? `${first.typeLabel.toLowerCase()} ${first.subject ?? ''}`.trim() : null;

    const visit = (changes: Partial<Query>) => {
        const next: Query = { ...query, ...changes };
        router.get(base, queryParams(next, { perPage: defaultPerPage }, { perPage: 'per_page' }), { preserveState: true, preserveScroll: true, replace: true });
    };

    const pruneLog = () => {
        const days: FieldInfo = {
            kind: 'field', type: 'number', name: 'days', label: t('Keep the last … days'), required: true, disabled: false,
            help: t('Older lines are permanently deleted. Pruning is itself recorded, and alerts are sent.'), placeholder: null, span: 1,
            default: prune?.keepDays ?? 365, min: 1,
        };
        confirm(t('Delete old activity log lines?'), (values) => new Promise<boolean>((resolve) => router.post(`${base}/prune`, { days: values.days }, {
            preserveScroll: true, onSuccess: () => resolve(true), onError: () => resolve(false),
        })), { label: t('Prune…'), destructive: true, fields: [days] });
    };

    return (
        <div className="flex flex-col gap-4">
            <Head title={t('Activity log')} />
            {confirmDialog}
            <PageHeader
                title={t('Activity log')}
                menu={prune ? [{ label: t('Prune…'), icon: <Trash2 />, destructive: true, onSelect: pruneLog }] : []}
            />

            <div className="flex flex-wrap items-center gap-2">
                <SearchInput className="sm:w-64" value={query.search} onSearch={(search) => visit({ search })}
                    aria-label={t('Search the activity log')} placeholder={t('Search names, actions or IP…')} />
                <MultiSelectFilter label={t('Source')} value={query.source} onChange={(source) => visit({ source })}
                    options={sources.map((source) => ({ value: source, label: sourceLabel(source) }))} />
                <MultiSelectFilter label={t('Who')} value={query.user} onChange={(user) => visit({ user })}
                    options={people} />
                <MultiSelectFilter label={t('Type')} value={query.type} onChange={(type) => visit({ type, subject: null })}
                    options={types} />
                <MultiSelectFilter label={t('Action')} value={query.action} onChange={(action) => visit({ action })}
                    options={actions} />
                <div className="flex items-center gap-2">
                    <DatePicker className="w-36" placeholder={t('From')} value={query.from} onChange={(from) => visit({ from })} />
                    <DatePicker className="w-36" placeholder={t('To')} value={query.to} onChange={(to) => visit({ to })} />
                </div>
                {query.ip && (
                    <Button variant="secondary" size="sm" onClick={() => visit({ ip: null })} aria-label={t('Clear the IP filter')}>
                        {t('IP :ip', { ip: query.ip })}<X />
                    </Button>
                )}
                {query.subject && (
                    <Button variant="secondary" size="sm" onClick={() => visit({ subject: null })}>
                        {historyOf ? t('History of :item', { item: historyOf }) : t('History of one item')}<X />
                    </Button>
                )}
                {(query.source.length > 0 || query.type.length > 0 || query.action.length > 0 || query.user.length > 0 || query.from || query.to) && (
                    <Button variant="ghost" size="sm" onClick={() => visit({ source: [], type: [], action: [], user: [], from: null, to: null, subject: null })}>
                        <X /> {t('Clear filters')}
                    </Button>
                )}
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button variant="outline" className="ml-auto"><Columns3 /> {t('Columns')}</Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        <DropdownMenuLabel>{t('Show columns')}</DropdownMenuLabel>
                        {COLUMNS.map((column) => (
                            <DropdownMenuCheckboxItem key={column} checked={show(column)} onSelect={(event) => event.preventDefault()}
                                onCheckedChange={() => void setColumns(toggleColumn(shown, column, [...COLUMNS]))}>
                                {columnLabel[column]}
                            </DropdownMenuCheckboxItem>
                        ))}
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>

            <Card className="gap-0 overflow-hidden py-0">
                <Table className="sunrice-resource-table" role="table">
                    <TableHeader className="bg-muted/60" role="rowgroup">
                        <TableRow className="hover:bg-transparent" role="row">
                            <TableHead className="w-44" role="columnheader">{t('When')}</TableHead>
                            {show('who') && <TableHead className="w-48" role="columnheader">{t('Who')}</TableHead>}
                            {show('what') && <TableHead role="columnheader">{t('What')}</TableHead>}
                            {show('details') && <TableHead role="columnheader">{t('Details')}</TableHead>}
                            {show('ip') && <TableHead className="w-36" role="columnheader">{t('IP address')}</TableHead>}
                        </TableRow>
                    </TableHeader>
                    <TableBody role="rowgroup">
                        {rows.data.length === 0 && (
                            <TableRow role="row"><TableCell role="cell" data-col="empty" colSpan={1 + shown.length} className="h-24 text-center text-muted-foreground">
                                {filtered ? <NothingMatches onClear={() => visit({ search: '', source: [], type: [], action: [], user: [], from: null, to: null, ip: null, subject: null })} /> : t('Nothing recorded yet.')}
                            </TableCell></TableRow>
                        )}
                        {rows.data.map((row, i) => (
                            <TableRow key={row.id} role="row" className="sunrice-row-in" style={{ '--i': i } as React.CSSProperties}>
                                <TableCell role="cell" data-col={show('what') ? 'field' : 'title'} data-label={t('When')} className="align-top whitespace-nowrap text-muted-foreground">{formatDateTime(row.at)}</TableCell>
                                {show('who') && <TableCell role="cell" data-col="field" data-label={t('Who')} className="align-top"><div>
                                    {row.userId ? (
                                        <button type="button" className="text-left underline-offset-4 hover:underline" onClick={() => visit({ user: [row.userId as string] })}>{row.user}</button>
                                    ) : <span>{row.user ?? (row.source === 'system' ? t('System') : t('Someone not signed in'))}</span>}
                                    {row.impersonator !== null && <div className="text-xs text-muted-foreground">{t('Impersonated by :name', { name: row.impersonator })}</div>}
                                    <div className="mt-0.5 flex flex-wrap gap-1 max-lg:justify-end">
                                        {showsSourceBadge(row) && <Badge variant={row.source === 'security' ? 'warning' : 'secondary'}>{sourceLabel(row.source)}{row.via && (row.source === 'ai' || !row.panel) ? ` · ${row.via}` : ''}</Badge>}
                                        {row.panel && <Badge variant="secondary">{row.panel}</Badge>}
                                    </div>
                                </div></TableCell>}
                                {show('what') && <TableCell role="cell" data-col="title" className="align-top">
                                    <span className="font-medium">{row.actionLabel}</span>{' '}
                                    {!row.self && (
                                        <>
                                            <span className="text-muted-foreground">{row.type === 'account' ? t('for') : row.typeLabel.toLowerCase()}</span>{' '}
                                            {row.url ? <Link href={row.url} className="underline-offset-4 hover:underline">{row.subject}</Link> : <span>{row.subject}</span>}
                                        </>
                                    )}
                                </TableCell>}
                                {show('details') && <TableCell role="cell" data-col="field" data-label={t('Details')} className={cn('align-top text-sm text-muted-foreground', row.changed.length === 0 && !row.note && 'max-lg:hidden!')}><div>
                                    {row.changed.length > 0 && <span>{row.changed.join(', ')}</span>}
                                    {row.note && <span>{row.changed.length > 0 ? ' · ' : ''}{row.note}</span>}
                                </div></TableCell>}
                                {show('ip') && <TableCell role="cell" data-col="field" data-label={t('IP address')} className="align-top text-xs whitespace-nowrap text-muted-foreground"><div className="font-mono">
                                    {row.ip && (query.ip === row.ip ? <span>{row.ip}</span> : (
                                        <button type="button" className="hover:text-foreground hover:underline" title={t('Show only what came from :ip', { ip: row.ip })}
                                            onClick={() => visit({ ip: row.ip })}>{row.ip}</button>
                                    ))}
                                    {!row.ip && '—'}
                                </div></TableCell>}
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
                <ListFooter from={rows.from} to={rows.to} total={rows.total} page={rows.currentPage} pages={rows.lastPage} prevUrl={rows.prevUrl} nextUrl={rows.nextUrl}
                    perPage={{ value: query.perPage, options: perPageOptions, onChange: (perPage) => visit({ perPage }) }} />
            </Card>
        </div>
    );
}
