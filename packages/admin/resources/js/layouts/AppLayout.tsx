import * as React from 'react';
import { Direction } from 'radix-ui';
import { router, usePage } from '@inertiajs/react';
import { toast } from 'sonner';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { BreadcrumbProvider } from '@/components/app/breadcrumbs';
import { LeaveDialog } from '@/components/app/leave-dialog';
import { CommandPalette, isCommandPaletteShortcut, setCommandPaletteOpen, useCommandPaletteOpen } from '@/components/app/command-palette';
import { AppShell } from '@/layouts/AppShell';
import { loadedPage } from '@/lib/page-registry';
import type { SharedProps } from '@/types';
import { errorToast } from '@/lib/error-toast';
import { t } from '@/lib/i18n';

/**
 * What every page has around it: the frame (the panel's own AppShell, or a named panel's from its bundle) and,
 * outside it so that no frame can lose them, the messages, the errors of a refused form, the command palette and
 * "Leave without saving?".
 */
export default function AppLayout({ children }: { children: React.ReactNode }) {
    const page = usePage<SharedProps>();
    const { flash, sunrice } = page.props;
    // Loaded before the page shows (app.tsx). One that couldn't be: the panel's own, rather than nothing.
    const Shell = loadedPage(sunrice.layout) ?? AppShell;
    const direction = Direction.useDirection();
    const paletteOpen = useCommandPaletteOpen();

    // Cmd/Ctrl+K opens the command palette from anywhere in the admin.
    React.useEffect(() => {
        const onKeyDown = (event: KeyboardEvent) => {
            if (!isCommandPaletteShortcut(event)) return;
            event.preventDefault();
            setCommandPaletteOpen(!paletteOpen);
        };
        window.addEventListener('keydown', onKeyDown);

        return () => window.removeEventListener('keydown', onKeyDown);
    }, [paletteOpen]);

    // Each message once: keyed by its id, so the same text twice toasts twice.
    React.useEffect(() => {
        if (flash.success) {
            const action = flash.action;
            toast.success(flash.success, {
                ...(flash.id ? { id: `${flash.id}:success` } : {}),
                ...(action ? {
                    action: { label: action.label, onClick: () => router.visit(action.url, { method: action.method, data: action.data as never, preserveScroll: true }) },
                    duration: 8000,
                } : {}),
            });
        }
        if (flash.error) toast.error(flash.error, flash.id ? { id: `${flash.id}:error` } : undefined);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [flash.id, flash.success, flash.error]);

    // A rejected form is never silent: pages show field errors inline, this covers the rest.
    React.useEffect(
        () =>
            router.on('error', (event) => {
                const shown = errorToast(event.detail.errors, (message, count) => t(':message (+:count more)', { message, count }));
                if (shown) toast.error(shown.message, { id: shown.id });
            }),
        [],
    );

    return (
        <TooltipProvider delayDuration={0}>
            <BreadcrumbProvider>
                <Shell>{children}</Shell>
                <Toaster position={direction === 'rtl' ? 'top-left' : 'top-right'} />
                <CommandPalette />
                <LeaveDialog />
            </BreadcrumbProvider>
        </TooltipProvider>
    );
}
