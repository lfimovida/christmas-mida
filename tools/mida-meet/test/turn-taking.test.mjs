// LF-100584 (André 30/10): Mida takes her turn in a real pause, stops within ~300 ms when someone starts
// speaking over her (barge-in), and resumes from the interrupted sentence on «não, não, continua».
// Driven with simulated Recall VAD (speech_on/off), STT partials/finals and a fake audio player.
import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import * as h from '../test-support/harness.mjs';
const { isContinueText, isNegatedGoOn, continueCandidate, bareYesNo, splitSentences, bridged } = await import('../lib/turn.js');
const { config } = h.lib.config;

// Short pauses keep the suite fast; the barge-in threshold stays at its default (250 ms) on purpose.
config.turn.pauseMs = 150;
config.turn.maxWaitMs = 1500;
const BARGE_MS = config.turn.bargeInMinSpeechMs;
const STOP_BUDGET_MS = 300;

const meetings = [];
let n = 58400;
function meeting(overrides = {}) {
    const uuid = h.uuidFor(++n);
    const deps = h.fakeDeps({ tts: h.recordingTts(), ...overrides });
    const m = new h.lib.meeting.Meeting({ sid: uuid.replaceAll('-', ''), uuid, generation: h.generationForUuid(uuid), botId: 'synthetic-bot', status: 'in_call_recording', muted: false, proactive: false, greeted: true }, deps);
    meetings.push(m);
    const events = [];
    m.emit = (event) => events.push(event);
    const decisions = () => events.filter((e) => e.kind === 'decision').map((e) => e.decision);
    return { m, deps, events, decisions };
}
after(() => meetings.forEach((m) => m.close()));

const RUI = { id: 7, name: 'Rui' };
const ANSWER = 'O seguro auto cobre danos próprios. A franquia é de duzentos euros. O prazo de carência é de trinta dias.';
const [S1, S2, S3] = splitSentences(ANSWER);
const midaLines = (m) => h.lib.store.readJsonl(m.sid, 'live.jsonl').filter((l) => l.mida);
const handled = (extra = {}) => ({ handled: true, reply: '', links: [], awaitingConfirmation: false, expiresAt: null, executed: [], reason: null, ...extra });

/** Someone starts talking over Mida and keeps talking; resolves with the stop latency. */
async function interrupt(m, player, who = RUI) {
    const before = player.stops().length;
    const t0 = Date.now();
    h.vad(m, who, true);
    await h.waitFor(() => player.stops().length > before, { what: 'TTS stopped', timeout: 3000 });
    const latency = player.stops().at(-1).at - t0;
    h.vad(m, who, false);
    return latency;
}

test('the reply is spoken sentence by sentence', () => {
    assert.deepEqual([S1, S2, S3], ['O seguro auto cobre danos próprios.', 'A franquia é de duzentos euros.', 'O prazo de carência é de trinta dias.']);
    assert.deepEqual(splitSentences('Sim. Feito: lead criada.'), ['Sim. Feito: lead criada.'], 'a short fragment stays with its neighbour');
    assert.equal(bridged('A franquia é de duzentos euros.'), 'Como dizia, a franquia é de duzentos euros.');
});

test('barge-in: speech over Mida stops her TTS in under 300 ms, cancels synthesis and records the sentence', async () => {
    const { m, deps, decisions, events } = meeting();
    const player = h.fakePlayer(m, { playMs: 400 });
    const done = m.enqueueSpeak(ANSWER);
    await h.waitFor(() => player.spoken().length === 1, { what: 'first sentence playing' });
    const latency = await interrupt(m, player);
    await done;
    assert.ok(latency < STOP_BUDGET_MS, `stopped after ${latency} ms`);
    assert.ok(latency >= BARGE_MS - 5, `waited for the blip threshold (${latency} ms)`);
    // The next sentence had been prefetched: its synthesis is aborted and it never plays.
    assert.equal(deps.tts.calls[1].text, S2);
    assert.equal(deps.tts.calls[1].signal.aborted, true);
    await h.sleep(500);
    assert.deepEqual(player.spoken(), [S1]);
    assert.ok(decisions().includes('barge-in'));
    assert.match(events.find((e) => e.decision === 'barge-in').text, /sentence 1\/3/);
    assert.equal(m.interrupted.index, 0);
    assert.equal(midaLines(m).length, 0, 'nothing was said to the end');
});

