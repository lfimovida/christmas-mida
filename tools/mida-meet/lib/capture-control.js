// No policy authority is shipped here. HTTP claims and disk snapshots cannot grant access;
// the authority is an injected verify() (lib/platform-authority.js in production).
export const CAPTURE_STATES = new Set(['requested', 'joining', 'awaiting_authorization', 'authorized', 'starting', 'capturing', 'stopping', 'stopped', 'closed', 'blocked']);
export const CAPTURE_HOLD = 'provider_pre_capture_unverified';
const permits = new WeakMap();
const terminal = new Set(['call_ended', 'done', 'cancelled', 'fatal', 'error']);
const fail = (message, status = 423, code = CAPTURE_HOLD) => Object.assign(new Error(message), { status, code });
const requestOk = id => typeof id === 'string' && /^[A-Za-z0-9_-]{1,100}$/.test(id);
const text = value => typeof value === 'string' && value.trim().length > 0 && value.length <= 200;

export function consumeCapturePermit(value, operation, binding = {}) {
    const p = value && typeof value === 'object' ? permits.get(value) : null;
    if (!p || p.used || p.operation !== operation || p.uuid !== binding.uuid || p.generation !== binding.generation
        || (p.botId && p.botId !== binding.botId) || p.expiresAt <= p.owner.now()
        || p.epoch !== p.owner.epoch || p.owner.stopRequested) throw fail('invalid or expired capture permit');
    p.used = true;
}

export class CaptureControl {
    constructor({ meta, save, stopLocal = () => {}, provider, recordingConfig = () => null, verify = null, now = () => Date.now(), recovered = false }) {
        if (!meta?.uuid || !meta.generation || typeof save !== 'function' || !provider) throw new TypeError('capture context required');
        Object.assign(this, { meta, save, stopLocal, provider, recordingConfig, verify, now });
        this.generation = meta.generation;
        this.epoch = 0;
        this.grant = null;
        this.startTask = null;
        this.pendingStart = null;
        this.stopTask = null;
        this.safetyTask = null;
        this.stopRequested = false;
        this.everCaptured = false;
        this.expiryTimer = null;
        const old = meta.capture;
        const restore = recovered || old !== undefined;
        this.capture = { mode: 'controlled', state: restore ? 'blocked' : 'requested',
            revision: (Number.isSafeInteger(old?.revision) && old.revision >= 0 ? old.revision : 0) + 1,
            generation: this.generation, reason: restore ? 'restart_reverification_required' : null };
        if (restore) {
            this.stopRequested = true;
            if (requestOk(old?.startRequest?.id)) this.capture.startRequest = { id: old.startRequest.id, state: 'interrupted' };
            this.closeLocal();
        }
        this.persist();
        if (restore && meta.botId) this.scheduleSafetyStop();
    }

