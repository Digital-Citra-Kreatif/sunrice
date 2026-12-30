import assert from 'node:assert/strict';
import { afterEach, test } from 'node:test';
import { globSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import type { ReactElement } from 'react';
import { openersOf, returnFocus } from '../../packages/admin/resources/js/lib/return-focus.ts';
import { loadAdminModule, render } from './support/render.ts';

/* Portals don't render to static HTML, so this looks at what the component returns. */
function contentProps(component: (props: object) => ReactElement, props: object, slot: string): any {
    let tree: unknown;
    render(() => { tree = component(props); return null; }, {});
    const find = (node: any): any => {
        if (Array.isArray(node)) return node.map(find).find(Boolean);
        if (!node?.props) return undefined;
        return node.props['data-slot'] === slot ? node : find(node.props.children);
    };

    return find(tree).props;
}
const contentClasses = (...of: Parameters<typeof contentProps>): string => contentProps(...of).className;

test('no dialog or sheet is taller than the screen, and what doesn\'t fit scrolls', async () => {
    const { DialogContent } = await loadAdminModule<any>('components/ui/dialog.tsx');
    const { AlertDialogContent } = await loadAdminModule<any>('components/ui/alert-dialog.tsx');
    const { SheetContent } = await loadAdminModule<any>('components/ui/sheet.tsx');

    for (const classes of [contentClasses(DialogContent, {}, 'dialog-content'), contentClasses(AlertDialogContent, {}, 'alert-dialog-content')]) {
        assert.match(classes, /max-h-\[calc\(100dvh-2rem\)\]/);
        assert.match(classes, /\boverflow-y-auto\b/);
    }
    for (const side of ['top', 'right', 'bottom', 'left']) {
        const classes = contentClasses(SheetContent, { side }, 'sheet-content');
        assert.match(classes, /\bmax-h-dvh\b/);
        assert.match(classes, /\boverflow-y-auto\b/);
    }
    // A dialog's own height wins.
    const own = contentClasses(DialogContent, { className: 'max-h-[90vh] overflow-hidden' }, 'dialog-content');
    assert.doesNotMatch(own, /100dvh|overflow-y-auto/);
});

test('a popover takes the room there is and scrolls, unless it may leave the screen', async () => {
    const { PopoverContent } = await loadAdminModule<any>('components/ui/popover.tsx');
    assert.match(contentClasses(PopoverContent, {}, 'popover-content'), /max-h-\(--radix-popover-content-available-height\) overflow-y-auto/);
    assert.doesNotMatch(contentClasses(PopoverContent, { avoidCollisions: false }, 'popover-content'), /max-h-|overflow-y-auto/);
});

test('a dialog or sheet with something typed in it doesn\'t close by itself: it asks', async () => {
    for (const [file, name, slot] of [['dialog', 'Dialog', 'dialog'], ['alert-dialog', 'AlertDialog', 'alert-dialog'], ['sheet', 'Sheet', 'sheet']] as const) {
        const component = (await loadAdminModule<any>(`components/ui/${file}.tsx`))[name];
        const closed: string[] = [];
        for (const dirty of [undefined, true]) {
            const root = contentProps(component, { open: true, dirty, onOpenChange: () => closed.push(String(dirty)) }, slot);
            assert.equal('dirty' in root, false);
            root.onOpenChange(false);
        }
        assert.deepEqual(closed, ['undefined'], name);
    }
});

test('Cancel in a dialog goes through the dialog, which asks', () => {
    const root = fileURLToPath(new URL('../../packages/', import.meta.url));
    for (const file of globSync('{admin,cms}/resources/js/**/*.tsx', { cwd: root })) {
        const code = readFileSync(root + file, 'utf8');
        // Not the edit lock: it has no fields and can't be closed, and its Cancel goes a step back.
        if (!code.includes('<DialogContent') || file.endsWith('edit-lock.tsx')) continue;
        assert.doesNotMatch(code, /<Button[^\n]*onClick[^\n]*>\{t\('Cancel'\)\}/, `${file}: put it in a DialogClose`);
    }
});

/* A page of plain objects: just what return-focus asks of the DOM. */
class Node {
    isConnected = true;
    focusable = true;
    attributes = new Map<string, string>();
    style: Record<string, string> = {};
    parent: Node | null;
    id: string;
    role: string | null;
    constructor(parent: Node | null, id = '', role: string | null = null) { this.parent = parent; this.id = id; this.role = role; }
    set tabIndex(value: number) { this.attributes.set('tabindex', String(value)); }
    hasAttribute(name: string) { return this.attributes.has(name); }
    addEventListener() {}
    contains(other: Node | null): boolean { return other !== null && (other === this || this.contains(other.parent)); }
    closest(): Node | null { return this.role ? this : this.parent?.closest() ?? null; }
    focus() { if (this.focusable) page.activeElement = this; }
}
let page: any;
let removed: () => void;
function openPage() {
    const body = new Node(null);
    const main = new Node(body);
    const buttons = new Map<string, Node>();
    page = {
        body, main, buttons, activeElement: body,
        querySelector: (selector: string) => (selector === 'main' ? main : buttons.get(selector.match(/"(.+)"/)![1]!) ?? null),
        addEventListener() {}, removeEventListener() {},
    };
    Object.assign(globalThis, {
        document: page, CSS: { escape: (id: string) => id },
        MutationObserver: class { constructor(run: () => void) { removed = run; } observe() {} disconnect() { removed = () => {}; } },
    });

    return page as { body: Node; main: Node; buttons: Map<string, Node>; activeElement: Node };
}
afterEach(() => { for (const name of ['document', 'CSS', 'MutationObserver']) delete (globalThis as any)[name]; });

test('closing a dialog gives the focus back to what opened it', () => {
    const { main } = openPage();
    const button = new Node(main);
    assert.equal(returnFocus(openersOf(button as any)), true);
    assert.equal(page.activeElement, button);
});

test('opened from a menu item, it goes to the menu\'s button', () => {
    const { body, main, buttons } = openPage();
    const button = new Node(main);
    buttons.set('menu-1', button);
    const item = new Node(new Node(body, 'menu-1', 'menu'));
    const openers = openersOf(item as any);
    item.isConnected = false;
    returnFocus(openers);
    assert.equal(page.activeElement, button);
});

test('with the opener gone or disabled, or removed a moment later, it goes to the page\'s content', () => {
    const { main } = openPage();
    const row = new Node(main);
    row.isConnected = false;
    assert.equal(returnFocus(openersOf(row as any)), false);
    assert.equal(page.activeElement, main);

    const { body, main: next } = openPage();
    const disabled = new Node(next);
    disabled.focusable = false;
    returnFocus(openersOf(disabled as any));
    assert.equal(page.activeElement, next);

    page.activeElement = body;
    const deleted = new Node(next);
    returnFocus(openersOf(deleted as any));
    assert.equal(page.activeElement, deleted);
    deleted.isConnected = false;
    page.activeElement = body;
    removed();
    assert.equal(page.activeElement, next);
});

test('every dialog and sheet does so, unless its own onCloseAutoFocus prevents it', async () => {
    for (const [file, name, slot] of [['dialog', 'DialogContent', 'dialog-content'], ['alert-dialog', 'AlertDialogContent', 'alert-dialog-content'], ['sheet', 'SheetContent', 'sheet-content']] as const) {
        const component = (await loadAdminModule<any>(`components/ui/${file}.tsx`))[name];
        const { body, main } = openPage();
        const close = (props: object) => contentProps(component, props, slot).onCloseAutoFocus(new Event('close', { cancelable: true }));
        close({ onCloseAutoFocus: (event: Event) => event.preventDefault() });
        assert.equal(page.activeElement, body, name);
        close({});
        assert.equal(page.activeElement, main, name);
    }
});

test('focus that was put somewhere on purpose stays, and one dialog above another gives it back to that one', () => {
    const { body, main } = openPage();
    const field = new Node(main);
    page.activeElement = field;
    returnFocus([new Node(main) as any]);
    assert.equal(page.activeElement, field);

    const dialog = new Node(body, 'dialog-1', 'dialog');
    const button = new Node(dialog);
    page.activeElement = dialog;
    returnFocus([button as any]);
    assert.equal(page.activeElement, button);
});

test('toasts use the panel\'s font, and titles of more than one line have room', async () => {
    const { Toaster } = await loadAdminModule<any>('components/ui/sonner.tsx');
    let toaster: any;
    render(() => { toaster = Toaster({}); return null; }, {});
    assert.equal(toaster.props.style.fontFamily, 'inherit');
    const { CardTitle } = await loadAdminModule<any>('components/ui/card.tsx');
    assert.doesNotMatch(render(CardTitle, {}), /leading-none/);
});
