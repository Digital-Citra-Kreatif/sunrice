import * as React from 'react';
import { Node, NodeViewContent, NodeViewWrapper, ReactNodeViewRenderer, canInsertNode, mergeAttributes, type Editor, type ReactNodeViewProps } from '@tiptap/react';
import type { Node as ProseMirrorNode } from '@tiptap/pm/model';
import { NodeSelection, TextSelection } from '@tiptap/pm/state';
import { Lock, Users } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { t } from '@/lib/i18n';
import {
    AUDIENCE_TOKENS, audienceLabel, audienceNeedsRoles, audienceTokenLabel, parseAudienceToken, parseRolesJson, rolesJson, validAudience, type AudienceToken,
} from '@/lib/rich-audience';

/** The node names, also used at the call sites (rich-text-editor.tsx). */
export const PAYWALL_DIVIDER = 'paywallDivider';
export const AUDIENCE_SECTION = 'audienceSection';

/**
 * The paywall divider: an atom that saves exactly `<hr data-paywall="1">`
 * and marks the remainder of the text as members-only. It is kept apart
 * from the plain horizontal rule (StarterKit's): its parse rule asks for
 * the data-paywall attribute and runs before the plain `hr` rule (priority),
 * so a normal divider never gains the attribute and this one never loses it.
 * The label the editor shows lives in the node view, outside the document.
 */
export const PaywallDivider = Node.create({
    name: PAYWALL_DIVIDER,
    // Before StarterKit's horizontalRule, so `hr[data-paywall]` parses as this.
    priority: 1000,
    group: 'block',
    atom: true,
    parseHTML() {
        return [{ tag: 'hr[data-paywall]', priority: 60 }];
    },
    renderHTML() {
        return ['hr', { 'data-paywall': '1' }];
    },
    addNodeView() {
        return ReactNodeViewRenderer(PaywallDividerView);
    },
});

function PaywallDividerView() {
    return (
        <NodeViewWrapper className="sunrice-paywall">
            <span className="sunrice-paywall-line" aria-hidden />
            <span className="sunrice-paywall-label" contentEditable={false}>
                <Lock className="size-3.5" aria-hidden />
                {t('Members only below')}
            </span>
        </NodeViewWrapper>
    );
}

/**
 * An audience block: blocks wrapped in
 * `<section data-audience="roles" data-roles='["premium","gold"]'>…</section>`.
 * `data-roles` is always a JSON string array (empty for the tokens that
 * choose no roles). A section whose token isn't known isn't an audience
 * block: its content parses without it rather than under a wrong audience.
 * The readable label the editor shows on it lives in the node view, outside
 * the document, so it is never saved as content.
 */
export const AudienceSection = Node.create({
    name: AUDIENCE_SECTION,
    group: 'block',
    content: 'block+',
    defining: true,
    addOptions() {
        return { HTMLAttributes: {} };
    },
    addAttributes() {
        return {
            audience: {
                default: 'roles' as AudienceToken,
                parseHTML: (element: HTMLElement) => parseAudienceToken(element.getAttribute('data-audience')) ?? 'roles',
                renderHTML: (attributes: Record<string, unknown>) => ({ 'data-audience': attributes.audience }),
            },
            roles: {
                default: [] as string[],
                parseHTML: (element: HTMLElement) => parseAudienceToken(element.getAttribute('data-audience')) ? parseRolesJson(element.getAttribute('data-roles')) : [],
                renderHTML: (attributes: Record<string, unknown>) => ({
                    'data-roles': rolesJson(Array.isArray(attributes.roles) ? (attributes.roles as string[]) : []),
                }),
            },
        };
    },
    parseHTML() {
        return [{
            tag: 'section[data-audience]',
        }];
    },
    renderHTML({ HTMLAttributes }) {
        return ['section', mergeAttributes(this.options.HTMLAttributes, HTMLAttributes), 0];
    },
    addNodeView() {
        return ReactNodeViewRenderer(AudienceSectionView);
    },
});

function AudienceSectionView({ node }: ReactNodeViewProps) {
    const audience = parseAudienceToken(typeof node.attrs.audience === 'string' ? node.attrs.audience : null) ?? 'roles';
    const roles = Array.isArray(node.attrs.roles) ? node.attrs.roles.filter((role: unknown): role is string => typeof role === 'string') : [];

    return (
        <NodeViewWrapper as="section" className="sunrice-audience" data-audience={audience}>
            <div className="sunrice-audience-bar" contentEditable={false}>
                <Users className="size-3.5 shrink-0" aria-hidden />
                <span>{t('Audience')}: {audienceLabel(audience, roles, t)}</span>
            </div>
            <NodeViewContent className="sunrice-audience-content" />
        </NodeViewWrapper>
    );
}

