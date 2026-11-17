// Synthetic concurrent Recall streams; no prototype recordings or network.
import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import WebSocket from 'ws';
import * as h from '../test-support/harness.mjs';
const platform = await h.fakePlatform();
const recall = h.fakeRecall();
const w = await h.startWorker(h.fakeDeps({ recall }));
after(async () => { await w.worker.close(); await platform.close(); });
function event(bot, type, participant, data = {}, relative = 1) {
    return JSON.stringify({ event: type, data: { bot: { id: bot }, data: { ...data, participant: participant ? { id: participant.id, name: participant.name } : undefined, timestamp: { relative } } } });
}
function stream(bot, who, phrase, chat) {
    const audio = Buffer.concat([h.MARKER, Buffer.from(phrase)]).toString('base64');
    return [event(bot, 'participant_events.join', who, {}, .1), event(bot, 'participant_events.speech_on', who, {}, .2), event(bot, 'audio_mixed_raw.data', who, { buffer: audio }, .3), event(bot, 'participant_events.speech_off', who, {}, 1.2), event(bot, 'participant_events.chat_message', who, { data: { text: chat } }, 1.3)];
}
async function replay(wsBase, sid, generation, bot, messages) {
    const ws = new WebSocket(`${wsBase}/ws/recall?sid=${sid}&generation=${encodeURIComponent(generation)}`, { headers: h.signedRecallHeaders() });
    await new Promise((resolve, reject) => { ws.once('open', resolve); ws.once('error', reject); });
    for (const message of messages) { ws.send(message); await h.sleep(1); }
    return ws;
}
test('two concurrent synthetic meetings do not cross-talk', { timeout: 30000 }, async () => {
    const a = h.uuidFor(101), b = h.uuidFor(202);
    const ra = await w.api('POST', '/api/meetings', h.createBody(a, platform));
    const rb = await w.api('POST', '/api/meetings', h.createBody(b, platform, { variant: 'web_4_core' }));
    assert.equal(ra.status, 201); assert.equal(rb.status, 201);
    const ma = w.worker.byUuid(a), mb = w.worker.byUuid(b);
    const sockets = await Promise.all([replay(w.wsBase, ma.sid, ma.meta.generation, ra.json.bot_id, stream(ra.json.bot_id, { id: 1, name: 'Ana Alfa' }, 'Mida, diga algo sobre carência Alfa', 'documento Alfa')), replay(w.wsBase, mb.sid, mb.meta.generation, rb.json.bot_id, stream(rb.json.bot_id, { id: 2, name: 'Bruno Beta' }, 'Mida, diga algo sobre prazo Beta', 'ata Beta'))]);
    try {
        await h.waitFor(() => ma.recognizer && mb.recognizer, { what: 'independent recognizers' });
        assert.notEqual(ma.recognizer, mb.recognizer);
        await Promise.all([ma.outbox.drained(), mb.outbox.drained()]);
        await h.waitFor(() => platform.events(a, 'transcript').some((e) => /carência Alfa/.test(e.text || '')) && platform.events(b, 'transcript').some((e) => /prazo Beta/.test(e.text || '')), { what: 'both transcript callbacks' });
        await h.waitFor(() => platform.events(a, 'chat').some((e) => /documento Alfa/.test(e.text || '')) && platform.events(b, 'chat').some((e) => /ata Beta/.test(e.text || '')), { what: 'both chat callbacks' });
        const text = (uuid, kind) => platform.events(uuid, kind).map((e) => `${e.speaker || ''}|${e.text || ''}`).join('\n');
        assert.match(text(a, 'transcript'), /carência Alfa/); assert.match(text(b, 'transcript'), /prazo Beta/);
        assert.doesNotMatch(text(a, 'transcript'), /Beta/); assert.doesNotMatch(text(b, 'transcript'), /Alfa/);
        assert.match(text(a, 'chat'), /documento Alfa/); assert.match(text(b, 'chat'), /ata Beta/);
        assert.doesNotMatch(text(a, 'chat'), /Beta/); assert.doesNotMatch(text(b, 'chat'), /Alfa/);
        assert.equal(ma.meta.uuid, a); assert.equal(mb.meta.uuid, b);
    } finally {
        sockets.forEach((ws) => ws.close());
    }
});
