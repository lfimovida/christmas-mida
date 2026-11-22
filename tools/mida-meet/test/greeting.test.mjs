import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as h from '../test-support/harness.mjs';

// LF-101083 (André 18/11): in a controlled (platform) meeting the chat join notice already says who
// Mida is and that the meeting is recorded, so she no longer SPEAKS a greeting on entering, but only
// when that chat notice was confirmed sent (t43 a1 on 24e72cf): a failed send keeps the spoken greeting.
// Legacy meetings have no chat notice: the spoken greeting is their only recording notice and stays.
const fakeWs = () => ({ readyState: 1, sent: [], send(x) { this.sent.push(x); }, close() { this.readyState = 3; } });
const make = (n, extra = {}, deps = h.fakeDeps()) => new h.lib.meeting.Meeting({ sid: `greeting${n}`, generation: h.generationForUuid(h.uuidFor(n)), status: 'in_call_recording', gpu: true, ...extra }, deps);
const greets = (m) => h.lib.store.readJsonl(m.sid, 'decisions.jsonl').filter((d) => d.kind === 'greet');

async function controlled(n, sendChat) {
    const deps = h.fakeDeps();
    deps.recall.sendChat = sendChat;
    const m = make(n, { captureMode: 'controlled', uuid: h.uuidFor(14000 + n), botId: `bot-greet-${n}` }, deps);
    assert.ok(m.captureControl, 'fixture is a controlled meeting');
    m.speechAllowed = () => true; // capture granted: the state in which the old code spoke the greeting
    const said = [];
    m.enqueueSpeak = (t) => { said.push(t); };
    m.joinNotice();
    m.addAvatar(fakeWs());
    m.recordingLive = true;
    m.maybeGreet();
    assert.equal(m.meta.greeted, true, 'marked greeted at once: no second greeting later');
    await h.sleep(2800);
    m.maybeGreet();
    return { m, said };
}

test('controlled meeting, chat notice sent: no spoken greeting, decision says chat notice', async () => {
    const chats = [];
    const { m, said } = await controlled(1, async (id, message) => { chats.push({ id, message }); });
    assert.equal(chats.length, 1, 'the chat notice went out once');
    assert.ok(m.meta.joinNoticeSentAt, 'send confirmed');
    assert.deepEqual(said, []);
    assert.deepEqual(greets(m).map((d) => d.spoken), [false], 'one decision row, not spoken');
    m.close();
});

test('controlled meeting, chat notice send FAILS: the spoken greeting stays (only notice left)', async () => {
    const { m, said } = await controlled(3, async () => { throw new Error('chat disabled in this meeting'); });
    assert.equal(m.meta.joinNoticeSentAt, undefined);
    assert.deepEqual(said, [h.lib.config.config.greeting]);
    assert.deepEqual(greets(m).map((d) => d.spoken), [true]);
    assert.match(greets(m)[0].reason, /not confirmed/);
    m.close();
});

test('controlled meeting, chat notice still pending when the greeting is due: spoken greeting stays', async () => {
    const { m, said } = await controlled(4, () => new Promise(() => {}));
    assert.deepEqual(said, [h.lib.config.config.greeting]);
    assert.deepEqual(greets(m).map((d) => d.spoken), [true]);
    m.close();
});

test('legacy meeting (no chat notice): the spoken greeting stays', async () => {
    const m = make(2);
    assert.equal(m.captureControl, undefined);
    const said = [];
    m.enqueueSpeak = (t) => { said.push(t); };
    m.addAvatar(fakeWs());
    m.recordingLive = true;
    m.maybeGreet();
    assert.ok(m.greetTimer);
    await h.sleep(2800);
    assert.deepEqual(said, [h.lib.config.config.greeting]);
    assert.deepEqual(greets(m).map((d) => d.spoken), [true]);
    m.close();
});
