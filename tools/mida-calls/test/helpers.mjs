import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

export const baseEnv = () => ({
    CALLS_ALLOWED_NUMBERS: '+351 912 345 678,00351966000111',
    CALLS_PIN: '4821',
    CALLS_PUBLIC_URL: 'https://calls.example.test',
    CALLS_WEBHOOK_TOKEN: 'w'.repeat(32),
    ACS_ENDPOINT: 'https://acs.example.test/',
    ACS_KEY: Buffer.from('k').toString('base64'),
    MIDA_PLATFORM_URL: 'https://lf.example.test',
    MIDA_CHANNEL_DOORWAY_KEY: 'doorway-key',
    AZURE_SPEECH_KEY: 'speech',
    DATA_DIR: fs.mkdtempSync(path.join(os.tmpdir(), 'mida-calls-')),
});
