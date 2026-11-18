// LF-100390 — every setting of the calls worker, read once from the environment.
// The worker refuses to start with an unsafe or incomplete setup (no allowlist, no PIN,
// no public URL, no doorway key): a prototype that answers phones must fail closed.

export const ENGINES = ['cascade', 'voicelive'];

const int = (v, d) => {
    const n = Number.parseInt(String(v ?? ''), 10);
    return Number.isFinite(n) ? n : d;
};

/** «+351 912 345 678», «00351912345678», «912345678» → «+351912345678»; null when not a phone number. */
export function normalizePhone(raw, defaultCountry = '351') {
    if (typeof raw !== 'string') return null;
    let s = raw.trim().replace(/^4:/, '').replace(/[\s().-]/g, '');
    if (s.startsWith('00')) s = `+${s.slice(2)}`;
    if (/^\d{9}$/.test(s)) s = `+${defaultCountry}${s}`;
    return /^\+\d{8,15}$/.test(s) ? s : null;
}

export function loadConfig(env = process.env) {
    const errors = [];
    const need = (name) => {
        const v = (env[name] ?? '').trim();
        if (!v) errors.push(`${name} is required`);
        return v;
    };

    const engine = (env.CALLS_ENGINE || 'cascade').trim();
    if (!ENGINES.includes(engine)) errors.push(`CALLS_ENGINE must be one of ${ENGINES.join('|')}`);

    const allowed = (env.CALLS_ALLOWED_NUMBERS || '').split(',').map((s) => s.trim()).filter(Boolean);
    const allowlist = allowed.map((n) => normalizePhone(n));
    if (!allowlist.length) errors.push('CALLS_ALLOWED_NUMBERS is required (comma-separated internal test phones)');
    if (allowlist.some((n) => n === null)) errors.push('CALLS_ALLOWED_NUMBERS has an entry that is not a phone number');
    // André 18/11: internal tests only. Two phones in the plan; a short list keeps it a prototype.
    if (allowlist.length > 5) errors.push('CALLS_ALLOWED_NUMBERS: at most 5 numbers in the prototype');

    // Caller ID can be spoofed: an allowlisted number alone is not enough to read a user's data.
    const pin = (env.CALLS_PIN || '').trim();
    if (!/^\d{4,8}$/.test(pin)) errors.push('CALLS_PIN must be 4-8 digits (spoken by the caller before any platform turn)');

    const publicUrl = (env.CALLS_PUBLIC_URL || '').trim().replace(/\/+$/, '');
    if (!/^https:\/\/[^/]+/.test(publicUrl) && env.CALLS_ALLOW_HTTP !== '1') errors.push('CALLS_PUBLIC_URL must be an https:// URL');

    const webhookToken = need('CALLS_WEBHOOK_TOKEN');
    if (webhookToken && webhookToken.length < 24) errors.push('CALLS_WEBHOOK_TOKEN must be at least 24 characters');

    const cfg = {
        port: int(env.PORT, 3000),
        dataDir: env.DATA_DIR || './data',
        publicUrl,
        webhookToken,
        engine,
        allowlist,
        pin,
        pinTries: 2,
        dailyMinutes: int(env.CALLS_DAILY_MINUTES, 30),
        maxCallSeconds: int(env.CALLS_MAX_CALL_SECONDS, 300),
        silenceHangupSeconds: int(env.CALLS_SILENCE_HANGUP_SECONDS, 45),
        greeting: 'Olá, sou a Mida, assistente virtual da L&F.',
        acs: {
            endpoint: need('ACS_ENDPOINT').replace(/\/+$/, ''),
            key: need('ACS_KEY'),
            apiVersion: env.ACS_API_VERSION || '2025-05-15',
        },
        platform: {
            url: need('MIDA_PLATFORM_URL').replace(/\/+$/, ''),
            doorwayKey: need('MIDA_CHANNEL_DOORWAY_KEY'),
            timeoutMs: int(env.MIDA_PLATFORM_TIMEOUT_MS, 60000),
        },
        speech: {
            key: engine === 'cascade' ? need('AZURE_SPEECH_KEY') : (env.AZURE_SPEECH_KEY || ''),
            region: env.AZURE_SPEECH_REGION || 'westeurope',
            language: 'pt-PT',
            voice: env.AZURE_SPEECH_VOICE || 'pt-PT-RaquelNeural',
        },
        voiceLive: {
            endpoint: engine === 'voicelive' ? need('VOICELIVE_ENDPOINT').replace(/\/+$/, '') : '',
            key: engine === 'voicelive' ? need('VOICELIVE_KEY') : '',
            model: env.VOICELIVE_MODEL || 'gpt-realtime',
            apiVersion: env.VOICELIVE_API_VERSION || '2025-10-01',
            voice: env.AZURE_SPEECH_VOICE || 'pt-PT-RaquelNeural',
        },
    };
    // Voice Live speaks 24 kHz PCM; the cascade uses 16 kHz (Azure STT/TTS native).
    cfg.sampleRate = engine === 'voicelive' ? 24000 : 16000;
    if (cfg.dailyMinutes < 1 || cfg.dailyMinutes > 600) errors.push('CALLS_DAILY_MINUTES must be 1-600');
    if (cfg.maxCallSeconds < 30 || cfg.maxCallSeconds > 1800) errors.push('CALLS_MAX_CALL_SECONDS must be 30-1800');

    if (errors.length) {
        const e = new Error(`mida-calls config: ${errors.join('; ')}`);
        e.errors = errors;
        throw e;
    }
    return cfg;
}