test('a short blip (cough, click) under the threshold does not stop her', async () => {
    const { m, decisions } = meeting();
    const player = h.fakePlayer(m, { playMs: 300 });
    const done = m.enqueueSpeak(ANSWER);
    await h.waitFor(() => player.spoken().length === 1, { what: 'first sentence playing' });
    h.vad(m, RUI, true);
    await h.sleep(BARGE_MS - 150);
    h.vad(m, RUI, false);
    await done;
    assert.deepEqual(player.spoken(), [S1, S2, S3]);
    assert.equal(player.stops().length, 0);
    assert.ok(!decisions().includes('barge-in'));
    assert.deepEqual(midaLines(m).map((l) => l.text), [ANSWER]);
});

test('speech that starts at the end of a sentence: she does not start the next one over it', async () => {
    const { m } = meeting();
    const player = h.fakePlayer(m, { playMs: 200 });
    const done = m.enqueueSpeak(ANSWER);
    await h.waitFor(() => player.spoken().length === 1, { what: 'first sentence playing' });
    await h.sleep(120);
    h.vad(m, RUI, true);
    await done;
    h.vad(m, RUI, false);
    assert.deepEqual(player.spoken(), [S1]);
    assert.equal(m.interrupted.index, 1, 'the first sentence was said to the end: resume at the second');
    assert.deepEqual(midaLines(m).map((l) => l.text), [S1]);
});

test('Mida\'s own voice (the bot participant) never interrupts her, also with a platform suffix', async () => {
    for (const name of [config.botName, `${config.botName} (Unverified)`, `  ${config.botName.toUpperCase()} - convidado`]) {
        const { m } = meeting();
        const player = h.fakePlayer(m, { playMs: 300 });
        const done = m.enqueueSpeak(ANSWER);
        await h.waitFor(() => player.spoken().length === 1, { what: 'first sentence playing' });
        h.vad(m, { id: 99, name }, true);
        await done;
        assert.equal(player.stops().length, 0, name);
        assert.deepEqual(player.spoken(), [S1, S2, S3]);
    }
    const { m } = meeting();
    assert.equal(m.isBot('Midas Ferreira'), false);
    assert.equal(m.isBot('Mida (LF)x'), false);
});

test('«não, não, continua» resumes from the interrupted sentence with a short bridge', async () => {
    const { m, decisions } = meeting();
    const player = h.fakePlayer(m, { playMs: 600 });
    const done = m.enqueueSpeak(ANSWER);
    await h.waitFor(() => player.spoken().length === 2, { what: 'second sentence playing' });
    await interrupt(m, player);
    await done;
    await m.handleUtterance('Rui', 'Não, não, continua.');
    await m.chain;
    assert.deepEqual(player.spoken(), [S1, S2, `Como dizia, a franquia é de duzentos euros.`, S3]);
    assert.ok(decisions().includes('resume-speech'));
    // The minutes get what she really said: the first sentence (cut after it), then the resumed part.
    assert.deepEqual(midaLines(m).map((l) => [l.text, !!l.interrupted]), [[S1, true], [`Como dizia, a franquia é de duzentos euros. ${S3}`, false]]);
    assert.equal(m.interrupted, null);
});

test('the continue matcher: pt-PT forms go on; refusals and new requests do not', () => {
    for (const yes of ['não, não, continua', 'Podes continuar.', 'Diz, diz.', 'Continua!', 'Sim, continua.', 'Desculpa, continua.',
        'Não, continue por favor.', 'Mida, continua.', 'Ok, podes seguir.', 'Pode continuar, Mida.', 'Não, diga, diga.', 'Estavas a dizer?']) {
        assert.equal(isContinueText(yes), true, yes);
    }
    for (const no of ['Não continues.', 'Não.', 'Sim.', 'Diz-me uma coisa, qual é o prazo?', 'Continua a ser caro?', 'Espera, qual é a franquia?',
        'Mida, silêncio.', 'Pode avançar.', 'Confirmo.', '']) {
        assert.equal(isContinueText(no), false, no);
    }
    assert.equal(bareYesNo('Sim, sim.'), 'yes');
    assert.equal(bareYesNo('Não, não.'), 'no');
    assert.equal(bareYesNo('Sim, mas qual é o prazo?'), null);
});

