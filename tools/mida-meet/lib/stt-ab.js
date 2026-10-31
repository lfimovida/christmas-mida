import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { SPEECH_PROFILE } from './speech-profile.js';

export const fileHash = file => crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');
export function wavInfo(file) {
    if (fs.statSync(file).size > 4 * 1024 * 1024) throw Error('AUDIO_LIMIT');
    const b = fs.readFileSync(file);
    if (b.length < 44 || b.toString('ascii', 0, 4) !== 'RIFF' || b.toString('ascii', 8, 12) !== 'WAVE' || b.readUInt32LE(4) + 8 !== b.length) throw Error('INVALID_WAV');
    let fmt, bytes;
    for (let offset = 12; offset + 8 <= b.length;) {
        const size = b.readUInt32LE(offset + 4), kind = b.toString('ascii', offset, offset + 4), from = offset + 8;
        if (from + size > b.length) throw Error('INVALID_WAV_CHUNK');
        if (kind === 'fmt ' && size >= 16 && !fmt) fmt = { format: b.readUInt16LE(from), channels: b.readUInt16LE(from + 2), rate: b.readUInt32LE(from + 4), bits: b.readUInt16LE(from + 14) };
        if (kind === 'data') { if (bytes !== undefined) throw Error('DUPLICATE_WAV_DATA'); bytes = size; }
        offset = from + size + (size % 2);
    }
    if (fmt?.format !== 1 || fmt?.channels !== 1 || fmt?.rate !== 16000 || fmt?.bits !== 16 || !bytes || bytes % 2 || bytes / 32000 > 120) throw Error('WAV_PROFILE_OR_DURATION');
    return { seconds: bytes / 32000, sha256: fileHash(file) };
}

export function makeAudioPlan(directory) {
    const root = path.resolve(directory), metrics = JSON.parse(fs.readFileSync(path.join(root, 'metrics.json'), 'utf8'));
    if (!metrics.originalPreserved) throw Error('ORIGINAL_INTEGRITY_REQUIRED');
    const files = ['baseline', 'normalized'].map(name => {
        const file = path.join(root, `${name}.wav`), info = wavInfo(file);
        if (info.sha256 !== metrics.variants?.[name]?.sha256) throw Error('METRICS_HASH_MISMATCH');
        return { name, file, ...info };
    });
    if (files[0].seconds !== files[1].seconds) throw Error('DURATION_CHANGED');
    return { schema: 'mida-audio-ab-v1', mode: 'PLAN_ONLY', changedFactor: 'constant gain only',
        profile: SPEECH_PROFILE, region: 'swedencentral', files, maxCalls: 2, retries: 0,
        price: { currency: 'USD', publicRetailPerHour: 1, retrieved: '2026-10-21',
            meter: 'Azure Speech / S1 / S1 Speech To Text / swedencentral',
            source: 'https://prices.azure.com/api/retail/prices', contractPriceVerified: false },
        estimatedUsd: files.reduce((sum, item) => sum + item.seconds / 3600, 0),
        limits: 'Two files <=120 s each; estimate is not a provider billing cap. No bots, LLM, database, tunnel or automatic retries.',
        criteria: { primary: 'WER against independent human-confirmed reference',
            promotion: 'Lower WER, no added semantic errors in names/owners/actions/dates/negation, and listening approval; ties keep original',
            criticalPhrases: ['names', 'task owner', 'negation', 'decisions', 'deadline', 'speech at end of file'] },
        subsequentExperiments: [
            'STT model A/B: same baseline.wav, identical domain hints, existing Azure vs alternative; do not compare changed audio and model together.',
            'Minutes A/B: fixed reviewed transcript and fixed GPT-4o deployment, legacy vs evidence prompt; zero unsupported decisions/owners/deadlines.',
            'Denoise: separate baseline vs denoise-experimental.wav experiment only after listening; do not combine with gain or model changes.',
        ],
        providerManagedVersion: 'Server model revision is not exposed/pinned; record run time and run both files consecutively.',
        paidCallsExecuted: 0 };
}

export function validateAudioPlan(plan, maxEstimatedUsd) {
    if (plan?.schema !== 'mida-audio-ab-v1' || plan.maxCalls !== 2 || plan.retries !== 0 || plan.region !== 'swedencentral'
        || JSON.stringify(plan.profile) !== JSON.stringify(SPEECH_PROFILE) || plan.files?.length !== 2
        || plan.files[0].name !== 'baseline' || plan.files[1].name !== 'normalized') throw Error('INVALID_PLAN');
    const info = plan.files.map(item => wavInfo(item.file));
    if (info.some((v, i) => v.sha256 !== plan.files[i].sha256 || v.seconds !== plan.files[i].seconds)
        || info[0].seconds !== info[1].seconds || plan.estimatedUsd !== info.reduce((sum, item) => sum + item.seconds / 3600, 0)
        || !Number.isFinite(maxEstimatedUsd) || maxEstimatedUsd <= 0 || maxEstimatedUsd > .10 || plan.estimatedUsd > maxEstimatedUsd) throw Error('PLAN_HASH_OR_ESTIMATE_LIMIT');
    return plan;
}
