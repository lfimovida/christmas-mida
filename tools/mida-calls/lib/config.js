// LF-100390 — every setting of the calls worker, read once from the environment.
// The worker refuses to start with an unsafe or incomplete setup (no allowlist, no PIN per number,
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

    // «+351912345678=482193,+351966000111=771204»: each internal test phone with ITS OWN PIN.
    // Caller ID can be spoofed, so the number alone never reads a user's data, and a PIN bound
    // to one number means a tester who knows his PIN cannot be answered as another tester (t44 a1 MED-2).
    const entries = (env.CALLS_ALLOWED_NUMBERS || '').split(',').map((s) => s.trim()).filter(Boolean);
    const pins = new Map();
    for (const entry of entries) {
        const [rawNumber, rawPin = ''] = entry.split('=');
        const number = normalizePhone(rawNumber);
        const pin = rawPin.trim();
        if (!number) errors.push('CALLS_ALLOWED_NUMBERS has an entry that is not a phone number');
        else if (!/^\d{6,8}$/.test(pin)) errors.push('CALLS_ALLOWED_NUMBERS: every number needs its own PIN of 6-8 digits (+351…=123456)');
        else if (pins.has(number)) errors.push('CALLS_ALLOWED_NUMBERS: a number is listed twice');
        else pins.set(number, pin);
    }
    if (!entries.length) errors.push('CALLS_ALLOWED_NUMBERS is required (comma-separated +351…=PIN)');
    if (new Set(pins.values()).size !== pins.size) errors.push('CALLS_ALLOWED_NUMBERS: two numbers share a PIN');
    // André 18/11: internal tests only. Two phones in the plan; a short list keeps it a prototype.
    if (entries.length > 5) errors.push('CALLS_ALLOWED_NUMBERS: at most 5 numbers in the prototype');
    if (env.CALLS_PIN) errors.push('CALLS_PIN is gone: give each number its own PIN in CALLS_ALLOWED_NUMBERS');
    const allowlist = [...pins.keys()];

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
        pins,
        pinTries: 2,
        // Wrong PINs per number per Lisbon day, across calls, before that number is refused until
        // the next day (t44 a1 MED-1: a spoofer could otherwise call again and again).
        maxPinFailuresPerDay: 3,
        usageFlushMs: 30_000,
        // LF-101089: several calls at once (each has its own session, token and engine); the
        // daily minute cap stays one shared counter on disk.
        maxConcurrent: int(env.CALLS_MAX_CONCURRENT, 3),
        // LF-101089: numbers outside the staff allowlist are answered as possible clients
        // (platform /mida/phone/*: lookup, NIF check, a card-only Mida). Off by default.
        clientsEnabled: env.CALLS_CLIENTS_ENABLED === '1',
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
    if (cfg.maxConcurrent < 1 || cfg.maxConcurrent > 10) errors.push('CALLS_MAX_CONCURRENT must be 1-10');
    // The client flow (NIF check, card-only turns) is built on the cascade engine only.
    if (cfg.clientsEnabled && engine !== 'cascade') errors.push('CALLS_CLIENTS_ENABLED=1 needs CALLS_ENGINE=cascade');
    if (cfg.dailyMinutes < 1 || cfg.dailyMinutes > 600) errors.push('CALLS_DAILY_MINUTES must be 1-600');
    if (cfg.maxCallSeconds < 30 || cfg.maxCallSeconds > 1800) errors.push('CALLS_MAX_CALL_SECONDS must be 30-1800');

    if (errors.length) {
        const e = new Error(`mida-calls config: ${errors.join('; ')}`);
        e.errors = errors;
        throw e;
    }
    return cfg;
}
