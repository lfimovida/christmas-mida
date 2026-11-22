// LF-100584: barge-in and turn-taking around the LF-100582 confirmation («Confirma …?» / «sim»), other
// people's queued requests, and answers kept when nobody pauses. Same fixtures as turn-taking.test.mjs.
import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import * as h from '../test-support/harness.mjs';
import { config, BARGE_MS, FAST_BARGE_MS, STOP_BUDGET_MS, longAt, withDefaultBarge, meetings, meetingFactory, RUI, ANSWER, S1, S2, S3, midaLines, handled, interrupt } from '../test-support/turn-fixtures.mjs';
const { isContinueText, isNegatedGoOn, continueCandidate, bareYesNo, splitSentences, bridged } = await import('../lib/turn.js');
after(() => meetings.forEach((m) => m.close()));
const meeting = meetingFactory(58700);

test('an interruption during a pending action never confirms it: the question is asked again, then «sim» confirms', async () => {
    const calls = [];
    const ask = async (meta, req) => {
        calls.push(req);
        if (calls.length === 1) return handled({ reply: 'Confirma: Criar lead para o João Teste? Diga «sim» para confirmar ou «não» para cancelar.', awaitingConfirmation: true, expiresAt: new Date(Date.now() + 120000).toISOString() });
        return handled({ reply: 'Feito.', executed: ['M-ACDE'] });
    };
    const { m } = meeting({ askPlatformAssistant: ask });
    const player = h.fakePlayer(m, { playMs: longAt(1) });
    await m.handleUtterance('Ana', 'Mida, cria uma lead para o João Teste.');
    await h.waitFor(() => player.spoken().length === 1, { what: 'confirmation question playing' });
    await interrupt(m, player);
    assert.equal(m.assistantPending, 0, 'the answer window is not open: the question was not heard');
    await m.handleUtterance('Rui', 'Sim.');
    await m.chain;
    assert.equal(calls.length, 1, 'the «sim» said over her is not sent to the platform');
    assert.deepEqual(player.spoken(), ['Confirma: Criar lead para o João Teste?', 'Como dizia, confirma: Criar lead para o João Teste?', 'Diga «sim» para confirmar ou «não» para cancelar.']);
    assert.ok(m.assistantPending > Date.now(), 'the window opens once the question has been said to the end');
    await m.handleUtterance('Rui', 'Sim.');
    await m.chain;
    assert.deepEqual(calls.map((c) => [c.text, c.followUp]), [['cria uma lead para o João Teste.', false], ['Sim.', true]]);
});

test('a 100 ms «sim» said over «Confirma…?» (too short to barge in) is never its answer', () => withDefaultBarge(async () => {
    const calls = [];
    const ask = async (meta, req) => {
        calls.push(req);
        if (calls.length === 1) return handled({ reply: 'Confirma: Criar lead para o João Teste?', awaitingConfirmation: true, expiresAt: new Date(Date.now() + 120000).toISOString() });
        return handled({ reply: 'Feito.', executed: ['M-ACDE'] });
    };
    const { m, events } = meeting({ askPlatformAssistant: ask });
    const player = h.fakePlayer(m, { playMs: 400 });
    await m.handleUtterance('Ana', 'Mida, cria uma lead para o João Teste.');
    await h.waitFor(() => player.spoken().length === 1, { what: 'question playing' });
    const blipStart = m.nowRel();
    h.vad(m, RUI, true);
    await h.sleep(100);
    h.vad(m, RUI, false);
    await m.chain;
    assert.equal(player.stops().length, 0, 'the blip did not stop her');
    assert.ok(m.assistantPending > Date.now(), 'the question was said to the end: the window is open');
    // The «sim» transcript arrives after the window opened, but the word started during the question.
    await m.handleUtterance('Rui', 'Sim.', blipStart, blipStart + 0.1);
    await m.chain;
    assert.equal(calls.length, 1, 'not forwarded as the confirmation');
    assert.ok(events.some((e) => e.decision === 'assistant-skip' && /started before the question finished/.test(e.text)));
    // A «sim» that starts after the question ended is the answer.
    await h.sleep(50);
    await m.handleUtterance('Rui', 'Sim.');
    await m.chain;
    assert.deepEqual(calls.map((c) => [c.text, c.followUp]), [['cria uma lead para o João Teste.', false], ['Sim.', true]]);
}));

