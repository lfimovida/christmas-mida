// All configuration comes from the environment (README.md lists every variable). Nothing secret has a default.
const env = (k, d = '') => process.env[k] ?? d;
const flag = (k) => env(k).trim() === '1';
const list = (k) => env(k).split(',').map((v) => v.trim().replace(/\/$/, '')).filter(Boolean);
// A blank variable (Coolify keeps empty ones) means "unset": Number('') would be 0 and turn polling off,
// remove retry delays or pick a random port. Non-numeric or negative values also fall back to the default.
export const num = (k, d) => {
    const raw = String(process.env[k] ?? '').trim();
    if (raw === '') return d;
    const v = Number(raw);
    return Number.isFinite(v) && v >= 0 ? v : d;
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
    allowUnsignedRecall: flag('MIDA_MEET_ALLOW_UNSIGNED_RECALL'),
    botName: env('BOT_NAME', 'Mida (LF)'),
    // Start capture by itself once in the call (the platform still decides); '0' restores the button-only flow.
    autoCapture: env('MIDA_MEET_AUTO_CAPTURE', '1').trim() !== '0',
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
        chatTimeoutMs: num('MIDA_AZURE_CHAT_TIMEOUT_MS', 30000) || 30000,
    },
    // LF-101133: second provider for answers and minutes when Azure fails (any OpenAI-compatible
    // host, e.g. Mistral). Empty base URL, key or model = off, the behaviour before this card.
    chatFallback: {
        provider: env('MIDA_CHAT_FALLBACK_PROVIDER', 'mistral').trim() || 'mistral',
        baseUrl: env('MIDA_CHAT_FALLBACK_BASE_URL').trim().replace(/\/$/, ''),
        key: env('MIDA_CHAT_FALLBACK_API_KEY'),
        model: env('MIDA_CHAT_FALLBACK_MODEL').trim(),
        timeoutMs: num('MIDA_CHAT_FALLBACK_TIMEOUT_MS', 30000) || 30000,
    },
    speech: {
        key: env('MIDA_SPEECH_KEY'),
        region: env('MIDA_SPEECH_REGION', 'swedencentral'),
        voice: env('MIDA_SPEECH_VOICE', 'pt-PT-RaquelNeural'),
        sttLanguage: env('MIDA_STT_LANGUAGE', 'pt-PT'),
        ttsTimeoutMs: num('MIDA_TTS_TIMEOUT_MS', 15000) || 15000,
    },
    callbacks: {
        batchMs: num('MIDA_MEET_CALLBACK_BATCH_MS', 2000),
        maxBatch: num('MIDA_MEET_CALLBACK_MAX_BATCH', 50),
        retryBaseMs: num('MIDA_MEET_CALLBACK_RETRY_MS', 1000),
        retryMaxMs: num('MIDA_MEET_CALLBACK_RETRY_MAX_MS', 5 * 60 * 1000),
        timeoutMs: num('MIDA_MEET_CALLBACK_TIMEOUT_MS', 15000),
        giveUpMs: num('MIDA_MEET_CALLBACK_GIVE_UP_MS', 6 * 60 * 60 * 1000),
        clientErrorAttempts: num('MIDA_MEET_CALLBACK_CLIENT_ERROR_ATTEMPTS', 3),
    },
    // LF-1845: after the platform's artifact ACK, ask Recall to delete that bot's media (default off).
    recallDeleteMedia: flag('MIDA_MEET_RECALL_DELETE_MEDIA'),
    // Meetings in ended|failed older than this are deleted from DATA_DIR by the daily sweep.
    retentionDays: num('MIDA_MEET_RETENTION_DAYS', 30),
    // Meetings joining or live at once; one more create answers 503.
    maxMeetings: num('MIDA_MEET_MAX_MEETINGS', 5),
    // http:// callback/join URLs only for 127.0.0.1/localhost, and only with this flag (local dev, tests).
    allowHttp: flag('MIDA_MEET_ALLOW_HTTP'),
    callbackOrigins: list('MIDA_MEET_CALLBACK_ORIGINS'),
    mediaHosts: list('MIDA_MEET_MEDIA_HOSTS'),
    pollMs: num('MIDA_MEET_POLL_MS', 20000), // 0 = no automatic Recall polling (tests drive it by hand)
    // After Recall says "done", wait this long for its pt transcript before writing the minutes from live STT.
    transcriptWaitMs: num('MIDA_MEET_TRANSCRIPT_WAIT_MS', 20 * 60 * 1000),
    recordingRecovery: {
        maxAttempts: num('MIDA_MEET_RECORDING_MAX_ATTEMPTS', 96),
        windowMs: num('MIDA_MEET_RECORDING_RECOVERY_MS', 24 * 60 * 60 * 1000),
        retryMs: num('MIDA_MEET_RECORDING_RETRY_MS', 15 * 60 * 1000),
    },
    joinNotice: 'Olá, sou a Mida, assistente da L&F. Esta reunião está a ser gravada e transcrita a pedido do organizador. Se não concordar, avise o organizador.',
    greeting: 'Olá, sou a Mida, assistente virtual da LF. Esta reunião está a ser gravada e transcrita para a ata.',
    proactive: { minConfidence: 0.85, cooldownMs: 3 * 60 * 1000, everyNFinals: 4 },
    followUpWindowMs: 8000,
    // LF-101021: start the knowledge-base answer together with the platform request (the platform's handled
    // reply still wins; the KB one is used only when the platform does not handle it). '0' = one after the other.
    parallelKb: env('MIDA_MEET_PARALLEL_KB', '1').trim() !== '0',
    // LF-101022: the answer's text not ready this long after the question → she says `phrase` once (audio
    // synthesised once and cached). MIDA_MEET_HOLDING_AFTER_MS=0 turns it off; a blank phrase keeps the default.
    holding: {
        afterMs: num('MIDA_MEET_HOLDING_AFTER_MS', 2000),
        phrase: env('MIDA_MEET_HOLDING_PHRASE').trim() || 'Um momento…',
    },
    // LF-100584: when Mida takes the floor, and when she gives it back. VAD = Recall's per-participant
    // speech_on/speech_off; partials = Azure STT `recognizing` results.
    turn: {
        // She starts speaking only after nobody has been heard for this long (a real pause).
        pauseMs: num('MIDA_MEET_TURN_PAUSE_MS', 700),
        // Longest she waits for that pause; after it the answer is kept and only a neutral cue is said at the
        // next pause («Tenho uma resposta…»). Never the chat: a reply may carry client data.
        maxWaitMs: num('MIDA_MEET_TURN_MAX_WAIT_MS', 8000),
        // How long a kept answer waits for «Mida» before it is dropped (logged).
        heldAnswerMs: num('MIDA_MEET_HELD_ANSWER_MS', 120000),
        // A partial result counts as "someone is speaking" for this long after it arrives.
        partialHoldMs: num('MIDA_MEET_TURN_PARTIAL_HOLD_MS', 800),
        // A speech_on with no speech_off after this long is a lost event, not someone still talking.
        vadStaleMs: num('MIDA_MEET_VAD_STALE_MS', 30000),
        // Barge-in: someone else's speech must last this long before her TTS stops (shorter = a blip/noise).
        bargeInMinSpeechMs: num('MIDA_MEET_BARGE_IN_MIN_SPEECH_MS', 250),
        // The first phrase heard within this long after a barge-in is the interruption («não, continua» / a new question).
        interruptionWindowMs: num('MIDA_MEET_INTERRUPTION_WINDOW_MS', 15000),
    },
    // LF-101019: answer a «Mida, …» seen in Azure's partial results as soon as that speaker stops
    // (Recall speech_off), instead of waiting for the final, which on mixed meeting audio can take up
    // to ~30 s. Off by default (MIDA_STT_EARLY_ANSWER=1 turns it on) until measured on DEV.
    // The partial must stay unchanged for earlyAnswerDelayMs after speech_off; if it keeps changing for
    // earlyAnswerMaxWaitMs the early answer is dropped and the final is handled as always.
    stt: { earlyAnswer: flag('MIDA_STT_EARLY_ANSWER'), earlyAnswerDelayMs: num('MIDA_STT_EARLY_ANSWER_DELAY_MS', 400),
        earlyAnswerMaxWaitMs: num('MIDA_STT_EARLY_ANSWER_MAX_WAIT_MS', 2500) },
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
