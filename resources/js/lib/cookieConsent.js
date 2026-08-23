/**
 * Cookie-consent state.
 *
 * The published Política de Cookies (/cookies) says strictly-necessary cookies
 * are used automatically and that everything else — análise, funcionalidade,
 * marketing — is only used after explicit consent given through a banner. This
 * module is the store behind that promise; `tracking.js` is what acts on it.
 *
 * The choice lives in a first-party cookie rather than localStorage so it
 * expires on its own after CONSENT_MAX_AGE_DAYS instead of lingering forever.
 *
 * Note it is NOT readable server-side: Laravel's EncryptCookies middleware has
 * no exception for it, so PHP sees null. Everything that acts on consent runs
 * in the browser. If something ever needs to branch on consent server-side, add
 * 'lf_cookie_consent' to the EncryptCookies except list first — reading it in
 * PHP without that will silently look like "never decided".
 */

export const CONSENT_COOKIE = 'lf_cookie_consent';

/**
 * Bump when the set of categories or the trackers behind them changes in a way
 * that makes an earlier answer no longer informed — stored choices from an
 * older version are treated as "never asked" and the banner shows again.
 */
export const CONSENT_VERSION = 1;

/** Six months, the upper bound CNPD guidance treats as reasonable for consent. */
export const CONSENT_MAX_AGE_DAYS = 180;

/**
 * Everything that is not strictly necessary. Mirrors the categories named in
 * sections 3.2 / 3.3 / 3.4 of the cookie policy.
 *
 * Today only `marketing` gates real trackers (Google Ads gtag + Meta Pixel).
 * `analytics` and `functionality` are collected and honoured by `hasConsent()`
 * so anything added later has a gate to sit behind — do not add a tracker in
 * those categories without checking `hasConsent()` first.
 */
export const OPTIONAL_CATEGORIES = ['analytics', 'functionality', 'marketing'];

/** Fired on window whenever the stored choice changes. */
export const CONSENT_CHANGE_EVENT = 'lf:cookie-consent-change';

/** Fired on window to re-open the banner from a "gerir cookies" link. */
export const CONSENT_OPEN_EVENT = 'lf:cookie-consent-open';

const ALL_DENIED = Object.freeze(
    OPTIONAL_CATEGORIES.reduce((acc, key) => ({ ...acc, [key]: false }), {}),
);

const ALL_GRANTED = Object.freeze(
    OPTIONAL_CATEGORIES.reduce((acc, key) => ({ ...acc, [key]: true }), {}),
);

export const DENY_ALL = ALL_DENIED;
export const ACCEPT_ALL = ALL_GRANTED;

function readCookie(name) {
    if (typeof document === 'undefined') {
        return null;
    }

    const match = document.cookie
        .split('; ')
        .find((row) => row.startsWith(`${name}=`));

    return match ? match.slice(name.length + 1) : null;
}

function writeCookie(name, value, days) {
    if (typeof document === 'undefined') {
        return;
    }

    const maxAge = days * 24 * 60 * 60;
    const secure = window.location.protocol === 'https:' ? '; Secure' : '';

    document.cookie = `${name}=${value}; Max-Age=${maxAge}; Path=/; SameSite=Lax${secure}`;
}

function deleteCookie(name) {
    if (typeof document === 'undefined') {
        return;
    }

    document.cookie = `${name}=; Max-Age=0; Path=/; SameSite=Lax`;
}

/**
 * The stored choice, or null when the visitor has never answered (or answered
 * an older version of the question).
 *
 * @returns {{version: number, analytics: boolean, functionality: boolean, marketing: boolean, decidedAt: string}|null}
 */
export function readConsent() {
    const raw = readCookie(CONSENT_COOKIE);

    if (!raw) {
        return null;
    }

    let parsed;

    try {
        parsed = JSON.parse(decodeURIComponent(raw));
    } catch {
        // Corrupt or hand-edited value — treat as never answered rather than
        // guessing, and clear it so we are not re-parsing garbage every load.
        deleteCookie(CONSENT_COOKIE);
        return null;
    }

    if (!parsed || parsed.version !== CONSENT_VERSION) {
        return null;
    }

    return {
        version: CONSENT_VERSION,
        decidedAt: parsed.decidedAt ?? null,
        ...OPTIONAL_CATEGORIES.reduce(
            (acc, key) => ({ ...acc, [key]: parsed[key] === true }),
            {},
        ),
    };
}

/** Whether a decision has been recorded at all. */
export function hasDecided() {
    return readConsent() !== null;
}

/**
 * Whether a non-essential category may be used. Denies until asked — the whole
 * point of prior consent.
 */
export function hasConsent(category) {
    const consent = readConsent();

    return consent ? consent[category] === true : false;
}

/**
 * Persist a choice and notify listeners.
 *
 * @param {Record<string, boolean>} preferences per-category answers
 */
export function saveConsent(preferences) {
    const previous = readConsent();

    const consent = {
        version: CONSENT_VERSION,
        decidedAt: new Date().toISOString(),
        ...OPTIONAL_CATEGORIES.reduce(
            (acc, key) => ({ ...acc, [key]: preferences[key] === true }),
            {},
        ),
    };

    writeCookie(
        CONSENT_COOKIE,
        encodeURIComponent(JSON.stringify(consent)),
        CONSENT_MAX_AGE_DAYS,
    );

    if (typeof window !== 'undefined') {
        window.dispatchEvent(
            new CustomEvent(CONSENT_CHANGE_EVENT, {
                detail: { consent, previous },
            }),
        );
    }

    return consent;
}

/** Forget the choice, so the banner asks again. Used by tests and by support. */
export function clearConsent() {
    deleteCookie(CONSENT_COOKIE);
}

/** Ask the banner to re-open so the visitor can change their mind. */
export function openCookiePreferences() {
    if (typeof window !== 'undefined') {
        window.dispatchEvent(new CustomEvent(CONSENT_OPEN_EVENT));
    }
}

/**
 * @param {(detail: {consent: object, previous: object|null}) => void} callback
 * @returns {() => void} unsubscribe
 */
export function onConsentChange(callback) {
    if (typeof window === 'undefined') {
        return () => {};
    }

    const handler = (event) => callback(event.detail);

    window.addEventListener(CONSENT_CHANGE_EVENT, handler);

    return () => window.removeEventListener(CONSENT_CHANGE_EVENT, handler);
}