test('a «sim» whose speech started during the question and is still going when it ends is not its answer', async () => {
    const calls = [];
    const ask = async (meta, req) => { calls.push(req); return handled({ reply: 'Confirma: Criar lead?', awaitingConfirmation: true, expiresAt: new Date(Date.now() + 120000).toISOString() }); };
    const { m } = meeting({ askPlatformAssistant: ask });
    const player = h.fakePlayer(m, { playMs: 200 });
    // The barge-in check would stop her, so Rui is not seen until the question has ended.
    config.turn.bargeInMinSpeechMs = 5000;
    try {
        await m.handleUtterance('Ana', 'Mida, cria uma lead.');
        await h.waitFor(() => player.spoken().length === 1, { what: 'question playing' });
        h.vad(m, RUI, true);
        await m.chain;
        h.vad(m, RUI, false);
        await m.handleUtterance('Rui', 'Sim.');
        await m.chain;
        assert.equal(calls.length, 1);
    } finally { config.turn.bargeInMinSpeechMs = FAST_BARGE_MS; }
});

test('a barge-in stops only her current speech: a request queued behind it is still answered', async () => {
    const calls = [];
    const ask = async (meta, req) => { calls.push(req); return handled({ reply: req.followUp ? 'Feito.' : 'Criei a lead da Ana.' }); };
    const { m, decisions } = meeting({ askPlatformAssistant: ask });
    const player = h.fakePlayer(m, { playMs: longAt(1) });
    const done = m.enqueueSpeak(ANSWER);
    await h.waitFor(() => player.spoken().length === 1, { what: 'answer to Rui playing' });
    await m.handleUtterance('Ana', 'Mida, cria uma lead para a Ana.');
    await interrupt(m, player);
    await done;
    await m.chain;
    assert.deepEqual(calls.map((c) => c.text), ['cria uma lead para a Ana.']);
    assert.deepEqual(player.spoken(), [S1, 'Criei a lead da Ana.']);
    assert.ok(!decisions().includes('dropped'));
});

test('a barge-in never loses a queued follow-up «sim»', async () => {
    const calls = [];
    const ask = async (meta, req) => { calls.push(req); return handled({ reply: 'Feito.', executed: ['M-ACDE'] }); };
    const { m } = meeting({ askPlatformAssistant: ask });
    const player = h.fakePlayer(m, { playMs: longAt(1) });
    m.assistantPending = Date.now() + 60000;
    const done = m.enqueueSpeak(ANSWER);
    await h.waitFor(() => player.spoken().length === 1, { what: 'first sentence playing' });
    await m.handleUtterance('Ana', 'Sim.');
    await interrupt(m, player);
    await done;
    await m.chain;
    assert.deepEqual(calls.map((c) => [c.text, c.followUp]), [['Sim.', true]]);
    assert.deepEqual(player.spoken(), [S1, 'Feito.']);
});

test('a job cancelled by «silêncio» is logged, never silently dropped', async () => {
    const { m, events } = meeting({ askPlatformAssistant: async () => handled({ reply: 'Ok.' }) });
    const player = h.fakePlayer(m, { playMs: longAt(1) });
    m.enqueueSpeak(ANSWER);
    await h.waitFor(() => player.spoken().length === 1, { what: 'first sentence playing' });
    await m.handleUtterance('Ana', 'Mida, cria uma lead.');
    m.silence('Rui');
    await h.sleep(50);
    assert.ok(events.some((e) => e.decision === 'dropped' && /request not answered: Mida was silenced/.test(e.text)));
});

test('a TTS failure mid-answer still writes the sentences she said to the minutes', async () => {
    let n = 0;
    const tts = async (text) => { if (++n === 2) throw new Error('TTS error'); return h.fakeTts(text); };
    const { m } = meeting({ tts });
    h.fakePlayer(m, { playMs: 100 });
    await m.enqueueSpeak(ANSWER);
    assert.deepEqual(midaLines(m).map((l) => [l.text, !!l.interrupted]), [[S1, true]]);
});

