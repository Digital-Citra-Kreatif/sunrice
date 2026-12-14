/**
 * The query string of a list's state: values that are empty (null, '')
 * or the same as their default are left out, and keys can be renamed
 * (`perPage` → `per_page`). A list (a multiple filter's values) is
 * comma-separated (as filterParam in filter-values.ts
 * does; a list when a value has a comma), and left out when empty.
 *
 *     queryParams({ search: '', perPage: 100 }, { perPage: 50 }, { perPage: 'per_page' }) // { per_page: 100 }
 */
export function queryParams(
    state: object,
    defaults: Record<string, string | number | boolean | null> = {},
    names: Record<string, string> = {},
): Record<string, string | number | string[]> {
    const params: Record<string, string | number | string[]> = {};
    for (const [key, value] of Object.entries(state) as [string, unknown][]) {
        if (Array.isArray(value)) {
            const values = value.filter((item): item is string => typeof item === 'string' && item !== '');
            if (values.length > 0) params[names[key] ?? key] = values.some((item) => item.includes(',')) ? values : values.join(',');
            continue;
        }
        if (value === null || value === undefined || value === '' || value === false || value === defaults[key]) continue;
        if (typeof value !== 'string' && typeof value !== 'number' && value !== true) continue;
        params[names[key] ?? key] = value === true ? 1 : value;
    }

    return params;
}
