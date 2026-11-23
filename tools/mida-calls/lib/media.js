// LF-100390 — the ACS bidirectional media-streaming WebSocket protocol (JSON text frames).
// Inbound:  {kind:"AudioMetadata", audioMetadata:{encoding, sampleRate, channels, length}}
//           {kind:"AudioData", audioData:{data:<base64 PCM S16LE>, timestamp, participantRawID, silent}}
// Outbound: {Kind:"AudioData", AudioData:{Data:<base64>}, StopAudio:null}
//           {Kind:"StopAudio", AudioData:null, StopAudio:{}}   (drops what ACS still has buffered: barge-in)
// Field case differs between samples, so the parser reads both.

const pick = (o, ...names) => {
    if (!o || typeof o !== 'object') return undefined;
    for (const n of names) if (o[n] !== undefined) return o[n];
    return undefined;
};

/** One inbound frame → { kind:'metadata', sampleRate } | { kind:'audio', pcm:Buffer, silent } | { kind:'other' }. */
export function parseMediaMessage(text, { frameBytes = 640 } = {}) {
    let m;
    try {
        m = JSON.parse(typeof text === 'string' ? text : text.toString('utf8'));
    } catch {
        return { kind: 'invalid' };
    }
    const kind = String(pick(m, 'kind', 'Kind') ?? '');
    if (kind === 'AudioMetadata') {
        const md = pick(m, 'audioMetadata', 'AudioMetadata') ?? {};
        return { kind: 'metadata', sampleRate: Number(pick(md, 'sampleRate', 'SampleRate')) || null, encoding: pick(md, 'encoding', 'Encoding') ?? null };
    }
    if (kind === 'AudioData') {
        const ad = pick(m, 'audioData', 'AudioData') ?? {};
        const silent = pick(ad, 'silent', 'Silent') === true;
        const data = pick(ad, 'data', 'Data');
        // A silent frame may arrive without data: keep the clock running with zeros.
        const pcm = typeof data === 'string' && data ? Buffer.from(data, 'base64') : Buffer.alloc(silent ? frameBytes : 0);
        return { kind: 'audio', pcm, silent };
    }
    return { kind: 'other' };
}

export const audioFrame = (pcm) => JSON.stringify({ Kind: 'AudioData', AudioData: { Data: pcm.toString('base64') }, StopAudio: null });
export const stopAudioFrame = () => JSON.stringify({ Kind: 'StopAudio', AudioData: null, StopAudio: {} });

/** Split PCM into chunks of `ms` milliseconds (16-bit mono). The last one may be shorter. */
export function chunkPcm(pcm, sampleRate, ms = 100) {
    const size = Math.max(2, Math.round((sampleRate * 2 * ms) / 1000) & ~1);
    const out = [];
    for (let i = 0; i < pcm.length; i += size) out.push(pcm.subarray(i, Math.min(i + size, pcm.length)));
    return out;
}

/**
 * Sends PCM to ACS paced at real time (a small lead), so StopAudio cuts Mida off quickly
 * when the caller talks over her. `onFirstAudio` fires once per utterance (latency metric).
 */
export class Player {
    constructor({ send, sampleRate, chunkMs = 100, leadMs = 300, setTimer = setTimeout, clearTimer = clearTimeout, now = Date.now }) {
        Object.assign(this, { send, sampleRate, chunkMs, leadMs, setTimer, clearTimer, now });
        this.queue = [];
        this.timer = null;
        this.playing = false;
        this.waiters = [];
        this.firstAudioCb = null;
        this.startedAt = 0;
        this.sentMs = 0;
    }

    /** Queue one utterance; resolves when all of it was handed to ACS (or it was stopped). */
    play(pcm, { onFirstAudio = null } = {}) {
        const chunks = chunkPcm(pcm, this.sampleRate, this.chunkMs);
        if (!chunks.length) return Promise.resolve();
        this.queue.push({ chunks, onFirstAudio, first: true });
        const done = new Promise((resolve) => this.waiters.push(resolve));
        if (!this.playing) {
            this.playing = true;
            this.startedAt = this.now();
            this.sentMs = 0;
            this.tick();
        }
        return done;
    }

    tick() {
        this.timer = null;
        while (this.queue.length) {
            const item = this.queue[0];
            const ahead = this.sentMs - (this.now() - this.startedAt);
            if (ahead > this.leadMs) break;
            const chunk = item.chunks.shift();
            if (item.first) {
                item.first = false;
                item.onFirstAudio?.();
            }
            this.send(audioFrame(chunk));
            this.sentMs += (chunk.length / 2 / this.sampleRate) * 1000;
            if (!item.chunks.length) this.queue.shift();
        }
        if (this.queue.length) {
            this.timer = this.setTimer(() => this.tick(), Math.max(10, this.chunkMs / 2));
            return;
        }
        // Everything handed over; ACS plays the rest of the lead.
        this.playing = false;
        this.resolveAll();
    }

    /** Caller spoke over Mida: drop our queue and ACS's buffer. */
    stop() {
        const wasPlaying = this.playing || this.queue.length > 0;
        if (this.timer) this.clearTimer(this.timer);
        this.timer = null;
        this.queue = [];
        this.playing = false;
        this.send(stopAudioFrame());
        this.resolveAll();
        return wasPlaying;
    }

    /** True while audio is queued or still within ACS's playback window. */
    get speaking() {
        return this.playing || this.sentMs - (this.now() - this.startedAt) > 0;
    }

    resolveAll() {
        const w = this.waiters;
        this.waiters = [];
        for (const r of w) r();
    }
}
