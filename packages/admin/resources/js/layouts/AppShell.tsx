import * as React from 'react';
import { usePage } from '@inertiajs/react';
import { SidebarInset, SidebarProvider } from '@/components/ui/sidebar';
import { AppSidebar } from '@/components/app/app-sidebar';
import { AppHeader } from '@/components/app/app-header';
import { ImpersonationNotice } from '@/components/app/impersonation-notice';

/** The sidebar's open/collapsed state, kept in a cookie by the sidebar. */
function sidebarDefaultOpen(): boolean {
    return typeof document === 'undefined' || !document.cookie.split('; ').includes('sidebar_state=false');
}

/** The panel's own frame around a page: sidebar and header. A named panel may have another (Panel::layout()). */
export function AppShell({ children }: { children: React.ReactNode }) {
    const page = usePage();

    return (
        <SidebarProvider defaultOpen={sidebarDefaultOpen()}>
            <AppSidebar />
            <SidebarInset className="min-w-0 overflow-x-clip border border-border/60 shadow-[0_4px_30px_-12px_rgb(0_0_0/0.08)]">
                <AppHeader />
                <main key={page.component} className="sunrice-page-enter mx-auto flex w-full max-w-screen-2xl flex-1 flex-col p-5 md:p-8 lg:p-10">{children}</main>
                <ImpersonationNotice />
            </SidebarInset>
        </SidebarProvider>
    );
}
