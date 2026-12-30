import * as React from 'react';
import { Deferred, Head, Link, usePage } from '@inertiajs/react';
import { ArrowRight, ArrowUpRight, CircleAlert, OctagonAlert, Sparkles, TrendingDown, TrendingUp, TriangleAlert } from 'lucide-react';
import { useBreadcrumbs } from '@/components/app/breadcrumbs';
import { CollapseRegion, CollapseToggle } from '@/components/app/collapse';
import { navIcon } from '@/components/app/nav-icon';
import { Badge } from '@/components/ui/badge';
import { Card } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { adminUrl } from '@/lib/admin-url';
import { dateLocale } from '@/lib/format';
import { panelLocale, t } from '@/lib/i18n';
import {
    COLLAPSED_PREFERENCE, formatStat, greeting, isExternal, parseCollapsed, quickLinks, relativeTime, spanClass, widgetHref, withCollapsed,
    type CardsData, type ListData, type ListRow, type Notice, type StatData, type Tone, type WidgetDefinition, type WidgetResult,
} from '@/lib/dashboard';
import { savePreference } from '@/lib/preferences';
import { cn } from '@/lib/utils';
import type { SharedProps } from '@/types';

interface Props {
    widgets: WidgetDefinition[];
    /** Notices with something to say, shown above everything else. */
    notices?: Notice[];
    /** The keys of the widgets this user folded away (a preference, so it follows them across devices). */
    collapsed?: string[];
}

const BADGE: Record<Tone, 'outline' | 'success' | 'warning' | 'destructive'> = { neutral: 'outline', success: 'success', warning: 'warning', danger: 'destructive' };

/** The dashboard: a greeting, then the widgets the panel and its plugins registered, their data arriving after the page. */
export default function Dashboard({ widgets, notices = [], collapsed: saved }: Props) {
    const { auth, sunrice, navigation } = usePage<SharedProps>().props;
    useBreadcrumbs([{ label: t('Dashboard') }]);
    const now = React.useMemo(() => new Date(), []);
    // The people of a named panel get no access that would bring widgets: the greeting and its links are the page.
    const quiet = sunrice.accountUrls !== undefined && widgets.length === 0;
    const name = auth.user?.name?.trim().split(/\s+/)[0];
    const [collapsed, setCollapsed] = React.useState(() => parseCollapsed(saved));
    const current = React.useRef(collapsed);
    const keys = React.useMemo(() => widgets.map((widget) => widget.key), [widgets]);
    // Folded data still loads with the rest (its count shows in the header); only the body folds.
    const toggle = React.useCallback((key: string) => {
        const next = withCollapsed(current.current, key, !current.current.includes(key), keys);
        current.current = next;
        setCollapsed(next);
        void savePreference(COLLAPSED_PREFERENCE, next.length > 0 ? next : null);
    }, [keys]);

    return (
        <>
            <Head title={t('Dashboard')} />
            <div className="space-y-6">
                {notices.length > 0 && (
                    <div className="space-y-3">
                        {notices.map((notice) => <NoticeAlert key={notice.key} notice={notice} />)}
                    </div>
                )}
                <section className="sunrice-atmosphere relative isolate overflow-hidden rounded-xl px-6 py-7 shadow-card sm:px-8 sm:py-9">
                    <div aria-hidden="true" className="pointer-events-none absolute inset-y-0 right-0 -z-10 hidden w-80 sm:block">
                        <div className="sunrice-orbit -top-20 -right-16" />
                        <div className="sunrice-orb -top-12 right-10 size-36! opacity-90" />
                        <div className="sunrice-orb right-56 bottom-6 size-7! opacity-80" />
                    </div>
                    <p className="text-xs font-medium tracking-[0.14em] uppercase opacity-60">
                        {sunrice.brand} · <time dateTime={now.toISOString()}>{now.toLocaleDateString(dateLocale(), { weekday: 'long', day: 'numeric', month: 'long' })}</time>
                    </p>
                    <h1 className="sunrice-page-title mt-2">{t(greeting(now))}{name ? `, ${name}` : ''}</h1>
                    {!quiet && <p className="mt-1 max-w-xl text-sm leading-relaxed opacity-70">{t('Here\'s what\'s happening.')}</p>}
                    <QuickLinks links={quickLinks(navigation, 4, t('Administration'))} />
                </section>

                {quiet ? null : widgets.length === 0 ? (
                    <Card className="items-center gap-2 py-14 text-center">
                        <span className="grid size-10 place-items-center rounded-full bg-muted text-muted-foreground"><Sparkles className="size-5" /></span>
                        <p className="text-sm font-medium">{t('Nothing to show yet')}</p>
                        <p className="max-w-sm text-[13px] text-muted-foreground">{t('Widgets appear here as you get access to content and tools.')}</p>
                    </Card>
                ) : (
                    <div className="grid grid-cols-1 items-start gap-4 md:grid-cols-2 xl:grid-cols-3">
                        {widgets.map((widget, i) => (
                            <div key={widget.key} className={cn('sunrice-row-in min-w-0', spanClass(widget.span))} style={{ '--i': i } as React.CSSProperties}>
                                <Widget widget={widget} now={now} open={!collapsed.includes(widget.key)} onToggle={toggle} />
                            </div>
                        ))}
                    </div>
                )}
            </div>
        </>
    );
}