    snapshot() {
        return { mode: 'controlled', state: this.capture.state, revision: this.capture.revision, generation: this.generation,
            reason: this.capture.reason, provider_confirmed: this.capture.state === 'capturing' && !this.stopRequested };
    }
    closeLocal() { try { this.stopLocal(); } catch { /* authority still invalidated */ } }
    persist() {
        this.meta.capture = { ...this.capture };
        try { this.save(); }
        catch (error) { this.block('persistence_failure', false); throw error; }
    }
    transition(state, reason = null) {
        this.capture = { ...this.capture, state, reason, revision: this.capture.revision + 1 };
        this.persist();
    }
    block(reason, persist = true) {
        clearTimeout(this.expiryTimer);
        this.stopRequested = true;
        this.epoch++;
        this.grant = null;
        this.closeLocal();
        this.capture = { ...this.capture, state: 'blocked', reason, revision: this.capture.revision + 1 };
        this.meta.capture = { ...this.capture };
        if (persist) { try { this.save(); } catch { /* no recursion on failed disk */ } }
        this.scheduleSafetyStop();
    }
    fail(reason) { this.block(reason); return this.snapshot(); }
    async trusted(operation) {
        if (typeof this.verify !== 'function') throw fail('capture verification unavailable');
        let result;
        try { result = await this.verify({ operation, uuid: this.meta.uuid, generation: this.generation, botId: this.meta.botId || null }); }
        catch { throw fail('capture verification unavailable'); }
        if (!result || result.verified !== true || result.operation !== operation || result.uuid !== this.meta.uuid || result.generation !== this.generation
            || !Number.isFinite(Date.parse(result.expiresAt)) || Date.parse(result.expiresAt) <= this.now()) throw fail('capture verification denied');
        return result;
    }
    mint(operation, expiresAt) {
        const permit = Object.freeze({});
        permits.set(permit, { owner: this, epoch: this.epoch, operation, uuid: this.meta.uuid, generation: this.generation,
            botId: operation === 'start' ? this.meta.botId : null, expiresAt: Math.min(this.now() + 60000, Date.parse(expiresAt)), used: false });
        return permit;
    }
    async prepareJoin() {
        if (this.capture.state !== 'requested' || this.stopRequested) throw fail('join state conflict', 409, 'capture_state_conflict');
        const epoch = this.epoch;
        const result = await this.trusted('join');
        if (epoch !== this.epoch || this.stopRequested) throw fail('admission no longer current');
        this.transition('joining');
        return this.mint('join', result.expiresAt);
    }
    start({ generation, request_id } = {}) {
        if (generation !== this.generation) return Promise.reject(fail('generation mismatch', 409, 'generation_mismatch'));
        if (!requestOk(request_id)) return Promise.reject(fail('invalid request id', 422, 'invalid_request_id'));
        if (this.startTask) return this.startTask.id === request_id ? this.startTask.promise : Promise.reject(fail('start already requested', 409, 'capture_start_conflict'));
        if (this.capture.startRequest) return this.capture.startRequest.id === request_id ? Promise.resolve(this.snapshot()) : Promise.reject(fail('start already requested', 409, 'capture_start_conflict'));
        if (this.capture.state !== 'awaiting_authorization' || !this.meta.botId || this.stopRequested) return Promise.reject(fail('capture authorization pending'));
        const task = { id: request_id, promise: null };
        this.startTask = task; // reserve before the verifier's first await
        task.promise = Promise.resolve().then(() => this.startOnce(request_id)).finally(() => { this.startTask = null; });
        return task.promise;
    }
    async startOnce(id) {
        const epoch = this.epoch;
        let proof;
        try { proof = await this.trusted('capture'); }
        catch { this.block('authorization_unverified'); throw fail('capture verification denied'); }
        if (epoch !== this.epoch || this.stopRequested || this.capture.state !== 'awaiting_authorization') throw fail('authorization no longer current');
        const participants = proof.participantIds;
        const zoomIds = proof.zoomConfUserIds ?? [];
        // Separately approved LF solo-pilot procedure: the authenticated host is
        // verified by the Windows operator before capture, with the Zoom room locked.
        // Never derive this branch from an HTTP claim or invent Recall session IDs.
        const host = proof.hostAttestation;
        const assisted = this.meta.platform === 'zoom' && host?.procedure === 'host-assisted-locked-solo-v1'
            && host.authenticatedZoomAccount === true && host.onlyHostAndMida === true && host.meetingLocked === true
            && /^[a-f0-9]{64}$/.test(host.zoomAccountHash || '') && host.evidenceHash === proof.evidenceHash;
        // André 29/10: the organiser's declaration at meeting creation is the authority (platform
        // MeetingAuthority). It covers the whole room and honestly claims no admission control;
        // per-participant verification is a separate card.
        const org = proof.organiserAttestation;
        const attested = !assisted && org?.procedure === 'organiser-notice-v1' && org.evidenceHash === proof.evidenceHash
            && Number.isFinite(Date.parse(org.attestedAt)) && proof.admissionsControlled === false
            && Array.isArray(participants) && participants.length === 0 && Array.isArray(zoomIds) && zoomIds.length === 0;
        if (!/^[a-f0-9]{64}$/i.test(proof.evidenceHash || '') || !text(proof.authorityId) || !text(proof.policyVersion) || !text(proof.noticeVersion)
            || !Array.isArray(participants) || (!participants.length && !assisted && !attested) || participants.length > 512 || !participants.every(text)
            || new Set(participants).size !== participants.length || (proof.admissionsControlled !== true && !attested) || typeof proof.postProcessingAllowed !== 'boolean'
            || !Array.isArray(zoomIds) || zoomIds.length > 512 || !zoomIds.every(text) || new Set(zoomIds).size !== zoomIds.length
            || (zoomIds.length > 0 && this.meta.platform !== 'zoom')
            || (proof.botId !== undefined && proof.botId !== this.meta.botId)) {
            this.block('invalid_authorization_proof'); throw fail('invalid authorization proof');
        }
        this.capture.verification = { evidenceHash: proof.evidenceHash, authorityId: proof.authorityId,
            policyVersion: proof.policyVersion, noticeVersion: proof.noticeVersion, expiresAt: proof.expiresAt,
            checkedAt: new Date(this.now()).toISOString() };
        this.transition('authorized');
        this.grant = { expiresAt: proof.expiresAt, participantIds: [...participants], zoomConfUserIds: [...zoomIds], postProcessingAllowed: proof.postProcessingAllowed,
            assisted, attested, boundHostId: null, boundZoomId: null };
        this.armExpiry();
        this.capture.startRequest = { id, state: 'intent' };
        this.transition('starting'); // durable before external side effects
        try {
            const body = this.recordingConfig(), permit = this.mint('start', proof.expiresAt);
            this.pendingStart = Promise.resolve().then(() => {
                if (!this.grantCurrent() || this.stopRequested || epoch !== this.epoch) throw fail('authorization no longer current');
                return this.provider.startRecording(this.meta.botId, body, permit);
            });
            await this.pendingStart;
            if (epoch !== this.epoch || this.stopRequested) return this.snapshot();
            this.capture.startRequest = { id, state: 'accepted' };
            this.startAcceptedAt = this.now();
            this.persist(); // fresh provider observation is still required
            return this.snapshot();
        } catch {
            this.block('start_outcome_ambiguous');
            throw fail('capture start unconfirmed', 502, 'capture_start_unconfirmed');
        } finally { this.pendingStart = null; }
    }
    observe(code) {
        if (this.grant && !this.grantCurrent()) this.block('authorization_expired');
        if (['blocked', 'stopped', 'closed'].includes(this.capture.state)) {
            if (code === 'in_call_recording') this.scheduleSafetyStop();
            return this.snapshot();
        }
        if (code === 'in_call_not_recording') {
            if (this.capture.state === 'joining') this.transition('awaiting_authorization');
            else if (this.capture.state === 'capturing') this.block('unexpected_capture_stop');
            else if (this.capture.state === 'starting' && this.startAcceptedAt && this.now() - this.startAcceptedAt > 30000) this.block('capture_start_unconfirmed');
        } else if (code === 'in_call_recording') {
            if (this.capture.state === 'capturing') this.allowLive();
            else if (this.capture.state === 'starting' && this.capture.startRequest?.state === 'accepted' && this.grantCurrent()) {
                this.everCaptured = true;
                this.transition('capturing');
            } else if (!['starting', 'stopping'].includes(this.capture.state)) this.block('unexpected_provider_capture');
        } else if (terminal.has(code)) {
            if (this.capture.state === 'starting' || this.pendingStart) this.block('capture_start_unconfirmed');
            else { this.closeLocal(); this.transition('closed'); }
        } else if (this.capture.state === 'capturing') this.block('provider_state_unverified');
        return this.snapshot();
    }
    // Periodic re-verification (platform authority). An explicit denial stops capture now;
    // an unreachable authority renews nothing, so the grant lapses at its own expiresAt.
    async renew() {
        if (!this.grant || typeof this.verify !== 'function') return this.snapshot();
        const epoch = this.epoch;
        // After the call only the minutes of what was captured remain to be authorised.
        const phase = ['stopping', 'stopped', 'closed'].includes(this.capture.state) ? 'post' : 'live';
        let result;
        try { result = await this.verify({ operation: 'lease', uuid: this.meta.uuid, generation: this.generation, botId: this.meta.botId || null, phase }); }
        catch (error) { if (error?.denied === true && epoch === this.epoch) this.block('authorization_revoked'); return this.snapshot(); }
        if (epoch !== this.epoch || !this.grant) return this.snapshot();
        if (!result || result.verified !== true || result.operation !== 'lease' || result.uuid !== this.meta.uuid || result.generation !== this.generation
            || (result.botId != null && result.botId !== this.meta.botId)
            || (result.evidenceHash !== undefined && result.evidenceHash !== this.capture.verification?.evidenceHash)
            || !Number.isFinite(Date.parse(result.expiresAt)) || Date.parse(result.expiresAt) <= this.now()) {
            this.block('authorization_revoked'); return this.snapshot();
        }
        this.grant.expiresAt = result.expiresAt;
        this.armExpiry();
        return this.snapshot();
    }
    async checkAwaiting() {
        if (this.grant || !this.meta.botId || !['joining', 'awaiting_authorization'].includes(this.capture.state) || typeof this.verify !== 'function') return this.snapshot();
        const epoch = this.epoch;
        try { await this.trustedRaw('awaiting'); }
        catch (error) { if (error?.denied === true && epoch === this.epoch && !this.grant) this.block('authorization_revoked'); }
        return this.snapshot();
    }
    async trustedRaw(operation) {
        const result = await this.verify({ operation, uuid: this.meta.uuid, generation: this.generation, botId: this.meta.botId || null });
        if (!result || result.verified !== true || result.operation !== operation || result.uuid !== this.meta.uuid || result.generation !== this.generation)
            throw Object.assign(new Error('capture verification denied'), { denied: true });
        return result;
    }
    grantCurrent() { return !!this.grant && Date.parse(this.grant.expiresAt) > this.now(); }
    armExpiry() {
        clearTimeout(this.expiryTimer);
        if (!this.grant) return;
        this.expiryTimer = setTimeout(() => {
            if (!this.grantCurrent()) this.block('authorization_expired');
            else this.armExpiry();
        }, Math.min(2147483647, Math.max(0, Date.parse(this.grant.expiresAt) - this.now())));
        this.expiryTimer.unref?.();
    }
    dispose() { clearTimeout(this.expiryTimer); this.grant = null; }
    allowLive() {
        if (this.capture.state === 'capturing' && !this.grantCurrent()) this.block('authorization_expired');
        return this.capture.state === 'capturing' && !this.stopRequested && this.grantCurrent();
    }
    allowProcessing() {
        if (this.capture.state === 'capturing') return this.allowLive();
        return this.everCaptured && ['stopped', 'closed'].includes(this.capture.state) && this.grantCurrent() && this.grant.postProcessingAllowed;
    }
    participant(id, participant = null) {
        if (!this.allowLive()) return false;
        if (id == null || !text(String(id))) { this.block('uncovered_participant'); return false; }
        const zoom = participant?.extra_data?.zoom;
        if (this.grant.assisted) {
            // Provider-signed events bind the actual session ID only when observed.
            // A guest, second identity or non-host invalidates the solo pilot grant.
            if (participant?.is_host !== true || zoom?.guest !== false || !text(zoom.conf_user_id)
                || (this.grant.boundHostId && this.grant.boundHostId !== String(id))
                || (this.grant.boundZoomId && this.grant.boundZoomId !== zoom.conf_user_id)) {
                this.block('solo_pilot_identity_or_roster_changed'); return false;
            }
            this.grant.boundHostId = String(id); this.grant.boundZoomId = zoom.conf_user_id;
            if (!this.grant.participantIds.includes(String(id))) this.grant.participantIds.push(String(id));
            return true;
        }
        // Organiser-attested grant: the organiser answered for informing everyone in the room.
        if (this.grant.attested) return true;
        // Only the trusted server proof can pre-authorize stable Zoom identities. Names,
        // calendar email guesses and organizer checkbox values are never identity evidence.
        if (this.meta.platform === 'zoom' && zoom?.guest === false && text(zoom.conf_user_id)
            && this.grant.zoomConfUserIds.includes(zoom.conf_user_id) && id != null) {
            if (!this.grant.participantIds.includes(String(id))) this.grant.participantIds.push(String(id));
            return true;
        }
        if (!this.grant.participantIds.includes(String(id))) { this.block('uncovered_participant'); return false; }
        return true;
    }
    scheduleSafetyStop() {
        if (!this.meta.botId || this.safetyTask) return;
        const pending = this.pendingStart;
        this.safetyTask = Promise.resolve().then(async () => {
            if (pending) { try { await pending; } catch { /* still stop after a lost start response */ } }
            try {
                await this.boundBot();
                try { await this.provider.stopRecording(this.meta.botId); }
                finally { await this.provider.leaveCall?.(this.meta.botId); }
            } catch { /* never stop a foreign bot, and never claim confirmed */ }
        }).finally(() => { this.safetyTask = null; });
    }
    async boundBot() {
        if (!this.meta.botId || typeof this.provider.getBot !== 'function') throw fail('bot verification unavailable');
        const bot = await this.provider.getBot(this.meta.botId), md = bot?.metadata || {};
        if (bot?.id !== this.meta.botId || md.app !== 'mida-meet' || md.sid !== this.meta.sid || md.generation !== this.generation) throw fail('bot identity mismatch');
        return bot;
    }
    stop({ generation, request_id, reason = 'operator_stop' } = {}) {
        if (generation !== this.generation) return Promise.reject(fail('generation mismatch', 409, 'generation_mismatch'));
        if (!requestOk(request_id)) return Promise.reject(fail('invalid request id', 422, 'invalid_request_id'));
        if (this.stopTask) return this.stopTask.id === request_id ? this.stopTask.promise : Promise.reject(fail('stop pending', 409, 'capture_stop_conflict'));
        if (this.capture.stopRequest?.id === request_id) return Promise.resolve(this.snapshot());
        this.stopRequested = true;
        this.epoch++;
        this.closeLocal();
        const retain = ['operator_stop', 'pilot_duration_limit'].includes(reason) && this.everCaptured && this.grantCurrent() && this.grant.postProcessingAllowed;
        if (!retain) this.grant = null;
        this.capture.stopRequest = { id: request_id };
        const wasTerminal = ['closed', 'blocked', 'stopped'].includes(this.capture.state);
        try { this.transition(wasTerminal ? this.capture.state : 'stopping', wasTerminal ? this.capture.reason : reason); }
        catch (error) { return Promise.reject(error); }
        const task = { id: request_id, promise: null };
        this.stopTask = task;
        task.promise = Promise.resolve().then(async () => {
            if (this.pendingStart) { try { await this.pendingStart; } catch { /* verify stop below */ } }
            try {
                await this.boundBot();
                try { await this.provider.stopRecording(this.meta.botId); } catch { /* status may prove already stopped */ }
                const bot = await this.boundBot(), code = bot?.status_changes?.at(-1)?.code;
                if (!(code === 'in_call_not_recording' || terminal.has(code))) throw fail('provider stop unconfirmed');
                if (['closed', 'blocked', 'stopped'].includes(this.capture.state)) return this.snapshot();
                this.transition('stopped', reason);
                return this.snapshot();
            } catch { this.block('provider_stop_unconfirmed'); throw fail('provider stop unconfirmed', 502, 'provider_stop_unconfirmed'); }
        }).finally(() => { this.stopTask = null; });
        return task.promise;
    }
}
