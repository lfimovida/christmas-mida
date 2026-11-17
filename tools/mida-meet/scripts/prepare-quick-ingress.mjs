// Generates a reviewable proxy file only. Never starts Caddy or a tunnel.
import fs from 'node:fs';
import path from 'node:path';
import { localRoot } from '../lib/local-env.js';

try {
    const [flag, host, ...extra] = process.argv.slice(2);
    if (flag !== '--hostname' || extra.length || !host || host.length > 253
        || !/^[a-z0-9]+(?:-[a-z0-9]+)*\.trycloudflare\.com$/.test(host)) throw Error();
    const source = fs.readFileSync(path.join(localRoot, 'tools/mida-meet/local-pilot/Caddyfile.example'), 'utf8');
    if (!source.includes('host mida-pilot.example.invalid')) throw Error();
    const output = path.join(localRoot, '.local-validation/pilot-ingress', `${host}.Caddyfile`);
    fs.mkdirSync(path.dirname(output), { recursive: true });
    fs.writeFileSync(output, source.replaceAll('mida-pilot.example.invalid', host), { flag: 'wx' });
    console.log(`Prepared ${output}; no server/tunnel started.`);
} catch { console.error('INVALID_CONFIGURATION: hostname or existing output; nothing started.'); process.exitCode = 1; }