const NOTICE_TONE: Record<Notice['tone'], { box: string; icon: string }> = {
    warning: { box: 'border-amber-500/40 bg-amber-500/10 text-amber-950 dark:text-amber-100', icon: 'text-amber-600 dark:text-amber-400' },
    danger: { box: 'border-destructive/40 bg-destructive/10 text-red-950 dark:text-red-100', icon: 'text-destructive' },
};

/** A notice: a full-width alert with its title, text and link. */
function NoticeAlert({ notice }: { notice: Notice }) {
    const Icon = notice.tone === 'danger' ? OctagonAlert : TriangleAlert;

    return (
        <div role="alert" className={cn('flex flex-wrap items-start gap-x-4 gap-y-2 rounded-xl border px-5 py-4 shadow-card', NOTICE_TONE[notice.tone].box)}>
            <Icon aria-hidden="true" className={cn('mt-0.5 size-5 shrink-0', NOTICE_TONE[notice.tone].icon)} />
            <div className="min-w-0 flex-1 basis-64">
                {notice.title && <p className="text-sm font-semibold">{notice.title}</p>}
                <p className={cn('text-[13px] leading-relaxed', notice.title && 'mt-0.5 opacity-90')}>{notice.text}</p>
            </div>
            {notice.link && (
                <SmartLink url={notice.link.url} className="inline-flex shrink-0 items-center gap-1 self-center rounded-md bg-background/70 px-3 py-1.5 text-[13px] font-medium text-foreground ring-1 ring-border/70 transition-colors hover:bg-background focus-visible:ring-4 focus-visible:ring-ring-glow focus-visible:outline-none">
                    {notice.link.label ?? t('Open')}
                    <ArrowRight aria-hidden="true" className="size-3.5" />
                </SmartLink>
            )}
        </div>
    );
}

function QuickLinks({ links }: { links: ReturnType<typeof quickLinks> }) {
    if (links.length === 0) return null;

    return (
        <nav aria-label={t('Quick links')} className="mt-6 flex flex-wrap gap-2">
            {links.map((link) => {
                const Icon = navIcon(link.icon);

                return (
                    <Link
                        key={link.key}
                        href={adminUrl(link.url)}
                        prefetch
                        className="inline-flex items-center gap-1.5 rounded-full bg-card/60 px-3 py-1.5 text-[13px] font-medium text-foreground ring-1 ring-border/60 backdrop-blur transition-[background-color,transform] duration-150 ease-out-quart hover:bg-card focus-visible:ring-4 focus-visible:ring-ring-glow focus-visible:outline-none active:scale-[0.98]"
                    >
                        <Icon className="size-3.5 text-muted-foreground" />
                        {link.label}
                    </Link>
                );
            })}
        </nav>
    );
}

/** A link inside the panel (an Inertia visit), outside it, or no link. */
function SmartLink({ url, className, children, ...rest }: { url: string | null; className?: string; children: React.ReactNode; 'aria-label'?: string }) {
    if (url === null) return <div className={className}>{children}</div>;
    const href = widgetHref(url, adminUrl);

    return isExternal(href)
        ? <a href={href} className={className} target="_blank" rel="noopener noreferrer" {...rest}>{children}</a>
        : <Link href={href} className={className} {...rest}>{children}</Link>;
}

