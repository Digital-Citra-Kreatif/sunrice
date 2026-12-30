import assert from 'node:assert/strict';
import { test } from 'node:test';
import { loadAdminModule } from './support/render.ts';

type Show = (value: string | Date | null | undefined, locale?: string) => string;
const { formatDate, formatDateTime, formatTime } = await loadAdminModule<{ formatDate: Show; formatDateTime: Show; formatTime: Show }>('lib/format.ts');
const at = new Date(2026, 9, 19, 14, 30);

test('writes a date the same way everywhere: the day first, the 24-hour clock', () => {
    assert.equal(formatDate(at, 'en'), '19 Oct 2026');
    assert.equal(formatDateTime(at.toISOString(), 'en'), '19 Oct 2026, 14:30');
    assert.equal(formatTime(at, 'en'), '14:30');
    assert.equal(formatDate(at, 'id'), '19 Okt 2026');
    assert.equal(formatDateTime(at, 'id'), '19 Okt 2026, 14.30');
    assert.equal(formatDateTime(new Date(2026, 9, 19, 0, 5), 'en'), '19 Oct 2026, 00:05');
});

test('a date without a time is that day in every time zone', () => {
    assert.equal(formatDate('2026-10-19', 'en'), '19 Oct 2026');
});

test('no date, or a broken one, is a dash', () => {
    for (const nothing of [null, undefined, '', 'soon']) {
        assert.equal(formatDate(nothing), '—');
        assert.equal(formatDateTime(nothing), '—');
    }
});
