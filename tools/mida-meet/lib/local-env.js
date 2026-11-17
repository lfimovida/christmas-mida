// Explicit local tooling only. Production and offline tests never load Laravel's .env.
import fs from 'node:fs';
import { parseEnv } from 'node:util';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

export const localRoot = fileURLToPath(new URL('../../../', import.meta.url));
export const localEnvPath = fileURLToPath(new URL('../../../.env', import.meta.url));
export const EU_RECALL_BASE = 'https://eu-central-1.recall.ai/api/v1';

export function localRecallConfig(path = localEnvPath) {
    let source, values;
    try { source = fs.readFileSync(path, 'utf8'); values = parseEnv(source); }
    catch (error) { return { keyStatus: error.code === 'ENOENT' ? 'MISSING' : 'INVALID_CONFIGURATION', baseStatus: 'INVALID_CONFIGURATION' }; }
    const duplicate = name => (source.match(new RegExp(`^\\s*(?:export\\s+)?${name}\\s*=`, 'gm')) || []).length > 1;
    const key = values.RECALL_API_KEY;
    const keyStatus = !key ? 'MISSING' : duplicate('RECALL_API_KEY') || /\s|\$\{|[\x00-\x1f\x7f]/.test(key)
        ? 'INVALID_CONFIGURATION' : 'CONFIGURED';
    let baseStatus = 'INVALID_CONFIGURATION';
    try {
        const url = new URL(values.RECALL_BASE || EU_RECALL_BASE);
        if (!duplicate('RECALL_BASE') && url.origin === 'https://eu-central-1.recall.ai' && !url.username && !url.password
            && !url.search && !url.hash && ['/', '/api/v1', '/api/v1/'].includes(url.pathname)) baseStatus = 'CONFIGURED';
    } catch { /* Never print a parser error containing a credential-bearing URL. */ }
    return { keyStatus, baseStatus, key: keyStatus === 'CONFIGURED' ? key : undefined,
        base: baseStatus === 'CONFIGURED' ? EU_RECALL_BASE : undefined };
}

// Explicit local launchers only; production startup remains process-environment only.
export const LOCAL_WORKER_NAMES = [
    'MIDA_MEET_WORKER_TOKEN', 'WEBHOOK_SECRET', 'MIDA_AZURE_ENDPOINT', 'MIDA_AZURE_API_KEY',
    'MIDA_AZURE_DEPLOYMENT', 'MIDA_AZURE_API_VERSION', 'MIDA_AZURE_EMBEDDING_DEPLOYMENT',
    'MIDA_SPEECH_KEY', 'MIDA_SPEECH_REGION', 'MIDA_SPEECH_VOICE', 'MIDA_STT_LANGUAGE',
    'PUBLIC_URL', 'MIDA_MEET_CALLBACK_ORIGINS', 'MIDA_MEET_MEDIA_HOSTS',
];
const localDefaults = { MIDA_AZURE_API_VERSION: '2024-10-21', MIDA_SPEECH_VOICE: 'pt-PT-RaquelNeural', MIDA_STT_LANGUAGE: 'pt-PT' };
const invalidText = value => /\$\{|[\x00-\x20\x7f]|[<>]/.test(value) || /^(?:replace[-_]?me|your[-_]|changeme)/i.test(value);
function httpsOrigin(value) {
    try {
        const u = new URL(value);
        return u.protocol === 'https:' && !u.username && !u.password && !u.search && !u.hash
            && ['', '/'].includes(u.pathname) && !u.port && /^[a-z0-9][a-z0-9.-]+\.[a-z]{2,}$/i.test(u.hostname)
            && !/(?:^|\.)(?:localhost|invalid|example|test)$|^example\.(?:com|org|net)$|^mida-meet\.outsmartis\.dev$/i.test(u.hostname);
    } catch { return false; }
}

export function localWorkerConfig(path = localEnvPath, inherited = process.env) {
    const recall = localRecallConfig(path);
    let source = '', file = {}, fileStatus;
    try { source = fs.readFileSync(path, 'utf8'); file = parseEnv(source); }
    catch (error) { fileStatus = error.code === 'ENOENT' ? 'MISSING' : 'INVALID_CONFIGURATION'; }
    const duplicate = name => (source.match(new RegExp(`^\\s*(?:export\\s+)?${name}\\s*=`, 'gm')) || []).length > 1;
    const report = { RECALL_API_KEY: recall.keyStatus, RECALL_BASE: recall.baseStatus }, values = {};
    for (const name of [...LOCAL_WORKER_NAMES, 'MIDA_MEET_CALLBACK_ORIGIN']) {
        // Explicit file values, including blank/invalid ones, never fall back to another environment's value.
        const value = Object.hasOwn(file, name) ? file[name] : inherited[name] ?? localDefaults[name];
        report[name] = fileStatus === 'INVALID_CONFIGURATION' || duplicate(name) ? 'INVALID_CONFIGURATION'
            : !value ? 'MISSING' : invalidText(value) ? 'INVALID_CONFIGURATION' : 'CONFIGURED';
        if (report[name] === 'CONFIGURED') values[name] = value;
    }
    const check = (name, validate) => {
        if (report[name] === 'CONFIGURED' && !validate(values[name])) report[name] = 'INVALID_CONFIGURATION';
    };
    for (const name of ['MIDA_AZURE_ENDPOINT', 'PUBLIC_URL', 'MIDA_MEET_CALLBACK_ORIGIN']) check(name, httpsOrigin);
    for (const name of ['MIDA_AZURE_DEPLOYMENT', 'MIDA_AZURE_EMBEDDING_DEPLOYMENT']) check(name, v => /^[a-z0-9][a-z0-9_.-]{0,127}$/i.test(v));
    check('MIDA_AZURE_API_VERSION', v => /^20\d\d-\d\d-\d\d(?:-preview)?$/.test(v));
    check('MIDA_SPEECH_REGION', v => /^[a-z][a-z0-9]{1,39}$/.test(v));
    check('MIDA_SPEECH_VOICE', v => /^pt-PT-[A-Za-z]+Neural$/.test(v));
    check('MIDA_STT_LANGUAGE', v => v === 'pt-PT');
    check('MIDA_MEET_WORKER_TOKEN', v => v.length >= 32);
    check('WEBHOOK_SECRET', v => /^whsec_[A-Za-z0-9+/]+={0,2}$/.test(v) && Buffer.from(v.slice(6), 'base64').length >= 16);
    check('MIDA_MEET_CALLBACK_ORIGINS', v => httpsOrigin(v) && v.replace(/\/$/, '') === values.PUBLIC_URL?.replace(/\/$/, ''));
    check('MIDA_MEET_CALLBACK_ORIGIN', v => v.replace(/\/$/, '') === values.PUBLIC_URL?.replace(/\/$/, ''));
    check('MIDA_MEET_MEDIA_HOSTS', v => v.split(',').every(host => /^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\.[a-z]{2,}$/i.test(host)
        && !/(?:^|\.)(?:localhost|invalid|example|test)$/.test(host)));
    const config = { report };
    // Credentials do not appear in accidental JSON serialization of this result.
    Object.defineProperty(config, 'values', { value: { ...values, RECALL_API_KEY: recall.key, RECALL_BASE: recall.base } });
    return config;
}

export function applyLocalPilotEnvironment(config, env = process.env, { pendingMedia = false } = {}) {
    if (Object.entries(config.report).some(([name,status]) => status !== 'CONFIGURED'
        && !(pendingMedia === true && name === 'MIDA_MEET_MEDIA_HOSTS' && status === 'MISSING'))) throw Error('INVALID_CONFIGURATION');
    for (const name of LOCAL_WORKER_NAMES) env[name] = config.values[name] ?? '';
    applyLocalWorkerEnvironment({ keyStatus: config.report.RECALL_API_KEY, baseStatus: config.report.RECALL_BASE,
        key: config.values.RECALL_API_KEY, base: config.values.RECALL_BASE }, env);
}

export function localPlatformConfig(envPath = localEnvPath, inherited = process.env) {
    let file, source;
    try { source = fs.readFileSync(envPath, 'utf8'); file = parseEnv(source); }
    catch { return { report: { LARAVEL_ENV: 'INVALID_CONFIGURATION' } }; }
    const worker = localWorkerConfig(envPath, inherited), report = {}, values = {};
    // Laravel keeps its own .env. Set only the verified application/DB values
    // in the child to prevent a stale inherited environment overriding this worktree.
    for (const name of ['APP_ENV', 'APP_KEY', 'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD']) {
        const override = `MIDA_PILOT_${name}`;
        const value = Object.hasOwn(inherited, override) ? inherited[override] : file[name];
        const duplicates = (source.match(new RegExp(`^\\s*(?:export\\s+)?${name}\\s*=`, 'gm')) || []).length > 1;
        report[name] = duplicates || (value && /\$\{|[\x00-\x1f\x7f]/.test(value)) ? 'INVALID_CONFIGURATION' : value ? 'CONFIGURED' : 'MISSING';
        if (value) values[name] = value;
    }
    const check = (name, valid) => { if (report[name] === 'CONFIGURED' && !valid) report[name] = 'INVALID_CONFIGURATION'; };
    check('APP_ENV', values.APP_ENV === 'local');
    check('APP_KEY', /^base64:[a-z0-9+/]+={0,2}$/i.test(values.APP_KEY || '') && Buffer.from(values.APP_KEY.slice(7), 'base64').length === 32);
    // This launcher is exclusively for the isolated 3310 pilot. A database-name
    // override alone must never authorize writing through the DEV connection.
    for (const [name, expected] of Object.entries({ DB_CONNECTION: 'mysql', DB_HOST: '127.0.0.1',
        DB_PORT: '3310', DB_DATABASE: 'mida_meet_pilot_local', DB_USERNAME: 'mida_meet_pilot' })) check(name, values[name] === expected);
    check('DB_PASSWORD', (values.DB_PASSWORD || '').length >= 32);
    for (const name of ['MIDA_MEET_WORKER_TOKEN', 'MIDA_MEET_CALLBACK_ORIGIN']) {
        report[name] = worker.report[name];
        values[name] = worker.values[name];
    }
    report.LARAVEL_CONFIG_CACHE = ['bootstrap/cache/config.php', '.local-validation/pilot-platform/cache/config.php']
        .some(file => fs.existsSync(path.join(localRoot, file))) ? 'INVALID_CONFIGURATION' : 'CONFIGURED';
    Object.assign(values, { APP_URL: 'http://127.0.0.1:8440', MIDA_MEET_WORKER_URL: 'http://127.0.0.1:8442',
        DB_URL: '', DATABASE_URL: '', DB_SOCKET: '', MYSQL_ATTR_SSL_CA: '', FILESYSTEM_DISK: 'local',
        APP_BASE_PATH: localRoot, APP_PUBLIC_PATH: path.join(localRoot, 'public'),
        APP_DEBUG: 'false', MAIL_MAILER: 'array', QUEUE_CONNECTION: 'sync', MIDA_MEET_INVITES: '0', MIDA_ENABLED: 'false',
        LOG_CHANNEL: 'single', LOG_STACK: 'single',
        SENTRY_DSN: '', SENTRY_LARAVEL_DSN: '', TELESCOPE_ENABLED: 'false', PULSE_ENABLED: 'false',
        SESSION_DRIVER: 'file', SESSION_COOKIE: 'lf_mida_pilot_local_session', SESSION_DOMAIN: '127.0.0.1', SESSION_SECURE_COOKIE: 'false',
        CACHE_STORE: 'file', CACHE_PREFIX: 'lf_mida_pilot_local_', LARAVEL_STORAGE_PATH: path.join(localRoot, '.local-validation/pilot-platform/storage') });
    // Laravel resolves these against basePath. A Windows drive prefix is not
    // recognized as absolute by normalizeCachePath, so use relative paths.
    for (const cache of ['CONFIG', 'ROUTES', 'EVENTS', 'SERVICES', 'PACKAGES']) values[`APP_${cache}_CACHE`] = `.local-validation/pilot-platform/cache/${cache.toLowerCase()}.php`;
    const config = { report };
    Object.defineProperty(config, 'values', { value: values });
    return config;
}

export function applyLocalWorkerEnvironment(config, env = process.env) {
    if (config.keyStatus !== 'CONFIGURED' || config.baseStatus !== 'CONFIGURED') throw Error('INVALID_CONFIGURATION');
    // Only these two values come from Laravel's file. Never import mailbox, DB,
    // NODE_OPTIONS or unrelated Laravel secrets; never fall back to an inherited key.
    Object.assign(env, { RECALL_API_KEY: config.key, RECALL_BASE: config.base,
        MIDA_MEET_INVITES: '0', MIDA_MEET_LEGACY_ADMIN: '0', MIDA_MEET_ALLOW_UNSIGNED_RECALL: '0',
        MIDA_MEET_ALLOW_HTTP: '0', MIDA_MEET_MAX_MEETINGS: '1', MIDA_MEET_LISTEN_HOST: '127.0.0.1', PORT: '8442',
        DATA_DIR: path.join(localRoot, '.local-validation', 'pilot-worker'),
        ASSETS_DIR: path.join(localRoot, '.local-validation', 'pilot-assets') });
}

export async function verifyRecallReadAccess(config, fetchImpl = fetch) {
    const endpoint = `${EU_RECALL_BASE}/bot/`;
    const result = { endpoint, method: 'GET', http_status: null, duration_ms: 0, result: 'INVALID_CONFIGURATION' };
    if (config.keyStatus !== 'CONFIGURED' || config.baseStatus !== 'CONFIGURED'
        || process.env.NODE_TLS_REJECT_UNAUTHORIZED === '0') return result;
    const started = performance.now();
    try {
        // Documented metadata filter avoids fetching the workspace's existing meetings.
        // Do not parse, persist, print or follow links from the response body.
        const url = new URL(endpoint);
        url.searchParams.set('metadata__mida_local_access_probe', crypto.randomUUID());
        const response = await fetchImpl(url, { method: 'GET', redirect: 'manual',
            headers: { authorization: `Token ${config.key}`, accept: 'application/json' }, signal: AbortSignal.timeout(15000) });
        result.http_status = response.status;
        await response.body?.cancel().catch(() => {});
        if (response.status === 200) result.result = 'CONFIGURED';
    } catch { /* Network/provider errors can contain headers/URLs; expose no raw error. */ }
    result.duration_ms = Math.round(performance.now() - started);
    return result;
}
