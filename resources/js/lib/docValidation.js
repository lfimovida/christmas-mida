// Pure helper for the permanent validation counter in the "Documentos Submetidos
// pelo Cliente" box (LF-100102). Extracted so the tri-state logic can be tested
// without rendering React.
//
// fundingValidationSummary counts REJECTED documents separately from PENDING, so
// a box with 0 pending is NOT necessarily "all validated": it may hold documents
// that were rejected and are waiting on a fresh submission. Reporting green there
// would tell the GC everything is fine while two documents were sent back.
//
// Returns null when there is nothing submitted to count; otherwise a tone:
//   'pending'   — still to validate (blue)
//   'rejected'  — none pending, but some rejected → awaiting re-submission (amber)
//   'validated' — everything validated (green)
export function validationCounterState(validation) {
    if (!validation || !validation.total || validation.total <= 0) return null;
    if (validation.pending > 0) {
        return { tone: 'pending', count: validation.pending };
    }
    if (validation.rejected > 0) {
        return { tone: 'rejected', count: validation.rejected };
    }
    return { tone: 'validated', count: 0 };
}
