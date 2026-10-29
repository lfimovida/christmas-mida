// Local orchestration helpers. No providers, secrets or network access here.
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { fileURLToPath } from 'node:url';

export const pilotRoot = fileURLToPath(new URL('../../../', import.meta.url));
export const ingressRoot = path.join(pilotRoot, '.local-validation/pilot-ingress');
export const allowedPublicHost = host => typeof host === 'string' && host.length <= 253
    && /^[a-z0-9]+(?:-[a-z0-9]+)*\.trycloudflare\.com$/.test(host);
export const reviewHost = 'review-only-mida.trycloudflare.com';
export const binaries = {
    caddy: { file: '.local-validation/bin/caddy/caddy.exe', sha256: '79c43d6e18b5762a3ccfefc60d8ad3bbcbe6438d175fa18a5d6aa560e36f7044' },
    cloudflared: { file: '.local-validation/bin/cloudflared.exe', sha256: '12c7c887f8aaab779aef1dfa9b60673530a5adb88ecc55dd6df8f56e0b70f199' },
};
// Caddy's extracted hash is checked against the official ZIP before it is pinned.
export function verifiedBinary(name) {
    const item = binaries[name];
    if (!item) throw Error('unknown tool');
    const file = path.join(pilotRoot, item.file);
    const sha = crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');
    if (sha !== item.sha256) throw Error('binary integrity mismatch');
    return file;
}
export function childEnvironment(extra = {}) {
    // No provider/DB credentials, Cloudflare tunnel options, proxy env or global
    // config injection reach Caddy/cloudflared/the synthetic fixture child.
    const env = {};
    for (const name of ['SystemRoot','SYSTEMROOT','WINDIR','ComSpec','COMSPEC','TEMP','TMP','PATH','Path','PATHEXT','NUMBER_OF_PROCESSORS','PROCESSOR_ARCHITECTURE']) {
        if (process.env[name] !== undefined) env[name] = process.env[name];
    }
    Object.assign(env, { USERPROFILE: path.join(ingressRoot, 'isolated-profile'),
        APPDATA: path.join(ingressRoot, 'isolated-profile/AppData/Roaming'),
        LOCALAPPDATA: path.join(ingressRoot, 'isolated-profile/AppData/Local'), ...extra });
    return env;
}
export function proxySource(host) {
    if (!allowedPublicHost(host)) throw Error('exact temporary hostname required');
    const template = fs.readFileSync(path.join(pilotRoot, 'tools/mida-meet/local-pilot/Caddyfile.example'), 'utf8');
    if (!template.includes('host mida-pilot.example.invalid')) throw Error('unexpected proxy template');
    return template.replaceAll('mida-pilot.example.invalid', host);
}
export function runtimeFor(host, active) {
    if (!allowedPublicHost(host) || typeof active !== 'boolean') throw Error('invalid runtime');
    const origin = `https://${host}`;
    return { schema: 'mida-pilot-ingress', active, PUBLIC_URL: origin,
        MIDA_MEET_CALLBACK_ORIGIN: origin, MIDA_MEET_CALLBACK_ORIGINS: origin };
}
