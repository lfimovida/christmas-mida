// All configuration comes from the environment (README.md lists every variable). Nothing secret has a default.
const env = (k, d = '') => process.env[k] ?? d;
const flag = (k) => env(k) === '1';
const num = (k, d) => {
    const v = Number(env(k, String(d)));
    return Number.isFinite(v) ? v : d;
};

export const config = {
    port: num('PORT', 3000),
    dataDir: env('DATA_DIR', './data'),
    assetsDir: env('ASSETS_DIR', './assets'),
    publicUrl: env('PUBLIC_URL', 'http://localhost:3000').replace(/\/$/, ''),
    // Bearer the platform sends on /api/*. Callbacks to the platform carry the per-meeting callback_token
    // the platform gave at creation (in phase 1 the platform sends this same shared token there).
    workerToken: env('MIDA_MEET_WORKER_TOKEN'),
    legacyAdmin: flag('MIDA_MEET_LEGACY_ADMIN'),
    invites: flag('MIDA_MEET_INVITES'),
    admin: { user: env('ADMIN_USER', 'andre'), password: env('ADMIN_PASSWORD') },
    webhookSecret: env('WEBHOOK_SECRET'),
    botName: env('BOT_NAME', 'Mida (LF)'),
    recall: {
        base: env('RECALL_BASE', 'https://eu-central-1.recall.ai/api/v1').replace(/\/$/, ''),
        key: env('RECALL_API_KEY'),
        capacityRetries: num('RECALL_CAPACITY_RETRIES', 10),
        capacityRetryMs: num('RECALL_CAPACITY_RETRY_MS', 30000),
    },
    azure: {
        endpoint: env('MIDA_AZURE_ENDPOINT').replace(/\/$/, ''),
        key: env('MIDA_AZURE_API_KEY'),
        deployment: env('MIDA_AZURE_DEPLOYMENT'),
        apiVersion: env('MIDA_AZURE_API_VERSION', '2024-10-21'),
        embeddingDeployment: env('MIDA_AZURE_EMBEDDING_DEPLOYMENT'),
    },
    speech: {
        key: env('MIDA_SPEECH_KEY'),
        region: env('MIDA_SPEECH_REGION', 'swedencentral'),
        voice: env('MIDA_SPEECH_VOICE', 'pt-PT-RaquelNeural'),
        sttLanguage: env('MIDA_STT_LANGUAGE', 'pt-PT'),
    },
    callbacks: {
        batchMs: num('MIDA_MEET_CALLBACK_BATCH_MS', 2000),
        maxBatch: num('MIDA_MEET_CALLBACK_MAX_BATCH', 50),
        retryBaseMs: num('MIDA_MEET_CALLBACK_RETRY_MS', 1000),
        retryMaxMs: num('MIDA_MEET_CALLBACK_RETRY_MAX_MS', 5 * 60 * 1000),
        timeoutMs: num('MIDA_MEET_CALLBACK_TIMEOUT_MS', 15000),
    },
    pollMs: num('MIDA_MEET_POLL_MS', 20000), // 0 = no automatic Recall polling (tests drive it by hand)
    // After Recall says "done", wait this long for its pt transcript before writing the minutes from live STT.
    transcriptWaitMs: num('MIDA_MEET_TRANSCRIPT_WAIT_MS', 20 * 60 * 1000),
    greeting: 'Olá, sou a Mida, assistente virtual da LF. Esta reunião está a ser gravada e transcrita para a ata.',
    proactive: { minConfidence: 0.85, cooldownMs: 3 * 60 * 1000, everyNFinals: 4 },
    followUpWindowMs: 8000,
};

export function assertConfig(c = config) {
    const missing = [];
    if (!c.workerToken) missing.push('MIDA_MEET_WORKER_TOKEN');
    if (c.legacyAdmin && !c.admin.password) missing.push('ADMIN_PASSWORD (MIDA_MEET_LEGACY_ADMIN=1)');
    if (!c.webhookSecret) missing.push('WEBHOOK_SECRET');
    if (!c.recall.key) missing.push('RECALL_API_KEY');
    if (!c.azure.endpoint || !c.azure.key || !c.azure.deployment) missing.push('MIDA_AZURE_*');
    if (!c.speech.key) missing.push('MIDA_SPEECH_KEY');
    if (missing.length) throw new Error('Missing env: ' + missing.join(', '));
}
