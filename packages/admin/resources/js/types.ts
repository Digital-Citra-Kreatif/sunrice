/** Page data every admin page receives (see HandleInertiaRequests). */

import type { BrandDisplay } from '@/lib/branding';

export interface NavLink {
    key: string;
    label: string;
    url: string;
    icon: string;
}

export interface NavItem extends NavLink {
    children: NavLink[];
    /** Other addresses it's current on (Settings: the pages among the settings sections). */
    matches?: string[];
}

export interface NavGroup {
    group: string | null;
    items: NavItem[];
}

export interface BundleInfo {
    id: string;
    module: string | null;
    styles: string[];
    pages: string[];
    /** Prefixes of other bundles' pages this one adds to (PluginBundle::extends()): loaded on them after their own. */
    extends?: string[];
}

/** Settings → Branding with the panel's defaults filled in (Support\Branding::toArray()). */
export interface Branding {
    name: string;
    tagline: string;
    /** The logo image's URL, or null for the lettermark. */
    logo: string | null;
    /** The logo is wider than square (a wordmark): shown instead of the name. */
    logoWide?: boolean;
    /** What the top of the sidebar shows: Settings → Branding → Sidebar shows, resolved (Branding::display()). */
    display: BrandDisplay;
    /** The square mark, as the favicon and the collapsed sidebar show it: the browser icon, else a square logo; null for the lettermark. */
    mark: string | null;
    /** The name's first letter, shown without a logo. */
    lettermark: string;
    color: string | null;
    /** For the sign-in page: a named panel has none and isn't sent this. */
    login: {
        layout: 'split' | 'centered';
        eyebrow: string;
        headline: string;
        text: string;
        footer: string;
        image: string | null;
    };
}

/** The success toast's button (flashed as "success_action"): Undo and the like. */
export interface FlashAction { label: string; url: string; method: 'get' | 'post'; data: Record<string, unknown> }

export interface SharedProps {
    /** locale: the panel's language; locales: those a user may pick (code => name). */
    sunrice: { brand: string; branding: Branding; path: string; bundles: BundleInfo[]; commandSearches?: { id: string; url: string; minLength: number }[]; richTextLinks?: { key: string; label: string }[]; locale: string; direction: 'ltr' | 'rtl'; locales: Record<string, string>;
        /** Only in a named panel: the bundle page that is its frame (Panel::layout()), and the app's own account pages (Panel::accountUrls()). */
        layout?: string | null; accountUrls?: { profile: string | null; signOut: string; token: string | null } };
    auth: { user: { id: string | number; name: string | null; email: string | null } | null };
    /** Set while impersonating `auth.user`: who is really there. */
    impersonation?: { by: string } | null;
    navigation: NavGroup[];
    /** `id` is new for each message shown, so the same text twice toasts twice. */
    flash: { id: string | null; success: string | null; error: string | null; action?: FlashAction | null };
    [key: string]: unknown;
}
