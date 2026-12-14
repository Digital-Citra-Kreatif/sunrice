/**
 * A list filter's values in the query string, as the server reads them
 * (Sunrice\Admin\Support\FilterValues): one as it is (`source=ai`), several
 * comma-separated (`source=ai,admin`), or as an array when a value has a
 * comma of its own (`source[]=a,b&source[]=c`).
 */

export interface FilterOption {
    value: string;
    label: string;
}

/** The query value for these values: undefined for none. */
export function filterParam(values: readonly string[]): string | string[] | undefined {
    if (values.length === 0) return undefined;

    return values.some((value) => value.includes(',')) ? [...values] : values.join(',');
}

/** The values in a query value (a string, comma-separated or not, or an array). */
export function parseFilterParam(value: string | readonly string[] | null | undefined): string[] {
    const parts = typeof value === 'string' ? value.split(',') : Array.isArray(value) ? value : [];

    return [...new Set(parts.map((part) => part.trim()).filter((part) => part !== ''))];
}

/** The values with one ticked or unticked, in the options' order. */
export function toggleFilterValue(values: readonly string[], value: string, options: readonly FilterOption[]): string[] {
    const next = values.includes(value) ? values.filter((v) => v !== value) : [...values, value];
    const order = options.map((option) => option.value);

    return [...next].sort((a, b) => (order.indexOf(a) === -1 ? order.length : order.indexOf(a)) - (order.indexOf(b) === -1 ? order.length : order.indexOf(b)));
}

/**
 * What a filter's button says: its label alone with nothing chosen, the
 * option with one ("Admin"), else how many (count) beside the label.
 */
export function filterSummary(values: readonly string[], options: readonly FilterOption[]): { text: string | null; count: number } {
    if (values.length !== 1) return { text: null, count: values.length };

    return { text: options.find((option) => option.value === values[0])?.label ?? values[0] ?? null, count: 1 };
}

/** Whether two lists hold the same values, in any order. */
export function sameValues(a: readonly string[], b: readonly string[]): boolean {
    return a.length === b.length && a.every((value) => b.includes(value));
}

/**
 * How many of these options are ticked, for a "Select all" box: true when
 * all of them, 'indeterminate' when some, false when none (or no options).
 */
export function filterSelection(values: readonly string[], options: readonly FilterOption[]): { state: boolean | 'indeterminate'; count: number; total: number } {
    const count = options.filter((option) => values.includes(option.value)).length;
    const total = options.length;

    return { state: count === 0 || total === 0 ? false : count === total ? true : 'indeterminate', count, total };
}

/**
 * The values with these options (the ones shown, say) all ticked, or all
 * unticked when every one already is; values outside them are kept. In the
 * order of `order` (all the filter's options).
 */
export function toggleAllFilterValues(values: readonly string[], options: readonly FilterOption[], order: readonly FilterOption[]): string[] {
    const scope = options.map((option) => option.value);
    const next = filterSelection(values, options).state === true
        ? values.filter((value) => !scope.includes(value))
        : [...new Set([...values, ...scope])];
    const position = order.map((option) => option.value);
    const rank = (value: string) => (position.indexOf(value) === -1 ? position.length : position.indexOf(value));

    return next.sort((a, b) => rank(a) - rank(b));
}
