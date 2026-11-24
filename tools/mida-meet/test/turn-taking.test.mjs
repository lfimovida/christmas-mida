// LF-100584 (André 30/10): Mida takes her turn in a real pause, stops within ~300 ms when someone starts
// speaking over her (barge-in), and resumes from the interrupted sentence on «não, não, continua».
// Driven with simulated Recall VAD (speech_on/off), STT partials/finals and a fake audio player.
// The confirmation, queue and kept-answer cases are in turn-taking-confirm.test.mjs.
import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import * as h from '../test-support/harness.mjs';
import { config, BARGE_MS, FAST_BARGE_MS, STOP_BUDGET_MS, longAt, withDefaultBarge, withBarge, meetings, meetingFactory, RUI, ANSWER, S1, S2, S3, midaLines, handled, interrupt } from '../test-support/turn-fixtures.mjs';
const { isContinueText, isNegatedGoOn, continueCandidate, bareYesNo, splitSentences, bridged } = await import('../lib/turn.js');
after(() => meetings.forEach((m) => m.close()));
const meeting = meetingFactory(58400);

test('the reply is spoken sentence by sentence', () => {
    assert.deepEqual([S1, S2, S3], ['O seguro auto cobre danos próprios.', 'A franquia é de duzentos euros.', 'O prazo de carência é de trinta dias.']);
    assert.deepEqual(splitSentences('Sim. Feito: lead criada.'), ['Sim. Feito: lead criada.'], 'a short fragment stays with its neighbour');
    assert.equal(bridged('A franquia é de duzentos euros.'), 'Como dizia, a franquia é de duzentos euros.');
});

test('barge-in: speech over Mida stops her TTS in under 300 ms, cancels synthesis and records the sentence', () => withDefaultBarge(async () => {
    assert.equal(BARGE_MS, 250, 'the production default');
    const { m, deps, decisions, events } = meeting();
    const player = h.fakePlayer(m, { playMs: longAt(1) });
    const done = m.enqueueSpeak(ANSWER);
    await h.waitFor(() => player.spoken().length === 1, { what: 'first sentence playing', every: 5 });
    const latency = await interrupt(m, player);
    await done;
    assert.ok(latency < STOP_BUDGET_MS, `stopped after ${latency} ms`);
    assert.ok(latency >= BARGE_MS - 5, `waited for the blip threshold (${latency} ms)`);
    // The next sentence had been prefetched: its synthesis is aborted and it never plays.
    assert.equal(deps.tts.calls[1].text, S2);
    assert.equal(deps.tts.calls[1].signal.aborted, true);
    await h.sleep(150);
    assert.deepEqual(player.spoken(), [S1]);
    assert.ok(decisions().includes('barge-in'));
    assert.match(events.find((e) => e.decision === 'barge-in').text, /sentence 1\/3/);
    assert.equal(m.interrupted.index, 0);
    assert.equal(midaLines(m).length, 0, 'nothing was said to the end');
    assert.ok(!events.some((e) => e.kind === 'error'), 'the aborted prefetch is not reported as an error');
}));

test('a barge-in while the next sentence is still synthesising: the aborted TTS is not reported as an error', async () => {
    // Like Azure: the synthesis rejects when its signal is aborted.
    const tts = (text, { signal }) => (text === S1 ? h.fakeTts(text) : new Promise((resolve, reject) => {
        const t = setTimeout(() => resolve(h.fakeTts(text)), 2000);
        signal.addEventListener('abort', () => { clearTimeout(t); reject(new Error('TTS aborted')); }, { once: true });
    }));
    const { m, events } = meeting({ tts });
    const player = h.fakePlayer(m, { playMs: 30 });
    const done = m.enqueueSpeak(ANSWER);
    await h.waitFor(() => player.spoken().length === 1, { what: 'first sentence playing', every: 5 });
    // S1 has ended; she waits for S2's audio while Rui starts talking.
    await h.sleep(40);
    h.vad(m, RUI, true);
    await h.waitFor(() => events.some((e) => e.decision === 'barge-in'), { what: 'barge-in' });
    h.vad(m, RUI, false);
    await done;
    assert.ok(!events.some((e) => e.kind === 'error'), JSON.stringify(events.filter((e) => e.kind === 'error')));
    assert.equal(m.interrupted.index, 1);
});