test('«Não continue.», «Não, não fale.», «Mida, não fale», «Não diga!», «Não acabe.» mean stop, never go on', async () => {
    for (const stop of ['Não continue.', 'Não, não fale.', 'Mida, não fale', 'Não diga!', 'Não acabe.', 'Não vai.', 'Não segue.']) {
        assert.equal(isContinueText(stop), false, stop);
        assert.equal(isNegatedGoOn(stop.replace(/^Mida, /, '')), true, stop);
        assert.equal(continueCandidate(stop), false, `${stop} is never left to the model`);
    }
    for (const stop of ['Não continue.', 'Mida, não fale']) {
        const asked = [];
        const chat = async (messages) => { asked.push(messages[0].content); return {}; };
        const { m, events } = meeting({ chat });
        const player = h.fakePlayer(m, { playMs: 600 });
        const done = m.enqueueSpeak(ANSWER);
        await h.waitFor(() => player.spoken().length === 1, { what: 'first sentence playing' });
        await interrupt(m, player);
        await done;
        await m.handleUtterance('Rui', stop);
        await m.chain;
        await h.sleep(300);
        assert.deepEqual(player.spoken(), [S1], `${stop}: no resume`);
        assert.ok(events.some((e) => e.decision === 'interruption' && /told to stop/.test(e.text)), stop);
        assert.equal(asked.length, 0);
    }
});

test('«continua a dar erro» / «não continua assim»: neither resume nor stop-by-matcher, and never sent to the model', async () => {
    for (const text of ['continua a dar erro', 'não continua assim']) {
        assert.equal(isContinueText(text), false, text);
        assert.equal(isNegatedGoOn(text), false, text);
        assert.equal(continueCandidate(text), false, text);
        const asked = [];
        const chat = async (messages) => { asked.push(messages[0].content); return {}; };
        const { m, events } = meeting({ chat });
        const player = h.fakePlayer(m, { playMs: 600 });
        const done = m.enqueueSpeak(ANSWER);
        await h.waitFor(() => player.spoken().length === 1, { what: 'first sentence playing' });
        await interrupt(m, player);
        await done;
        await m.handleUtterance('Rui', text);
        await m.chain;
        assert.deepEqual(player.spoken(), [S1], text);
        assert.ok(events.some((e) => e.decision === 'interruption' && /new speech over Mida/.test(e.text)), text);
        assert.equal(asked.filter((c) => c.includes('CONTINUAR')).length, 0);
    }
});

test('fallback: a short «go on» the matcher does not know is asked to the model; a failed check never resumes', async () => {
    for (const [verdict, resumes] of [[{ continue: true }, true], [{ continue: false }, false], [new Error('down'), false]]) {
        const chat = h.fakeChat();
        const asked = [];
        const wrapped = async (messages, opts) => {
            if (messages[0].content.includes('CONTINUAR')) { asked.push(messages.at(-1).content); if (verdict instanceof Error) throw verdict; return verdict; }
            return chat(messages, opts);
        };
        const { m } = meeting({ chat: wrapped });
        const player = h.fakePlayer(m, { playMs: 600 });
        const done = m.enqueueSpeak(ANSWER);
        await h.waitFor(() => player.spoken().length === 1, { what: 'first sentence playing' });
        await interrupt(m, player);
        await done;
        await m.handleUtterance('Rui', 'Força, força.');
        await m.chain;
        assert.deepEqual(asked, ['Frase: "Força, força."']);
        assert.deepEqual(player.spoken(), resumes ? [S1, 'Como dizia, o seguro auto cobre danos próprios.', S2, S3] : [S1], JSON.stringify(verdict));
    }
});

test('a new question over Mida drops the old answer and answers the new one', async () => {
    const answers = [ANSWER, 'A franquia mínima é de cem euros.', 'Custa trinta euros por mês.'];
    const chat = async (messages, opts) => (messages[0].content.includes('CONTINUAR') ? { continue: false } : answers.shift());
    const { m, decisions } = meeting({ chat });
    const player = h.fakePlayer(m, { playMs: 600 });
    await m.handleUtterance('Ana', 'Mida, o que cobre o seguro auto?');
    await h.waitFor(() => player.spoken().length === 1, { what: 'first sentence playing' });
    await interrupt(m, player);
    await m.handleUtterance('Rui', 'Mida, e a franquia mínima?');
    await m.chain;
    assert.deepEqual(player.spoken(), [S1, 'A franquia mínima é de cem euros.']);
    assert.ok(decisions().includes('interruption'));
    // Without her name, a question asked over her is still for her.
    m.enqueueSpeak(ANSWER);
    await h.waitFor(() => player.spoken().length === 3, { what: 'another answer playing' });
    await interrupt(m, player);
    await m.handleUtterance('Rui', 'E quanto custa por mês?');
    await m.chain;
    assert.deepEqual(player.spoken().slice(2), [S1, 'Custa trinta euros por mês.']);
    await h.sleep(400);
    assert.ok(!player.spoken().includes(S2), 'the dropped answer never comes back');
});

