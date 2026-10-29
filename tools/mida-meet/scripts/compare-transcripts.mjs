// No configuration, credentials or network. Human reference must be independent of the engines.
import fs from 'node:fs';
import path from 'node:path';
import { wordErrors } from '../lib/transcript-quality.js';
try {
    const args = process.argv.slice(2);
    if (args.length !== 6 || args[0] !== '--reference' || args[2] !== '--meeting-dir' || args[4] !== '--output') throw Error();
    const read = file => { if (fs.statSync(file).size > 4 * 1024 * 1024) throw Error(); return fs.readFileSync(file, 'utf8'); };
    const reference = JSON.parse(read(args[1]));
    if (reference.provenance !== 'human-confirmed' || !Array.isArray(reference.phrases) || reference.phrases.some(p => typeof p !== 'string')) throw Error();
    const live = read(path.join(args[3], 'live.jsonl')).trim().split(/\r?\n/).filter(Boolean).map(line => JSON.parse(line)).filter(l => !l.mida);
    const final = JSON.parse(read(path.join(args[3], 'recall-final.json'))).filter(s => String(s.participant?.name || '').toLowerCase() !== 'mida');
    const azure = live.map(l => l.text).join(' '), recall = final.flatMap(s => s.words || []).map(w => w.text).join(' ');
    const text = reference.phrases.join(' ');
    const report = { schema: 'mida-stt-baseline-v1', reference, normalization: 'NFKC; case and punctuation ignored; accents significant',
        caveat: 'Historical engines used different contexts and streaming modes. This is a baseline, not a controlled model A/B.',
        azure: { text: azure, ...wordErrors(text, azure) }, recall: { text: recall, ...wordErrors(text, recall) },
        azureByPhrase: live.length === reference.phrases.length ? reference.phrases.map((p, i) => ({ reference: p, hypothesis: live[i].text, ...wordErrors(p, live[i].text) })) : null,
        newSttCalls: 0 };
    fs.writeFileSync(args[5], JSON.stringify(report, null, 2), { flag: 'wx' });
    console.log(JSON.stringify({ azure: { wer: report.azure.wer, errors: report.azure.errors }, recall: { wer: report.recall.wer, errors: report.recall.errors }, referenceWords: report.azure.referenceWords, newSttCalls: 0 }));
} catch { console.error('TRANSCRIPT_COMPARISON_FAILED: use a confirmed reference, existing meeting directory and new output file.'); process.exitCode = 1; }
