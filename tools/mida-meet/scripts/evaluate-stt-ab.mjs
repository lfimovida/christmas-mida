// Evaluate only after transcription; the human reference is never used as STT context.
import fs from 'node:fs';
import path from 'node:path';
import { wordErrors } from '../lib/transcript-quality.js';
try {
    const args = process.argv.slice(2);
    if (args.length !== 8 || args[0] !== '--reference' || args[2] !== '--plan' || args[4] !== '--results-dir' || args[6] !== '--output') throw Error();
    const read = file => { if (fs.statSync(file).size > 4 * 1024 * 1024) throw Error(); return JSON.parse(fs.readFileSync(file, 'utf8')); };
    const reference = read(args[1]), plan = read(args[3]), receipt = read(path.join(args[5], 'execution.json'));
    if (reference.provenance !== 'human-confirmed' || !Array.isArray(reference.phrases) || reference.phrases.some(p => typeof p !== 'string') || plan.schema !== 'mida-audio-ab-v1' || receipt.state !== 'completed' || JSON.stringify(receipt.attempted) !== '["baseline","normalized"]') throw Error();
    const variants = {};
    for (const name of ['baseline', 'normalized']) {
        const result = read(path.join(args[5], `${name}.json`));
        if (JSON.stringify(result.profile) !== JSON.stringify(plan.profile) || result.inputSha256 !== plan.files.find(item => item.name === name)?.sha256 || typeof result.text !== 'string') throw Error();
        variants[name] = { text: result.text, ...wordErrors(reference.phrases.join(' '), result.text) };
    }
    if (!variants.baseline.referenceWords) throw Error();
    const delta = variants.normalized.wer - variants.baseline.wer;
    const report = { schema: 'mida-audio-ab-evaluation-v1', changedFactor: 'constant gain only', reference,
        variants, deltaWer: delta, werWinner: delta < 0 ? 'normalized' : 'baseline',
        promoted: false, decision: 'Requires listening and semantic review; a WER win alone cannot approve a candidate.',
        semanticChecklist: Array.isArray(reference.semanticChecks) ? reference.semanticChecks : ['Verify names, owners, actions, deadlines, negation and speech at end of file against human reference.'], newProviderCalls: 0 };
    fs.writeFileSync(args[7], JSON.stringify(report, null, 2), { flag: 'wx' });
    console.log(JSON.stringify({ deltaWer: delta, werWinner: report.werWinner, promoted: false, providerCalls: 0 }));
} catch { console.error('AB_EVALUATION_REFUSED: independent reference, matching plan and completed results are required; existing outputs are preserved.'); process.exitCode = 1; }
