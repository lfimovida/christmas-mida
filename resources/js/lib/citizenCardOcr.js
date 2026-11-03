// Only the existing, approved holder fields may be confirmed. No OCR draft is persisted.
export const CC_OCR_FIELDS = ['name', 'birth_date'];

// Stable Array.sort preserves the relative order of every non-CC row.
export function citizenCardFirst(a, b) {
    return Number(!!b.is_cc_slot) - Number(!!a.is_cc_slot);
}

export function selectedCitizenCardFields(draft, selected) {
    return Object.fromEntries(CC_OCR_FIELDS
        .filter((field) => selected[field] === true)
        .map((field) => [field, draft[field] ?? '']));
}

const OCR_HOLDER_UNKNOWN = 'A leitura automática do CC não está disponível para este titular.';

/**
 * #691 F3: what the «Extrair dados do CC» controls may do for one titular.
 * `ocr` is the backend's citizenCardOcr prop ({ enabled, holders: { [id]: reason|null } }),
 * `permitted` the page's own permission check. Fails closed: no prop, flag off or an
 * unknown titular never offers the extraction.
 *  - visible: false → render nothing (feature off or no permission);
 *  - allowed: false with a reason → show the reason instead of the control.
 */
export function citizenCardOcrAccess(ocr, holderId, permitted) {
    if (!permitted || !ocr?.enabled) return { visible: false, allowed: false, reason: null };
    const holders = ocr.holders || {};
    if (holderId == null || !Object.prototype.hasOwnProperty.call(holders, String(holderId))) {
        return { visible: true, allowed: false, reason: OCR_HOLDER_UNKNOWN };
    }
    const reason = holders[String(holderId)] ?? null;
    return { visible: true, allowed: reason === null, reason };
}

/**
 * LF-1556: whether the «Extrair dados do CC» button is worth offering for this
 * titular — the backend's citizenCardOcr.review ({ [id]: bool }): true while a
 * field the CC fills is empty or the holder's data was not checked against the
 * CC received (the CC is newer than the holder's last change). Without the map
 * (older backend) the button stays, as before. The «Extrair os dados do CC»
 * box next to a NEW upload is not affected.
 */
export function citizenCardOcrNeedsReview(ocr, holderId) {
    const review = ocr?.review;
    if (!review || holderId == null || !Object.prototype.hasOwnProperty.call(review, String(holderId))) return true;
    return review[String(holderId)] !== false;
}

/** The server's refusal reason for the consent gate (409 reason=rgpd_consent), else null. */
export function citizenCardRefusalMessage(error) {
    const data = error?.response?.data;
    return data?.reason === 'rgpd_consent' && typeof data.message === 'string' ? data.message : null;
}

export function citizenCardResponseMatches(result, proposalId, holderId, documentId) {
    return String(result?.proposal_id) === String(proposalId)
        && String(result?.holder_id) === String(holderId)
        && String(result?.document_id) === String(documentId);
}
