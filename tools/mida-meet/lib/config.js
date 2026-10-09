// All configuration comes from the environment (/opt/mida-meet/.env on development-central).
const env = (k, d = '') => process.env[k] ?? d;

export const config = {
    port: Number(env('PORT', '3000')),
    dataDir: env('DATA_DIR', './data'),
    assetsDir: env('ASSETS_DIR', './assets'),
    publicUrl: env('PUBLIC_URL', 'http://localhost:3000').replace(/\/$/, ''),
    admin: { user: env('ADMIN_USER', 'andre'), password: env('ADMIN_PASSWORD') },
    webhookSecret: env('WEBHOOK_SECRET'),
    botName: env('BOT_NAME', 'Mida (LF)'),
    recall: { base: env('RECALL_BASE', 'https://eu-central-1.recall.ai/api/v1').replace(/\/$/, ''), key: env('RECALL_API_KEY') },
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
    greeting: 'Olá, sou a Mida, assistente virtual da LF. Esta reunião está a ser gravada e transcrita para a ata.',
    proactive: { minConfidence: 0.85, cooldownMs: 3 * 60 * 1000, everyNFinals: 4 },
    followUpWindowMs: 8000,
};

export function assertConfig() {
    const missing = [];
    if (!config.admin.password) missing.push('ADMIN_PASSWORD');
    if (!config.webhookSecret) missing.push('WEBHOOK_SECRET');
    if (!config.recall.key) missing.push('RECALL_API_KEY');
    if (!config.azure.endpoint || !config.azure.key || !config.azure.deployment) missing.push('MIDA_AZURE_*');
    if (!config.speech.key) missing.push('MIDA_SPEECH_KEY');
    if (missing.length) throw new Error('Missing env: ' + missing.join(', '));
}
