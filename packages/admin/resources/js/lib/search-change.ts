/** How long typing pauses before a list searches by itself (Enter searches at once). */
export const SEARCH_DEBOUNCE_MS = 400;

/**
 * What a change to a list's search box does: 'now' when the box was emptied (its ×, Esc,
 * or deleting the text) while the list is searched, so the full list comes back at once;
 * 'later' for typing (debounced); 'none' when the list already shows that search.
 */
export function searchChange(typed: string, current: string | null | undefined): 'now' | 'later' | 'none' {
    const next = typed.trim();
    if (next === (current ?? '').trim()) return 'none';

    return next === '' ? 'now' : 'later';
}
