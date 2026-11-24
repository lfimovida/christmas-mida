// LF-100582 (André 30/10): «Mida, cria uma proposta de seguro…» in a meeting. Woken utterances go to the
// platform's /assistant (the chat's tools, as the organiser); its reply is spoken. A write is asked out
// loud and only a «sim» right after it is forwarded as the confirmation.
import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import * as h from '../test-support/harness.mjs';
const { askAssistant } = await import('../lib/platform-assistant.js');
const { platformAuthority, signBody, SIGNATURE_HEADER } = await import('../lib/platform-authority.js');

const meetings = [];
let n = 41000;
function meeting(overrides = {}) {
    const uuid = h.uuidFor(++n);
    const deps = h.fakeDeps(overrides);
    const m = new h.lib.meeting.Meeting({ sid: uuid.replaceAll('-', ''), uuid, generation: h.generationForUuid(uuid), botId: 'synthetic-bot', status: 'in_call_recording', muted: false, proactive: false }, deps);
    meetings.push(m);
    const events = [];
    m.emit = (event) => events.push(event);
    return { m, deps, events };
}
after(() => meetings.forEach((m) => m.close()));
function avatar(m) {
    const messages = [];
    const ws = { readyState: 1, send(raw) {
        const msg = JSON.parse(raw); messages.push(msg);
        if (msg.type === 'speak') queueMicrotask(() => m.onAvatarMessage({ type: 'ended', id: msg.id, outcome: 'completed' }, ws));
    }, close() {} };
    m.addAvatar(ws);
    return { messages, spoken: () => messages.filter((x) => x.type === 'speak').map((x) => x.text) };
}
const handled = (extra = {}) => ({ handled: true, reply: '', links: [], awaitingConfirmation: false, expiresAt: null, executed: [], reason: null, ...extra });

/** Fake platform assistant: answers with `answers` in order and records each request. */
function assistant(...answers) {
    const calls = [];
    const fn = async (meta, req) => {
        calls.push({ uuid: meta.uuid, ...req });
        const next = answers.shift();
        if (next instanceof Error) throw next;
        return next ?? handled({ reply: 'Ok.' });
    };
    fn.calls = calls;
    return fn;
}

test('a woken request goes to the platform and its reply is spoken, not the KB answer', async () => {
    const ask = assistant(handled({ reply: 'Criei a lead do João Teste.', executed: [] }));
    const { m, deps, events } = meeting({ askPlatformAssistant: ask });
    const av = avatar(m);
    await m.handleUtterance('Ana', 'Mida, cria uma lead para o João Teste.');
    await m.chain;
    assert.deepEqual(ask.calls.map(({ text, speaker, followUp }) => ({ text, speaker, followUp })),
        [{ text: 'cria uma lead para o João Teste.', speaker: 'Ana', followUp: false }]);
    assert.deepEqual(av.spoken(), ['Criei a lead do João Teste.']);
    // LF-101021: a KB answer may have started alongside the platform request; it is never spoken.
    // Exact list of what she said (a KB answer would be a second line, e.g. «Resposta: …» from the fake chat).
    assert.deepEqual(h.lib.store.readJsonl(m.sid, 'live.jsonl').filter((l) => l.mida).map((l) => l.text), ['Criei a lead do João Teste.'], 'no KB answer spoken');
    assert.ok(events.some((e) => e.kind === 'decision' && e.decision === 'assistant'));
    // Spoken reply lands in the transcript, so it is in the minutes.
    assert.ok(h.lib.store.readJsonl(m.sid, 'live.jsonl').some((l) => l.mida && l.text === 'Criei a lead do João Teste.'));
});

test('platform unavailable or not handling it: the KB answer as before', async () => {
    for (const answer of [new Error('timeout'), handled({ handled: false, reason: 'organizer_unavailable' })]) {
        const ask = assistant(answer);
        const { m, deps } = meeting({ askPlatformAssistant: ask });
        const av = avatar(m);
        await m.handleUtterance('Ana', 'Mida, o que cobre o seguro de saúde?');
        await m.chain;
        assert.equal(ask.calls.length, 1);
        assert.deepEqual(av.spoken(), ['Resposta: o que cobre o seguro de saúde?']);
        assert.ok(deps.chat.calls.length >= 1);
    }
});

