import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { localRecallConfig, applyLocalWorkerEnvironment, localWorkerConfig, applyLocalPilotEnvironment, localPlatformConfig, verifyRecallReadAccess, EU_RECALL_BASE } from '../lib/local-env.js';
import * as h from '../test-support/harness.mjs';

function fixture(source, fn) {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mida-env-test-'));
    try {
        const file = path.join(dir, '.env');
        if (source !== null) fs.writeFileSync(file, source);
        return fn(file);
    } finally { fs.rmSync(dir, { recursive: true }); }
}
const synthetic = 'synthetic-local-key-only';
const valid = { keyStatus: 'CONFIGURED', baseStatus: 'CONFIGURED', key: synthetic, base: EU_RECALL_BASE };

test('local file missing is reported without an inherited key fallback', () => fixture(null, file => {
    assert.equal(localRecallConfig(file).keyStatus, 'MISSING');
}));

test('selective local loading normalizes EU API path, overrides inherited Recall and imports no Laravel secrets', () => fixture(
    `RECALL_API_KEY="${synthetic}" # test\nRECALL_BASE=https://eu-central-1.recall.ai\nDB_PASSWORD=do-not-import\nIMAP_PASSWORD=do-not-import\nNODE_OPTIONS=do-not-import\n`, file => {
        const config = localRecallConfig(file);
        assert.equal(config.keyStatus, 'CONFIGURED'); assert.equal(config.base, EU_RECALL_BASE);
        const env = { RECALL_API_KEY: 'unrelated-inherited-key', MIDA_MEET_INVITES: '1', APP_URL: 'unchanged' };
        applyLocalWorkerEnvironment(config, env);
        assert.equal(env.RECALL_API_KEY, synthetic); assert.equal(env.MIDA_MEET_INVITES, '0');
        assert.equal(env.MIDA_MEET_LEGACY_ADMIN, '0'); assert.equal(env.MIDA_MEET_ALLOW_UNSIGNED_RECALL, '0');
        assert.equal(env.MIDA_MEET_LISTEN_HOST, '127.0.0.1'); assert.equal(env.MIDA_MEET_MAX_MEETINGS, '1');
        assert.match(env.DATA_DIR, /[\\/]\.local-validation[\\/]pilot-worker$/);
        assert.equal(env.APP_URL, 'unchanged');
        for (const key of ['DB_PASSWORD', 'IMAP_PASSWORD', 'NODE_OPTIONS']) assert.equal(env[key], undefined);
    }));

test('duplicate and interpolated keys fail closed without including file content in errors', () => {
    for (const source of [`RECALL_API_KEY=${synthetic}\nRECALL_API_KEY=another`, 'RECALL_API_KEY="${FROM_ELSEWHERE}"', 'RECALL_API_KEY="a\nb"']) {
        fixture(source, file => {
            const config = localRecallConfig(file);
            assert.equal(config.keyStatus, 'INVALID_CONFIGURATION');
            assert.throws(() => applyLocalWorkerEnvironment(config, {}), /^Error: INVALID_CONFIGURATION$/);
        });
    }
});

test('non-EU, credential-bearing, redirected-path and query-bearing base URLs are rejected', () => {
    for (const base of ['https://us-east-1.recall.ai/api/v1', 'https://eu-central-1.recall.ai.attacker.invalid',
        'https://user:password@eu-central-1.recall.ai', 'http://eu-central-1.recall.ai',
        'https://eu-central-1.recall.ai/wrong', 'https://eu-central-1.recall.ai/?token=secret']) {
        fixture(`RECALL_API_KEY=${synthetic}\nRECALL_BASE=${base}`, file => assert.equal(localRecallConfig(file).baseStatus, 'INVALID_CONFIGURATION'));
    }
});