/** What the Audience dialog acts on. */
export type AudienceTarget =
    | { mode: 'edit'; pos: number; audience: AudienceToken; roles: string[] }
    | { mode: 'wrap' }
    | { mode: 'blocked' };

/**
 * What the selection means for the Audience dialog: the audience block it is
 * in (edit), the selected blocks to wrap (wrap), or a selection crossing a
 * block's edge, which is left alone rather than nested inside another
 * (blocked).
 */
export function audienceTarget(editor: Editor): AudienceTarget {
    const { selection, doc } = editor.state;
    if (selection instanceof NodeSelection && selection.node.type.name === AUDIENCE_SECTION) {
        return { mode: 'edit', pos: selection.from, ...attrsOf(selection.node) };
    }
    const { $from, $to } = selection;
    for (let depth = $from.depth; depth > 0; depth--) {
        if ($from.node(depth).type.name !== AUDIENCE_SECTION) continue;
        // Fully inside: edit it. Crossing its edge: leave it alone.
        return $to.pos <= $from.after(depth) ? { mode: 'edit', pos: $from.before(depth), ...attrsOf($from.node(depth)) } : { mode: 'blocked' };
    }
    let crosses = false;
    doc.nodesBetween($from.pos, $to.pos, (node) => {
        if (node.type.name === AUDIENCE_SECTION) { crosses = true; return false; }
        return true;
    });

    return crosses ? { mode: 'blocked' } : { mode: 'wrap' };
}

function attrsOf(node: ProseMirrorNode): { audience: AudienceToken; roles: string[] } {
    return {
        audience: parseAudienceToken(typeof node.attrs.audience === 'string' ? node.attrs.audience : null) ?? 'roles',
        roles: Array.isArray(node.attrs.roles) ? node.attrs.roles.filter((role: unknown): role is string => typeof role === 'string') : [],
    };
}

/**
 * Puts a paywall divider at the cursor, as StarterKit's own divider command
 * does: the cursor goes on after it, in a new paragraph when it is last.
 */
export function insertPaywallDivider(editor: Editor): boolean {
    const type = editor.schema.nodes[PAYWALL_DIVIDER];
    if (!type || !canInsertNode(editor.state, type)) return false;
    const { selection } = editor.state;
    const chain = editor.chain().focus();
    if (selection instanceof NodeSelection) chain.insertContentAt(selection.$to.pos, { type: PAYWALL_DIVIDER });
    else chain.insertContent({ type: PAYWALL_DIVIDER });

    return chain.command(({ state, tr, dispatch }) => {
        if (dispatch) {
            const { $to } = tr.selection;
            const posAfter = $to.end();
            if ($to.nodeAfter) {
                if ($to.nodeAfter.isTextblock) tr.setSelection(TextSelection.create(tr.doc, $to.pos + 1));
                else if ($to.nodeAfter.isBlock) tr.setSelection(NodeSelection.create(tr.doc, $to.pos));
                else tr.setSelection(TextSelection.create(tr.doc, $to.pos));
            } else {
                const paragraph = state.schema.nodes.paragraph?.create();
                if (paragraph) {
                    tr.insert(posAfter, paragraph);
                    tr.setSelection(TextSelection.create(tr.doc, posAfter + 1));
                }
            }
            tr.scrollIntoView();
        }

        return true;
    }).run();
}

/** Saves new choices on the audience block at `pos` (the dialog's edit mode). */
export function updateAudienceBlock(editor: Editor, pos: number, audience: AudienceToken, roles: string[]) {
    const node = editor.state.doc.nodeAt(pos);
    if (!node || node.type.name !== AUDIENCE_SECTION) return;
    editor.view.dispatch(editor.state.tr.setNodeMarkup(pos, undefined, { ...node.attrs, audience, roles }));
}

/** Takes the audience block at `pos` away, keeping its content in place. */
export function unwrapAudienceBlock(editor: Editor, pos: number) {
    const node = editor.state.doc.nodeAt(pos);
    if (!node || node.type.name !== AUDIENCE_SECTION) return;
    editor.view.dispatch(editor.state.tr.replaceWith(pos, pos + node.nodeSize, node.content));
}

/**
 * The Audience dialog: who the selected blocks (or the audience block the
 * cursor is in) are visible to on the site. The roles tokens refuse an empty
 * choice; a block being edited can also be unwrapped here.
 */
