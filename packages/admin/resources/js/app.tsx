import '../css/admin.css';
import { useLayoutEffect, type ReactNode } from 'react';
import { config, createInertiaApp, router, usePage } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
import { Direction } from 'radix-ui';
import { initializeAppearance } from '@/hooks/use-appearance';
import { pageTitle } from '@/lib/branding';
import { guardHistory, type GuardedWindow } from '@/lib/history-guard';
import { askToLeave } from '@/lib/leave-confirm';
import { trackPanelPath } from '@/lib/admin-url';
import { pluginPage, type PageComponent } from '@/lib/page-registry';
import { flushPrefetchAfterWrites } from '@/lib/prefetch-flush';
import { keepHistoryPrivate } from '@/lib/private-history';
import type { SharedProps } from '@/types';

initializeAppearance();
// After a save, links don't show pages prefetched before it.
flushPrefetchAfterWrites(router);

// Page to page, the old page fades as the new one rises (admin.css ::view-transition-*),
// unless the person asked for less motion. Filters and pagination keep their state and stay put.
const viewTransitions = typeof document !== 'undefined' && 'startViewTransition' in document && !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
config.set('visitOptions', (_href, options) => (viewTransitions && !options.preserveState && (options.method ?? 'get') === 'get' ? { viewTransition: true } : {}));

// The panel's own pages, each in its own chunk; the layout (sidebar, menus, command palette) in its
// own too, loaded with the first page that has it, so the main script stays small (a sign-in page needs neither).
const corePages = import.meta.glob<{ default: PageComponent }>('./pages/**/*.tsx');
const appLayout = () => import('@/layouts/AppLayout').then((module) => module.default);
const directionalPages = new WeakSet<PageComponent>();

function PanelDirection({ children }: { children: ReactNode }) {
    const { locale, direction } = usePage<SharedProps>().props.sunrice;

    useLayoutEffect(() => {
        document.documentElement.lang = locale.replaceAll('_', '-');
        document.documentElement.dir = direction;
    }, [locale, direction]);

    return <Direction.Provider dir={direction}>{children}</Direction.Provider>;
}

let brand = 'Admin';

createInertiaApp({
    title: (title) => pageTitle(title, brand),
    resolve: async (name, page) => {
        const props = page?.props as Partial<SharedProps> | undefined;
        brand = props?.sunrice?.brand ?? brand;

        const core = corePages[`./pages/${name}.tsx`];
        const layout = appLayout(); // alongside the page, not after it
        // A named panel's own frame (AppLayout shows it). Without it the page still shows, in the panel's.
        const frame = props?.sunrice?.layout ? pluginPage(props.sunrice.layout, props.sunrice.bundles).catch((error: unknown) => console.error(error)) : undefined;
        const component = core ? (await core()).default : await pluginPage(name, props?.sunrice?.bundles ?? []);

        await frame;
        const AppLayout = !component.bare && component.layout === undefined ? await layout : undefined;
        if (!directionalPages.has(component)) {
            // A plugin's page without the panel's frame asks before leaving too.
            const LeaveDialog = !core && !AppLayout ? (await import('@/components/app/leave-dialog')).LeaveDialog : undefined;
            const renderLayout = component.layout ?? ((child: ReactNode) => AppLayout ? <AppLayout>{child}</AppLayout> : child);
            // The layout is inside Inertia's page context, including on bare auth pages.
            component.layout = (child: ReactNode) => <PanelDirection>{renderLayout(child)}{LeaveDialog && <LeaveDialog />}</PanelDirection>;
            directionalPages.add(component);
        }

        return component;
    },
    setup({ el, App, props }) {
        trackPanelPath((props.initialPage.props as Partial<SharedProps>).sunrice?.path);
        // Before Inertia listens to the browser (it starts with the first render).
        const readable = keepHistoryPrivate(window, router, props.initialPage);
        guardHistory(window as unknown as GuardedWindow, askToLeave); // after it: somebody else's page is never asked about
        void readable.then(() => createRoot(el).render(<App {...props} />));
    },
    progress: { color: '#71717a' },
});