test('speech heard without any per-participant VAD is logged once (barge-in cannot fire)', async () => {
    const { m, events } = meeting();
    await m.onFinal({ text: 'Bom dia.', offsetSec: 0, durationSec: 0.5 });
    await m.onFinal({ text: 'Vamos começar.', offsetSec: 1, durationSec: 0.5 });
    assert.equal(events.filter((e) => e.decision === 'vad-missing').length, 1);
    const other = meeting();
    h.vad(other.m, RUI, true);
    h.vad(other.m, RUI, false);
    await other.m.onFinal({ text: 'Bom dia.', offsetSec: 0, durationSec: 0.5 });
    assert.equal(other.events.filter((e) => e.decision === 'vad-missing').length, 0);
});

test('with the answer window already open, a «sim» said over another reply is not the confirmation', async () => {
    const calls = [];
    const ask = async (meta, req) => { calls.push(req); return handled({ reply: 'Feito.' }); };
    const { m } = meeting({ askPlatformAssistant: ask });
    const player = h.fakePlayer(m, { playMs: longAt(1, 5) });
    const window = Date.now() + 60000;
    m.assistantPending = window;
    const done = m.enqueueSpeak(ANSWER);
    await h.waitFor(() => player.spoken().length === 1, { what: 'first sentence playing' });
    await interrupt(m, player);
    await done;
    await m.handleUtterance('Rui', 'Sim, sim.');
    await m.chain;
    assert.equal(calls.length, 0);
    assert.equal(m.assistantPending, window, 'the pending action is untouched');
    assert.deepEqual(player.spoken(), [S1, 'Como dizia, o seguro auto cobre danos próprios.', S2, S3], 'agreement = go on');
    // Not a bare yes: it is new speech, and still never the confirmation.
    const again = m.enqueueSpeak(ANSWER);
    await h.waitFor(() => player.spoken().length === 5, { what: 'another answer playing' });
    await interrupt(m, player);
    await again;
    await m.handleUtterance('Rui', 'Sim, pode avançar com isso.');
    await m.chain;
    assert.equal(calls.length, 0, 'a yes-shaped interruption is not forwarded as the follow-up');
    assert.equal(m.assistantPending, window);
});

test('turn-taking: nobody pauses → the answer is kept, a neutral cue at the next pause, the answer on «Mida»; never the chat', async () => {
    const calls = [];
    const ask = async (meta, req) => {
        calls.push(req);
        if (calls.length === 1) return handled({ reply: 'Confirma: Criar lead para o João Teste?', awaitingConfirmation: true, expiresAt: new Date(Date.now() + 120000).toISOString() });
        return handled({ reply: 'Feito.', executed: ['M-ACDE'] });
    };
    const { m, deps, decisions } = meeting({ askPlatformAssistant: ask });
    const player = h.fakePlayer(m, { playMs: 50 });
    h.vad(m, RUI, true);
    await m.handleUtterance('Ana', 'Mida, cria uma lead para o João Teste.');
    await m.chain;
    assert.equal(player.spoken().length, 0, 'never over Rui');
    assert.ok(decisions().includes('turn-held'));
    assert.equal(m.assistantPending, 0, 'the confirmation window does not open for a question nobody heard');
    h.vad(m, RUI, false);
    await h.waitFor(() => player.spoken().length === 1, { what: 'cue at the pause' });
    await m.chain;
    assert.deepEqual(player.spoken(), ['Tenho uma resposta, digam «Mida» quando quiserem.']);
    assert.equal(m.assistantPending, 0);
    await m.handleUtterance('Ana', 'Mida.');
    await m.chain;
    assert.deepEqual(player.spoken().slice(1), ['Confirma: Criar lead para o João Teste?']);
    assert.ok(m.assistantPending > Date.now(), 'the window opens once the question was said by voice');
    await h.sleep(20);
    await m.handleUtterance('Ana', 'Sim.');
    await m.chain;
    assert.deepEqual(calls.map((c) => c.followUp), [false, true]);
    assert.equal(deps.recall.calls.chat.length, 0, 'nothing ever went to the meeting chat');
});

