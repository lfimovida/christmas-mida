// Test helper: a throwaway headless Chrome with remote debugging, its
// profile under this directory, killed by PID and deleted afterwards.
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const CANDIDATES = [process.env.CHROME_BIN, '/opt/google/chrome/chrome', '/usr/bin/google-chrome', '/usr/bin/chromium'].filter(Boolean);

export function findChrome() {
    return CANDIDATES.find((p) => fs.existsSync(p)) || null;
}

export async function launchChrome() {
    const bin = findChrome();
    if (!bin) return null;
    const profile = fs.mkdtempSync(path.join(HERE, '..', '.test-chrome-'));
    const args = [
        '--headless=new',
        `--user-data-dir=${profile}`,
        '--remote-debugging-address=127.0.0.1',
        '--remote-debugging-port=0',
        '--no-first-run',
        '--no-default-browser-check',
        '--disable-gpu',
        '--disable-dev-shm-usage',
        '--disable-background-networking',
        '--disable-component-update',
        '--disable-sync',
        '--metrics-recording-only',
    ];
    if (process.getuid && process.getuid() === 0) args.push('--no-sandbox');
    args.push('about:blank');
    // detached: its own process group, so kill() takes the helpers (crashpad,
    // zygotes) down with it and nothing keeps writing into the profile.
    const child = spawn(bin, args, { stdio: ['ignore', 'ignore', 'pipe'], detached: true });
    const wsEndpoint = await new Promise((resolve, reject) => {
        let buf = '';
        const timer = setTimeout(() => reject(new Error('chrome did not start')), 20_000);
        child.stderr.on('data', (c) => {
            buf += c;
            const m = buf.match(/DevTools listening on (ws:\/\/\S+)/);
            if (m) {
                clearTimeout(timer);
                resolve(m[1]);
            }
        });
        child.on('exit', () => {
            clearTimeout(timer);
            reject(new Error('chrome exited'));
        });
    });
    child.stderr.resume();
    return {
        wsEndpoint,
        pid: child.pid,
        async kill() {
            const group = (sig) => {
                try {
                    process.kill(-child.pid, sig);
                } catch {
                    /* already gone */
                }
            };
            if (child.exitCode === null) {
                await new Promise((r) => {
                    child.once('exit', r);
                    group('SIGTERM');
                    setTimeout(() => group('SIGKILL'), 5000).unref();
                });
            }
            group('SIGKILL'); // stragglers in the group
            await new Promise((r) => setTimeout(r, 300));
            fs.rmSync(profile, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 });
        },
    };
}
