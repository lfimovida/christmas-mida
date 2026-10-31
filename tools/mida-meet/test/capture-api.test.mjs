import { test, after } from "node:test";
import assert from "node:assert/strict";
import crypto from "node:crypto";
import * as h from "../test-support/harness.mjs";
const authority = ({ operation, uuid, generation, botId }) => ({ verified: true, operation, uuid, generation, botId, expiresAt: new Date(Date.now() + 6e4).toISOString(), evidenceHash: "b".repeat(64), authorityId: "fixture-authority", policyVersion: "fixture-policy", noticeVersion: "fixture-notice", participantIds: ["human-1"], admissionsControlled: true, postProcessingAllowed: true });
let platform, w, fixture;
function controlledDeps(overrides = {}) {
  const recall = h.fakeRecall();
  const starts = [], stops = [];
  const original = recall;
  recall.calls.start = starts;
  recall.calls.stop = stops;
  recall.startRecording = async (id, body, permit) => {
    starts.push({ id, body, permit });
    const bot = recall.bots.get(id);
    bot.status_changes.push({ code: "in_call_recording", created_at: (/* @__PURE__ */ new Date()).toISOString() });
  };
  recall.stopRecording = async (id) => {
    stops.push(id);
    const bot = recall.bots.get(id);
    if (bot) bot.status_changes.push({ code: "in_call_not_recording", created_at: (/* @__PURE__ */ new Date()).toISOString() });
  };
  const deps = h.fakeDeps({ recall, verifyCaptureAuthority: authority, ...overrides });
  return { deps, recall, starts, stops, original };
}
after(async () => {
  await w?.worker.close();
  await platform?.close();
});
test("controlled creation is pre-capture and invalid authority makes no provider start", async () => {
  platform = await h.fakePlatform();
  fixture = controlledDeps({ verifyCaptureAuthority: null });
  w = await h.startWorker(fixture.deps);
  const uuid = h.uuidFor(11001), body = h.createBody(uuid, platform, { capture_mode: "controlled" });
  const denied = await w.api("POST", "/api/meetings", body);
  assert.equal(denied.status, 423, JSON.stringify(denied.body));
  assert.equal(fixture.starts.length, 0);
});
test("controlled creation records null config and valid start is one-shot", async () => {
  await w.worker.close();
  fixture = controlledDeps();
  w = await h.startWorker(fixture.deps);
  const uuid = h.uuidFor(11002), body = h.createBody(uuid, platform, { capture_mode: "controlled" });
  const created = await w.api("POST", "/api/meetings", body);
  assert.equal(created.status, 201);
  const bot = w.worker.byUuid(uuid).meta.botId;
  const payload = xPayload(w, uuid);
  assert.equal(payload.recording_config, null);
  const m = w.worker.byUuid(uuid);
  xSetStatus(m.meta.botId, "in_call_not_recording");
  await m.poll();
  const first = await w.api("POST", `/api/meetings/${uuid}/actions`, { action: "start_capture", request_id: "capture-1" });
  assert.equal(first.status, 200);
  await m.poll();
  assert.equal(m.captureControl.snapshot().state, "capturing");
  const again = await w.api("POST", `/api/meetings/${uuid}/actions`, { action: "start_capture", request_id: "capture-1" });
  assert.equal(again.status, 200);
  assert.equal(fixture.starts.length, 1);
  assert.equal(bot, m.meta.botId);
});
test("forged HTTP authorization fields cannot unlock controlled capture", async () => {
  fixture.deps.verifyCaptureAuthority = null;
  const before = fixture.starts.length;
  const uuid = h.uuidFor(11003), body = h.createBody(uuid, platform, { capture_mode: "controlled", authorization: { status: "valid", evidenceHash: "a".repeat(64) } });
  const created = await w.api("POST", "/api/meetings", body);
  assert.equal(created.status, 423);
  assert.equal(fixture.starts.length, before);
});
function xPayload() {
  return fixture.recall.calls.create.at(-1);
}
function xSetStatus(id, code) {
  fixture.recall.setStatus(id, code);
}
