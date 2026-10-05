/**
 * Search in the Business Partner picker of a credit process (LF-1105).
 *
 * The picker receives the whole contacts memory (business_partners, no server
 * pagination), so the filtering happens here, on name, email and phone:
 *
 * - text is compared without accents, case or surrounding spaces;
 * - phones are compared by their digits too, because "Novo contacto" stores the
 *   number exactly as typed ("912 345 678", "+351 933 000 111"), so a search for
 *   "912345678" must still find it. The Portuguese prefix (+351 / 00351) is
 *   ignored on both sides;
 * - the partner currently selected in the <select> is always kept in the list
 *   (the select must never hold a value with no option), but it does NOT count
 *   as a match — otherwise the "no results" message could never show while a
 *   partner is selected.
 */

const COMBINING_MARKS = /[̀-ͯ]/g;
const MIN_PHONE_DIGITS = 3;

/**
 * @param {unknown} value
 * @returns {string} lower-case, accent-free, trimmed
 */
export function normalizePartnerSearch(value) {
    return (value == null ? "" : String(value))
        .toLowerCase()
        .normalize("NFD")
        .replace(COMBINING_MARKS, "")
        .trim();
}

/**
 * Digits of a stored phone, without the Portuguese prefix when what follows is
 * a full 9-digit national number.
 * @param {unknown} phone
 * @returns {string}
 */
export function storedPhoneDigits(phone) {
    const digits = (phone == null ? "" : String(phone)).replace(/\D/g, "");
    return digits.replace(/^(?:00)?351(?=\d{9}$)/, "");
}

/**
 * Digits of a search query, or "" when the query is not a phone search (it has
 * letters, or too few digits to mean anything). A leading +351 / 00351 is
 * dropped even on a partial number ("+351 96").
 * @param {unknown} search
 * @returns {string}
 */
export function queryPhoneDigits(search) {
    const raw = (search == null ? "" : String(search)).trim();
    if (/\p{L}/u.test(raw)) return "";
    const digits = raw
        .replace(/^(?:\+|00)\s*3\s*5\s*1/, "")
        .replace(/\D/g, "")
        .replace(/^351(?=\d{9}$)/, "");
    return digits.length >= MIN_PHONE_DIGITS ? digits : "";
}

/**
 * @param {{name?: string, email?: string, phone?: string}} partner
 * @param {unknown} search raw search text
 * @returns {boolean}
 */
export function partnerMatchesSearch(partner, search) {
    const query = normalizePartnerSearch(search);
    if (!query || !partner) return false;

    if ([partner.name, partner.email, partner.phone].some((field) => normalizePartnerSearch(field).includes(query))) {
        return true;
    }

    const digits = queryPhoneDigits(search);
    return digits !== "" && storedPhoneDigits(partner.phone).includes(digits);
}

/**
 * @param {Array<{id: number|string, name?: string, email?: string, phone?: string}>} options
 * @param {unknown} search raw search text
 * @param {number|string|null} selectedId the <select>'s current value
 * @returns {{options: Array, matchCount: number, query: string}}
 *   options   — what the <select> renders (matches + the selected partner)
 *   matchCount — real matches only, the selected partner excluded
 *   query     — the normalised query ("" = no search)
 */
export function filterPartnerOptions(options, search, selectedId = "") {
    const list = Array.isArray(options) ? options : [];
    const query = normalizePartnerSearch(search);
    if (!query) {
        return { options: list, matchCount: list.length, query };
    }

    const selected = selectedId == null ? "" : String(selectedId);
    let matchCount = 0;
    const filtered = list.filter((partner) => {
        const matches = partnerMatchesSearch(partner, search);
        if (matches) matchCount++;
        return matches || (selected !== "" && String(partner.id) === selected);
    });

    return { options: filtered, matchCount, query };
}

/**
 * Text of a picker option. The phone is shown so a match found by phone can be
 * confirmed in the list itself.
 * @param {{name?: string, email?: string, phone?: string}} partner
 * @returns {string}
 */
export function partnerOptionLabel(partner) {
    const name = partner?.name ?? "";
    const email = partner?.email ? ` — ${partner.email}` : "";
    const phone = partner?.phone ? ` · ${partner.phone}` : "";
    return `${name}${email}${phone}`;
}
