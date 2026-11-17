// Durable, provider-neutral usage accounting. Values are deliberately estimates when
// the provider did not return a measured quantity; missing checkpoints remain unknown.
import crypto from 'node:crypto';
const valid = (n) => typeof n === 'number' && Number.isFinite(n) && n >= 0;
const COUNTERS = ['recall_seconds', 'stt_seconds', 'tts_chars', 'llm_tokens'];

export function normalizeUsage(previous = {}, generation = null) {
    const base = { recall_seconds: 0, variant: previous.variant || null, stt_seconds: 0, tts_chars: 0, llm_tokens: 0, estimated: ['recall_seconds'], incomplete: false, generation };
    const u = { ...base, ...structuredClone(previous) };
    u.sessions = Array.isArray(previous.sessions) ? previous.sessions : [];
    u.operations = u.operations && typeof u.operations === 'object' && !Array.isArray(u.operations) ? u.operations : {};
    u.pending = u.pending && typeof u.pending === 'object' && !Array.isArray(u.pending) ? u.pending : {};
    u.observed = u.observed && typeof u.observed === 'object' && !Array.isArray(u.observed) ? u.observed : {};
    u.session = generation; u.generation = generation;
    u.revision = previous.revision || 0; u.schema_version = 1;
    u.unknown = Array.isArray(previous.unknown) ? [...previous.unknown] : [];
    return u;
}

export function addOperation(usage, operation, details = {}) {
    const dimensions = Object.fromEntries(['provider', 'service', 'deployment', 'model', 'unit'].filter((k) => details[k]).map((k) => [k, String(details[k])]));
    const key = Object.keys(dimensions).length ? `${operation}:${crypto.createHash('sha256').update(JSON.stringify(dimensions)).digest('hex').slice(0, 16)}` : operation;
    usage.observed ||= {};
    if (details.idempotencyKey && usage.observed[details.idempotencyKey]) return false;
    const item = usage.operations[key] ||= { operation, ...dimensions, calls: 0, estimated: false };
    item.calls += details.calls ?? 1;
    for (const field of ['input_tokens', 'output_tokens', 'total_tokens', 'chars', 'seconds']) {
        if (valid(details[field])) item[field] = (item[field] || 0) + details[field];
    }
    if (details.model) item.model = String(details.model);
    if (details.deployment) item.deployment = String(details.deployment);
    if (details.provider) item.provider = String(details.provider);
    if (details.estimated) item.estimated = true;
    item.incomplete = !!item.incomplete || !!details.incomplete;
    if (details.from && details.until) {
        if (!item.from && item.calls > (details.calls ?? 1)) item.incomplete = true;
        item.from = item.from && item.from < details.from ? item.from : details.from;
        item.until = item.until && item.until > details.until ? item.until : details.until;
    }
    if (details.idempotencyKey) usage.observed[details.idempotencyKey] = true;
    return true;
}

export function checkpoint(usage) {
    usage.lastCheckpointAt = new Date().toISOString();
    return usage;
}

export function ledgerSnapshot(usage, generation) {
    return { schema_version: 1, generation: generation || null, session: generation || null, usage: JSON.parse(JSON.stringify(usage)), saved_at: new Date().toISOString() };
}

// Accounting has its own durable checkpoints. Its failures leave voice operational,
// preserve the last measured lower bound and explicitly make the result incomplete.
export class UsageLedger {
    constructor({ generation, previous = {}, fresh = false, read, write, onError = () => {}, now = Date.now }) {
        this.write = write; this.onError = onError; this.now = now; this.blocked = false; this.lastAudioSave = now();
        this.state = normalizeUsage(previous, generation);
        try {
            const saved = read();
            if (saved) {
                if (saved.schema_version !== 1 || saved.generation !== generation || !saved.usage || saved.usage.session !== generation
                    || COUNTERS.some((key) => !valid(saved.usage[key]) && saved.usage[key] !== null)
                    || !Number.isSafeInteger(saved.usage.revision) || saved.usage.revision < 0
                    || ['operations', 'pending', 'observed'].some((key) => !saved.usage[key] || typeof saved.usage[key] !== 'object' || Array.isArray(saved.usage[key]))
                    || Object.values(saved.usage.pending).some((intent) => !intent || typeof intent.operation !== 'string')
                    || Object.values(saved.usage.operations).some((item) => !item || typeof item.operation !== 'string'
                        || ['calls', 'input_tokens', 'output_tokens', 'total_tokens', 'chars', 'seconds'].some((key) => item[key] !== undefined && !valid(item[key])))) throw new Error('invalid usage ledger');
                this.state = normalizeUsage(saved.usage, generation);
                for (const key of COUNTERS) if (valid(previous[key])) this.state[key] = Math.max(previous[key], this.state[key] || 0);
            } else if (!fresh) {
                for (const key of COUNTERS) if (!valid(previous[key])) { this.state[key] = null; this.markUnknown(key); }
                this.markUnknown('legacy_snapshot');
            }
        } catch {
            this.blocked = true; this.markUnknown('persistence');
            for (const key of COUNTERS) if (!valid(previous[key])) { this.state[key] = null; this.markUnknown(key); }
        }
        for (const intent of Object.values(this.state.pending)) {
            if (!intent.observed) this.markUnknown('pending_request', intent.operation);
        }
        if (this.state.audio_open) this.markUnknown('stt_seconds', 'stt');
        this.state.pending = {}; this.state.audio_open = false;
    }

