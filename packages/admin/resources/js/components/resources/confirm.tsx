import * as React from 'react';
import { usePage } from '@inertiajs/react';
import { InputError } from '@/components/app/input-error';
import {
    AlertDialog, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { deferred } from '@/components/app/deferred';
import type { FieldValue } from './fields';
import type { FieldInfo } from './types';
import { t } from '@/lib/i18n';

// The fields (with the date and media pickers) load when a confirmation asks for some, not with every list.
const FieldInput = deferred(() => import('./fields'), 'FieldInput');

/** What a dialog with fields runs: resolves to whether it succeeded (the dialog stays open otherwise). */
export type ConfirmRun = (values: Record<string, FieldValue>) => void | Promise<boolean>;

interface Prompt {
    question: string;
    label: string;
    destructive: boolean;
    fields: FieldInfo[];
    /** What the fields start with. */
    initial: Record<string, FieldValue>;
}

export interface ConfirmOptions {
    /** The confirm button's words: what it does ("Delete", "Move to trash"), never "Yes" or "Continue". The "…" of the button that asked is left out. */
    label: string;
    /** A red button, for what destroys something. */
    destructive?: boolean;
    /** Fields the dialog asks for; their values go to `run`. */
    fields?: FieldInfo[];
}

interface Request {
    prompt: Prompt;
    run: ConfirmRun;
    busy: boolean;
}

/**
 * An action's dialog fields for the records it runs on: a select with
 * `withoutTargets` (Select::withoutTargets()) leaves out their keys, so a
 * Delete dialog doesn't offer the users being deleted as "Transfer to".
 */
export function forTargets(fields: FieldInfo[], keys: (string | number)[]): FieldInfo[] {
    const targets = keys.map(String);

    return fields.map((field) => (field.withoutTargets === true && Array.isArray(field.options)
        ? { ...field, options: (field.options as { value: string }[]).filter((option) => !targets.includes(String(option.value))) }
        : field));
}

/** Nothing, an empty text and a switch that is off are the same: nothing was filled in. */
function sameValue(a: FieldValue | undefined, b: FieldValue | undefined): boolean {
    const filled = (value: FieldValue | undefined) => JSON.stringify(value === undefined || value === '' || value === false ? null : value);

    return filled(a) === filled(b);
}

/**
 * A confirm() that looks like the admin: `const [confirm, dialog] = useConfirm()`,
 * then confirm(question, run, { label, destructive }) and render `dialog`.
 * With fields, the dialog asks for them and gives their values to `run`;
 * it stays open while `run` resolves to false, showing the page's errors,
 * and asks before it closes with something filled in.
 * Shared with plugins as `useConfirm` in @imajiner/admin-sdk/ui, without the fields.
 */
export function useConfirm(): [(question: string | null, run: ConfirmRun, options: ConfirmOptions) => void, React.ReactNode] {
    const [prompt, setPrompt] = React.useState<Prompt | null>(null);
    const [open, setOpen] = React.useState(false);
    const [values, setValues] = React.useState<Record<string, FieldValue>>({});
    const [busy, setBusy] = React.useState(false);
    const active = React.useRef<Request | null>(null);
    const errors = (usePage().props as { errors?: Record<string, string> }).errors ?? {};

    const confirm = React.useCallback((question: string | null, run: ConfirmRun, { label, destructive = false, fields = [] }: ConfirmOptions) => {
        if (question === null && fields.length === 0) {
            void run({});
        } else {
            const initial = Object.fromEntries(fields.map((field) => [field.name, (field.default as FieldValue | undefined) ?? null]));
            const next = { question: question ?? '', label: label.replace(/…$/, ''), destructive, fields, initial };
            active.current = { prompt: next, run, busy: false };
            setPrompt(next);
            setValues(initial);
            setBusy(false);
            setOpen(true);
        }
    }, []);

    const close = () => {
        // Radix keeps the content mounted while it animates out. Keep the prompt and its values intact.
        active.current = null;
        setOpen(false);
    };

    const submit = async () => {
        const request = active.current;
        if (!request || request.prompt !== prompt || request.busy) return;
        request.busy = true;
        try {
            const result = request.run(values);
            if (active.current !== request) return;
            if (result === undefined) {
                close();
            } else {
                setBusy(true);
                if (await result && active.current === request) close();
            }
        } finally {
            if (active.current === request) {
                request.busy = false;
                setBusy(false);
            }
        }
    };

    const dirty = prompt !== null && !busy && prompt.fields.some(({ name }) => !sameValue(values[name], prompt.initial[name]));
    const dialog = (
        <AlertDialog open={open} dirty={dirty} onOpenChange={(nextOpen) => {
            const request = active.current;
            if (!nextOpen && request && request.prompt === prompt && !request.busy) close();
        }}>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>{t('Are you sure?')}</AlertDialogTitle>
                    <AlertDialogDescription className={prompt?.question ? undefined : 'sr-only'}>{prompt?.question || prompt?.label}</AlertDialogDescription>
                </AlertDialogHeader>
                {prompt && prompt.fields.length > 0 && (
                    <div className="grid gap-4">
                        {prompt.fields.map((field) => (
                            <div key={field.name} className="grid gap-2">
                                <Label htmlFor={`field-${field.name}`}>
                                    {field.label}
                                    {field.required && <span className="text-destructive" aria-hidden>*</span>}
                                </Label>
                                <FieldInput field={field} value={values[field.name] ?? null} invalid={!!errors[field.name]}
                                    onChange={(value) => {
                                        if (active.current?.prompt === prompt) setValues((current) => ({ ...current, [field.name]: value }));
                                    }} />
                                {field.help && <p className="text-sm text-muted-foreground">{field.help}</p>}
                                <InputError message={errors[field.name]} />
                            </div>
                        ))}
                    </div>
                )}
                <AlertDialogFooter>
                    <AlertDialogCancel disabled={busy}>{t('Cancel')}</AlertDialogCancel>
                    <Button type="button" variant={prompt?.destructive ? 'destructive' : 'default'} disabled={busy} onClick={() => void submit()}>
                        {prompt?.label}
                    </Button>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );

    return [confirm, dialog];
}