function Widget({ widget, now, open, onToggle }: { widget: WidgetDefinition; now: Date; open: boolean; onToggle: (key: string) => void }) {
    const props = usePage().props as Record<string, unknown>;
    const id = React.useId();
    const bodyId = `${id}-body`;
    const titleId = `${id}-title`;
    const toggle = <CollapseToggle open={open} controls={bodyId} describedBy={titleId} onToggle={() => onToggle(widget.key)} />;
    const body = (
        <Deferred data={widget.prop} fallback={<WidgetSkeleton type={widget.type} />} rescue={<Unavailable />}>
            {() => {
                const result = props[widget.prop] as WidgetResult | undefined;
                if (!result || !result.ok) return <Unavailable />;
                if (widget.type === 'stat') return <StatBody widget={widget} data={result.data as StatData} />;
                if (widget.type === 'cards') return <CardsBody widget={widget} data={result.data as CardsData} />;

                return <ListBody widget={widget} data={result.data as ListData} now={now} />;
            }}
        </Deferred>
    );

    if (widget.type === 'stat') {
        return (
            <Card className="group relative gap-0 px-5 py-5" data-collapsed={open ? undefined : ''}>
                <div className="flex items-center justify-between gap-3">
                    <h2 id={titleId} className="min-w-0 text-[13px] font-medium text-muted-foreground">
                        {widget.link ? (
                            <SmartLink url={widget.link.url} className="after:absolute after:inset-0 after:rounded-lg focus-visible:outline-none">{widget.title}</SmartLink>
                        ) : widget.title}
                    </h2>
                    <div className="flex shrink-0 items-center gap-1.5">
                        <WidgetIcon name={widget.icon} />
                        {toggle}
                    </div>
                </div>
                <CollapseRegion id={bodyId} open={open}>
                    <div className="pt-3">{body}</div>
                </CollapseRegion>
                {widget.link && open && <ArrowUpRight aria-hidden="true" className="absolute right-4 bottom-4 size-4 text-muted-foreground/0 transition-colors duration-200 group-hover:text-muted-foreground" />}
            </Card>
        );
    }

    return (
        <Card className="gap-0 overflow-hidden py-0" data-collapsed={open ? undefined : ''}>
            <header className={cn('flex items-start justify-between gap-3 px-5 pt-5 pb-3 transition-[padding] duration-200 ease-out motion-reduce:transition-none', !open && 'pb-5')}>
                <div className="min-w-0">
                    <div className="flex items-center gap-2">
                        <WidgetIcon name={widget.icon} />
                        <h2 id={titleId} className="truncate text-[15px] font-semibold tracking-tight">{widget.title}</h2>
                        <Deferred data={widget.prop} fallback={<></>}>
                            {() => {
                                const result = props[widget.prop] as WidgetResult<ListData> | undefined;

                                return result?.ok && typeof result.data.count === 'number' && result.data.count > 0
                                    ? <Badge variant="secondary">{formatStat(result.data.count)}</Badge>
                                    : null;
                            }}
                        </Deferred>
                    </div>
                    {widget.description && <p className="mt-1 text-[13px] text-muted-foreground">{widget.description}</p>}
                </div>
                <div className="flex shrink-0 items-center gap-3">
                    {widget.link && (
                        <SmartLink url={widget.link.url} className="inline-flex shrink-0 items-center gap-1 rounded-md text-[13px] text-muted-foreground transition-colors hover:text-foreground focus-visible:ring-4 focus-visible:ring-ring-glow focus-visible:outline-none">
                            {widget.link.label ?? t('See all')}
                            <ArrowRight className="size-3.5" />
                        </SmartLink>
                    )}
                    {toggle}
                </div>
            </header>
            <CollapseRegion id={bodyId} open={open}>
                <div className="border-t border-border/60">{body}</div>
            </CollapseRegion>
        </Card>
    );
}

function WidgetIcon({ name }: { name: string | null }) {
    if (!name) return null;
    const Icon = navIcon(name);

    return <Icon aria-hidden="true" className="size-4 shrink-0 text-muted-foreground/80" />;
}

function StatBody({ widget, data }: { widget: WidgetDefinition; data: StatData }) {
    const Trend = data.trend === 'down' ? TrendingDown : TrendingUp;

    return (
        <div className="sunrice-row-in">
            <p className="text-3xl font-semibold tracking-tight tabular-nums" aria-label={`${widget.title}: ${formatStat(data.value)}`}>{formatStat(data.value)}</p>
            {(data.delta || data.description) && (
                <p className="mt-1.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted-foreground">
                    {data.delta && (
                        <span className={cn('inline-flex items-center gap-1 font-medium tabular-nums', data.trend === 'up' && 'text-emerald-700 dark:text-emerald-400', data.trend === 'down' && 'text-rose-700 dark:text-rose-400')}>
                            {data.trend && <Trend className="size-3.5" />}
                            {data.delta}
                        </span>
                    )}
                    {data.description && <span>{data.description}</span>}
                </p>
            )}
        </div>
    );
}