test('authenticated verification sends one GET only and cancels rather than reading the body', async () => {
    let calls = 0, cancelled = false;
    const result = await verifyRecallReadAccess(valid, async (url, options) => {
        calls++;
        assert.equal(url.origin + url.pathname, EU_RECALL_BASE + '/bot/');
        assert.ok(url.searchParams.has('metadata__mida_local_access_probe'));
        assert.equal(options.method, 'GET'); assert.equal(options.redirect, 'manual');
        assert.equal(options.headers.authorization, `Token ${synthetic}`);
        return { status: 200, body: { cancel: async () => { cancelled = true; } }, json() { assert.fail('body must not be read'); } };
    });
    assert.equal(calls, 1); assert.equal(cancelled, true); assert.equal(result.http_status, 200);
    assert.equal(result.result, 'CONFIGURED'); assert.ok(!JSON.stringify(result).includes(synthetic));
});

test('HTTP failures and redirects never trigger retries or disclose provider details', async () => {
    for (const status of [301, 401, 403, 429, 500]) {
        let calls = 0;
        const result = await verifyRecallReadAccess(valid, async () => { calls++; return new Response(synthetic, { status }); });
        assert.equal(calls, 1); assert.equal(result.result, 'INVALID_CONFIGURATION');
        assert.equal(result.http_status, status); assert.ok(!JSON.stringify(result).includes(synthetic));
    }
    const error = await verifyRecallReadAccess(valid, async () => { throw Error(`Authorization: ${synthetic}`); });
    assert.equal(error.http_status, null); assert.ok(!JSON.stringify(error).includes(synthetic));
});

test('missing/invalid local configuration cannot make a request', async () => {
    for (const keyStatus of ['MISSING', 'INVALID_CONFIGURATION']) {
        const result = await verifyRecallReadAccess({ ...valid, keyStatus }, () => assert.fail('request must remain blocked'));
        assert.equal(result.result, 'INVALID_CONFIGURATION'); assert.equal(result.http_status, null);
    }
});

test('local worker listener can bind only to loopback without changing the normal default', async () => {
    const worker = h.lib.app.createWorker({ deps: h.fakeDeps() });
    try {
        await worker.listen(0, '127.0.0.1');
        assert.equal(worker.server.address().address, '127.0.0.1');
    } finally { await worker.close(); }
});

const pilotValues = {
    RECALL_API_KEY: synthetic, RECALL_BASE: EU_RECALL_BASE,
    MIDA_MEET_WORKER_TOKEN: 'synthetic-internal-token-with-over-32-characters',
    WEBHOOK_SECRET: `whsec_${Buffer.from('synthetic-workspace-signature-key').toString('base64')}`,
    MIDA_AZURE_ENDPOINT: 'https://synthetic-resource.openai.azure.com', MIDA_AZURE_API_KEY: 'synthetic-azure-key',
    MIDA_AZURE_DEPLOYMENT: 'synthetic-chat', MIDA_AZURE_EMBEDDING_DEPLOYMENT: 'synthetic-embedding',
    MIDA_SPEECH_KEY: 'synthetic-speech-key', MIDA_SPEECH_REGION: 'westeurope',
    PUBLIC_URL: 'https://mida-pilot.synthetic-lf.pt', MIDA_MEET_CALLBACK_ORIGIN: 'https://mida-pilot.synthetic-lf.pt',
    MIDA_MEET_CALLBACK_ORIGINS: 'https://mida-pilot.synthetic-lf.pt', MIDA_MEET_MEDIA_HOSTS: 'media.synthetic-lf.pt',
};
const envSource = values => Object.entries(values).map(([k, v]) => `${k}=${v}`).join('\n');
const platformValues = { ...pilotValues, APP_ENV: 'local', APP_KEY: `base64:${Buffer.alloc(32, 's').toString('base64')}`,
    DB_CONNECTION: 'mysql', DB_HOST: '127.0.0.1', DB_PORT: '3310', DB_DATABASE: 'mida_meet_pilot_local',
    DB_USERNAME: 'mida_meet_pilot', DB_PASSWORD: 'synthetic-db-password-with-over-32-characters' };

