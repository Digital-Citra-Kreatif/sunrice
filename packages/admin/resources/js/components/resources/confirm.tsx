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
    destructive: boolean;
    fields: FieldInfo[];
    label: string | null;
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

/**
 * A confirm() that looks like the admin: `const [confirm, dialog] = useConfirm()`.
 * With fields, the dialog asks for them and gives their values to `run`;
 * it stays open while `run` resolves to false, showing the page's errors.
 * The confirm button says "Continue" unless given a label that names what
 * it does ("Permanently delete" in the trash).
 */
export function useConfirm(): [(question: string | null, run: ConfirmRun, destructive?: boolean, fields?: FieldInfo[], label?: string) => void, React.ReactNode] {
    const [prompt, setPrompt] = React.useState<Prompt | null>(null);
    const [open, setOpen] = React.useState(false);
    const [values, setValues] = React.useState<Record<string, FieldValue>>({});
    const [busy, setBusy] = React.useState(false);
    const active = React.useRef<Request | null>(null);
    const errors = (usePage().props as { errors?: Record<string, string> }).errors ?? {};

    const confirm = React.useCallback((question: string | null, run: ConfirmRun, destructive = false, fields: FieldInfo[] = [], label?: string) => {
        if (question === null && fields.length === 0) {
            void run({});
        } else {
            const next = { question: question ?? t('Are you sure?'), destructive, fields, label: label ?? null };
            active.current = { prompt: next, run, busy: false };
            setPrompt(next);
            setValues(Object.fromEntries(fields.map((field) => [field.name, (field.default as FieldValue | undefined) ?? null])));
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

    const dialog = (
        <AlertDialog open={open} onOpenChange={(nextOpen) => {
            const request = active.current;
            if (!nextOpen && request && request.prompt === prompt && !request.busy) close();
        }}>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>{t('Are you sure?')}</AlertDialogTitle>
                    <AlertDialogDescription>{prompt?.question}</AlertDialogDescription>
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
                        {prompt?.label ?? t('Continue')}
                    </Button>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );

    return [confirm, dialog];
}
