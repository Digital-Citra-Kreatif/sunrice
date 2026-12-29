import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';

const read = (path: string) => readFile(new URL(`../../packages/admin/resources/${path}`, import.meta.url), 'utf8');

/** The contrast of two greys written as oklch(L 0 0): their luminance is L cubed. */
const contrast = (a: number, b: number) => (Math.max(a, b) ** 3 + 0.05) / (Math.min(a, b) ** 3 + 0.05);

test('a tab that isn\'t selected is readable, light and dark', async () => {
    const tabs = await read('js/components/ui/tabs.tsx');
    // The token on the list's bg-muted, not a faded foreground.
    assert.match(tabs, /whitespace-nowrap text-muted-foreground /);
    assert.doesNotMatch(tabs, /text-(muted-)?foreground\/\d/);

    const css = await read('css/admin.css');
    const values = (name: string) => [...css.matchAll(new RegExp(`--${name}: oklch\\(([\\d.]+) 0 0\\)`, 'g'))].map((match) => Number(match[1]));
    const [backgrounds, texts] = [values('muted'), values('muted-foreground')];
    assert.equal(backgrounds.length, 2);
    assert.equal(texts.length, 2);
    for (const i of [0, 1]) assert.ok(contrast(backgrounds[i]!, texts[i]!) >= 4.5, `${backgrounds[i]} on ${texts[i]}`);
});

type Rgb = [number, number, number];

/** An oklch() colour as linear light, clipped to what a screen shows. */
function linear(l: number, c: number, h: number): Rgb {
    const a = c * Math.cos((h * Math.PI) / 180);
    const b = c * Math.sin((h * Math.PI) / 180);
    const x = (l + 0.3963377774 * a + 0.2158037573 * b) ** 3;
    const y = (l - 0.1055613458 * a - 0.0638541728 * b) ** 3;
    const z = (l - 0.0894841775 * a - 1.291485548 * b) ** 3;
    const clip = (value: number) => Math.min(1, Math.max(0, value));

    return [
        clip(4.0767416621 * x - 3.3077115913 * y + 0.2309699292 * z),
        clip(-1.2684380046 * x + 2.6097574011 * y - 0.3413193965 * z),
        clip(-0.0041960863 * x - 0.7034186147 * y + 1.707614701 * z),
    ];
}
const encode = (v: number) => (v <= 0.0031308 ? 12.92 * v : 1.055 * v ** (1 / 2.4) - 0.055);
const decode = (v: number) => (v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4);
/** A see-through colour on another, mixed as a browser does. */
const over = (top: Rgb, alpha: number, under: Rgb): Rgb => top.map((v, i) => decode(encode(v) * alpha + encode(under[i]!) * (1 - alpha))) as Rgb;
const luminance = ([r, g, b]: Rgb) => 0.2126 * r + 0.7152 * g + 0.0722 * b;

test('a status badge is readable on the page, in a hovered row and in a ticked one', async () => {
    const [badge, table, css, palette] = await Promise.all([
        read('js/components/ui/badge.tsx'), read('js/components/ui/table.tsx'), read('css/admin.css'),
        readFile(new URL('../../node_modules/tailwindcss/theme.css', import.meta.url), 'utf8'),
    ]);
    const colour = (name: string): Rgb => {
        const [, l, c, h] = new RegExp(`--color-${name}: oklch\\(([\\d.]+)% ([\\d.]+) ([\\d.]+)\\)`).exec(palette)!;
        return linear(Number(l) / 100, Number(c), Number(h));
    };
    const token = (name: string, dark: number): Rgb => linear(Number([...css.matchAll(new RegExp(`--${name}: oklch\\(([\\d.]+) 0 0\\)`, 'g'))][dark]![1]), 0, 0);
    assert.match(table, /hover:bg-muted\/40 .*data-\[state=selected\]:bg-accent-tint/);

    for (const dark of [0, 1]) {
        const card = token('card', dark);
        const surfaces = { page: token('background', dark), card, hovered: over(token('muted', dark), 0.4, card), ticked: over(token('primary', dark), dark ? 0.1 : 0.07, card) };
        for (const variant of ['success', 'warning']) {
            const classes = new RegExp(`${variant}:\\s*"([^"]+)"`).exec(badge)![1]!;
            const prefix = dark ? 'dark:' : '(?:^| )';
            const [, fill, alpha] = new RegExp(`${prefix}bg-([a-z]+-\\d+)/(\\d+)`).exec(classes)!;
            const [, text] = new RegExp(`${prefix}text-([a-z]+-\\d+)`).exec(classes)!;
            for (const [name, surface] of Object.entries(surfaces)) {
                const [a, b] = [luminance(colour(text!)), luminance(over(colour(fill!), Number(alpha) / 100, surface))];
                const ratio = (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
                assert.ok(ratio >= 4.5, `${variant}, ${dark ? 'dark' : 'light'}, ${name}: ${ratio.toFixed(2)}`);
            }
        }
    }
});

test('the panel under a row of tabs shows that it has the focus', async () => {
    const content = /data-slot="tabs-content"\s+className=\{cn\("([^"]+)"/.exec(await read('js/components/ui/tabs.tsx'))![1]!;
    assert.match(content, /focus-visible:ring-\[3px\] focus-visible:ring-ring\/50/);
});

test('a list\'s closed filter is as wide as what it says', async () => {
    const [list, range] = await Promise.all([read('js/pages/Resources/Index.tsx'), read('js/components/resources/date-range-filter.tsx')]);
    assert.match(list, /<SelectTrigger className="w-auto max-w-full min-w-40" aria-label=\{filter\.label\}>/);
    assert.equal(range.match(/<DatePicker className="w-auto max-w-full min-w-40"/g)?.length, 2);
});