test('explicit pending-media startup keeps an empty download allowlist and refuses every other missing/invalid setting',()=>{
    fixture(envSource({...pilotValues,MIDA_MEET_MEDIA_HOSTS:''}),file=>{
        const c=localWorkerConfig(file,{}),env={};assert.equal(c.report.MIDA_MEET_MEDIA_HOSTS,'MISSING');
        assert.throws(()=>applyLocalPilotEnvironment(c,{}));
        applyLocalPilotEnvironment(c,env,{pendingMedia:true});assert.equal(env.MIDA_MEET_MEDIA_HOSTS,'');
    });
    for(const patch of [{MIDA_MEET_MEDIA_HOSTS:'*.recall.ai'},{MIDA_MEET_MEDIA_HOSTS:'',WEBHOOK_SECRET:''}]){
        fixture(envSource({...pilotValues,...patch}),file=>assert.throws(()=>applyLocalPilotEnvironment(localWorkerConfig(file,{}),{},{pendingMedia:true})));
    }
});

test('Laravel launcher prepares private ports, shared token and isolated storage without bootstrapping or modifying credentials', () => fixture(envSource(platformValues), file => {
    const source = fs.readFileSync(file, 'utf8'), config = localPlatformConfig(file, {});
    assert.ok(Object.values(config.report).every(status => status === 'CONFIGURED'));
    assert.equal(config.values.MIDA_MEET_WORKER_TOKEN, pilotValues.MIDA_MEET_WORKER_TOKEN);
    assert.equal(config.values.MIDA_MEET_WORKER_URL, 'http://127.0.0.1:8442');
    assert.equal(config.values.APP_URL, 'http://127.0.0.1:8440');
    assert.equal(config.values.APP_KEY, platformValues.APP_KEY); assert.equal(config.values.DB_PASSWORD, platformValues.DB_PASSWORD);
    assert.match(config.values.LARAVEL_STORAGE_PATH, /pilot-platform[\\/]storage$/);
    assert.equal(config.values.QUEUE_CONNECTION, 'sync'); assert.equal(config.values.MAIL_MAILER, 'array');
    assert.equal(config.values.DB_URL, ''); assert.equal(config.values.DATABASE_URL, '');
    assert.equal(config.values.DB_SOCKET, ''); assert.equal(config.values.FILESYSTEM_DISK, 'local');
    assert.equal(config.values.APP_PACKAGES_CACHE, '.local-validation/pilot-platform/cache/packages.php');
    assert.ok(!JSON.stringify(config).includes(platformValues.DB_PASSWORD));
    assert.equal(fs.readFileSync(file, 'utf8'), source);
}));

test('Laravel real-pilot launcher rejects DEV/test databases, remote DB, stale production env and duplicate credentials', () => {
    for (const patch of [{ DB_DATABASE: 'lf_seguros' }, { DB_DATABASE: 'LF_SEGUROS' }, { DB_DATABASE: 'test_lf_seguros' },
        { DB_PORT: '3306' }, { DB_USERNAME: 'lf_seguros' }, { DB_USERNAME: 'root' }, { DB_HOST: 'localhost' },
        { DB_PASSWORD: '' }, { DB_HOST: 'remote.synthetic-lf.pt' }, { APP_ENV: 'production' }, { APP_KEY: 'invalid' }]) {
        fixture(envSource({ ...platformValues, ...patch }), file => {
            assert.ok(Object.values(localPlatformConfig(file, {}).report).some(status => status !== 'CONFIGURED'));
        });
    }
    fixture(envSource(platformValues) + '\nAPP_KEY=duplicate', file => {
        assert.equal(localPlatformConfig(file, {}).report.APP_KEY, 'INVALID_CONFIGURATION');
    });
    fixture(envSource({ ...platformValues, DB_PORT: '3306', DB_DATABASE: 'lf_seguros', DB_USERNAME: 'lf_seguros' }), file => {
        const inherited = { MIDA_PILOT_DB_DATABASE: 'mida_meet_pilot_local', DB_DATABASE: 'stale-inherited' };
        assert.equal(localPlatformConfig(file, inherited).report.DB_PORT, 'INVALID_CONFIGURATION');
        const config = localPlatformConfig(file, { ...inherited, MIDA_PILOT_DB_CONNECTION: 'mysql',
            MIDA_PILOT_DB_HOST: '127.0.0.1', MIDA_PILOT_DB_PORT: '3310', MIDA_PILOT_DB_USERNAME: 'mida_meet_pilot',
            MIDA_PILOT_DB_PASSWORD: platformValues.DB_PASSWORD });
        assert.equal(config.report.DB_DATABASE, 'CONFIGURED');
        assert.equal(config.values.DB_DATABASE, 'mida_meet_pilot_local');
        assert.ok(Object.values(config.report).every(status => status === 'CONFIGURED'));
        assert.equal(config.values.DB_PORT, '3310'); assert.equal(config.values.DB_USERNAME, 'mida_meet_pilot');
        assert.ok(fs.readFileSync(file, 'utf8').includes('DB_DATABASE=lf_seguros'));
        assert.equal(localPlatformConfig(file, { ...inherited, MIDA_PILOT_DB_PASSWORD: '' }).report.DB_PASSWORD, 'MISSING');
    });
});

