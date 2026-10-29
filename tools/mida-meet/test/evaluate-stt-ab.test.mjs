import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';

test('offline A/B evaluator checks provenance and fingerprints and never promotes a WER winner automatically', () => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mida-score-'));
    try {
        const write = (name, object) => fs.writeFileSync(path.join(dir, name), JSON.stringify(object));
        const profile = { provider: 'synthetic-offline' };
        write('reference.json', { provenance: 'human-confirmed', phrases: ['A Ana revê a proposta.'] });
        write('plan.json', { schema: 'mida-audio-ab-v1', profile, files: [{ name: 'baseline', sha256: 'synthetic-a' }, { name: 'normalized', sha256: 'synthetic-b' }] });
        write('execution.json', { state: 'completed', attempted: ['baseline', 'normalized'] });
        write('baseline.json', { inputSha256: 'synthetic-a', profile, text: 'A Ana resolve o projeto.' });
        write('normalized.json', { inputSha256: 'synthetic-b', profile, text: 'A Ana revê a proposta.' });
        const args = ['--import', './test-support/offline-guard.mjs', 'scripts/evaluate-stt-ab.mjs', '--reference', path.join(dir, 'reference.json'), '--plan', path.join(dir, 'plan.json'), '--results-dir', dir, '--output', path.join(dir, 'evaluation.json')];
        const run = () => spawnSync(process.execPath, args, { encoding: 'utf8' });
        assert.equal(run().status, 0);
        const report = JSON.parse(fs.readFileSync(path.join(dir, 'evaluation.json')));
        assert.equal(report.werWinner, 'normalized'); assert.equal(report.promoted, false); assert.equal(report.newProviderCalls, 0);
        const original = fs.readFileSync(path.join(dir, 'evaluation.json'));
        assert.equal(run().status, 1); assert.deepEqual(fs.readFileSync(path.join(dir, 'evaluation.json')), original);
        write('normalized.json', { inputSha256: 'wrong-file', profile, text: 'A Ana revê a proposta.' });
        args[args.length - 1] = path.join(dir, 'invalid.json');
        assert.equal(run().status, 1); assert.equal(fs.existsSync(path.join(dir, 'invalid.json')), false);
    } finally { fs.rmSync(dir, { recursive: true, force: true }); }
});