function ListBody({ widget, data, now }: { widget: WidgetDefinition; data: ListData; now: Date }) {
    if (data.rows.length === 0) return <Empty text={widget.empty ?? t('Nothing here yet.')} icon={widget.icon} />;

    return (
        <ul className="divide-y divide-border/60">
            {data.rows.map((row, i) => (
                <li key={`${i}-${row.title}`} className="sunrice-row-in" style={{ '--i': i } as React.CSSProperties}>
                    <Row row={row} now={now} />
                </li>
            ))}
        </ul>
    );
}

function Row({ row, now }: { row: ListRow; now: Date }) {
    const when = relativeTime(row.at, now, panelLocale());

    return (
        <SmartLink url={row.url} className={cn('flex items-center gap-3 px-5 py-2.5', row.url !== null && 'transition-colors duration-150 hover:bg-muted/40 focus-visible:bg-muted/40 focus-visible:outline-none')}>
            <div className="min-w-0 flex-1">
                <p className="truncate text-sm font-medium">{row.title}</p>
                {row.meta && <p className="truncate text-xs text-muted-foreground">{row.meta}</p>}
            </div>
            {row.badge && <Badge variant={BADGE[row.tone]}>{row.badge}</Badge>}
            {when && <time dateTime={row.at ?? undefined} className="w-24 shrink-0 text-right text-xs text-muted-foreground tabular-nums max-sm:hidden">{when}</time>}
        </SmartLink>
    );
}

function CardsBody({ widget, data }: { widget: WidgetDefinition; data: CardsData }) {
    if (data.cards.length === 0) return <Empty text={widget.empty ?? t('Nothing here yet.')} icon={widget.icon} />;

    return (
        <div className="grid gap-3 p-4 sm:grid-cols-2">
            {data.cards.map((card, i) => {
                const Icon = navIcon(card.icon ?? undefined);

                return (
                    <SmartLink
                        key={`${i}-${card.title}`}
                        url={card.url}
                        className={cn('sunrice-row-in flex gap-3 rounded-lg border border-border/70 p-3.5', card.url !== null && 'transition-[border-color,box-shadow] duration-200 ease-out-quart hover:border-border hover:shadow-card')}
                    >
                        {card.icon && <Icon aria-hidden="true" className="mt-0.5 size-4 shrink-0 text-muted-foreground" />}
                        <div className="min-w-0">
                            <p className="text-sm font-medium">{card.title}</p>
                            {card.text && <p className="mt-0.5 text-[13px] leading-relaxed text-muted-foreground">{card.text}</p>}
                        </div>
                    </SmartLink>
                );
            })}
        </div>
    );
}

function Empty({ text, icon }: { text: string; icon: string | null }) {
    const Icon = navIcon(icon ?? undefined);

    return (
        <div className="flex flex-col items-center gap-2 px-5 py-10 text-center">
            <span className="grid size-9 place-items-center rounded-full bg-muted text-muted-foreground"><Icon className="size-4" /></span>
            <p className="text-[13px] text-muted-foreground">{text}</p>
        </div>
    );
}

function Unavailable() {
    return (
        <div role="status" className="flex items-center gap-2 px-5 py-6 text-[13px] text-muted-foreground">
            <CircleAlert className="size-4 shrink-0" />
            {t('This couldn\'t be loaded right now.')}
        </div>
    );
}

function WidgetSkeleton({ type }: { type: WidgetDefinition['type'] }) {
    if (type === 'stat') {
        return (
            <div aria-hidden="true" className="space-y-2.5">
                <Skeleton className="h-8 w-24" />
                <Skeleton className="h-3 w-36" />
            </div>
        );
    }

    return (
        <div aria-hidden="true" className="divide-y divide-border/60">
            {[0, 1, 2, 3].map((i) => (
                <div key={i} className="flex items-center gap-3 px-5 py-3">
                    <div className="flex-1 space-y-1.5">
                        <Skeleton className="h-3.5" style={{ width: `${70 - i * 12}%` }} />
                        <Skeleton className="h-2.5 w-24" />
                    </div>
                    <Skeleton className="h-3 w-14" />
                </div>
            ))}
        </div>
    );
}
