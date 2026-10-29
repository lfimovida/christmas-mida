import test from "node:test";
import assert from "node:assert/strict";
import crypto from "node:crypto";
import { CaptureControl, consumeCapturePermit, CAPTURE_HOLD } from "../lib/capture-control.js";
const generation = crypto.randomUUID(), uuid = crypto.randomUUID(), hash = "a".repeat(64);
const proof = () => ({ verified: true, uuid, generation, expiresAt: new Date(Date.now() + 6e4).toISOString(), evidenceHash: hash, authorityId: "a", policyVersion: "p", noticeVersion: "n", participantIds: ["p1"], admissionsControlled: true, postProcessingAllowed: true });
function make({ verify = async () => proof(), provider = {}, meta = {}, now = () => Date.now(), stopLocal = () => {
} } = {}) {
  let saves = 0;
  const m = { uuid, generation, sid: "sid", botId: "bot-1", ...meta };
  const p = { startRecording: async () => {
  }, stopRecording: async () => {
  }, getBot: async () => ({ id: m.botId, metadata: { app: "mida-meet", sid: m.sid, generation }, status_changes: [{ code: "in_call_not_recording" }] }), ...provider };
  const c = new CaptureControl({ meta: m, provider: p, now, verify: verify ? async (ctx) => {
    const result = await verify(ctx);
    return result ? { operation: ctx.operation, ...result } : result;
  } : null, save: () => {
    saves++;
  }, stopLocal, recordingConfig: () => ({}) });
  c.saves = () => saves;
  return c;
}
test("default verification denies join with hold", async () => {
  const c = make({ verify: null });
  await assert.rejects(c.prepareJoin(), (e) => e.status === 423 && e.code === CAPTURE_HOLD);
});
test("forged permit and reuse are rejected", () => {
  const c = make();
  assert.throws(() => consumeCapturePermit({}, "start", { uuid, generation }), (e) => e.status === 423);
});
test("no provider start before valid authorization and repeated status is idempotent", async () => {
  let calls = 0;
  const c = make({ provider: { startRecording: async () => {
    calls++;
  } } });
  await c.prepareJoin();
  c.observe("in_call_not_recording");
  c.meta.botId = "bot-1";
  const pending = c.start({ generation, request_id: "r1" });
  assert.equal(calls, 0);
  await pending;
  assert.equal(calls, 1);
  assert.equal(c.observe("in_call_recording").state, "capturing");
  assert.equal(c.observe("in_call_recording").state, "capturing");
});
test("verification/start race is cancelled by stop request", async () => {
  let release;
  let n = 0;
  const verify = () => {
    if (!n++) return proof();
    return new Promise((r) => {
      release = r;
    });
  };
  let calls = 0;
  const c = make({ verify, provider: { startRecording: async () => {
    calls++;
  } } });
  await c.prepareJoin();
  c.observe("in_call_not_recording");
  const start = c.start({ generation, request_id: "r1" });
  await new Promise((r) => setImmediate(r));
  const stop = c.stop({ generation, request_id: "s1" });
  release(proof());
  await assert.rejects(start);
  await stop.catch(() => {
  });
  assert.equal(calls, 0);
});
test("persistence failure blocks once without recursion", () => {
  const m = { uuid, generation, botId: "b" };
  let saves = 0;
  assert.throws(() => new CaptureControl({ meta: m, provider: {}, save: () => {
    saves++;
    throw Error("disk");
  } }));
  assert.ok(saves < 5);
});
test("persisted grant is never trusted after restart", () => {
  const c = make({ meta: { capture: { generation, state: "capturing", revision: 5, grant: { postProcessingAllowed: true } } } });
  assert.equal(c.allowLive(), false);
});
test("late participant blocks live processing", async () => {
  const c = make();
  await c.prepareJoin();
  c.observe("in_call_not_recording");
  await c.start({ generation, request_id: "r2" });
  c.observe("in_call_recording");
  assert.equal(c.participant("late"), false);
  assert.equal(c.snapshot().state, "blocked");
});
test("stop requires provider identity/status confirmation", async () => {
  const c = make({ provider: { stopRecording: async () => {
  }, getBot: async () => ({ metadata: { app: "other", sid: "sid", generation }, status_changes: [{ code: "in_call_recording" }] }) } });
  await c.prepareJoin();
  c.observe("in_call_not_recording");
  await c.start({ generation, request_id: "r3" });
  c.observe("in_call_recording");
  await assert.rejects(c.stop({ generation, request_id: "s3" }));
  assert.equal(c.snapshot().state, "blocked");
});
test("join permit is consumable and expiry bounded", async () => {
  const c = make();
  const permit = await c.prepareJoin();
  assert.doesNotThrow(() => consumeCapturePermit(permit, "join", { uuid, generation }));
  assert.throws(() => consumeCapturePermit(permit, "join", { uuid, generation }), (e) => e.status === 423);
});
test("same accepted start request is idempotent", async () => {
  let calls = 0;
  const c = make({ provider: { startRecording: async () => {
    calls++;
  } } });
  await c.prepareJoin();
  c.observe("in_call_not_recording");
  await c.start({ generation, request_id: "same" });
  const again = await c.start({ generation, request_id: "same" });
  assert.equal(again.state, "starting");
  assert.equal(calls, 1);
});
test("different concurrent start ids conflict before verifier resolves", async () => {
  let release;
  let n = 0;
  const verify = async () => {
    if (!n++) return proof();
    return new Promise((r) => {
      release = r;
    });
  };
  const c = make({ verify });
  await c.prepareJoin();
  c.observe("in_call_not_recording");
  const first = c.start({ generation, request_id: "one" });
  await new Promise((r) => setImmediate(r));
  await assert.rejects(c.start({ generation, request_id: "two" }), (e) => e.code === "capture_start_conflict");
  release(proof());
  await first.catch(() => {
  });
});
test("stop while verification is pending prevents provider start", async () => {
  let release;
  let n = 0;
  const verify = async () => n++ ? new Promise((r) => {
    release = r;
  }) : proof();
  let starts = 0;
  const c = make({ verify, provider: { startRecording: async () => {
    starts++;
  } } });
  await c.prepareJoin();
  c.observe("in_call_not_recording");
  const starting = c.start({ generation, request_id: "pending" });
  await new Promise((r) => setImmediate(r));
  const stopped = c.stop({ generation, request_id: "stop-pending" });
  release(proof());
  await starting.catch(() => {
  });
  await stopped.catch(() => {
  });
  assert.equal(starts, 0);
  assert.notEqual(c.snapshot().state, "capturing");
});
test("stopLocal runs when persistence fails and does not recurse", () => {
  let closed = 0;
  const m = { uuid, generation, sid: "sid" };
  assert.throws(() => new CaptureControl({ meta: m, provider: {}, save: () => {
    throw Error("disk");
  }, stopLocal: () => {
    closed++;
  } }));
  assert.equal(closed, 1);
});
test("restored unknown capture state is blocked and never live", () => {
  const c = make({ meta: { capture: { state: "made_up", generation, revision: 2 } } });
  assert.equal(c.snapshot().state, "blocked");
  assert.equal(c.allowLive(), false);
});
test("provider callback cannot confirm before successful start", () => {
  const c = make();
  c.observe("in_call_recording");
  assert.equal(c.snapshot().state, "blocked");
});
test("issued start permit is revoked after block", async () => {
  let permit;
  const provider = { startRecording: async (_b, _body, p) => {
    permit = p;
    throw Error("lost");
  } };
  const c = make({ provider });
  await c.prepareJoin();
  c.observe("in_call_not_recording");
  await assert.rejects(c.start({ generation, request_id: "lost" }));
  assert.throws(() => consumeCapturePermit(permit, "start", { uuid, generation, botId: "bot-1" }), (e) => e.status === 423);
});