test('a kept answer older than 2 min is dropped and logged, never spoken, even after the cue', async () => {
    const { m, events, decisions } = meeting();
    const player = h.fakePlayer(m, { playMs: 20 });
    h.vad(m, RUI, true);
    await m.enqueueSpeak(ANSWER);
    h.vad(m, RUI, false);
    await h.waitFor(() => player.spoken().length === 1, { what: 'cue at the pause' });
    await m.chain;
    assert.ok(m.held, 'kept after the cue');
    m.held.at -= 3 * 60 * 1000;
    await m.handleUtterance('Ana', 'Mida.');
    await m.chain;
    assert.deepEqual(player.spoken(), ['Tenho uma resposta, digam «Mida» quando quiserem.'], 'the stale answer is never said');
    assert.equal(m.held, null);
    assert.ok(events.some((e) => e.decision === 'dropped' && /expired/.test(e.text)));
    assert.ok(!decisions().includes('held-delivered'));
    assert.ok(decisions().includes('bare'), 'the «Mida» is handled as a normal call');
});

test('a kept answer expires on its own too (no «Mida» needed)', async () => {
    const { m, events } = meeting();
    h.fakePlayer(m, { playMs: 20 });
    h.vad(m, RUI, true);
    await m.enqueueSpeak('Olá a todos.');
    m.held.at -= 3 * 60 * 1000;
    await h.waitFor(() => events.some((e) => e.decision === 'dropped' && /expired/.test(e.text)), { what: 'expiry logged' });
    h.vad(m, RUI, false);
    assert.equal(m.held, null);
    assert.equal(m.cueTimer, null);
});

test('the cue found no pause after all: the watcher tries again at the next pause', async () => {
    // Synthesis takes 30 ms, so Rui is talking again by the time the cue is ready.
    const { m } = meeting({ tts: async (text) => { await h.sleep(30); return h.fakeTts(text); } });
    const player = h.fakePlayer(m, { playMs: 20 });
    h.vad(m, RUI, true);
    await m.enqueueSpeak('Olá a todos.');
    // A pause just long enough to queue the cue, then Rui talks through the whole cue wait.
    h.vad(m, RUI, false);
    await h.waitFor(() => m.held?.cued, { what: 'cue queued', every: 2 });
    h.vad(m, RUI, true);
    await m.chain;
    assert.equal(player.spoken().length, 0);
    assert.equal(m.held.cued, false, 'ready to cue again');
    h.vad(m, RUI, false);
    await h.waitFor(() => player.spoken().length === 1, { what: 'cue at the next pause' });
    assert.deepEqual(player.spoken(), ['Tenho uma resposta, digam «Mida» quando quiserem.']);
});

test('a look-alike bare wake word («Mira», «Nida») goes through the model check before the kept answer', async () => {
    for (const [verdict, delivered] of [[false, false], [true, true]]) {
        const base = h.fakeChat();
        const asked = [];
        const chat = async (messages, opts) => {
            if (messages[0].content.includes('Decida se a frase é dirigida')) { asked.push(messages.at(-1).content); return { addressed: verdict }; }
            return base(messages, opts);
        };
        const { m, decisions } = meeting({ chat });
        const player = h.fakePlayer(m, { playMs: 20 });
        h.vad(m, RUI, true);
        await m.enqueueSpeak('Olá a todos.');
        h.vad(m, RUI, false);
        await h.waitFor(() => player.spoken().length === 1, { what: 'cue at the pause' });
        await m.chain;
        await m.handleUtterance('Ana', 'Mira.');
        await m.chain;
        assert.equal(asked.length, 1, 'the model was asked');
        assert.equal(decisions().includes('held-delivered'), delivered, `addressed=${verdict}`);
        assert.equal(player.spoken().includes('Olá a todos.'), delivered);
    }
});

test('no avatar page: a platform reply is withheld from the meeting chat; the window does not open', async () => {
    const ask = async () => handled({ reply: 'Confirma: Criar lead para o João Teste?', awaitingConfirmation: true, expiresAt: new Date(Date.now() + 120000).toISOString() });
    const { m, deps, decisions } = meeting({ askPlatformAssistant: ask });
    await m.handleUtterance('Ana', 'Mida, cria uma lead para o João Teste.');
    await m.chain;
    assert.equal(deps.recall.calls.chat.length, 0);
    assert.ok(decisions().includes('chat-withheld'));
    assert.equal(m.assistantPending, 0);
});

