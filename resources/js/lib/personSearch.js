/**
 * Free-text matching for the person pickers ("Associar Agente", creator
 * selectors, searchable user dropdowns).
 *
 * These used to filter with `name.toLowerCase().includes(query)`, which only
 * matches a contiguous substring. Typing a first name and a surname —
 * "Tiago Teixeira" for "Tiago João Ribeiro Teixeira" — therefore found nothing,
 * and since the emails are usually `first.last`, searching by email appeared to
 * be the only thing that worked. Roughly three quarters of the agent list has a
 * middle name, so this hit most searches.
 *
 * Every whitespace-separated token must now appear somewhere in the name or the
 * email, in any order. Accents are folded too, so "joao" finds "João".
 */

/** Lowercase and strip diacritics so "JOÃO" and "joao" compare equal. */
export function normalizeForSearch(value) {
    return String(value ?? "")
        .normalize("NFD")
        .replace(/[\u0300-\u036f]/g, "")
        .toLowerCase();
}

/**
 * @param {{name?: string, email?: string}} person
 * @param {string} query
 * @returns {boolean} true for an empty query, so callers can filter unconditionally
 */
export function matchesPersonQuery(person, query) {
    const tokens = normalizeForSearch(query).split(/\s+/).filter(Boolean);
    if (tokens.length === 0) {
        return true;
    }

    const haystack = `${normalizeForSearch(person?.name)} ${normalizeForSearch(person?.email)}`;

    return tokens.every((token) => haystack.includes(token));
}