    markUnknown(reason, operation = null) {
        this.state.incomplete = true;
        this.state.unknown = [...new Set([...(this.state.unknown || []), reason])];
        if (operation) {
            this.state.operations[operation] ||= { operation };
            this.state.operations[operation].incomplete = true;
        }
    }

    persist() {
        this.state.revision++;
        this.state.lastCheckpointAt = new Date(this.now()).toISOString();
        if (this.blocked) return false;
        try { this.write(ledgerSnapshot(this.state, this.state.generation)); return true; }
        catch {
            this.markUnknown('persistence');
            try { this.onError(); } catch { /* accounting alerts cannot stop speech */ }
            return false;
        }
    }

    begin(operation) {
        const id = crypto.randomUUID(); this.state.pending[id] = { operation, observed: false, from: new Date(this.now()).toISOString() }; this.persist(); return id;
    }

    tokens(id, total, details = {}) {
        const intent = this.state.pending[id];
        if (!intent || intent.observed || !valid(total)) return;
        const incomplete = !valid(details.input_tokens) || !valid(details.output_tokens);
        if (addOperation(this.state, intent.operation, { ...details, total_tokens: total, incomplete, idempotencyKey: id, from: intent.from, until: new Date(this.now()).toISOString() })) {
            this.state.llm_tokens = (this.state.llm_tokens || 0) + total;
        }
        if (incomplete) this.markUnknown(!valid(details.input_tokens) ? 'input_tokens' : 'output_tokens', intent.operation);
        intent.observed = true; this.persist();
    }

    finish(id, observedWithoutTokens = false) {
        const intent = this.state.pending[id]; if (!intent) return;
        if (!intent.observed && !observedWithoutTokens) this.markUnknown('pending_request', intent.operation);
        delete this.state.pending[id]; this.persist();
    }

    tts(id, chars, voice) {
        const intent = this.state.pending[id]; if (!intent || intent.observed) return;
        addOperation(this.state, 'tts', { chars, provider: 'azure_speech', service: 'tts', model: voice, unit: 'character', idempotencyKey: id, from: intent.from, until: new Date(this.now()).toISOString() });
        this.state.tts_chars = (this.state.tts_chars || 0) + chars;
        // Count locally submitted characters; leave the intent until SDK success.
        this.persist();
    }

    startAudio() {
        this.state.audio_open = true;
        this.audioFrom = new Date(this.now()).toISOString();
        // Internal billing dimension for the streaming recognizer; not a provider SKU or price.
        addOperation(this.state, 'stt', { calls: 1, provider: 'azure_speech', service: 'stt', model: 'streaming', unit: 'second', from: this.audioFrom, until: this.audioFrom }); this.persist();
    }

    audio(seconds) {
        if (!valid(seconds)) return;
        this.state.stt_seconds = (this.state.stt_seconds || 0) + seconds;
        addOperation(this.state, 'stt', { calls: 0, seconds, provider: 'azure_speech', service: 'stt', model: 'streaming', unit: 'second', from: this.audioFrom, until: new Date(this.now()).toISOString() });
        if (this.now() - this.lastAudioSave >= 1000) { this.lastAudioSave = this.now(); this.persist(); }
    }

    stopAudio() { this.state.audio_open = false; this.persist(); }
    snapshot() { const { pending, observed, audio_open, ...result } = this.state; return structuredClone(result); }
}