test('pilot loads the exact Azure/Recall file values selectively, without modifying the file or exposing secrets', () => fixture(
    envSource({ ...pilotValues, DB_PASSWORD: 'not-imported', SMTP_PASSWORD: 'not-imported', NODE_OPTIONS: 'not-imported', MIDA_MEET_INVITES: '1' }), file => {
        const original = fs.readFileSync(file, 'utf8');
        const config = localWorkerConfig(file, {});
        assert.ok(Object.values(config.report).every(status => status === 'CONFIGURED'));
        assert.ok(!JSON.stringify(config).includes(pilotValues.MIDA_AZURE_API_KEY));
        const env = { MIDA_AZURE_API_KEY: 'other-environment-key', APP_URL: 'unchanged' };
        applyLocalPilotEnvironment(config, env);
        for (const name of ['RECALL_API_KEY', 'MIDA_AZURE_API_KEY', 'MIDA_SPEECH_KEY', 'MIDA_SPEECH_REGION', 'MIDA_AZURE_EMBEDDING_DEPLOYMENT']) assert.equal(env[name], pilotValues[name]);
        for (const name of ['DB_PASSWORD', 'SMTP_PASSWORD', 'NODE_OPTIONS']) assert.equal(env[name], undefined);
        assert.equal(env.MIDA_MEET_INVITES, '0'); assert.equal(env.MIDA_MEET_ALLOW_UNSIGNED_RECALL, '0');
        assert.equal(env.APP_URL, 'unchanged'); assert.equal(fs.readFileSync(file, 'utf8'), original);
    }));

test('missing, duplicate, blank, interpolated and conflicting pilot settings cannot fall back or partially load credentials', () => {
    const variants = [
        { MIDA_SPEECH_KEY: '' }, { MIDA_SPEECH_REGION: '${UNKNOWN}' }, { MIDA_AZURE_ENDPOINT: 'http://localhost' },
        { MIDA_AZURE_ENDPOINT: 'https://user:password@azure.synthetic-lf.pt' },
        { MIDA_AZURE_ENDPOINT: 'https://azure.synthetic-lf.pt/openai/deployments/x' },
        { MIDA_AZURE_DEPLOYMENT: 'chat/path' }, { MIDA_AZURE_EMBEDDING_DEPLOYMENT: '' },
        { PUBLIC_URL: 'https://mida-pilot.example.invalid' }, { MIDA_MEET_WORKER_TOKEN: 'short' },
        { WEBHOOK_SECRET: 'not-a-workspace-signing-key' }, { MIDA_MEET_CALLBACK_ORIGINS: 'https://foreign.synthetic-lf.pt' },
        { MIDA_MEET_MEDIA_HOSTS: '*.recall.ai' }, { MIDA_MEET_CALLBACK_ORIGIN: 'https://foreign.synthetic-lf.pt' },
    ];
    for (const patch of variants) fixture(envSource({ ...pilotValues, ...patch }), file => {
        const config = localWorkerConfig(file, pilotValues), env = { original: 'unchanged' };
        assert.ok(Object.values(config.report).some(status => status !== 'CONFIGURED'));
        assert.throws(() => applyLocalPilotEnvironment(config, env), /^Error: INVALID_CONFIGURATION$/);
        assert.deepEqual(env, { original: 'unchanged' });
    });
    fixture(envSource(pilotValues) + '\nMIDA_AZURE_API_KEY=duplicate', file => {
        assert.equal(localWorkerConfig(file, {}).report.MIDA_AZURE_API_KEY, 'INVALID_CONFIGURATION');
    });
});

