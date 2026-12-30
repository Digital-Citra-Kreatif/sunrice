import * as React from 'react';
import * as jsxRuntime from 'react/jsx-runtime';
import * as ReactDOM from 'react-dom';
import * as ReactDOMClient from 'react-dom/client';
import * as Inertia from '@inertiajs/react';
import { toast } from 'sonner';
import { SDK_VERSION, type SharedModuleName } from '@imajiner/admin-sdk/shared';
import type { SunriceRuntime } from '@imajiner/admin-sdk';
import { useBreadcrumbs } from '@/components/app/breadcrumbs';
import { CollapsibleCard, CollapsibleCardGroup } from '@/components/app/collapsible-card';
import { ColorInput } from '@/components/app/color-input';
import { registerCommandSource } from '@/components/app/command-palette';
import { deferred } from '@/components/app/deferred';
import { CodeEditor } from '@/components/app/code-editor';
import { useConfirm } from '@/components/resources/confirm';
import { DeveloperHelp } from '@/components/app/developer-help';
import { KeptEditsNotice, useEditLock, ViewingNotice } from '@/components/app/edit-lock';
import { LanguageTabs } from '@/components/app/language-tabs';
import { PageHeader } from '@/components/app/page-header';
import { RichTextEditor } from '@/components/app/rich-text';
import { SettingsLayout, SettingsNav } from '@/components/app/settings-nav';
import { TrashHint } from '@/components/app/trash-hint';
import { ListFooter, NothingMatches } from '@/components/app/list-parts';
import { TrashBanner, TrashTitle } from '@/components/app/trash-view';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Command, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList, CommandSeparator } from '@/components/ui/command';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import {
    DropdownMenu, DropdownMenuCheckboxItem, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Popover, PopoverAnchor, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { SearchInput } from '@/components/app/search-input';
import { LinkAttributes } from '@/components/app/link-attributes';
import { LinkSourcePicker } from '@/components/app/link-source-picker';
import { adminUrl } from '@/lib/admin-url';
import { moveItem } from '@/lib/move-item';
import { cardSummary } from '@/lib/card-summary';
import { formatDate, formatDateTime, formatTime } from '@/lib/format';
import { t } from '@/lib/i18n';
import { registerPage, registerPageLoader } from '@/lib/page-registry';
import { useTablePreferences } from '@/lib/use-table-preferences';
import { useUnsavedChanges } from '@/lib/use-unsaved-changes';

// Large (date-fns, dnd-kit, the media library): loaded with the first page that shows them.
const DatePicker = deferred(() => import('@/components/app/date-picker'), 'DatePicker', React.createElement(Skeleton, { className: 'h-9 w-full' }));
const MediaPickerInput = deferred(() => import('@/components/media/media-picker'), 'MediaPickerInput', React.createElement(Skeleton, { className: 'h-24 w-full' }));
const SortableList = deferred(() => import('@/components/app/sortable-list'), 'SortableList');
const SortableHandle = deferred(() => import('@/components/app/sortable-list'), 'SortableHandle');
// A settings page's fields (SettingsFields::props()), with every field type.
const FormSections = deferred(() => import('@/components/resources/form-sections'), 'FormSections', React.createElement(Skeleton, { className: 'h-48 w-full' }));

/** What `@imajiner/admin-sdk/ui` gives plugins. Keep in step with SHARED_MODULES (a test checks). */
const ui = {
    Badge, Button, Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle, Checkbox, cardSummary, CodeEditor, CollapsibleCard, CollapsibleCardGroup, ColorInput,
    Command, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList, CommandSeparator, DatePicker, DeveloperHelp,
    Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger,
    DropdownMenu, DropdownMenuCheckboxItem, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger,
    formatDate, formatDateTime, FormSections, formatTime, Input, KeptEditsNotice, Label, LanguageTabs, LinkAttributes, LinkSourcePicker, ListFooter, MediaPickerInput, moveItem, NothingMatches, PageHeader, Popover, PopoverAnchor, PopoverContent, PopoverTrigger, registerCommandSource, RichTextEditor, SearchInput,
    Select, SelectContent, SelectItem, SelectTrigger, SelectValue, Separator, SettingsLayout, SettingsNav, Skeleton, SortableHandle, SortableList, Switch,
    Table, TableBody, TableCell, TableHead, TableHeader, TableRow, Tabs, TabsContent, TabsList, TabsTrigger,
    Textarea, Tooltip, TooltipContent, TooltipTrigger, toast, TrashBanner, TrashHint, TrashTitle, useBreadcrumbs, useConfirm, useEditLock, useTablePreferences, useUnsavedChanges, ViewingNotice,
};

const modules: Record<SharedModuleName, Record<string, unknown>> = {
    react: React,
    'react/jsx-runtime': jsxRuntime,
    'react-dom': ReactDOM,
    'react-dom/client': ReactDOMClient,
    '@inertiajs/react': Inertia,
    '@imajiner/admin-sdk/ui': ui,
};

/**
 * window.Sunrice, which plugin bundles use through @imajiner/admin-sdk.
 * Installed, in its own chunk, before the first plugin bundle loads
 * (lib/page-registry.ts): the panel's own pages never load it.
 */
export function installRuntime(): void {
    const runtime: SunriceRuntime = { version: SDK_VERSION, modules, registerPage, registerPageLoader, adminUrl, t };
    Object.defineProperty(globalThis, 'Sunrice', { value: Object.freeze(runtime), writable: false, configurable: false });
}
