/*
 * The site search box's live results (packages/cms/resources/site/search-box.js, printed by
 * <x-sunrice-cms::search-box>), run in a small fake DOM: what it asks the server and when, what it
 * shows, and the keyboard.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../packages/cms/resources/site/search-box.js', import.meta.url), 'utf8');

type Listener = (event: FakeEvent) => void;

class FakeEvent {
    type: string;
    bubbles = false;
    defaultPrevented = false;
    target: El | null = null;
    constructor(type: string, init: Record<string, unknown> = {}) { this.type = type; Object.assign(this, init); }
    preventDefault() { this.defaultPrevented = true; }
}

class El {
    attrs = new Map<string, string>();
    children: El[] = [];
    parent: El | null = null;
    hidden = false;
    textContent = '';
    value = '';
    selectionStart = 0;
    selectionEnd = 0;
    classes = new Set<string>();
    listeners = new Map<string, Listener[]>();
    html = '';
    classList = {
        add: (name: string) => this.classes.add(name),
        remove: (name: string) => this.classes.delete(name),
        contains: (name: string) => this.classes.has(name),
    };
    tag: string;
    constructor(tag: string, attrs: Record<string, string> = {}, children: El[] = []) {
        this.tag = tag;
        for (const [name, value] of Object.entries(attrs)) this.setAttribute(name, value);
        children.forEach((child) => this.append(child));
    }
    get id() { return this.attrs.get('id') ?? ''; }
    set id(value: string) { this.attrs.set('id', value); }
    getAttribute(name: string) { return this.attrs.has(name) ? this.attrs.get(name)! : null; }
    setAttribute(name: string, value: string) { if (name === 'hidden') this.hidden = true; else this.attrs.set(name, String(value)); }
    removeAttribute(name: string) { this.attrs.delete(name); }
    append(child: El) { child.parent = this; this.children.push(child); }
    descendants(): El[] { return this.children.flatMap((child) => [child, ...child.descendants()]); }
    matches(selector: string) {
        const m = /^\[([\w-]+)(?:="([^"]*)")?\]$/.exec(selector);
        if (!m) throw new Error(`Unsupported selector ${selector}`);
        return this.attrs.has(m[1]) && (m[2] === undefined || this.attrs.get(m[1]) === m[2]);
    }
    querySelectorAll(selector: string) { return this.descendants().filter((el) => el.matches(selector)); }
    querySelector(selector: string) { return this.querySelectorAll(selector)[0] ?? null; }
    contains(other: El | null): boolean { for (let el = other; el; el = el.parent) if (el === this) return true; return false; }
    set innerHTML(html: string) {
        // The server's options: <li … role="option" data-url="…">…</li>, top level only.
        this.html = html;
        this.children = [];
        for (const [, attributes] of html.matchAll(/<li\b([^>]*)>/g)) {
            const attrs: Record<string, string> = {};
            for (const [, name, value] of attributes.matchAll(/([\w-]+)="([^"]*)"/g)) attrs[name] = value;
            this.append(new El('li', attrs));
        }
    }
    get innerHTML() { return this.html; }
    addEventListener(type: string, listener: Listener) { this.listeners.set(type, [...(this.listeners.get(type) ?? []), listener]); }
    dispatchEvent(event: FakeEvent) {
        event.target ??= this;
        for (let el: El | null = this; el; el = event.bubbles ? el.parent : null) {
            (el.listeners.get(event.type) ?? []).forEach((listener) => listener(event));
        }
        return !event.defaultPrevented;
    }
    scrollIntoView() {}
    setSelectionRange(start: number, end: number) { this.selectionStart = start; this.selectionEnd = end; }
}

type Answer = { ok: boolean; json: () => Promise<unknown> };

function setUp(attrs: Record<string, string> = {}) {
    const input = new El('input', { id: 'sunrice-search', 'data-sunrice-search-input': '', role: 'combobox', 'aria-expanded': 'false' });
    const list = new El('ul', { id: 'sunrice-search-results', role: 'listbox', 'data-sunrice-search-results': '' });
    const empty = new El('p', { 'data-sunrice-search-empty': '', hidden: '' });
    const suggestion = new El('a', { 'data-sunrice-search-suggestion': '', hidden: '' });
    const all = new El('a', { 'data-sunrice-search-all': '', hidden: '' });
    const panel = new El('div', { 'data-sunrice-search-panel': '', hidden: '' }, [list, empty, suggestion, all]);
    const status = new El('p', { role: 'status', 'data-sunrice-search-status': '' });
    const form = new El('form', { 'data-sunrice-search-box': 'https://site.test/search/suggestions', 'data-locale': 'id', 'data-delay': '350', ...attrs }, [input, panel, status]);
    const body = new El('body', {}, [form]);

    let now = 0;
    let timers: { at: number; run: () => void; id: number }[] = [];
    let nextId = 1;
    const requests: { url: string; signal: AbortSignal; resolve: (answer: Answer) => void; reject: (error: unknown) => void }[] = [];
    const assigned: string[] = [];
    const events: FakeEvent[] = [];
    form.addEventListener('sunrice:search', (event) => events.push(event));

    const window = {
        location: { href: 'https://site.test/id/blog', assign: (url: string) => assigned.push(url) },
        URL,
        AbortController,
        CustomEvent: class extends FakeEvent { constructor(type: string, init: Record<string, unknown> = {}) { super(type, init); } },
        fetch: (url: string, options: { signal: AbortSignal }) => new Promise<Answer>((resolve, reject) => {
            requests.push({ url, signal: options.signal, resolve, reject });
            options.signal?.addEventListener('abort', () => reject(new Error('aborted')));
        }),
    };
    const document = { readyState: 'complete', querySelectorAll: (selector: string) => body.querySelectorAll(selector), addEventListener() {} };
    runInNewContext(source, {
        window,
        document,
        setTimeout: (run: () => void, ms: number) => { const id = nextId++; timers.push({ at: now + ms, run, id }); return id; },
        clearTimeout: (id: number) => { timers = timers.filter((timer) => timer.id !== id); },
    });

    const type = (value: string) => { input.value = value; input.dispatchEvent(new FakeEvent('input')); };
    const key = (name: string) => { const event = new FakeEvent('keydown', { key: name }); input.dispatchEvent(event); return event; };
    const wait = (ms: number) => {
        now += ms;
        const due = timers.filter((timer) => timer.at <= now);
        timers = timers.filter((timer) => timer.at > now);
        due.forEach((timer) => timer.run());
    };
    const answer = async (index: number, data: unknown, ok = true) => {
        requests[index].resolve({ ok, json: async () => data });
        for (let i = 0; i < 5; i++) await new Promise((resolve) => setImmediate(resolve));
    };

    return { form, input, list, panel, empty, suggestion, all, status, requests, assigned, events, type, key, wait, answer };
}

const two = {
    count: 7, message: '7 hasil', url: 'https://site.test/id/search?q=kopi', more: 'Lihat semua 7 hasil',
    suggestion: null, suggestion_url: null, suggestion_message: null,
    html: '<li class="sunrice-search-box__option" role="option" aria-selected="false" data-url="https://site.test/id/blog/kopi"><a>…</a></li>'
        + '<li class="sunrice-search-box__option" role="option" aria-selected="false" data-url="https://site.test/id/blog/teh"><a>…</a></li>',
};

test('asks once typing pauses, with the language and collections, and cancels what\'s stale', async () => {
    const box = setUp({ 'data-collection': 'blog,help' });
    box.type('k');
    box.wait(1000);
    assert.equal(box.requests.length, 0); // one character: not yet

    box.type('ko');
    box.wait(200);
    box.type('kop');
    box.wait(200);
    box.type('kopi');
    box.wait(349);
    assert.equal(box.requests.length, 0);
    box.wait(1);
    assert.equal(box.requests.length, 1);
    const url = new URL(box.requests[0].url);
    assert.equal(url.pathname, '/search/suggestions');
    assert.equal(url.searchParams.get('q'), 'kopi');
    assert.equal(url.searchParams.get('locale'), 'id');
    assert.equal(url.searchParams.get('collection'), 'blog,help');

    // Typing on aborts the request in flight; its answer, if it comes, is ignored.
    box.type('kopi susu');
    assert.equal(box.requests[0].signal.aborted, true);
    box.wait(350);
    assert.equal(new URL(box.requests[1].url).searchParams.get('q'), 'kopi susu');
    await box.answer(1, two);
    assert.equal(box.panel.hidden, false);
});

test('shows the results, the count for screen readers and a link to all of them', async () => {
    const box = setUp();
    box.type('kopi');
    box.wait(350);
    await box.answer(0, two);

    assert.equal(box.panel.hidden, false);
    assert.equal(box.input.getAttribute('aria-expanded'), 'true');
    const options = box.list.querySelectorAll('[role="option"]');
    assert.deepEqual(options.map((option) => option.id), ['sunrice-search-option-0', 'sunrice-search-option-1']);
    assert.equal(box.status.textContent, '7 hasil');
    assert.equal(box.all.hidden, false);
    assert.equal(box.all.getAttribute('href'), 'https://site.test/id/search?q=kopi');
    assert.equal(box.all.textContent, 'Lihat semua 7 hasil');
    assert.equal(box.empty.hidden, true);
    assert.equal(box.suggestion.hidden, true);
    assert.equal(box.events.length, 1);
    assert.deepEqual({ ...(box.events[0] as unknown as { detail: object }).detail }, { query: 'kopi', count: 7, suggestion: null });
});

test('ignores an answer to what is no longer typed', async () => {
    const box = setUp();
    box.type('kopi');
    box.wait(350);
    box.input.value = 'teh'; // changed, its input event not handled yet
    await box.answer(0, two);
    assert.equal(box.panel.hidden, true);
    assert.equal(box.list.children.length, 0);
});

test('offers "Did you mean" when nothing matches, and says when there is nothing', async () => {
    const box = setUp();
    box.type('kopu');
    box.wait(350);
    await box.answer(0, { count: 0, message: 'Tidak ada hasil untuk “kopu”', url: 'https://site.test/id/search?q=kopu', html: '', suggestion: 'kopi', suggestion_url: 'https://site.test/id/search?q=kopi', suggestion_message: 'Mungkin maksud Anda “kopi”?' });

    assert.equal(box.panel.hidden, false);
    assert.equal(box.suggestion.hidden, false);
    assert.equal(box.suggestion.textContent, 'Mungkin maksud Anda “kopi”?');
    assert.equal(box.suggestion.getAttribute('href'), 'https://site.test/id/search?q=kopi');
    assert.equal(box.empty.hidden, false);
    assert.equal(box.empty.textContent, 'Tidak ada hasil untuk “kopu”');
    assert.equal(box.all.hidden, true);
    assert.equal(box.status.textContent, 'Tidak ada hasil untuk “kopu” Mungkin maksud Anda “kopi”?');

    box.type('zzzz');
    box.wait(350);
    await box.answer(1, { count: 0, message: 'Tidak ada hasil untuk “zzzz”', url: 'https://site.test/id/search?q=zzzz', html: '', suggestion: null });
    assert.equal(box.empty.hidden, false);
    assert.equal(box.empty.textContent, 'Tidak ada hasil untuk “zzzz”');
    assert.equal(box.suggestion.hidden, true);
});

test('moves through the results with the arrow keys, opens one with Enter and closes with Escape', async () => {
    const box = setUp();
    box.type('kopi');
    box.wait(350);
    await box.answer(0, two);
    const [first, second] = box.list.querySelectorAll('[role="option"]');

    assert.equal(box.key('ArrowDown').defaultPrevented, true);
    assert.equal(box.input.getAttribute('aria-activedescendant'), first.id);
    assert.equal(first.getAttribute('aria-selected'), 'true');
    assert.equal(first.classList.contains('is-active'), true);
    box.key('ArrowDown');
    assert.equal(box.input.getAttribute('aria-activedescendant'), second.id);
    assert.equal(first.getAttribute('aria-selected'), 'false');
    box.key('ArrowDown'); // past the last: back in the input
    assert.equal(box.input.getAttribute('aria-activedescendant'), null);
    box.key('ArrowUp'); // from the input: the last
    assert.equal(box.input.getAttribute('aria-activedescendant'), second.id);

    const enter = box.key('Enter');
    assert.equal(enter.defaultPrevented, true);
    assert.deepEqual(box.assigned, ['https://site.test/id/blog/teh']);

    assert.equal(box.key('Escape').defaultPrevented, true);
    assert.equal(box.panel.hidden, true);
    assert.equal(box.input.getAttribute('aria-expanded'), 'false');
    assert.equal(box.input.getAttribute('aria-activedescendant'), null);
    // Enter with nothing chosen: the form searches as usual.
    assert.equal(box.key('Enter').defaultPrevented, false);
    // ↓ opens them again.
    box.key('ArrowDown');
    assert.equal(box.panel.hidden, false);
});

test('closes when focus leaves the box, and an error or a cleared box shows nothing', async () => {
    const box = setUp();
    box.type('kopi');
    box.wait(350);
    await box.answer(0, two);
    box.form.dispatchEvent(Object.assign(new FakeEvent('focusout'), { relatedTarget: box.all }));
    assert.equal(box.panel.hidden, false); // still inside
    box.form.dispatchEvent(Object.assign(new FakeEvent('focusout'), { relatedTarget: null }));
    assert.equal(box.panel.hidden, true);

    box.type('teh');
    box.wait(350);
    await box.answer(1, {}, false); // 429 and the like
    assert.equal(box.panel.hidden, true);

    box.type('');
    assert.equal(box.list.children.length, 0);
    assert.equal(box.status.textContent, '');
});

test('puts the cursor at the end of what was typed when the box gets focus again', async () => {
    const box = setUp();
    box.input.value = 'kopi susu';
    box.input.dispatchEvent(new FakeEvent('focus'));
    assert.equal(box.input.selectionStart, 9);
    assert.equal(box.input.selectionEnd, 9);
    // A selection of the visitor's own is left alone.
    box.input.setSelectionRange(0, 4);
    box.input.dispatchEvent(new FakeEvent('focus'));
    assert.equal(box.input.selectionEnd, 4);
});