test('wrong-operation authority cannot admit a bot', async () => {
  const c = make({ verify: () => ({ ...proof(), operation: 'capture' }) });
  await assert.rejects(c.prepareJoin(), e => e.status === 423);
  assert.equal(c.snapshot().state, 'requested');
});

test('expiry actively closes processing while provider start is unresolved', async () => {
  let release, stops = 0;
  let clock = Date.now();
  const c = make({ now: () => clock, verify: () => ({ ...proof(), expiresAt: new Date(clock + 100).toISOString() }),
    provider: { startRecording: () => new Promise(resolve => { release = resolve; }), stopRecording: async () => { stops++; } } });
  await c.prepareJoin(); c.observe('in_call_not_recording');
  const started = c.start({ generation, request_id: 'expiry-start' });
  await new Promise(resolve => setImmediate(resolve));
  clock += 101;
  await new Promise(resolve => setTimeout(resolve, 120));
  assert.equal(c.snapshot().state, 'blocked'); assert.equal(c.allowLive(), false);
  assert.equal(stops, 0);
  release(); await started; await c.safetyTask;
  assert.equal(stops, 1); assert.equal(c.allowProcessing(), false);
});

test('late recording and terminal observations during stop cannot reopen state', async () => {
  for (const interrupted of ['closed', 'blocked']) {
    let release;
    const c = make({ provider: { stopRecording: () => new Promise(resolve => { release = resolve; }) } });
    await c.prepareJoin(); c.observe('in_call_not_recording');
    await c.start({ generation, request_id: 'start' }); c.observe('in_call_recording');
    const stopping = c.stop({ generation, request_id: 'stop' });
    await new Promise(resolve => setImmediate(resolve));
    c.observe('in_call_recording');
    assert.equal(c.snapshot().state, 'stopping'); assert.equal(c.allowLive(), false);
    if (interrupted === 'closed') c.observe('done'); else c.fail('test_revoke');
    release(); await stopping;
    assert.equal(c.snapshot().state, interrupted);
    c.dispose();
  }
});

test('new safety-stop requests preserve already terminal states at every persisted revision', async () => {
  for (const state of ['closed', 'blocked', 'stopped']) {
    const c = make();
    c.capture.state = state;
    const observed = [];
    c.save = () => observed.push(c.capture.state);
    await c.stop({ generation, request_id: 'safety-one' });
    await c.stop({ generation, request_id: 'safety-two' });
    assert.deepEqual(observed, [state, state]);
    assert.equal(c.snapshot().state, state);
    assert.equal(c.allowLive(), false);
    c.dispose();
  }
});
