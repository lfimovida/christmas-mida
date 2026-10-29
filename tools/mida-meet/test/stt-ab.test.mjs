import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { makeAudioPlan, validateAudioPlan, fileHash, wavInfo } from '../lib/stt-ab.js';
import { SPEECH_PROFILE, configureRecognition, addRecognitionPhrases } from '../lib/speech-profile.js';
function wav(seconds = 1) {
    const b = Buffer.alloc(44 + seconds * 32000);
    b.write('RIFF'); b.writeUInt32LE(b.length - 8, 4); b.write('WAVEfmt ', 8); b.writeUInt32LE(16, 16);
    b.writeUInt16LE(1, 20); b.writeUInt16LE(1, 22); b.writeUInt32LE(16000, 24); b.writeUInt32LE(32000, 28);
    b.writeUInt16LE(2, 32); b.writeUInt16LE(16, 34); b.write('data', 36); b.writeUInt32LE(b.length - 44, 40);
    return b;
}
function fixture(fn) {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mida-ab-'));
    try {
        for (const name of ['baseline', 'normalized']) fs.writeFileSync(path.join(dir, `${name}.wav`), wav());
        fs.writeFileSync(path.join(dir, 'metrics.json'), JSON.stringify({ originalPreserved: true, variants: Object.fromEntries(['baseline', 'normalized'].map(name => [name, { sha256: fileHash(path.join(dir, `${name}.wav`)) }])) }));
        fn(dir);
    } finally { fs.rmSync(dir, { recursive: true, force: true }); }
}
test('offline plan freezes files, duration and unchanged speech profile; no domain test phrases', () => fixture(dir => {
    const p = makeAudioPlan(dir);
    assert.equal(p.mode, 'PLAN_ONLY'); assert.equal(p.paidCallsExecuted, 0);
    assert.equal(p.estimatedUsd, 2 / 3600); assert.equal(validateAudioPlan(p, .10), p);
    assert.equal(p.profile.phrases.includes('Aurora'), false);
    assert.throws(() => validateAudioPlan(p, .00001));
    assert.throws(() => validateAudioPlan({ ...p, region: 'other-region' }, .10));
    assert.throws(() => validateAudioPlan({ ...p, maxCalls: 3 }, .10));
    fs.appendFileSync(p.files[0].file, 'tampered');
    assert.throws(() => validateAudioPlan(p, .10));
}));
test('wrong WAV format, truncated headers and excessive duration are refused before provider work', () => fixture(dir => {
    const file = path.join(dir, 'wrong.wav'), b = wav(); b.writeUInt16LE(2, 22);
    fs.writeFileSync(file, b); assert.throws(() => wavInfo(file));
    fs.writeFileSync(file, wav().subarray(0, 20)); assert.throws(() => wavInfo(file));
    fs.writeFileSync(file, wav(121)); assert.throws(() => wavInfo(file));
}));
test('live and file replay configure the identical locale, phrase list, timeout and profanity behavior', () => {
    const cfg = { setProperty: (key, value) => { cfg.property = [key, value]; }, setProfanity: v => { cfg.profanity = v; } }, phrases = [];
    const sdk = { SpeechConfig: { fromSubscription: () => cfg }, PropertyId: { Speech_SegmentationSilenceTimeoutMs: 'timeout' }, ProfanityOption: { Raw: 'raw' }, PhraseListGrammar: { fromRecognizer: () => ({ addPhrase: p => phrases.push(p) }) } };
    assert.equal(configureRecognition(sdk, { key: 'synthetic', region: 'synthetic' }), cfg);
    addRecognitionPhrases(sdk, {});
    assert.equal(cfg.speechRecognitionLanguage, 'pt-PT'); assert.deepEqual(cfg.property, ['timeout', '700']);
    assert.equal(cfg.profanity, 'raw'); assert.deepEqual(phrases, SPEECH_PROFILE.phrases);
});
test('paid CLI without explicit authorization flag refuses execution before loading credentials', () => {
    const result = spawnSync(process.execPath, ['scripts/stt-file-ab.mjs', '--run', 'missing-plan.json'], { encoding: 'utf8', env: {} });
    assert.equal(result.status, 1); assert.match(result.stderr, /AB_REFUSED_OR_FAILED/);
});
