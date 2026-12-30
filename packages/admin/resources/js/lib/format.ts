import { panelLocale } from '@/lib/i18n';

const DAY: Intl.DateTimeFormatOptions = { day: 'numeric', month: 'short', year: 'numeric' };
const TIME: Intl.DateTimeFormatOptions = { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' };

/** The language dates are written in: the panel's, with English as British, so the day always comes first. */
export function dateLocale(locale: string | undefined = panelLocale()): string | undefined {
    return locale === 'en' ? 'en-GB' : locale;
}

function show(value: string | Date | null | undefined, options: Intl.DateTimeFormatOptions, locale?: string): string {
    if (!value) return '—';
    // A date without a time is that day here, not midnight in UTC (the day before, west of it).
    const date = new Date(typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value) ? `${value}T00:00` : value);

    return Number.isNaN(date.getTime()) ? '—' : date.toLocaleString(dateLocale(locale), options);
}

/** "19 Oct 2026", "19 Okt 2026" in Indonesian; "—" without a date. Shared with plugins in @imajiner/admin-sdk/ui. */
export function formatDate(value: string | Date | null | undefined, locale?: string): string {
    return show(value, DAY, locale);
}

/** "19 Oct 2026, 14:30", "19 Okt 2026, 14.30" in Indonesian; "—" without a date. Shared with plugins in @imajiner/admin-sdk/ui. */
export function formatDateTime(value: string | Date | null | undefined, locale?: string): string {
    return show(value, { ...DAY, ...TIME }, locale);
}

/** "14:30", "14.30" in Indonesian; "—" without a date. Shared with plugins in @imajiner/admin-sdk/ui. */
export function formatTime(value: string | Date | null | undefined, locale?: string): string {
    return show(value, TIME, locale);
}