test('a short blip (cough, click) under the threshold does not stop her', () => withDefaultBarge(async () => {
    const { m, decisions } = meeting();
    const player = h.fakePlayer(m, { playMs: (k) => (k === 1 ? 200 : 20) });
    const done = m.enqueueSpeak(ANSWER);
    await h.waitFor(() => player.spoken().length === 1, { what: 'first sentence playing' });
    h.vad(m, RUI, true);
    await h.sleep(BARGE_MS - 190);
    h.vad(m, RUI, false);
    await done;
    assert.deepEqual(player.spoken(), [S1, S2, S3]);
    assert.equal(player.stops().length, 0);
    assert.ok(!decisions().includes('barge-in'));
    assert.deepEqual(midaLines(m).map((l) => l.text), [ANSWER]);
}));

test('speech that starts at the end of a sentence: she does not start the next one over it', () => withBarge(400, async () => {
    // Rui starts during S1 (150 ms); S1 ends long before the 400 ms barge-in check decides.
    const { m } = meeting();
    const player = h.fakePlayer(m, { playMs: (k) => (k === 1 ? 150 : 20) });
    const done = m.enqueueSpeak(ANSWER);
    await h.waitFor(() => player.spoken().length === 1, { what: 'first sentence playing', every: 2 });
    h.vad(m, RUI, true);
    await done;
    h.vad(m, RUI, false);
    assert.deepEqual(player.spoken(), [S1]);
    assert.equal(m.interrupted.index, 1, 'the first sentence was said to the end: resume at the second');
    assert.deepEqual(midaLines(m).map((l) => l.text), [S1]);
}));

test('Mida\'s own voice (the bot participant) never interrupts her, also with a platform suffix', async () => {
    for (const name of [config.botName, `${config.botName} (Unverified)`, `  ${config.botName.toUpperCase()} - convidado`]) {
        const { m } = meeting();
        const player = h.fakePlayer(m, { playMs: (k) => (k === 1 ? 120 : 20) });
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
    const player = h.fakePlayer(m, { playMs: longAt(2) });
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
    for (const yes of ['Força, acaba.', 'não, não, continua', 'Podes continuar.', 'Diz, diz.', 'Continua!', 'Sim, continua.', 'Desculpa, continua.',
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
        const player = h.fakePlayer(m, { playMs: longAt(1) });
        const done = m.enqueueSpeak(ANSWER);
        await h.waitFor(() => player.spoken().length === 1, { what: 'first sentence playing' });
        await interrupt(m, player);
        await done;
        await m.handleUtterance('Rui', stop);
        await m.chain;
        await h.sleep(80);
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
        const player = h.fakePlayer(m, { playMs: longAt(1) });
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
        const player = h.fakePlayer(m, { playMs: longAt(1) });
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
    const player = h.fakePlayer(m, { playMs: longAt(1, 3) });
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
    await h.sleep(150);
    assert.ok(!player.spoken().includes(S2), 'the dropped answer never comes back');
});

test('turn-taking: she never starts while someone is speaking, and starts after a real pause', async () => {
    const { m, decisions } = meeting();
    const player = h.fakePlayer(m, { playMs: 50 });
    h.vad(m, RUI, true);
    const done = m.enqueueSpeak('Olá a todos.');
    await h.sleep(150);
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
    // The partial hold (120 ms here) is longer than the pause (20 ms): only the hold explains this wait.
    assert.ok(config.turn.partialHoldMs > config.turn.pauseMs * 3);
    const waited = player.log.find((x) => x.type === 'speak').at - t0;
    assert.ok(waited >= config.turn.partialHoldMs - 5, `waited ${waited} ms`);
});

test('an interruption window that passed: the next phrase is ordinary conversation', async () => {
    const { m } = meeting();
    const player = h.fakePlayer(m, { playMs: longAt(1) });
    const done = m.enqueueSpeak(ANSWER);
    await h.waitFor(() => player.spoken().length === 1, { what: 'first sentence playing' });
    await interrupt(m, player);
    await done;
    m.interrupted.at -= config.turn.interruptionWindowMs + 1;
    await m.handleUtterance('Rui', 'Continua.');
    await m.chain;
    assert.deepEqual(player.spoken(), [S1]);
});

