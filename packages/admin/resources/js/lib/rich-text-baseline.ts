/**
 * Keeps the rich text editor's own clean-ups of the HTML it was given out of
 * the form, so opening a record doesn't count as an edit.
 *
 * TipTap reads the saved HTML into its document and writes it back its own
 * way: it adds an empty paragraph after a list or an image at the end (the
 * trailing node, appended to the first transaction, even one that only opens
 * a menu), drops attributes it doesn't keep, quotes and orders attributes its
 * way. Reported as a change, any of these marked the form dirty ("You have
 * unsaved edits", the leave-page question) before anyone typed.
 *
 * - `normalised(html)`: the editor's HTML after a change no one made (its
 *   creation, a transaction that didn't change the text itself but had the
 *   text normalised); nothing is reported (undefined). While the form still
 *   holds the saved value, this is the saved value as the editor writes it.
 * - `edit(html)`: the HTML after a real edit (typing, a toolbar button,
 *   paste, undo); reported, except that the saved value as the editor writes
 *   it reports the saved value itself, so undoing every edit is clean again.
 */
export function richTextBaseline(initial: string): {
    normalised(html: string | null): undefined;
    edit(html: string | null): string | null;
} {
    // The saved value as the editor writes it (null: empty), once known.
    let clean: string | null | undefined;
    // What the form was last told: the saved value until a real edit.
    let reported: string | null = initial;

    return {
        normalised(html) {
            if (reported === initial) clean = html;
            return undefined;
        },
        edit(html) {
            reported = clean !== undefined && html === clean ? initial : html;
            return reported;
        },
    };
}
