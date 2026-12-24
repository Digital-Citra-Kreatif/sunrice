import * as React from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { Direction } from 'radix-ui';
import { ChevronsUpDown, Languages, LogOut, Monitor, Moon, Sun, UserRound } from 'lucide-react';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import {
    DropdownMenu, DropdownMenuContent, DropdownMenuGroup, DropdownMenuItem, DropdownMenuLabel,
    DropdownMenuRadioGroup, DropdownMenuRadioItem, DropdownMenuSeparator, DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { SidebarMenu, SidebarMenuButton, SidebarMenuItem, useSidebar } from '@/components/ui/sidebar';
import { useAppearance, type Appearance } from '@/hooks/use-appearance';
import { adminUrl } from '@/lib/admin-url';
import { initials } from '@/lib/branding';
import { t } from '@/lib/i18n';
import type { SharedProps } from '@/types';

type User = NonNullable<SharedProps['auth']['user']>;

function UserInfo({ user }: { user: User }) {
    return (
        <>
            <Avatar className="size-8">
                <AvatarFallback className="bg-sidebar-accent text-xs font-medium text-sidebar-accent-foreground">{initials(user.name, user.email)}</AvatarFallback>
            </Avatar>
            <span className="grid min-w-0 flex-1 text-start text-sm leading-tight">
                <span className="truncate font-medium">{user.name ?? user.email}</span>
                {user.name && <span className="truncate text-xs text-muted-foreground">{user.email}</span>}
            </span>
        </>
    );
}

/**
 * The signed-in user at the foot of the sidebar: their account, appearance (light, dark, system), the panel's language
 * and logging out. In a named panel the account and logging out are the app's own pages, so the browser opens them.
 */
export function NavUser() {
    const { auth, sunrice } = usePage<SharedProps>().props;
    const { isMobile, state } = useSidebar();
    const towardsContent = Direction.useDirection() === 'rtl' ? 'left' : 'right';
    const { appearance, updateAppearance } = useAppearance();
    const signOut = React.useRef<HTMLFormElement>(null);
    const user = auth.user;
    const own = sunrice.accountUrls;
    if (!user) return null;

    return (
        <SidebarMenu>
            <SidebarMenuItem>
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <SidebarMenuButton size="lg" tooltip={user.name ?? user.email ?? t('Account')}
                            className="data-[state=open]:bg-sidebar-accent data-[state=open]:text-sidebar-accent-foreground">
                            <UserInfo user={user} />
                            <ChevronsUpDown className="ms-auto size-4" />
                        </SidebarMenuButton>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent className="w-(--radix-dropdown-menu-trigger-width) min-w-56"
                        side={isMobile ? 'bottom' : state === 'collapsed' ? towardsContent : 'top'} align="end" sideOffset={4}>
                        <DropdownMenuLabel className="p-0 font-normal">
                            <div className="flex items-center gap-2 px-1 py-1.5"><UserInfo user={user} /></div>
                        </DropdownMenuLabel>
                        <DropdownMenuSeparator />
                        {(!own || own.profile) && (
                            <>
                                <DropdownMenuItem asChild>
                                    {own?.profile ? <a href={own.profile}><UserRound /> {t('Your account')}</a>
                                        : <Link href={adminUrl('account')}><UserRound /> {t('Your account')}</Link>}
                                </DropdownMenuItem>
                                <DropdownMenuSeparator />
                            </>
                        )}
                        <DropdownMenuGroup>
                            <DropdownMenuLabel className="text-xs font-normal text-muted-foreground">{t('Appearance')}</DropdownMenuLabel>
                            <DropdownMenuRadioGroup value={appearance} onValueChange={(value) => updateAppearance(value as Appearance)}>
                                <DropdownMenuRadioItem value="light"><Sun /> {t('Light')}</DropdownMenuRadioItem>
                                <DropdownMenuRadioItem value="dark"><Moon /> {t('Dark')}</DropdownMenuRadioItem>
                                <DropdownMenuRadioItem value="system"><Monitor /> {t('System')}</DropdownMenuRadioItem>
                            </DropdownMenuRadioGroup>
                        </DropdownMenuGroup>
                        {Object.keys(sunrice.locales ?? {}).length > 1 && (
                            <>
                                <DropdownMenuSeparator />
                                <DropdownMenuGroup>
                                    <DropdownMenuLabel className="flex items-center gap-1.5 text-xs font-normal text-muted-foreground"><Languages className="size-3.5" /> {own ? t('Language') : t('Panel language')}</DropdownMenuLabel>
                                    {/* The page reloads in the new language: its words come with the page. */}
                                    <DropdownMenuRadioGroup value={sunrice.locale}
                                        onValueChange={(locale) => router.put(adminUrl('language'), { locale }, { onSuccess: () => window.location.reload() })}>
                                        {Object.entries(sunrice.locales).map(([code, name]) => (
                                            <DropdownMenuRadioItem key={code} value={code}>{name}</DropdownMenuRadioItem>
                                        ))}
                                    </DropdownMenuRadioGroup>
                                </DropdownMenuGroup>
                            </>
                        )}
                        <DropdownMenuSeparator />
                        <DropdownMenuItem onSelect={() => (own ? signOut.current?.requestSubmit() : router.post(adminUrl('logout')))}>
                            <LogOut /> {t('Log out')}
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
                {/* Outside the menu, which is gone once an item is chosen. The app's page it leads to can't clear the history kept here. */}
                {own && <form ref={signOut} method="post" action={own.signOut} onSubmit={() => router.clearHistory()} hidden><input type="hidden" name="_token" value={own.token ?? ''} /></form>}
            </SidebarMenuItem>
        </SidebarMenu>
    );
}
