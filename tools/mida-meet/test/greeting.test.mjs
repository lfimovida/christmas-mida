import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as h from '../test-support/harness.mjs';

// LF-101083 (André 18/11): in a controlled (platform) meeting the chat join notice already says who
// Mida is and that the meeting is recorded, so she no longer SPEAKS a greeting on entering.
// Legacy meetings have no chat notice: the spoken greeting is their only recording notice and stays.
const fakeWs = () => ({ readyState: 1, sent: [], send(x) { this.sent.push(x); }, close() { this.readyState = 3; } });
const make = (n, extra = {}) => new h.lib.meeting.Meeting({ sid: `greeting${n}`, generation: h.generationForUuid(h.uuidFor(n)), status: 'in_call_recording', gpu: true, ...extra }, h.fakeDeps());
const greets = (m) => h.lib.store.readJsonl(m.sid, 'decisions.jsonl').filter((d) => d.kind === 'greet');

test('controlled meeting: no spoken greeting, the greet decision says chat notice only', async () => {
    const m = make(1, { captureMode: 'controlled', uuid: h.uuidFor(14001) });
    assert.ok(m.captureControl, 'fixture is a controlled meeting');
    m.speechAllowed = () => true; // capture granted: the state in which the old code spoke the greeting
    let spoke = 0;
    m.enqueueSpeak = () => { spoke++; };
    m.addAvatar(fakeWs());
    m.recordingLive = true;
    m.maybeGreet();
    assert.equal(m.greetTimer, null, 'nothing scheduled');
    assert.equal(m.meta.greeted, true, 'still marked greeted: no retry later');
    await h.sleep(2800);
    assert.equal(spoke, 0);
    m.maybeGreet();
    assert.deepEqual(greets(m).map((d) => d.spoken), [false], 'one decision row, not spoken');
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