test('a write is confirmed out loud: the next plain «sim» is forwarded as the follow-up', async () => {
    const ask = assistant(
        handled({ reply: 'Confirma: Iniciar proposta de seguro — Nome João Teste? Diga «sim» para confirmar ou «não» para cancelar.',
            awaitingConfirmation: true, expiresAt: new Date(Date.now() + 120000).toISOString() }),
        handled({ reply: 'Feito: Iniciar proposta de seguro.', executed: ['M-ACDE'] }));
    const { m, events } = meeting({ askPlatformAssistant: ask });
    const av = avatar(m);
    await m.handleUtterance('Ana', 'Mida, cria uma proposta de seguro auto para o João Teste.');
    await m.chain;
    // Chatter without the wake word is not an answer to the question.
    await m.handleUtterance('Rui', 'Acho que o carro é de 2019.');
    await m.chain;
    assert.equal(ask.calls.length, 1, 'only yes/no-shaped speech answers the confirmation');
    await m.handleUtterance('Rui', 'Sim.');
    await m.chain;
    assert.deepEqual(ask.calls.map((c) => [c.text, c.followUp]), [['cria uma proposta de seguro auto para o João Teste.', false], ['Sim.', true]]);
    // Spoken sentence by sentence (LF-100584: a barge-in knows where she stopped).
    assert.deepEqual(av.spoken(), ['Confirma: Iniciar proposta de seguro — Nome João Teste?', 'Diga «sim» para confirmar ou «não» para cancelar.', 'Feito: Iniciar proposta de seguro.']);
    const action = events.find((e) => e.kind === 'decision' && e.decision === 'assistant-action');
    assert.ok(action, 'the executed action is logged in the meeting events');
    assert.match(action.text, /executed M-ACDE/);
    // The yes is used up: another plain «sim» is just conversation.
    await m.handleUtterance('Rui', 'Sim.');
    await m.chain;
    assert.equal(ask.calls.length, 2);
});

test('the confirmation window closes: a late «sim» is not forwarded', async () => {
    const ask = assistant(handled({ reply: 'Confirma: Criar lead?', awaitingConfirmation: true, expiresAt: new Date(Date.now() + 120000).toISOString() }));
    const { m } = meeting({ askPlatformAssistant: ask });
    avatar(m);
    await m.handleUtterance('Ana', 'Mida, cria uma lead.');
    await m.chain;
    m.assistantPending = Date.now() - 1;
    await m.handleUtterance('Ana', 'Sim.');
    await m.chain;
    assert.equal(ask.calls.length, 1);
});

test('mute: nothing reaches the platform, and «silêncio» drops the pending confirmation', async () => {
    const ask = assistant(handled({ reply: 'Confirma: Criar lead?', awaitingConfirmation: true, expiresAt: new Date(Date.now() + 120000).toISOString() }));
    const { m } = meeting({ askPlatformAssistant: ask });
    const av = avatar(m);
    await m.handleUtterance('Ana', 'Mida, cria uma lead.');
    await m.chain;
    await m.handleUtterance('Ana', 'Mida, silêncio.');
    await m.handleUtterance('Ana', 'Sim.');
    await m.handleUtterance('Ana', 'Mida, sim, confirmo.');
    await m.chain;
    assert.equal(ask.calls.length, 1);
    assert.equal(av.spoken().length, 1);
});

test('a «sim» the platform did not receive is never answered from the knowledge base', async () => {
    const ask = assistant(handled({ reply: 'Confirma: Criar lead?', awaitingConfirmation: true, expiresAt: new Date(Date.now() + 120000).toISOString() }), new Error('timeout'));
    const { m, deps } = meeting({ askPlatformAssistant: ask });
    const av = avatar(m);
    await m.handleUtterance('Ana', 'Mida, cria uma lead.');
    await m.chain;
    await m.handleUtterance('Ana', 'Sim, confirmo.');
    await m.chain;
    assert.equal(ask.calls.length, 2);
    // LF-101021: the first request may start a KB answer alongside the platform; the «sim» never does.
    assert.equal(deps.chat.calls.filter((c) => c.user.includes('Sim, confirmo')).length, 0);
    assert.deepEqual(av.spoken().slice(-2), ['Não consegui confirmar a ação com a plataforma.', 'Verifique lá, por favor.']);
});

test('without the platform assistant the worker answers from the KB as before', async () => {
    const { m, deps } = meeting();
    const av = avatar(m);
    await m.handleUtterance('Ana', 'Mida, cria uma lead.');
    await m.chain;
    assert.deepEqual(av.spoken(), ['Resposta: cria uma lead.']);
    assert.ok(deps.chat.calls.length >= 1);
});

