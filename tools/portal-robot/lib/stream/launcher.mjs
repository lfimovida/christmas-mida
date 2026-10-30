// LF-1560 (fatia 2) — one throwaway browser per session.
//
//  - LocalChromeLauncher: a headless Chrome process on this machine, its own
//    temporary profile (password manager and autofill off), egress only
//    through the allowlist proxy, killed by process group and its profile
//    deleted at the end. Used by the tests and on dev.
//  - DockerLauncher: the production shape — one container per session with a
//    memory/CPU/pids limit, read-only root, the profile on a tmpfs, no
//    capabilities, on an internal network whose only exit is the allowlist
//    proxy, `docker rm -fv` at the end. Built from the same flags; NOT run in
//    the tests (see the PR's threat model).
//
// Both return {cdp, pid|container, kill()}. kill() is idempotent.
import { execFile, spawn } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { promisify } from 'node:util';
import { VIEWPORT } from './input.mjs';

const execFileP = promisify(execFile);

export const CHROME_CANDIDATES = ['/opt/google/chrome/chrome', '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser'];

export function findChrome(bin = process.env.CHROME_BIN) {
    return [bin, ...CHROME_CANDIDATES].filter(Boolean).find((p) => fs.existsSync(p)) || null;
}

/** The flags every session browser gets, wherever it runs. */
export function chromeArgs({ profileDir, proxyUrl, debugAddress = '127.0.0.1', debugPort = 0 }) {
    return [
        '--headless=new',
        `--user-data-dir=${profileDir}`,
        `--remote-debugging-address=${debugAddress}`,
        `--remote-debugging-port=${debugPort}`,
        `--proxy-server=${proxyUrl}`,
        // without this Chrome sends localhost/127.0.0.1 around the proxy
        '--proxy-bypass-list=<-loopback>',
        `--window-size=${VIEWPORT.width},${VIEWPORT.height}`,
        '--no-first-run',
        '--no-default-browser-check',
        '--disable-gpu',
        '--disable-dev-shm-usage',
        '--disable-background-networking',
        '--disable-component-update',
        '--disable-sync',
        '--disable-extensions',
        '--disable-default-apps',
        '--disable-client-side-phishing-detection',
        '--disable-features=AutofillServerCommunication,PasswordManagerOnboarding,Translate,MediaRouter',
        '--password-store=basic',
        '--metrics-recording-only',
        '--mute-audio',
    ];
}

/** Chrome preferences that keep it from offering to save, or saving, what is typed. */
export function writeProfilePrefs(profileDir) {
    const dir = path.join(profileDir, 'Default');
    fs.mkdirSync(dir, { recursive: true, mode: 0o700 });
    const prefs = {
        credentials_enable_service: false,
        credentials_enable_autosignin: false,
        profile: { password_manager_enabled: false },
        autofill: { enabled: false, profile_enabled: false, credit_card_enabled: false },
        download: { prompt_for_download: false, default_directory: path.join(profileDir, 'no-downloads') },
        savefile: { default_directory: path.join(profileDir, 'no-downloads') },
    };
    fs.writeFileSync(path.join(dir, 'Preferences'), JSON.stringify(prefs), { mode: 0o600 });
}

export class LocalChromeLauncher {
    constructor({ bin = findChrome(), proxyUrl, tmpRoot = os.tmpdir() } = {}) {
        if (!bin) throw new Error('no Chrome found (set CHROME_BIN)');
        if (!proxyUrl) throw new Error('LocalChromeLauncher needs the egress proxy url');
        this.bin = bin;
        this.proxyUrl = proxyUrl;
        this.tmpRoot = tmpRoot;
    }

    async launch() {
        const profileDir = fs.mkdtempSync(path.join(this.tmpRoot, 'lf1560-session-'));
        fs.chmodSync(profileDir, 0o700);
        writeProfilePrefs(profileDir);
        const args = chromeArgs({ profileDir, proxyUrl: this.proxyUrl });
        if (process.getuid && process.getuid() === 0) args.push('--no-sandbox');
        args.push('about:blank');
        // detached: own process group, so kill() takes the helpers with it
        const child = spawn(this.bin, args, { stdio: ['ignore', 'ignore', 'pipe'], detached: true });
        let cdp;
        try {
            cdp = await new Promise((resolve, reject) => {
                let buf = '';
                const timer = setTimeout(() => reject(new Error('chrome did not start')), 20_000);
                child.stderr.on('data', (c) => {
                    buf += c;
                    if (buf.length > 65536) buf = buf.slice(-4096);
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
        } catch (e) {
            await killGroup(child);
            fs.rmSync(profileDir, { recursive: true, force: true });
            throw e;
        }
        child.stderr.resume(); // drained, never read: Chrome's stderr is not ours to log
        let killed = false;
        return {
            cdp,
            pid: child.pid,
            profileDir,
            async kill() {
                if (killed) return;
                killed = true;
                await killGroup(child);
                fs.rmSync(profileDir, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 });
            },
        };
    }
}

async function killGroup(child) {
    const group = (sig) => {
        try {
            process.kill(-child.pid, sig);
        } catch {
            /* gone */
        }
    };
    if (child.exitCode === null && child.signalCode === null) {
        await new Promise((r) => {
            child.once('exit', r);
            group('SIGTERM');
            setTimeout(() => group('SIGKILL'), 3000).unref();
            setTimeout(r, 6000).unref();
        });
    }
    group('SIGKILL');
    await new Promise((r) => setTimeout(r, 200));
}

/**
 * Production shape (documented, not exercised by the tests). The image must
 * contain a Chrome/Chromium at /usr/bin/chromium; the network must be
 * `internal: true` with the egress proxy as its only other member.
 */
export class DockerLauncher {
    constructor({ image, network, proxyUrl, memory = '768m', cpus = '1', docker = 'docker' }) {
        if (!image || !network || !proxyUrl) throw new Error('DockerLauncher needs image, network and proxyUrl');
        Object.assign(this, { image, network, proxyUrl, memory, cpus, docker });
    }

    async launch(sid) {
        const name = `lf1560-session-${String(sid).replace(/[^a-zA-Z0-9]/g, '').slice(0, 40)}`;
        const args = [
            'run', '-d', '--rm', '--name', name,
            '--network', this.network,
            '--memory', this.memory, '--memory-swap', this.memory,
            '--cpus', this.cpus, '--pids-limit', '256',
            '--read-only', '--tmpfs', '/tmp:rw,size=256m,mode=1777',
            '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges',
            '--log-driver', 'none',
            this.image, '/usr/bin/chromium',
            ...chromeArgs({ profileDir: '/tmp/profile', proxyUrl: this.proxyUrl, debugAddress: '0.0.0.0', debugPort: 9222 }),
            'about:blank',
        ];
        await execFileP(this.docker, args, { timeout: 30_000 });
        const docker = this.docker;
        let killed = false;
        const kill = async () => {
            if (killed) return;
            killed = true;
            await execFileP(docker, ['rm', '-fv', name], { timeout: 30_000 }).catch(() => {});
        };
        // the stream service shares the network: reach the container by name
        const base = `http://${name}:9222`;
        const deadline = Date.now() + 20_000;
        for (;;) {
            try {
                const r = await fetch(`${base}/json/version`);
                if (r.ok) return { cdp: (await r.json()).webSocketDebuggerUrl.replace(/ws:\/\/[^/]+/, `ws://${name}:9222`), container: name, kill };
            } catch {
                /* not up yet */
            }
            if (Date.now() > deadline) {
                await kill();
                throw new Error('session container did not start');
            }
            await new Promise((r) => setTimeout(r, 300));
        }
    }
}