test('a fresh process loads file settings before adapters, with simulated Azure HTTP and Speech SDK only', () => fixture(envSource(pilotValues), file => {
    const result = spawnSync(process.execPath, ['--import', './test-support/offline-guard.mjs', '--input-type=module', '-e', `
        import assert from 'node:assert/strict';
        import http from 'node:http';
        import {localWorkerConfig,applyLocalPilotEnvironment} from './lib/local-env.js';
        const local=localWorkerConfig(process.env.LF_SYNTHETIC_ENV_FILE,{});
        applyLocalPilotEnvironment(local);
        const {config,assertConfig}=await import('./lib/config.js'); assertConfig();
        assert.equal(config.azure.key,'synthetic-azure-key'); assert.equal(config.speech.key,'synthetic-speech-key');
        assert.equal(config.speech.region,'westeurope'); assert.equal(config.speech.sttLanguage,'pt-PT');
        assert.equal(config.recall.key,'synthetic-local-key-only'); assert.equal(config.recall.base,'https://eu-central-1.recall.ai/api/v1');
        assert.equal(config.azure.endpoint,'https://synthetic-resource.openai.azure.com');
        const seen=[],server=http.createServer((req,res)=>{
            assert.equal(req.headers['api-key'],'synthetic-azure-key'); seen.push(req.url); req.resume();
            res.writeHead(200,{'content-type':'application/json'}).end(JSON.stringify(req.url.includes('/embeddings?')?{data:[{embedding:[1,0]}]}:{choices:[{message:{content:'synthetic answer'}}]}));
        });
        await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
        // Only this fixture replaces the destination after verifying exact env propagation.
        config.azure.endpoint='http://127.0.0.1:'+server.address().port; config.allowHttp=true;
        const azure=await import('./lib/azure.js');
        try {assert.equal(await azure.chat([]),'synthetic answer'); assert.deepEqual(await azure.embed('fiction'),[1,0]);}
        finally {server.closeAllConnections();await new Promise(resolve=>server.close(resolve));}
        assert.ok(seen[0].includes('/deployments/synthetic-chat/chat/completions?'));
        assert.ok(seen[1].includes('/deployments/synthetic-embedding/embeddings?'));
        const sdk={SpeechConfig:{fromSubscription(key,region){assert.equal(key,'synthetic-speech-key');assert.equal(region,'westeurope');return {}}},
            SpeechSynthesisOutputFormat:{Audio24Khz48KBitRateMonoMp3:1},ResultReason:{SynthesizingAudioCompleted:1},
            SpeechSynthesizer:class {speakSsmlAsync(ssml,ok){assert.ok(ssml.includes('pt-PT-RaquelNeural'));ok({reason:1,audioData:Buffer.from('fixture')});}close(){}}};
        await azure.tts('fiction',{sdk}); console.log('CONFIGURED');
    `], { cwd: fileURLToPath(new URL('../', import.meta.url)), env: { ...process.env, LF_SYNTHETIC_ENV_FILE: file }, encoding: 'utf8', timeout: 15000, windowsHide: true });
    assert.equal(result.status, 0, result.stderr);
    assert.equal(result.stdout.trim(), 'CONFIGURED');
}));