export function AudienceDialog({ editor, roles: offered, open, onClose }: {
    editor: Editor;
    /** The roles the site offers (the CMS's sunriceAudienceRoles page prop). */
    roles: string[];
    open: boolean;
    onClose: () => void;
}) {
    const [target, setTarget] = React.useState<AudienceTarget>({ mode: 'wrap' });
    const [audience, setAudience] = React.useState<AudienceToken>('members');
    const [chosen, setChosen] = React.useState<string[]>([]);
    // The roles listed when it opened: a saved block's roles stay listed even no longer offered.
    const [held, setHeld] = React.useState<string[]>([]);
    const [error, setError] = React.useState<string | null>(null);
    const selectId = React.useId();

    React.useEffect(() => {
        if (!open) return;
        const next = audienceTarget(editor);
        setTarget(next);
        setError(null);
        if (next.mode === 'edit') {
            setAudience(next.audience);
            setChosen(next.roles);
            setHeld(next.roles);
        } else {
            setAudience('members');
            setChosen([]);
            setHeld([]);
        }
    }, [open, editor]);

    const listed = [...new Set([...offered, ...held])];
    const needsRoles = audienceNeedsRoles(audience);
    // The tokens that choose roles need at least one; the others save none.
    const invalid = needsRoles && chosen.length === 0;
    const applied = needsRoles ? chosen : [];
    const dirty = target.mode !== 'blocked' && (audience !== (target.mode === 'edit' ? target.audience : 'members') || [...chosen].sort().join('\n') !== [...held].sort().join('\n'));

    const apply = () => {
        if (target.mode === 'blocked' || !validAudience(audience, applied)) return;
        if (target.mode === 'edit') {
            updateAudienceBlock(editor, target.pos, audience, applied);
        } else if (!editor.chain().focus().wrapIn(AUDIENCE_SECTION, { audience, roles: applied }).run()) {
            setError(t('These blocks can’t be wrapped in an audience block.'));
            return;
        }
        onClose();
    };

    const remove = () => {
        if (target.mode !== 'edit') return;
        unwrapAudienceBlock(editor, target.pos);
        onClose();
    };

    return (
        <Dialog open={open} dirty={dirty} onOpenChange={(next: boolean) => !next && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('Audience')}</DialogTitle>
                    <DialogDescription>
                        {target.mode === 'edit'
                            ? t('Choose who can see this block on the site.')
                            : t('Choose who can see the selected blocks on the site.')}
                    </DialogDescription>
                </DialogHeader>
                {target.mode === 'blocked' ? (
                    <p className="text-sm text-muted-foreground">
                        {t('The selection crosses an audience block. Place the cursor inside one to edit it, or select blocks outside one.')}
                    </p>
                ) : (
                    <div className="flex flex-col gap-4">
                        <div className="flex flex-col gap-2">
                            <Label htmlFor={selectId}>{t('Visible to')}</Label>
                            <Select value={audience} onValueChange={(next: string) => setAudience(parseAudienceToken(next) ?? 'roles')}>
                                <SelectTrigger id={selectId} className="w-full"><SelectValue /></SelectTrigger>
                                <SelectContent>
                                    {AUDIENCE_TOKENS.map((token) => (
                                        <SelectItem key={token} value={token} disabled={audienceNeedsRoles(token) && listed.length === 0}>
                                            {audienceTokenLabel(token, t)}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        {needsRoles && (
                            <div role="group" aria-label={t('Roles')} className="flex flex-col gap-2">
                                {listed.map((role) => (
                                    <label key={role} className="flex items-center gap-2 text-sm">
                                        <Checkbox
                                            checked={chosen.includes(role)}
                                            onCheckedChange={(checked: boolean) => setChosen(checked ? [...chosen, role] : chosen.filter((each) => each !== role))}
                                        />
                                        {role}
                                    </label>
                                ))}
                                {invalid && <p className="text-sm text-destructive">{t('Choose at least one role.')}</p>}
                            </div>
                        )}
                        {error && <p className="text-sm text-destructive">{error}</p>}
                    </div>
                )}
                <DialogFooter>
                    {target.mode === 'edit' && <Button type="button" variant="outline" onClick={remove}>{t('Remove audience')}</Button>}
                    <DialogClose asChild><Button type="button" variant="outline">{t('Cancel')}</Button></DialogClose>
                    {target.mode !== 'blocked' && (
                        <Button type="button" disabled={invalid} onClick={apply}>{target.mode === 'edit' ? t('Apply') : t('Wrap')}</Button>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
