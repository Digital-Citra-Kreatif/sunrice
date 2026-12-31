import assert from 'node:assert/strict';
import { test } from 'node:test';
import { App } from '@inertiajs/react';
import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { loadAdminModule } from './support/render.ts';

const sunrice = (more = {}) => ({ brand: 'Kebun', branding: { name: 'Kebun', tagline: '', logo: null, logoWide: false, display: 'logo_name', mark: null, lettermark: 'K', color: null }, path: '/app', bundles: [], locale: 'en', direction: 'ltr', locales: { en: 'English' }, ...more });
const own = { signOut: 'https://app.test/sign-out', profile: 'https://app.test/me', token: 'abc' };

/** A page with this data, as the panel shows it. */
function shown(component: unknown, props: object, children?: unknown, url = '/app'): string {
    const page = { component: 'Dashboard', url, version: null, props: { errors: {}, auth: { user: { id: 1, name: 'Budi', email: 'budi@example.com' } }, flash: { id: null, success: null, error: null, action: null }, navigation: [], impersonation: null, ...props } };

    return renderToStaticMarkup(createElement(App as any, { initialPage: page, initialComponent: () => createElement(component as any, null, children as any), resolveComponent: () => null, titleCallback: (t: string) => t, onHeadUpdate: () => undefined }));
}

test('a named panel\'s frame goes around the page and inside the messages, whatever it leaves out', async () => {
    const { default: AppLayout } = await loadAdminModule<{ default: unknown }>('layouts/AppLayout.tsx');
    const { registerPage } = await loadAdminModule<{ registerPage: (name: string, page: unknown) => void }>('lib/page-registry.ts');
    registerPage('Customer/Layout', ({ children }: any) => createElement('article', null, children));
    registerPage('Customer/Empty', () => createElement('article', null, 'nothing of the page'));

    const framed = shown(AppLayout, { sunrice: sunrice({ layout: 'Customer/Layout', accountUrls: own }) }, 'the page');
    assert.match(framed, /<article>the page<\/article>/);
    assert.doesNotMatch(framed, /data-sidebar/);
    for (const layout of ['Customer/Layout', 'Customer/Empty', undefined, 'Customer/NotLoaded']) {
        // Where the toasts show.
        assert.match(shown(AppLayout, { sunrice: sunrice({ layout, accountUrls: own }) }, 'the page'), /<section aria-label="Notifications/, String(layout));
    }
    // Without a frame, or with one that couldn't be loaded: the panel's own.
    assert.match(shown(AppLayout, { sunrice: sunrice({ layout: 'Customer/NotLoaded', accountUrls: own }) }, 'the page'), /data-sidebar.*the page/s);
});

test('a resource in a submenu stays active on its edit page', async () => {
    const { default: AppLayout } = await loadAdminModule<{ default: unknown }>('layouts/AppLayout.tsx');
    const navigation = [{ group: null, items: [
        { key: 'resources.users', label: 'Users', url: 'users', icon: 'users', children: [
            { key: 'resources.roles', label: 'Roles', url: 'roles', icon: 'shield' },
        ] },
    ] }];
    const html = shown(AppLayout, { sunrice: sunrice({ path: '/admin' }), navigation }, 'Edit role', '/admin/roles/5/edit');
    assert.match(html, /<a [^>]*data-active="true"[^>]*href="\/admin\/roles"/);
});

test('the user menu of a named panel signs out with a form of the app\'s, with its token', async () => {
    const { NavUser } = await loadAdminModule<{ NavUser: unknown }>('components/app/nav-user.tsx');
    const { SidebarProvider } = await loadAdminModule<{ SidebarProvider: unknown }>('components/ui/sidebar.tsx');
    const menu = (props: object) => shown(() => createElement(SidebarProvider as any, null, createElement(NavUser as any)), props);

    assert.match(menu({ sunrice: sunrice({ accountUrls: own }) }), /<form hidden="" action="https:\/\/app\.test\/sign-out" method="post"><input type="hidden" name="_token" value="abc"\/><\/form>/);
    assert.doesNotMatch(menu({ sunrice: sunrice() }), /<form/);
});

test('the dashboard of a named panel without widgets is its greeting', async () => {
    const { default: Dashboard } = await loadAdminModule<{ default: unknown }>('pages/Dashboard.tsx');
    const { BreadcrumbProvider } = await loadAdminModule<{ BreadcrumbProvider: unknown }>('components/app/breadcrumbs.tsx');
    const page = (more: object) => shown(() => createElement(BreadcrumbProvider as any, null, createElement(Dashboard as any, { widgets: [] })), { sunrice: sunrice(more) });

    assert.match(page({ accountUrls: own }), /, Budi/);
    assert.doesNotMatch(page({ accountUrls: own }), /Nothing to show yet|Here/);
    assert.match(page({}), /Nothing to show yet/);
});
