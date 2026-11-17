// Default is offline plan creation. Paid execution requires separate explicit user authorization.
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { makeAudioPlan, validateAudioPlan } from '../lib/stt-ab.js';
import { configureRecognition, addRecognitionPhrases } from '../lib/speech-profile.js';

async function transcribe(sdk, bytes, credentials) {
    return new Promise((resolve, reject) => {
        let rec, audio, timer, settled = false;
        const lines = [];
        const finish = error => {
            if (settled) return; settled = true; clearTimeout(timer);
            try { rec?.close(); audio?.close(); } catch { /* completion cleanup */ }
            if (error) reject(Error('STT_FILE_FAILED_NO_AUTOMATIC_RETRY')); else resolve(lines);
        };
        try {
            audio = sdk.AudioConfig.fromWavFileInput(bytes);
            const cfg = configureRecognition(sdk, credentials);
            // SDK 1.51.0 otherwise retries connections four times internally.
            // Same transport limit for A and B; never replay audio after a failure.
            cfg.setProperty('SPEECH-Error-MaxRetryCount', '0');
            rec = new sdk.SpeechRecognizer(cfg, audio);
            addRecognitionPhrases(sdk, rec);
            rec.recognized = (_s, event) => {
                if (!settled && event.result.reason === sdk.ResultReason.RecognizedSpeech && event.result.text) lines.push({ text: event.result.text, offsetSec: event.result.offset / 1e7, durationSec: event.result.duration / 1e7 });
            };
            rec.canceled = (_s, event) => { if (event.reason === sdk.CancellationReason.Error) finish(true); };
            rec.sessionStopped = () => finish(false);
            timer = setTimeout(() => finish(true), 180000);
            rec.startContinuousRecognitionAsync(() => {}, () => finish(true));
        } catch { finish(true); }
    });
}

try {
    const args = process.argv.slice(2);
    if (args.length === 4 && args[0] === '--prepare' && args[2] === '--output') {
        const plan = makeAudioPlan(args[1]);
        fs.writeFileSync(args[3], JSON.stringify(plan, null, 2), { flag: 'wx' });
        console.log(JSON.stringify({ mode: plan.mode, calls: 0, estimatedUsdIfAuthorized: plan.estimatedUsd, profile: plan.profile }));
    } else {
        if (args.length !== 7 || args[0] !== '--run' || args[2] !== '--output-dir' || args[4] !== '--max-estimated-usd' || args[6] !== '--authorize-paid-azure-stt') throw Error();
        const plan = validateAudioPlan(JSON.parse(fs.readFileSync(args[1], 'utf8')), Number(args[5]));
        const out = path.resolve(args[3]);
        if (fs.existsSync(out)) throw Error();
        // Load only after authorization/plan preflight. Never use Recall, chat, DB or mailbox credentials.
        const { localWorkerConfig } = await import('../lib/local-env.js');
        const local = localWorkerConfig();
        if (local.report.MIDA_SPEECH_KEY !== 'CONFIGURED' || local.report.MIDA_SPEECH_REGION !== 'CONFIGURED' || local.values.MIDA_SPEECH_REGION !== plan.region) throw Error();
        const sdk = (await import('microsoft-cognitiveservices-speech-sdk')).default;
        fs.mkdirSync(out); // Atomic exclusive directory claim; concurrent runs cannot share receipts.
        const receipt = { startedAt: new Date().toISOString(), state: 'running', attempted: [], retries: 0, sdkMaxRetryCount: 0,
            maxAuthorizedUsd: Number(args[5]), estimatedUsd: plan.estimatedUsd,
            estimatedUsdRoundingEachFileUpToOneSecond: plan.files.reduce((sum, item) => sum + Math.ceil(item.seconds) / 3600, 0),
            tariffBasis: plan.price, inputs: plan.files.map(({ name, seconds, sha256 }) => ({ name, seconds, sha256 })) };
        const save = () => fs.writeFileSync(path.join(out, 'execution.json'), JSON.stringify(receipt, null, 2));
        save();
        try {
            for (const item of plan.files) {
                // Recheck both inputs before every charge; a failed call stops the entire experiment.
                validateAudioPlan(plan, Number(args[5]));
                const bytes = fs.readFileSync(item.file);
                if (crypto.createHash('sha256').update(bytes).digest('hex') !== item.sha256) throw Error();
                receipt.attempted.push(item.name); save();
                const lines = await transcribe(sdk, bytes, { key: local.values.MIDA_SPEECH_KEY, region: plan.region, language: plan.profile.locale });
                fs.writeFileSync(path.join(out, `${item.name}.json`), JSON.stringify({ inputSha256: item.sha256, profile: plan.profile, lines, text: lines.map(l => l.text).join(' ') }, null, 2), { flag: 'wx' });
            }
            receipt.state = 'completed'; receipt.endedAt = new Date().toISOString(); save();
        } catch { receipt.state = 'failed-no-retry'; save(); throw Error(); }
        console.log(JSON.stringify({ state: receipt.state, attemptedCalls: receipt.attempted.length, estimatedUsd: receipt.estimatedUsd }));
    }
} catch { console.error('AB_REFUSED_OR_FAILED: offline --prepare DIR --output FILE; paid --run PLAN --output-dir NEW_DIR --max-estimated-usd LIMIT --authorize-paid-azure-stt requires explicit user approval. No automatic retries.'); process.exitCode = 1; }