// ---------- adversarial review (fix round) ----------

test('MED: a «sim» said while the first call is in flight is discarded, never sent after the question', async () => {
    let release;
    const gate = new Promise((r) => { release = r; });
    const calls = [];
    const ask = async (meta, req) => {
        calls.push(req);
        if (calls.length === 1) await gate;
        return calls.length === 1
            ? handled({ reply: 'Confirma: Criar lead?', awaitingConfirmation: true, expiresAt: new Date(Date.now() + 120000).toISOString() })
            : handled({ reply: 'Feito.', executed: ['M-ACDE'] });
    };
    const { m } = meeting({ askPlatformAssistant: ask });
    const av = avatar(m);
    await m.handleUtterance('Ana', 'Mida, cria uma lead.');
    await h.sleep(0);
    // Said before anyone heard the question.
    await m.handleUtterance('Rui', 'Mida, sim.');
    release();
    await m.chain;
    await m.chain;
    assert.equal(calls.length, 1, 'the early yes never reaches the platform');
    assert.equal(typeof calls[0].heardAt, 'number', 'every request carries when it was heard');
    assert.deepEqual(av.spoken(), ['Confirma: Criar lead?']);
});

test('LOW 2: «Sim, Mida.» right after the question is the answer, sent without the wake word', async () => {
    const ask = assistant(handled({ reply: 'Confirma: Criar lead?', awaitingConfirmation: true, expiresAt: new Date(Date.now() + 120000).toISOString() }),
        handled({ reply: 'Feito.', executed: ['M-ACDE'] }));
    const { m } = meeting({ askPlatformAssistant: ask });
    avatar(m);
    await m.handleUtterance('Ana', 'Mida, cria uma lead.');
    await m.chain;
    await m.handleUtterance('Ana', 'Sim, Mida.');
    await m.chain;
    assert.equal(ask.calls.length, 2);
    assert.equal(ask.calls[1].followUp, true);
    assert.equal(ask.calls[1].text, 'Sim');
    // A woken «Mida, confirmo.» in the window is the answer too.
    const ask2 = assistant(handled({ reply: 'Confirma: Criar lead?', awaitingConfirmation: true, expiresAt: new Date(Date.now() + 120000).toISOString() }));
    const second = meeting({ askPlatformAssistant: ask2 });
    avatar(second.m);
    await second.m.handleUtterance('Ana', 'Mida, cria uma lead.');
    await second.m.chain;
    await second.m.handleUtterance('Ana', 'Mida, confirmo.');
    await second.m.chain;
    assert.deepEqual([ask2.calls[1].text, ask2.calls[1].followUp], ['confirmo.', true]);
});

test('a «Mida, sim» said during the question, ignored by the platform, does not close the answer window', async () => {
    const calls = [];
    const ask = async (meta, req) => {
        calls.push(req);
        if (calls.length === 1) return handled({ reply: 'Confirma: Criar lead?', awaitingConfirmation: true, expiresAt: new Date(Date.now() + 120000).toISOString() });
        // The early yes: not a follow-up, so the platform ignores it with an empty reply.
        if (!req.followUp) return handled({ reply: '' });
        return handled({ reply: 'Feito.', executed: ['M-ACDE'] });
    };
    const { m } = meeting({ askPlatformAssistant: ask });
    // An avatar whose playback ends only when we say so: the question is still being spoken.
    const spoken = [];
    let endSpeech = null;
    const ws = { readyState: 1, send(raw) {
        const msg = JSON.parse(raw);
        if (msg.type !== 'speak') return;
        spoken.push(msg.text);
        endSpeech = () => m.onAvatarMessage({ type: 'ended', id: msg.id, outcome: 'completed' }, ws);
    }, close() {} };
    m.addAvatar(ws);
    await m.handleUtterance('Ana', 'Mida, cria uma lead.');
    await h.waitFor(() => spoken.length === 1, { what: 'question spoken' });
    await m.handleUtterance('Rui', 'Mida, sim.');
    endSpeech();
    await m.chain;
    await m.chain;
    assert.deepEqual(calls.map((c) => [c.text, c.followUp]), [['cria uma lead.', false], ['sim.', false]]);
    // The real answer, right after the question: still the follow-up.
    await m.handleUtterance('Rui', 'Sim.');
    await h.waitFor(() => spoken.length === 2, { what: 'result spoken' });
    endSpeech();
    await m.chain;
    assert.deepEqual(calls.map((c) => [c.text, c.followUp]), [['cria uma lead.', false], ['sim.', false], ['Sim.', true]]);
    assert.deepEqual(spoken, ['Confirma: Criar lead?', 'Feito.']);
});

