// Env parsing: a blank variable (Coolify keeps empty ones) must mean "use the default", never 0.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const configUrl = new URL('../lib/config.js', import.meta.url).href;
const NUMERIC = ['PORT', 'MIDA_MEET_POLL_MS', 'MIDA_MEET_TRANSCRIPT_WAIT_MS', 'MIDA_MEET_CALLBACK_BATCH_MS', 'MIDA_MEET_CALLBACK_MAX_BATCH',
    'MIDA_MEET_CALLBACK_RETRY_MS', 'MIDA_MEET_CALLBACK_RETRY_MAX_MS', 'MIDA_MEET_CALLBACK_TIMEOUT_MS', 'MIDA_MEET_CALLBACK_GIVE_UP_MS',
    'MIDA_MEET_CALLBACK_CLIENT_ERROR_ATTEMPTS', 'MIDA_MEET_RETENTION_DAYS', 'MIDA_MEET_MAX_MEETINGS', 'RECALL_CAPACITY_RETRIES', 'RECALL_CAPACITY_RETRY_MS',
    'MIDA_MEET_TURN_PAUSE_MS', 'MIDA_MEET_TURN_MAX_WAIT_MS', 'MIDA_MEET_TURN_PARTIAL_HOLD_MS', 'MIDA_MEET_VAD_STALE_MS', 'MIDA_MEET_BARGE_IN_MIN_SPEECH_MS', 'MIDA_MEET_INTERRUPTION_WINDOW_MS', 'MIDA_MEET_HELD_ANSWER_MS'];

function loadWith(env) {
    const out = execFileSync(process.execPath, ['--input-type=module', '-e',
        `const { config } = await import(${JSON.stringify(configUrl)}); console.log(JSON.stringify(config));`], {
        env: { PATH: process.env.PATH, ...env }, cwd: fileURLToPath(new URL('..', import.meta.url)),
    });
    return JSON.parse(out.toString());
}

test('blank, spaces-only, non-numeric and negative numeric env values fall back to the defaults', () => {
    const defaults = loadWith({});
    for (const value of ['', '   ', 'abc', '-5']) {
        const c = loadWith(Object.fromEntries(NUMERIC.map((k) => [k, value])));
        assert.deepEqual(c, defaults, `value ${JSON.stringify(value)}`);
    }
    assert.equal(defaults.port, 3000);
    assert.equal(defaults.pollMs, 20000);
    assert.equal(defaults.callbacks.retryBaseMs, 1000);
    assert.equal(defaults.retentionDays, 30);
    assert.equal(defaults.maxMeetings, 5);
    assert.equal(defaults.allowHttp, false);
    assert.equal(defaults.legacyAdmin, false);
    assert.equal(defaults.invites, false);
    assert.deepEqual(defaults.turn, { pauseMs: 700, maxWaitMs: 8000, heldAnswerMs: 120000, partialHoldMs: 800, vadStaleMs: 30000, bargeInMinSpeechMs: 250, interruptionWindowMs: 15000 });
});

test('explicit values are used, including an explicit 0 where 0 is meaningful', () => {
    const c = loadWith({ PORT: '4100', MIDA_MEET_POLL_MS: '0', MIDA_MEET_MAX_MEETINGS: ' 8 ', MIDA_MEET_ALLOW_HTTP: '1' });
    assert.equal(c.port, 4100);
    assert.equal(c.pollMs, 0);
    assert.equal(c.maxMeetings, 8);
    assert.equal(c.allowHttp, true);
    const t = loadWith({ MIDA_MEET_BARGE_IN_MIN_SPEECH_MS: '180', MIDA_MEET_TURN_PAUSE_MS: '500' }).turn;
    assert.equal(t.bargeInMinSpeechMs, 180);
    assert.equal(t.pauseMs, 500);
});
