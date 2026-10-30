// LF-100584: shared set-up of the turn-taking suites (simulated Recall VAD, STT finals, fake player).
// Short, configurable waits keep each file well under the runner's 30 s per file; the tests that measure
// the real barge-in threshold run inside withDefaultBarge (production default, 250 ms).
import * as h from './harness.mjs';

const { splitSentences } = await import('../lib/turn.js');
export const { config } = h.lib.config;
export const BARGE_MS = config.turn.bargeInMinSpeechMs;
export const FAST_BARGE_MS = 60;
config.turn.pauseMs = 20;
config.turn.maxWaitMs = 150;
config.turn.partialHoldMs = 120;
config.turn.bargeInMinSpeechMs = FAST_BARGE_MS;
export const STOP_BUDGET_MS = 300;
/** Fake player durations: the sentences numbered `ns` play long enough to be interrupted, the rest 20 ms. */
export const longAt = (...ns) => (k) => (ns.includes(k) ? 1500 : 20);
/** Run `fn` with another barge-in threshold. */
export async function withBarge(ms, fn) {
    config.turn.bargeInMinSpeechMs = ms;
    try { return await fn(); } finally { config.turn.bargeInMinSpeechMs = FAST_BARGE_MS; }
}
/** Run `fn` with the production barge-in threshold. */
export const withDefaultBarge = (fn) => withBarge(BARGE_MS, fn);

export const meetings = [];
let n = 58400;
/** A synthetic in-call meeting; `base` keeps the two suites' meeting ids apart. */
export function meetingFactory(base) {
    n = base;
    return (overrides = {}) => {
        const uuid = h.uuidFor(++n);
        const deps = h.fakeDeps({ tts: h.recordingTts(), ...overrides });
        const m = new h.lib.meeting.Meeting({ sid: uuid.replaceAll('-', ''), uuid, generation: h.generationForUuid(uuid), botId: 'synthetic-bot', status: 'in_call_recording', muted: false, proactive: false, greeted: true }, deps);
        meetings.push(m);
        const events = [];
        m.emit = (event) => events.push(event);
        const decisions = () => events.filter((e) => e.kind === 'decision').map((e) => e.decision);
        return { m, deps, events, decisions };
    };
}

export const RUI = { id: 7, name: 'Rui' };
export const ANSWER = 'O seguro auto cobre danos próprios. A franquia é de duzentos euros. O prazo de carência é de trinta dias.';
export const [S1, S2, S3] = splitSentences(ANSWER);
export const midaLines = (m) => h.lib.store.readJsonl(m.sid, 'live.jsonl').filter((l) => l.mida);
export const handled = (extra = {}) => ({ handled: true, reply: '', links: [], awaitingConfirmation: false, expiresAt: null, executed: [], reason: null, ...extra });

/** Someone starts talking over Mida and keeps talking; resolves with the stop latency. */
export async function interrupt(m, player, who = RUI) {
    const before = player.stops().length;
    const t0 = Date.now();
    h.vad(m, who, true);
    await h.waitFor(() => player.stops().length > before, { what: 'TTS stopped', timeout: 3000, every: 5 });
    const latency = player.stops().at(-1).at - t0;
    h.vad(m, who, false);
    return latency;
}
