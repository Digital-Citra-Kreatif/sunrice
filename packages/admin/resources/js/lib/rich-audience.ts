/**
 * The paywall divider and audience blocks of the rich text editor
 * (components/app/rich-text-audience.tsx): the tokens an audience block
 * offers, its roles as the JSON string array the HTML carries, and the
 * readable labels the editor shows on them (never saved as content).
 */

/** Who an audience block (`<section data-audience="…">`) shows its content to. */
export const AUDIENCE_TOKENS = ['everyone', 'guests', 'members', 'roles', 'except'] as const;

export type AudienceToken = (typeof AUDIENCE_TOKENS)[number];

/** The tokens that choose holders of roles: at least one role must be picked. */
const ROLE_TOKENS: readonly AudienceToken[] = ['roles', 'except'];

/** The token of a `data-audience` attribute, or null when it isn't one. */
export function parseAudienceToken(value: string | null): AudienceToken | null {
    return (AUDIENCE_TOKENS as readonly string[]).includes(value ?? '') ? (value as AudienceToken) : null;
}

/** Whether the token asks for roles (roles, except), so an empty choice is refused. */
export function audienceNeedsRoles(token: AudienceToken): boolean {
    return ROLE_TOKENS.includes(token);
}

/**
 * The roles of a `data-roles` attribute: always a JSON string array in the
 * HTML; anything else (junk, a non-array) reads as no roles, including
 * a list with a non-string entry.
 */
export function parseRolesJson(value: string | null): string[] {
    if (typeof value !== 'string' || value === '') return [];
    try {
        const parsed: unknown = JSON.parse(value);
        return Array.isArray(parsed) && parsed.every((role) => typeof role === 'string' && role.length > 0) ? parsed : [];
    } catch {
        return [];
    }
}

/** The roles as the JSON string array `data-roles` carries ("[]" when none). */
export function rolesJson(roles: string[]): string {
    return JSON.stringify(roles);
}

/** Whether an audience choice can be applied: roles where the token asks for them. */
export function validAudience(token: AudienceToken, roles: string[]): boolean {
    return !audienceNeedsRoles(token) || roles.length > 0;
}

/** Says a text in the user's language (the panel's t); the tests run without one. */
type Translate = (text: string, replace?: Record<string, string | number>) => string;
const english: Translate = (text, replace = {}) => text.replace(/:([A-Za-z_]+)/g, (match, key: string) => (key in replace ? String(replace[key]) : match));

/** The token's name in the dialog's choices ("Members with any chosen role"). */
export function audienceTokenLabel(token: AudienceToken, t: Translate = english): string {
    switch (token) {
        case 'everyone': return t('Everyone');
        case 'guests': return t('Guests only');
        case 'members': return t('Members only');
        case 'roles': return t('Members with any chosen role');
        case 'except': return t('Everyone except chosen roles');
    }
}

/**
 * The readable label the editor shows on an audience block ("Members only",
 * "Everyone except holders of these roles: premium, gold"). It lives in the
 * node view, outside the document, so it is never saved as content.
 */
export function audienceLabel(token: AudienceToken, roles: string[], t: Translate = english): string {
    const list = roles.join(', ');
    switch (token) {
        case 'everyone': return t('Everyone');
        case 'guests': return t('Guests only');
        case 'members': return t('Members only');
        case 'roles': return t('Members with any of these roles: :roles', { roles: list });
        case 'except': return t('Everyone except holders of these roles: :roles', { roles: list });
    }
}