// ---------- the signed HTTP call ----------

async function signedPlatform(decide) {
    const seen = [];
    const server = http.createServer((req, res) => {
        let raw = '';
        req.on('data', (c) => { raw += c; });
        req.on('end', () => {
            const body = JSON.parse(raw || '{}');
            seen.push({ url: req.url, body, auth: req.headers.authorization, signatureOk: req.headers[SIGNATURE_HEADER] === signBody(h.WORKER_TOKEN, raw) });
            const { status = 200, out, sign = true } = decide(body);
            const text = JSON.stringify(out);
            const headers = { 'content-type': 'application/json' };
            if (sign) headers[SIGNATURE_HEADER] = signBody(h.WORKER_TOKEN, `${body.nonce}.${text}`);
            res.writeHead(status, headers).end(text);
        });
    });
    await new Promise((r) => server.listen(0, '127.0.0.1', r));
    return { seen, base: `http://127.0.0.1:${server.address().port}`, close: () => new Promise((r) => { server.closeAllConnections?.(); server.close(() => r()); }) };
}

test('askAssistant: signed request to <callback>/assistant, only a signed answer to this nonce counts', async () => {
    let mode = 'ok';
    const platform = await signedPlatform((body) => mode === 'ok'
        ? { out: { handled: true, reply: 'Feito.', links: [{ label: 'Lead', url: '/leads/1' }], awaiting_confirmation: false, expires_at: null, executed: ['M-ACDE'], uuid: body.uuid, nonce: body.nonce } }
        : mode === 'unsigned' ? { out: { handled: true, reply: 'forjado', uuid: body.uuid, nonce: body.nonce }, sign: false }
            : { status: 423, out: { handled: false, reason: 'authority_revoked' } });
    try {
        const uuid = h.uuidFor(41900);
        const meta = { uuid, generation: h.generationForUuid(uuid), botId: 'bot-9', callbackUrl: `${platform.base}/api/mida-meet/${uuid}`, callbackToken: 'cb-token' };
        const opts = { key: h.WORKER_TOKEN, fetchImpl: (url, o) => fetch(url, o) };
        const r = await askAssistant(meta, { text: 'sim', speaker: 'Ana', followUp: true, heardAt: Date.parse('2026-10-30T12:00:00.250Z') }, opts);
        assert.deepEqual(r, { handled: true, reply: 'Feito.', links: [{ label: 'Lead', url: '/leads/1' }], awaitingConfirmation: false, expiresAt: null, executed: ['M-ACDE'], reason: null });
        const req = platform.seen[0];
        assert.equal(req.url, `/api/mida-meet/${uuid}/assistant`);
        assert.equal(req.signatureOk, true);
        assert.equal(req.auth, 'Bearer cb-token');
        assert.deepEqual({ ...req.body, nonce: undefined }, { uuid, generation: meta.generation, bot_id: 'bot-9', nonce: undefined, text: 'sim', speaker: 'Ana', follow_up: true, heard_at: '2026-10-30T12:00:00.250Z' });
        mode = 'unsigned';
        await assert.rejects(askAssistant(meta, { text: 'x' }, opts), /unavailable: unsigned/);
        mode = 'denied';
        await assert.rejects(askAssistant(meta, { text: 'x' }, opts), /unavailable: HTTP 423/);
        await assert.rejects(askAssistant({ ...meta, callbackToken: '' }, { text: 'x' }, opts), /no callback/);
    } finally { await platform.close(); }
});

test('production wiring: platformAuthority exposes the assistant; an injected one is kept', () => {
    const wired = platformAuthority(h.fakeDeps({ syntheticOnly: false }), { key: h.WORKER_TOKEN, intervalMs: 3600000 });
    assert.equal(typeof wired.askPlatformAssistant, 'function');
    const own = async () => handled();
    assert.equal(platformAuthority(h.fakeDeps({ askPlatformAssistant: own }), { key: h.WORKER_TOKEN }).askPlatformAssistant, own);
});
