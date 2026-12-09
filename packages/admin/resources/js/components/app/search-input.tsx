import * as React from 'react';
import { Search, X } from 'lucide-react';

import { Input } from '@/components/ui/input';
import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { SEARCH_DEBOUNCE_MS, searchChange } from '@/lib/search-change';

type Props = {
    /** The search the list shows now (its query). */
    value: string | null | undefined;
    /** Run the search: after a pause while typing, at once on Enter, and at once with '' when the box is emptied. */
    onSearch: (search: string) => void;
    placeholder?: string;
    'aria-label'?: string;
    /** Classes for the wrapper (its width). */
    className?: string;
};

/**
 * A list's search box, one for every list: typing searches after a pause, Enter at once, and
 * emptying the box (our own ×, Esc, or deleting the text) shows the full list straight away.
 * The browser's own × is hidden. Shared with plugins as `SearchInput` in @imajiner/admin-sdk/ui.
 */
export function SearchInput({ value, onSearch, placeholder, className, ...rest }: Props) {
    const applied = value ?? '';
    const [text, setText] = React.useState(applied);
    const input = React.useRef<HTMLInputElement>(null);
    const timer = React.useRef<number | undefined>(undefined);
    const last = React.useRef(applied);
    const latest = React.useRef(onSearch);
    latest.current = onSearch;

    const stop = () => {
        window.clearTimeout(timer.current);
        timer.current = undefined;
    };
    const run = (search: string) => {
        stop();
        if (search === last.current.trim()) return;
        last.current = search;
        latest.current(search);
    };

    // Back/forward or another control changes the list's search: show it unless the user is typing.
    React.useEffect(() => {
        last.current = applied;
        if (document.activeElement !== input.current) setText(applied);
    }, [applied]);
    React.useEffect(() => stop, []);

    const change = (typed: string) => {
        setText(typed);
        stop();
        const when = searchChange(typed, last.current);
        if (when === 'now') run('');
        if (when === 'later') timer.current = window.setTimeout(() => run(typed.trim()), SEARCH_DEBOUNCE_MS);
    };

    return (
        <form role="search" className={cn('relative w-full max-w-xs', className)} onSubmit={(e) => { e.preventDefault(); run(text.trim()); }}>
            <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground" />
            <Input ref={input} type="search" value={text} placeholder={placeholder ?? t('Search…')} aria-label={rest['aria-label'] ?? t('Search')}
                className="pr-9 pl-9 [&::-webkit-search-cancel-button]:hidden [&::-webkit-search-cancel-button]:appearance-none [&::-webkit-search-decoration]:appearance-none"
                onChange={(e: React.ChangeEvent<HTMLInputElement>) => change(e.target.value)}
                onBlur={() => { if (timer.current !== undefined) run(text.trim()); }}
                onKeyDown={(e: React.KeyboardEvent) => { if (e.key === 'Escape' && text !== '') { e.preventDefault(); change(''); } }} />
            {text !== '' && (
                <button type="button" aria-label={t('Clear search')}
                    onClick={() => { change(''); input.current?.focus(); }}
                    className="absolute top-1/2 right-1.5 inline-flex size-7 -translate-y-1/2 items-center justify-center rounded-md text-muted-foreground hover:bg-accent hover:text-accent-foreground focus-visible:ring-2 focus-visible:ring-ring/50 focus-visible:outline-none">
                    <X className="size-4" />
                </button>
            )}
        </form>
    );
}
