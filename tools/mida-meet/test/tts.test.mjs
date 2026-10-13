import { test } from 'node:test';
import assert from 'node:assert/strict';
import { tts } from '../lib/azure.js';

function sdkStub({ mode = 'success', delay = 0, callbackOnClose = false } = {}) {
    let closes = 0;
    const sdk = {
        SpeechSynthesisOutputFormat: { Audio24Khz48KBitRateMonoMp3: 1 },
        ResultReason: { SynthesizingAudioCompleted: 1 },
        SpeechConfig: { fromSubscription: () => ({}) },
        SpeechSynthesizer: class {
            speakSsmlAsync(_ssml, done, failed) {
                this._done = done;
                if (mode === 'blocked') return;
                setTimeout(() => {
                    if (mode === 'error') return failed('synthetic error');
                    done(mode === 'late-failure'
                        ? { reason: 0, errorDetails: 'late' }
                        : { reason: 1, audioData: Uint8Array.from([1, 2, 3]) });
                }, delay);
            }
            close() {
                closes += 1;
                if (callbackOnClose) this._done?.({ reason: 1, audioData: Uint8Array.from([9]) });
            }
        },
    };
    return { sdk, closes: () => closes };
}

test('successful synthesis closes the SDK resource once', async () => {
    const stub = sdkStub();
    const result = await tts('olá', { sdk: stub.sdk, timeoutMs: 100 });
    assert.deepEqual([...result.audio], [1, 2, 3]);
    assert.equal(stub.closes(), 1);
});

test('SDK error rejects safely and closes once', async () => {
    const stub = sdkStub({ mode: 'error' });
    await assert.rejects(tts('x', { sdk: stub.sdk, timeoutMs: 100 }), { message: 'TTS error' });
    assert.equal(stub.closes(), 1);
});

test('blocked SDK times out, closes once, and ignores a late callback', async () => {
    const stub = sdkStub({ mode: 'blocked' });
    await assert.rejects(tts('x', { sdk: stub.sdk, timeoutMs: 5 }), { message: 'TTS timeout' });
    assert.equal(stub.closes(), 1);
});

test('late callback after timeout cannot resolve or close again', async () => {
    const stub = sdkStub({ delay: 30 });
    await assert.rejects(tts('x', { sdk: stub.sdk, timeoutMs: 5 }), { message: 'TTS timeout' });
    await new Promise((resolve) => setTimeout(resolve, 40));
    assert.equal(stub.closes(), 1);
});

test('timeout settles before SDK close can invoke a synchronous late callback', async () => {
    const stub = sdkStub({ mode: 'blocked', callbackOnClose: true });
    await assert.rejects(tts('x', { sdk: stub.sdk, timeoutMs: 5 }), { message: 'TTS timeout' });
    assert.equal(stub.closes(), 1);
});

test('abort closes once and the next synthesis succeeds', async () => {
    const controller = new AbortController();
    const stub = sdkStub({ delay: 20 });
    const pending = tts('x', { sdk: stub.sdk, timeoutMs: 100, signal: controller.signal });
    controller.abort();
    await assert.rejects(pending, { message: 'TTS aborted' });
    assert.equal(stub.closes(), 1);

    const next = sdkStub();
    await tts('seguinte', { sdk: next.sdk, timeoutMs: 100 });
    assert.equal(next.closes(), 1);
});

test('pre-aborted signal does not construct an SDK synthesizer', async () => {
    const controller = new AbortController();
    controller.abort();
    let constructed = 0;
    const stub = sdkStub();
    class NeverConstructed extends stub.sdk.SpeechSynthesizer { constructor() { constructed += 1; } }
    await assert.rejects(tts('x', { sdk: { ...stub.sdk, SpeechSynthesizer: NeverConstructed }, signal: controller.signal }), { message: 'TTS aborted' });
    assert.equal(constructed, 0);
});

test('canceled and malformed SDK results are safe failures', async () => {
    for (const result of [{ reason: 0 }, undefined]) {
        const stub = sdkStub();
        stub.sdk.SpeechSynthesizer = class {
            speakSsmlAsync(_ssml, done) { done(result); }
            close() {}
        };
        await assert.rejects(tts('x', { sdk: stub.sdk, timeoutMs: 100 }), { message: 'TTS failed' });
    }
});

test('synchronous SDK construction failure is safe', async () => {
    const stub = sdkStub();
    stub.sdk.SpeechSynthesizer = class { constructor() { throw new Error('secret SDK detail'); } };
    await assert.rejects(tts('x', { sdk: stub.sdk }), { message: 'TTS error' });
});

test('abort during SDK construction does not start synthesis or leak the synthesizer', async () => {
    const controller = new AbortController();
    let spoken = 0;
    let closed = 0;
    const stub = sdkStub();
    stub.sdk.SpeechSynthesizer = class {
        constructor() { controller.abort(); }
        speakSsmlAsync() { spoken += 1; }
        close() { closed += 1; }
    };
    await assert.rejects(tts('x', { sdk: stub.sdk, signal: controller.signal, timeoutMs: 100 }), { message: 'TTS aborted' });
    assert.equal(spoken, 0);
    assert.equal(closed, 1);
});
