import * as React from 'react';
import { Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';

export interface ListFooterProps {
    from: number | null;
    to: number | null;
    total: number;
    page: number;
    pages: number;
    prevUrl: string | null;
    nextUrl: string | null;
    /** The page size, for a list where one chooses it. */
    perPage?: { value: number; options: number[]; onChange: (perPage: number) => void };
    /** What an empty list says instead of the numbers ("No rows"). */
    empty?: string;
    className?: string;
}

/**
 * The foot of a list's card: which rows are shown and how many there are, the page size, and the
 * pages when there's more than one. Shared with plugins as `ListFooter` in @imajiner/admin-sdk/ui.
 */
export function ListFooter({ from, to, total, page, pages, prevUrl, nextUrl, perPage, empty, className }: ListFooterProps) {
    return (
        <div className={cn('flex flex-wrap items-center justify-between gap-4 border-t px-6 py-3 text-sm text-muted-foreground', className)}>
            <div className="flex items-center gap-4">
                <span>{from === null ? (empty ?? t('No rows')) : t(':from–:to of :total', { from, to, total })}</span>
                {perPage && total > (perPage.options[0] ?? 0) && (
                    <Select value={String(perPage.value)} onValueChange={(value) => perPage.onChange(Number(value))}>
                        <SelectTrigger className="h-8 w-auto" aria-label={t('Rows per page')}><SelectValue /></SelectTrigger>
                        <SelectContent>
                            {perPage.options.map((option) => <SelectItem key={option} value={String(option)}>{t(':count per page', { count: option })}</SelectItem>)}
                        </SelectContent>
                    </Select>
                )}
            </div>
            {/* Also on a page emptied by deleting its last row: the way back. */}
            {(pages > 1 || prevUrl) && (
                <div className="flex items-center gap-2">
                    <span>{t('Page :page of :pages', { page, pages })}</span>
                    <PageLink url={prevUrl} label={t('Previous page')}><ChevronLeft className="rtl:-scale-x-100" /></PageLink>
                    <PageLink url={nextUrl} label={t('Next page')}><ChevronRight className="rtl:-scale-x-100" /></PageLink>
                </div>
            )}
        </div>
    );
}

function PageLink({ url, label, children }: { url: string | null; label: string; children: React.ReactNode }) {
    return url ? (
        <Button variant="outline" size="icon" className="size-8" asChild>
            <Link href={url} preserveScroll aria-label={label}>{children}</Link>
        </Button>
    ) : (
        <Button variant="outline" size="icon" className="size-8" disabled aria-label={label}>{children}</Button>
    );
}

/**
 * What a list says when its search or filters leave nothing, with the way out.
 * Shared with plugins as `NothingMatches` in @imajiner/admin-sdk/ui.
 */
export function NothingMatches({ onClear }: { onClear: () => void }) {
    return (
        <span className="flex flex-col items-center gap-2">
            {t('Nothing matches.')}
            <Button type="button" variant="outline" size="sm" onClick={onClear}><X /> {t('Clear filters')}</Button>
        </span>
    );
}
