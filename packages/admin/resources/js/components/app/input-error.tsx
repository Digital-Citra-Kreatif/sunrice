import { cn } from '@/lib/utils';

/** A field's validation message, under the field. */
export function InputError({ message, className, id }: { message?: string; className?: string; id?: string }) {
    return message ? <p id={id} role="alert" className={cn('text-sm text-destructive', className)}>{message}</p> : null;
}