test('an interruption during a pending action never confirms it: the question is asked again, then «sim» confirms', async () => {
    const calls = [];
    const ask = async (meta, req) => {
        calls.push(req);
        if (calls.length === 1) return handled({ reply: 'Confirma: Criar lead para o João Teste? Diga «sim» para confirmar ou «não» para cancelar.', awaitingConfirmation: true, expiresAt: new Date(Date.now() + 120000).toISOString() });
        return handled({ reply: 'Feito.', executed: ['M-ACDE'] });
    };
    const { m } = meeting({ askPlatformAssistant: ask });
    const player = h.fakePlayer(m, { playMs: 600 });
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

test('a 100 ms «sim» said over «Confirma…?» (too short to barge in) is never its answer', async () => {
    const calls = [];
    const ask = async (meta, req) => {
        calls.push(req);
        if (calls.length === 1) return handled({ reply: 'Confirma: Criar lead para o João Teste?', awaitingConfirmation: true, expiresAt: new Date(Date.now() + 120000).toISOString() });
        return handled({ reply: 'Feito.', executed: ['M-ACDE'] });
    };
    const { m, events } = meeting({ askPlatformAssistant: ask });
    const player = h.fakePlayer(m, { playMs: 600 });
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
});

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
    } finally { config.turn.bargeInMinSpeechMs = BARGE_MS; }
});

test('a barge-in stops only her current speech: a request queued behind it is still answered', async () => {
    const calls = [];
    const ask = async (meta, req) => { calls.push(req); return handled({ reply: req.followUp ? 'Feito.' : 'Criei a lead da Ana.' }); };
    const { m, decisions } = meeting({ askPlatformAssistant: ask });
    const player = h.fakePlayer(m, { playMs: 600 });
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
    const player = h.fakePlayer(m, { playMs: 600 });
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
    const player = h.fakePlayer(m, { playMs: 600 });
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
    const player = h.fakePlayer(m, { playMs: 600 });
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

test('turn-taking: she never starts while someone is speaking, and starts after a real pause', async () => {
    const { m, decisions } = meeting();
    const player = h.fakePlayer(m, { playMs: 50 });
    h.vad(m, RUI, true);
    const done = m.enqueueSpeak('Olá a todos.');
    await h.sleep(400);
    assert.equal(player.spoken().length, 0, 'Rui is still talking');
    const off = Date.now();
    h.vad(m, RUI, false);
    await done;
    const started = player.log.find((x) => x.type === 'speak').at;
    assert.ok(started - off >= config.turn.pauseMs - 5, `waited ${started - off} ms after Rui stopped`);
    assert.ok(decisions().includes('turn-wait'));
});

test('turn-taking: an STT partial (someone mid-sentence) also holds her', async () => {
    const { m } = meeting();
    const player = h.fakePlayer(m, { playMs: 50 });
    m.onPartial({ text: 'eu acho que', offsetSec: 0, durationSec: 0.4 });
    const t0 = Date.now();
    await m.enqueueSpeak('Olá a todos.');
    assert.ok(player.log.find((x) => x.type === 'speak').at - t0 >= config.turn.pauseMs - 5);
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

test('no avatar page: a platform reply is withheld from the meeting chat; the window does not open', async () => {
    const ask = async () => handled({ reply: 'Confirma: Criar lead para o João Teste?', awaitingConfirmation: true, expiresAt: new Date(Date.now() + 120000).toISOString() });
    const { m, deps, decisions } = meeting({ askPlatformAssistant: ask });
    await m.handleUtterance('Ana', 'Mida, cria uma lead para o João Teste.');
    await m.chain;
    assert.equal(deps.recall.calls.chat.length, 0);
    assert.ok(decisions().includes('chat-withheld'));
    assert.equal(m.assistantPending, 0);
});

test('an interruption window that passed: the next phrase is ordinary conversation', async () => {
    const { m } = meeting();
    const player = h.fakePlayer(m, { playMs: 300 });
    const done = m.enqueueSpeak(ANSWER);
    await h.waitFor(() => player.spoken().length === 1, { what: 'first sentence playing' });
    await interrupt(m, player);
    await done;
    m.interrupted.at -= config.turn.interruptionWindowMs + 1;
    await m.handleUtterance('Rui', 'Continua.');
    await m.chain;
    assert.deepEqual(player.spoken(), [S1]);
});
