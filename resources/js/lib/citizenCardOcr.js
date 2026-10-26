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

export function citizenCardResponseMatches(result, proposalId, holderId, documentId) {
    return String(result?.proposal_id) === String(proposalId)
        && String(result?.holder_id) === String(holderId)
        && String(result?.document_id) === String(documentId);
}
