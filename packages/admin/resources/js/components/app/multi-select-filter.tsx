import * as React from 'react';
import { ChevronDown } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { type FilterOption, filterSelection, filterSummary, sameValues, toggleAllFilterValues, toggleFilterValue } from '@/lib/filter-values';
import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';

/** Past this many options, a box to find one. */
const FIND_FROM = 8;

/**
 * A list filter of checkboxes: tick one or several options, then Apply
 * (Clear chooses none, which lists everything). The button says the label,
 * the option when one is chosen, or how many.
 *
 * With two or more options, a tri-state "Select all" box heads the list
 * (ticked, a dash when some are, empty when none) with "3 of 8": it ticks
 * them all, or unticks them all when all are. While searching it acts on the
 * options shown ("Select all shown"). It changes the draft; Apply applies.
 *
 * Restyle it with `className` (the button) and `contentClassName` (the
 * panel), or through its `data-slot`s: multi-select-filter,
 * multi-select-filter-content, -all, -count, -options, -option and -actions.
 */
export function MultiSelectFilter({ label, options, value, onChange, className, contentClassName, id }: {
    /** What is filtered ("Source"): the button's text and the panel's name. */
    label: string;
    options: FilterOption[];
    /** The chosen values (none: everything). */
    value: string[];
    onChange: (values: string[]) => void;
    className?: string;
    contentClassName?: string;
    id?: string;
}) {
    const [open, setOpen] = React.useState(false);
    const [draft, setDraft] = React.useState<string[]>(value);
    const [find, setFind] = React.useState('');
    const generatedId = React.useId();
    const base = id ?? `filter-${generatedId}`;
    const summary = filterSummary(value, options);
    // A value no option has (a link to someone no longer listed): kept and shown.
    const all = [...options, ...value.filter((v) => !options.some((option) => option.value === v)).map((v) => ({ value: v, label: v }))];
    const finding = find.trim() !== '';
    const shown = finding ? all.filter((option) => option.label.toLocaleLowerCase().includes(find.trim().toLocaleLowerCase())) : all;
    const selection = filterSelection(draft, shown);

    const toggleOpen = (next: boolean) => {
        if (next) {
            setDraft(value);
            setFind('');
        }
        setOpen(next);
    };
    const apply = (values: string[]) => {
        setOpen(false);
        if (!sameValues(values, value)) onChange(values);
    };

    return (
        <Popover open={open} onOpenChange={toggleOpen}>
            <PopoverTrigger asChild>
                <Button id={base} variant="outline" data-slot="multi-select-filter" data-active={value.length > 0 ? '' : undefined}
                    aria-label={summary.count > 0 ? t(':filter: :count chosen', { filter: label, count: summary.count }) : label}
                    className={cn('max-w-72 justify-between font-normal', className)}>
                    <span className="truncate">
                        {summary.text !== null ? <><span className="text-muted-foreground">{label}:</span> {summary.text}</> : label}
                    </span>
                    {summary.count > 1 && <Badge variant="secondary" className="px-1.5">{summary.count}</Badge>}
                    <ChevronDown className="opacity-50" />
                </Button>
            </PopoverTrigger>
            <PopoverContent align="start" data-slot="multi-select-filter-content" aria-label={label} className={cn('flex w-64 flex-col gap-2 p-2', contentClassName)}>
                {all.length > FIND_FROM && (
                    <Input value={find} onChange={(event) => setFind(event.target.value)} placeholder={t('Search…')} aria-label={t('Find in :filter', { filter: label })} className="h-8" />
                )}
                {shown.length > 1 && (
                    <label htmlFor={`${base}-all`} data-slot="multi-select-filter-all"
                        className="flex cursor-pointer items-center gap-2 rounded-md border-b px-2 py-1.5 text-sm font-medium hover:bg-accent hover:text-accent-foreground">
                        <Checkbox id={`${base}-all`} checked={selection.state} aria-describedby={`${base}-count`}
                            onCheckedChange={() => setDraft((current) => toggleAllFilterValues(current, shown, all))} />
                        <span className="truncate">{finding ? t('Select all shown') : t('Select all')}</span>
                        <span id={`${base}-count`} data-slot="multi-select-filter-count" className="ml-auto shrink-0 text-xs font-normal text-muted-foreground tabular-nums">
                            {t(':count of :total', { count: selection.count, total: selection.total })}
                        </span>
                    </label>
                )}
                <div role="group" aria-label={label} data-slot="multi-select-filter-options" className="flex max-h-64 flex-col overflow-y-auto">
                    {shown.length === 0 && <p className="px-2 py-1.5 text-sm text-muted-foreground">{t('Nothing matches.')}</p>}
                    {shown.map((option, index) => {
                        const optionId = `${base}-option-${index}`;
                        return (
                            <label key={option.value} htmlFor={optionId} data-slot="multi-select-filter-option"
                                className="flex cursor-pointer items-center gap-2 rounded-md px-2 py-1.5 text-sm hover:bg-accent hover:text-accent-foreground">
                                <Checkbox id={optionId} checked={draft.includes(option.value)} onCheckedChange={() => setDraft((current) => toggleFilterValue(current, option.value, all))} />
                                <span className="truncate">{option.label}</span>
                            </label>
                        );
                    })}
                </div>
                <div data-slot="multi-select-filter-actions" className="flex items-center justify-end gap-2 border-t pt-2">
                    <Button type="button" variant="ghost" size="sm" disabled={draft.length === 0 && value.length === 0} onClick={() => apply([])}>{t('Clear')}</Button>
                    <Button type="button" size="sm" onClick={() => apply(draft)}>{t('Apply')}</Button>
                </div>
            </PopoverContent>
        </Popover>
    );
}
