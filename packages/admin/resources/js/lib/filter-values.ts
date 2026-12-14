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
