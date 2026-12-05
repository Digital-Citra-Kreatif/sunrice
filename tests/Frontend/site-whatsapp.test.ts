import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import vm from 'node:vm';

/*
 * The inline script of <x-sunrice-cms::whatsapp> (packages/cms/resources/site/whatsapp.js): what a kept page
 * can't know (the visitor's query string, the document title) is filled in the browser, and sunrice:whatsapp
 * events rebuild the link.
 */
const source = readFileSync(new URL('../../packages/cms/resources/site/whatsapp.js', import.meta.url), 'utf8');

type Listener = (event: { detail?: unknown }) => void;

class FakeLink {
    attributes = new Map<string, string>();
    listeners = new Map<string, Listener[]>();
    [key: string]: unknown;
    constructor(attributes: Record<string, string>) {
        Object.entries(attributes).forEach(([name, value]) => this.attributes.set(name, value));
    }
    getAttribute(name: string): string | null {
        return this.attributes.get(name) ?? null;
    }
    setAttribute(name: string, value: string): void {
        this.attributes.set(name, value);
    }
    addEventListener(type: string, listener: Listener): void {
        this.listeners.set(type, [...(this.listeners.get(type) ?? []), listener]);
    }
    dispatch(type: string, detail: unknown): void {
        (this.listeners.get(type) ?? []).forEach((listener) => listener({ detail }));
    }
}

function load(links: FakeLink[], search = '', title = 'Contact | Acme') {
    const document = {
        readyState: 'complete',
        title,
        querySelectorAll: () => links,
        addEventListener: () => {},
    };
    const window: Record<string, unknown> = { location: { search, href: 'https://acme.test/sofa' + search } };
    vm.runInNewContext(source, { window, document, URL, URLSearchParams, WeakMap, Object, JSON, String, Array, encodeURIComponent });

    return window.SunriceWhatsApp as {
        fill: (template: string, values: Record<string, string>) => string;
    };
}

function link(data: Record<string, unknown>): FakeLink {
    return new FakeLink({ href: 'https://wa.me/6281234567890', 'data-sunrice-whatsapp': JSON.stringify(data) });
}

function text(link: FakeLink): string {
    const href = link.getAttribute('href') ?? '';

    return decodeURIComponent(href.split('?text=')[1] ?? '');
}

test('fills placeholders as the server does, dropping empty ones', () => {
    const api = load([]);
    assert.equal(api.fill("Hi, I'm interested in {product} ({variant}) — {price}\nSKU: {sku}\nQuantity: {quantity}\n{url}", { product: 'Sofa', variant: '', quantity: '2', url: 'https://acme.test/sofa' }),
        "Hi, I'm interested in Sofa\nQuantity: 2\nhttps://acme.test/sofa");
    assert.equal(api.fill('{product} — {price}\n-- signed -', { product: 'Sofa' }), 'Sofa\n-- signed -');
    assert.equal(api.fill('{nope} Hello {title}', { title: 'Home' }), 'Hello Home');
});

test('keeps only the listed query parameters in {url} and reads {query.NAME} from the visitor\'s address', () => {
    const a = link({ phone: '6281234567890', message: 'Re {title} [{query.utm_source}]: {url}', values: { title: 'Sofa', url: 'https://acme.test/sofa' }, query: ['variant', 'utm_source'], documentTitle: false });
    load([a], '?variant=3&secret=x&utm_source=ig');
    assert.equal(a.getAttribute('href')?.startsWith('https://wa.me/6281234567890?text='), true);
    assert.equal(text(a), 'Re Sofa [ig]: https://acme.test/sofa?variant=3&utm_source=ig');
});

test('uses the document title when the server had none, and rebuilds on sunrice:whatsapp', () => {
    const a = link({ phone: '6281234567890', message: 'About {title} ({variant}) {quantity}: {url}', values: { title: '', url: 'https://acme.test/sofa?variant=1' }, query: [], documentTitle: true });
    load([a]);
    assert.equal(text(a), 'About Contact | Acme: https://acme.test/sofa?variant=1');

    a.dispatch('sunrice:whatsapp', { values: { variant: 'Charcoal', quantity: '2', url: 'https://acme.test/sofa?variant=7' } });
    assert.equal(text(a), 'About Contact | Acme (Charcoal) 2: https://acme.test/sofa?variant=7');
    a.dispatch('sunrice:whatsapp', { values: { quantity: '3' } });
    assert.equal(text(a), 'About Contact | Acme (Charcoal) 3: https://acme.test/sofa?variant=7');
});

test('leaves a link with a bad number alone', () => {
    const a = link({ phone: 'javascript:alert(1)', message: 'Hi', values: {}, query: [] });
    load([a]);
    assert.equal(a.getAttribute('href'), 'https://wa.me/6281234567890');
});
