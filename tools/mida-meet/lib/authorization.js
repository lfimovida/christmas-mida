// Technical facts only. No production authority or pre-capture provider mechanism is approved.
import crypto from 'node:crypto';
export const AUTH_STATES = new Set(['pending', 'valid', 'refused', 'revoked']);
export const PROVIDER_CAPTURE_HOLD = 'provider_pre_capture_unverified';
// Runtime bindings only: neither HTTP claims nor persisted JSON can grant access.
const captureControls = new WeakMap();
export function bindCaptureControl(meta, control) { captureControls.set(meta, control); }
export function mediaAuthorized(meta, deps = {}) {
    const control = captureControls.get(meta);
    if (control) return control.allowLive();
    return !meta?.captureMode && !meta?.capture && authorizationValid(meta, deps);
}

export function syntheticAuthorization(generation) {
    return { status: 'valid', generation: generation || null, checkedAt: new Date().toISOString(), scope: 'synthetic', evidenceHash: crypto.createHash('sha256').update(`synthetic-only:${generation}`).digest('hex') };
}

export function authorizationState(meta) {
    const a = meta?.authorization || {};
    return AUTH_STATES.has(a.status) ? a.status : 'pending';
}

export function authorizationValid(meta, { syntheticOnly = false } = {}) {
    const control = captureControls.get(meta);
    if (control) return control.allowProcessing();
    if (meta?.captureMode || meta?.capture) return false;
    const a = meta?.authorization;
    return syntheticOnly === true && a?.scope === 'synthetic' && a.status === 'valid'
        && /^[a-f0-9]{64}$/.test(a.evidenceHash || '') && Number.isFinite(Date.parse(a.checkedAt))
        && !!meta.generation && a.generation === meta.generation;
}

export function requireAuthorization(meta, { syntheticOnly = false } = {}) {
    if (!authorizationValid(meta, { syntheticOnly })) {
        const e = new Error('Captação e processamento bloqueados: autorização e mecanismo pré-captação por aprovar.');
        e.status = 423;
        e.code = syntheticOnly ? `authorization_${authorizationState(meta)}` : PROVIDER_CAPTURE_HOLD;
        throw e;
    }
}

export function invalidateForParticipant(meta, participantId) {
    if (!participantId || authorizationState(meta) !== 'valid') return false;
    meta.authorization = { ...meta.authorization, status: 'pending', reason: 'uncovered_participant', checkedAt: new Date().toISOString() };
    return true;
}
