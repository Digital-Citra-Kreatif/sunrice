import { Input } from '@/components/ui/input';
import { isHexColor, normalizeHex, readableOn } from '@/lib/branding';
import { cn } from '@/lib/utils';
import { t } from '@/lib/i18n';

export interface ColorInputProps {
    id?: string;
    /** "#1e66f5"; empty for none. While someone types, what they typed so far. */
    value: string | null;
    onChange: (value: string) => void;
    disabled?: boolean;
    invalid?: boolean;
    required?: boolean;
    /** The colour used when it's empty. */
    placeholder?: string;
    'aria-describedby'?: string;
    className?: string;
}

/**
 * A #rrggbb colour: a picker and the code, with a sample of the text that
 * goes on it. Empty means none. Shared with plugins in @imajiner/admin-sdk/ui.
 */
export function ColorInput({ id, value, onChange, disabled = false, invalid = false, required, placeholder, className, 'aria-describedby': describedBy }: ColorInputProps) {
    const color = value !== null && isHexColor(value) ? value : null;

    return (
        <div className={cn('flex items-center gap-2', className)}>
            {/* The swatch is ours (the native one shows black when empty); the picker sits invisibly on top. */}
            <span className="relative size-10 shrink-0 overflow-hidden rounded-lg border border-input bg-card shadow-xs transition-[border-color,box-shadow] duration-150 ease-out-quart focus-within:border-ring/70 focus-within:ring-4 focus-within:ring-ring-glow hover:border-ring/45 has-disabled:pointer-events-none has-disabled:opacity-50"
                style={{ background: color ?? 'linear-gradient(to top right, transparent calc(50% - 0.75px), var(--border) 50%, transparent calc(50% + 0.75px)), var(--card)' }}>
                <input type="color" aria-label={t('Pick a colour')} disabled={disabled} value={color?.toLowerCase() ?? '#000000'}
                    onChange={(e) => onChange(e.target.value)}
                    className="absolute inset-0 size-full cursor-pointer opacity-0 disabled:cursor-not-allowed" />
            </span>
            {/* Not cut to 7 characters: what's typed stays, and the server says what's wrong. Six hex digits get their #. */}
            <Input id={id} type="text" maxLength={20} spellCheck={false} className="font-mono" disabled={disabled} required={required} placeholder={placeholder}
                aria-invalid={invalid} aria-describedby={describedBy} value={value ?? ''} onChange={(e) => onChange(normalizeHex(e.target.value))} />
            {color && (
                <span aria-hidden="true" className={cn('flex h-10 shrink-0 items-center rounded-lg px-3 text-sm font-medium shadow-xs', disabled && 'opacity-50')} style={{ background: color, color: readableOn(color) }}>Aa</span>
            )}
        </div>
    );
}
