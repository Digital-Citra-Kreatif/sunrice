import { test } from 'node:test';
import assert from 'node:assert/strict';
import { bundleFor, extendersOf, joinPath } from '../../packages/admin/resources/js/lib/bundles.ts';
import { loadAdminModule } from './support/render.ts';

const bundle = (id: string, ...pages: string[]) => ({ id, module: `/${id}.js`, styles: [], pages });

test('finds the bundle that provides a page, longest prefix first', () => {
    const bundles = [bundle('shop', 'Shop/'), bundle('reports', 'Shop/Reports/'), bundle('crm', 'Crm/')];

    assert.equal(bundleFor('Shop/Orders/Index', bundles)?.id, 'shop');
    assert.equal(bundleFor('Shop/Reports/Sales', bundles)?.id, 'reports');
    assert.equal(bundleFor('Crm/Contacts', bundles)?.id, 'crm');
    assert.equal(bundleFor('Dashboard', bundles), undefined);
    assert.equal(bundleFor('Shopping/Cart', bundles), undefined);
});

test('joins admin URLs', () => {
    assert.equal(joinPath('/admin'), '/admin');
    assert.equal(joinPath('/admin', 'shop/orders'), '/admin/shop/orders');
    assert.equal(joinPath('admin/', '/shop'), '/admin/shop');
    assert.equal(joinPath('/backend/cms', 'x'), '/backend/cms/x');
    assert.equal(joinPath('/', 'x'), '/x');
    assert.equal(joinPath('/admin', 'https://example.com/a'), 'https://example.com/a');
    assert.equal(joinPath('/admin', '//cdn.example.com/a'), '//cdn.example.com/a');
});

test('loads a lazy plugin page once, when it first opens', async () => {
    const { pluginPage, registerPageLoader, registerPage } = await loadAdminModule<typeof import('../../packages/admin/resources/js/lib/page-registry.ts')>('lib/page-registry.ts');
    // Its bundle has already run (it registered the loaders), so nothing more is fetched.
    const bundles = [{ id: 'lazy', module: null, styles: [], pages: ['Lazy/'] }];
    const Orders = () => null;
    const Show = () => null;
    let calls = 0;
    registerPageLoader('Lazy/Orders', async () => { calls++; return { default: Orders }; });
    registerPageLoader('Lazy/Show', async () => Show);
    registerPage('Lazy/Plain', Orders);

    const [first, second] = await Promise.all([pluginPage('Lazy/Orders', bundles), pluginPage('Lazy/Orders', bundles)]);
    assert.equal(first, Orders);
    assert.equal(second, Orders);
    assert.equal(await pluginPage('Lazy/Orders', bundles), Orders);
    assert.equal(calls, 1);
    assert.equal(await pluginPage('Lazy/Show', bundles), Show);
    assert.equal(await pluginPage('Lazy/Plain', bundles), Orders);
});

test('a lazy page that fails to load is tried again on the next visit', async () => {
    const { pluginPage, registerPageLoader } = await loadAdminModule<typeof import('../../packages/admin/resources/js/lib/page-registry.ts')>('lib/page-registry.ts');
    const bundles = [{ id: 'flaky', module: null, styles: [], pages: ['Flaky/'] }];
    const Page = () => null;
    let calls = 0;
    registerPageLoader('Flaky/Page', async () => {
        calls++;
        if (calls === 1) throw new Error('offline');
        return { default: Page };
    });
    registerPageLoader('Flaky/Empty', async () => ({}) as never);

    await assert.rejects(pluginPage('Flaky/Page', bundles), /offline/);
    assert.equal(await pluginPage('Flaky/Page', bundles), Page);
    await assert.rejects(pluginPage('Flaky/Empty', bundles), /no component as default export/);
});

test('registered plugin styles keep the app theme last, and append normally when it is absent', async (t) => {
    const { pluginPage, registerPage } = await loadAdminModule<typeof import('../../packages/admin/resources/js/lib/page-registry.ts')>('lib/page-registry.ts');
    const theme = { href: '/theme.css' };
    const links = [theme];
    const globals = {
        document: {
            createElement: () => ({ href: '' }),
            querySelector: (selector: string) => links.find(({ href }) => selector.endsWith(`[href="${href}"]`)),
            head: {
                querySelector: (selector: string) => selector === 'link[data-sunrice-theme]' && links.includes(theme) ? theme : null,
                insertBefore: (link: typeof theme, anchor: typeof theme | null) => links.splice(anchor ? links.indexOf(anchor) : links.length, 0, link),
            },
        },
        CSS: { escape: (href: string) => href },
    };
    for (const [key, value] of Object.entries(globals)) {
        const prior = Object.getOwnPropertyDescriptor(globalThis, key);
        Object.defineProperty(globalThis, key, { configurable: true, value });
        t.after(() => {
            if (prior) Object.defineProperty(globalThis, key, prior);
            else Reflect.deleteProperty(globalThis, key);
        });
    }

    const bundles = [
        { id: 'themed', module: null, styles: ['/base.css'], pages: ['Themed/'] },
        { id: 'extender', module: null, styles: ['/extension.css', '/base.css'], pages: [], extends: ['Themed/'] },
        { id: 'default', module: null, styles: ['/default.css'], pages: ['Default/'] },
    ];
    registerPage('Themed/Index', () => null);
    registerPage('Default/Index', () => null);
    // Loaded plugin pages run their extenders even when their component has already registered.
    await pluginPage('Themed/Index', bundles);
    assert.deepEqual(links.map(({ href }) => href), ['/extension.css', '/base.css', '/theme.css']);

    links.splice(links.indexOf(theme), 1);
    await pluginPage('Default/Index', [...bundles, { id: 'default-style', module: null, styles: ['/base.css', '/default.css'], pages: [], extends: ['Default/'] }]);
    assert.deepEqual(links.map(({ href }) => href), ['/extension.css', '/base.css', '/default.css']);
});

test('lists the bundles that add to another bundle\'s pages', () => {
    const cms = bundle('cms', 'Cms/');
    const shop = { ...bundle('shop', 'Shop/'), extends: ['Cms/'] };
    const crm = { ...bundle('crm', 'Crm/'), extends: ['Cms/Entries/'] };

    assert.deepEqual(extendersOf('Cms/Entries/Edit', [cms, shop, crm], cms).map((b) => b.id), ['shop', 'crm']);
    assert.deepEqual(extendersOf('Cms/Terms/Edit', [cms, shop, crm], cms).map((b) => b.id), ['shop']);
    assert.deepEqual(extendersOf('Shop/Orders', [cms, shop, crm], shop).map((b) => b.id), []);
});
