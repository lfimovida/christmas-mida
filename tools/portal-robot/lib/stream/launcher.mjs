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
//  - RemoteDockerLauncher (LF-100699): the same containers, but this service
//    holds no Docker socket — it asks the internal launcher service
//    (launcher-service.mjs, the only container with the socket) to start,
//    locate and remove them, by name only.
//
// All return {cdp, pid|container, kill()}. kill() is idempotent.
//
// MED-3 (review of #805): a session browser must not outlive the service.
//  - local: Chrome runs under a small sh watchdog in its own process group;
//    Chrome gets PR_SET_PDEATHSIG=KILL (setpriv) against the watchdog, and the
//    watchdog polls the service pid: when the service dies (even SIGKILL) it
//    kills Chrome, deletes the profile and takes the whole group down.
//    reapOrphans() at startup removes whatever a dead service left (profile
//    folders carry the owning service pid, so a live sibling is never touched).
//  - docker: CDP listens on the container's own address (never 0.0.0.0),
//    `timeout -s KILL` caps the browser's lifetime, the container is labelled,
//    and reapOrphanContainers() at startup removes the containers this
//    instance left behind (its own instance label) plus any labelled
//    container older than the hard lifetime. A rolling deploy's new instance
//    never touches the old one's live sessions (R2-1, review of #805).
import { execFile, spawn } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { promisify } from 'node:util';
import { VIEWPORT } from './input.mjs';
import { SIGNATURE_HEADER, signRequest } from './sign.mjs';

const execFileP = promisify(execFile);

export const CHROME_CANDIDATES = ['/opt/google/chrome/chrome', '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser'];

export function findChrome(bin = process.env.CHROME_BIN) {
    return [bin, ...CHROME_CANDIDATES].filter(Boolean).find((p) => fs.existsSync(p)) || null;
}

/** The flags every session browser gets, wherever it runs. */
export function chromeArgs({ profileDir, proxyUrl, debugAddress = '127.0.0.1', debugPort = 0 }) {
    if (debugAddress === '0.0.0.0' || debugAddress === '::') throw new Error('CDP must never listen on every interface');
    return [
        '--headless=new',
        // Live run 05/11/2026: the IRS «Comprovativo» button opens the PDF tab from a script
        '--disable-popup-blocking',
        `--user-data-dir=${profileDir}`,
        // null: the docker entrypoint adds the container's own address
        ...(debugAddress ? [`--remote-debugging-address=${debugAddress}`] : []),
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

// $1 service pid, $2 profile dir, $3.. the browser command. Chrome dies with
// this shell (pdeathsig); this shell ends Chrome, the profile and its own
// process group when the service is gone or Chrome exits.
const WATCHDOG = [
    'svc=$1; prof=$2; shift 2',
    'if command -v setpriv >/dev/null 2>&1; then setpriv --pdeathsig KILL -- "$@" & else "$@" & fi',
    'c=$!',
    'echo "LF1560_CHROME_PID $c" >&2',
    'while kill -0 "$svc" 2>/dev/null && kill -0 "$c" 2>/dev/null; do sleep 0.5; done',
    'kill -KILL "$c" 2>/dev/null',
    'rm -rf -- "$prof"',
    'kill -KILL 0',
].join('\n');

export const PROFILE_PREFIX = 'lf1560-session-';
export const OUT_PREFIX = 'lf1560-out-';

export class LocalChromeLauncher {
    /** onBeforeRemove(profileDir): tests only, called after Chrome exited and before the profile is deleted. */
    constructor({ bin = findChrome(), proxyUrl, tmpRoot = os.tmpdir(), servicePid = process.pid, onBeforeRemove = null } = {}) {
        if (!bin) throw new Error('no Chrome found (set CHROME_BIN)');
        if (!proxyUrl) throw new Error('LocalChromeLauncher needs the egress proxy url');
        this.bin = bin;
        this.proxyUrl = proxyUrl;
        this.tmpRoot = tmpRoot;
        this.servicePid = servicePid;
        this.onBeforeRemove = onBeforeRemove;
    }

    async launch() {
        const profileDir = fs.mkdtempSync(path.join(this.tmpRoot, `${PROFILE_PREFIX}${this.servicePid}-`));
        fs.chmodSync(profileDir, 0o700);
        writeProfilePrefs(profileDir);
        const args = chromeArgs({ profileDir, proxyUrl: this.proxyUrl });
        if (process.getuid && process.getuid() === 0) args.push('--no-sandbox');
        args.push('about:blank');
        // detached: own process group (the watchdog leads it), so kill() takes Chrome and its helpers with it
        const child = spawn('/bin/sh', ['-c', WATCHDOG, 'lf1560-watchdog', String(this.servicePid), profileDir, this.bin, ...args], {
            stdio: ['ignore', 'ignore', 'pipe'],
            detached: true,
        });
        let cdp;
        let chromePid = null;
        try {
            cdp = await new Promise((resolve, reject) => {
                let buf = '';
                const timer = setTimeout(() => reject(new Error('chrome did not start')), 20_000);
                child.stderr.on('data', (c) => {
                    buf += c;
                    if (buf.length > 65536) buf = buf.slice(-4096);
                    const p = buf.match(/LF1560_CHROME_PID (\d+)/);
                    if (p) chromePid = Number(p[1]);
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
        child.stderr.removeAllListeners('data');
        child.stderr.resume(); // drained, never read: Chrome's stderr is not ours to log
        let killed = false;
        const onBeforeRemove = this.onBeforeRemove;
        return {
            cdp,
            pid: child.pid,
            chromePid,
            profileDir,
            async kill() {
                if (killed) return;
                killed = true;
                await killGroup(child);
                if (onBeforeRemove && fs.existsSync(profileDir)) await onBeforeRemove(profileDir);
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

const pidAlive = (pid) => {
    try {
        process.kill(pid, 0);
        return true;
    } catch (e) {
        return e.code === 'EPERM';
    }
};

const ownerPid = (name) => {
    const m = /^lf1560-(?:session|out)-(\d+)-/.exec(name);
    return m ? Number(m[1]) : null;
};

/**
 * Startup: kill the session browsers of a dead service and delete their
 * profiles and output folders. Only entries named after a dead owner pid.
 * @returns {{killed: number, removed: number}}
 */
export function reapOrphans(tmpRoot = os.tmpdir()) {
    const dead = (pid) => pid !== null && pid !== process.pid && !pidAlive(pid);
    const marker = `--user-data-dir=${path.join(tmpRoot, PROFILE_PREFIX)}`;
    let killed = 0;
    let procs = [];
    try {
        procs = fs.readdirSync('/proc').filter((n) => /^\d+$/.test(n));
    } catch {
        /* no /proc */
    }
    for (const p of procs) {
        let argv;
        try {
            argv = fs.readFileSync(`/proc/${p}/cmdline`, 'utf8').split('\0');
        } catch {
            continue;
        }
        const flag = argv.find((a) => a.startsWith(marker));
        if (!flag || !dead(ownerPid(path.basename(flag.slice('--user-data-dir='.length))))) continue;
        try {
            process.kill(Number(p), 'SIGKILL');
            killed++;
        } catch {
            /* gone */
        }
    }
    let removed = 0;
    for (const name of fs.readdirSync(tmpRoot)) {
        if (!dead(ownerPid(name))) continue;
        fs.rmSync(path.join(tmpRoot, name), { recursive: true, force: true });
        removed++;
    }
    return { killed, removed };
}

export const SESSION_LABEL = 'lf1560.portal-robot=session';
export const INSTANCE_LABEL = 'lf1560.portal-robot.instance';

/** This service instance: the container hostname by default (a restart keeps it, a new deploy does not). */
export const defaultInstance = () => String(process.env.PORTAL_STREAM_INSTANCE || os.hostname()).replace(/[^a-zA-Z0-9_.-]/g, '').slice(0, 63) || 'default';

/**
 * Startup (docker launcher). Removes a labelled session container when it was
 * started by THIS instance (a previous run of it, so nothing of it is live) or
 * when it is older than maxSeconds + a minute (past its hard lifetime: stuck).
 * Another instance's younger containers are live sessions: left alone.
 * `ownBefore` (ms): only this instance's containers created before it are
 * leftovers; one created later belongs to the running process (a background
 * reap must never remove a session that process has just opened).
 * @param {{docker?: string, instance?: string, maxSeconds?: number, now?: number, ownBefore?: number, run?: Function}} o
 * @returns {Promise<number>} how many were removed
 */
export async function reapOrphanContainers({ docker = 'docker', instance = defaultInstance(), maxSeconds = 1200, now = Date.now(), ownBefore = Infinity, run = execFileP } = {}) {
    const { stdout } = await run(docker, ['ps', '-a', '--filter', `label=${SESSION_LABEL}`, '--format', `{{.ID}}\t{{.Label "${INSTANCE_LABEL}"}}\t{{.CreatedAt}}`], { timeout: 30_000 });
    const stale = [];
    for (const line of String(stdout).split('\n')) {
        const [id, owner, createdAt] = line.split('\t');
        if (!id || !/^[a-f0-9]{6,64}$/.test(id.trim())) continue;
        // "2026-10-30 23:51:49 +0000 UTC"
        const m = /^(\d{4}-\d\d-\d\d) (\d\d:\d\d:\d\d) ([+-]\d\d)(\d\d)/.exec(String(createdAt || '').trim());
        const created = m ? Date.parse(`${m[1]}T${m[2]}${m[3]}:${m[4]}`) : NaN;
        const tooOld = Number.isFinite(created) && now - created > (maxSeconds + 60) * 1000;
        const ownLeftover = (owner || '').trim() === instance && (ownBefore === Infinity || (Number.isFinite(created) && created < ownBefore));
        if (ownLeftover || tooOld) stale.push(id.trim());
    }
    if (stale.length) await run(docker, ['rm', '-fv', ...stale], { timeout: 60_000 });
    return stale.length;
}

/** The `docker run` arguments of one session (pure, unit-tested). */
export function dockerRunArgs({ name, network, image, proxyUrl, memory, cpus, maxSeconds, instance = defaultInstance() }) {
    return [
        'run', '-d', '--rm', '--name', name,
        '--label', SESSION_LABEL,
        '--label', `${INSTANCE_LABEL}=${instance}`,
        '--network', network,
        '--memory', memory, '--memory-swap', memory,
        '--cpus', cpus, '--pids-limit', '256',
        '--read-only', '--tmpfs', '/tmp:rw,size=256m,mode=1777',
        '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges',
        '--stop-timeout', '5',
        '--log-driver', 'none',
        '--entrypoint', '/bin/sh',
        image,
        // LF-100608 (measured on DEV, Chromium 156): new headless ignores
        // --remote-debugging-address and listens on 127.0.0.1 only, so socat
        // forwards the container's own IPv4 on the internal network (never
        // 0.0.0.0) to it. `hostname -i` lists the IPv6 first: take the IPv4.
        // `timeout` is the hard lifetime; when it ends, so does the container.
        '-c',
        'max=$1; shift; ip=$(hostname -i | tr " " "\\n" | grep -m1 -E "^[0-9]+(\\.[0-9]+){3}$"); '
            + 'socat TCP-LISTEN:9222,bind="$ip",fork,reuseaddr TCP:127.0.0.1:9222 & '
            + 'exec timeout -s KILL "$max" "$@"',
        'lf1560-session', String(maxSeconds), '/usr/bin/chromium',
        // --no-sandbox: Chromium's own sandbox cannot start with every capability
        // dropped («No usable sandbox!», measured on DEV); the container is the
        // sandbox here (read-only root, cap-drop ALL, no-new-privileges, non-root
        // user, internal network behind the egress allowlist).
        ...chromeArgs({ profileDir: '/tmp/profile', proxyUrl, debugAddress: '127.0.0.1', debugPort: 9222 }),
        '--no-sandbox',
        'about:blank',
    ];
}

/** The container's IPv4 address on `network` (empty until Docker has assigned it). */
export async function containerIp(docker, name, network, run = execFileP) {
    const { stdout } = await run(docker, ['inspect', '-f', `{{with index .NetworkSettings.Networks "${network}"}}{{.IPAddress}}{{end}}`, name], { timeout: 10_000 });
    const ip = String(stdout).trim();
    return /^\d{1,3}(\.\d{1,3}){3}$/.test(ip) ? ip : null;
}

/** LF-100699: the only container names the launcher service accepts. */
export const SESSION_NAME_RE = /^lf1560-session-[a-zA-Z0-9]{1,40}$/;

/** The container name of a session (both launchers). */
export const sessionContainerName = (sid) => `lf1560-session-${String(sid).replace(/[^a-zA-Z0-9]/g, '').slice(0, 40)}`;

/**
 * Waits until the session container's Chrome answers on its DevTools port and
 * returns the session handle. The stream service shares the network, but Chrome
 * refuses DevTools requests whose Host is a name (only an IP or localhost:
 * «Host header is specified and is not an IP address or localhost»), so the
 * container is reached by its IP on that network.
 */
async function connectSession({ name, getIp, kill, cdpPort = 9222, timeoutMs = 20_000 }) {
    const deadline = Date.now() + timeoutMs;
    for (;;) {
        try {
            const ip = await getIp();
            if (ip) {
                const r = await fetch(`http://${ip}:${cdpPort}/json/version`);
                if (r.ok) return { cdp: (await r.json()).webSocketDebuggerUrl.replace(/ws:\/\/[^/]+/, `ws://${ip}:${cdpPort}`), container: name, kill };
            }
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

/**
 * Production shape (documented, not exercised by the tests). The image must
 * contain a Chrome/Chromium at /usr/bin/chromium; the network must be
 * `internal: true` with the egress proxy as its only other member.
 */
export class DockerLauncher {
    constructor({ image, network, proxyUrl, memory = '768m', cpus = '1', docker = 'docker', maxSeconds = 1200, instance = defaultInstance() }) {
        if (!image || !network || !proxyUrl) throw new Error('DockerLauncher needs image, network and proxyUrl');
        Object.assign(this, { image, network, proxyUrl, memory, cpus, docker, maxSeconds, instance });
    }

    async launch(sid) {
        const name = sessionContainerName(sid);
        const args = dockerRunArgs({ name, network: this.network, image: this.image, proxyUrl: this.proxyUrl, memory: this.memory, cpus: this.cpus, maxSeconds: this.maxSeconds, instance: this.instance });
        await execFileP(this.docker, args, { timeout: 30_000 });
        const docker = this.docker;
        let killed = false;
        const kill = async () => {
            if (killed) return;
            killed = true;
            await execFileP(docker, ['rm', '-fv', name], { timeout: 30_000 }).catch(() => {});
        };
        return connectSession({ name, getIp: () => containerIp(docker, name, this.network), kill });
    }
}

/** A signed request to the launcher service; resolves with {status, body}. */
async function launcherCall(url, key, method, path, payload, timeoutMs = 35_000) {
    const body = payload === undefined ? '' : JSON.stringify(payload);
    const r = await fetch(`${url}${path}`, {
        method,
        headers: { 'content-type': 'application/json', [SIGNATURE_HEADER]: signRequest(key, method, path, body) },
        body: body === '' ? undefined : body,
        signal: AbortSignal.timeout(timeoutMs),
    });
    const text = await r.text();
    let json = null;
    try {
        json = text ? JSON.parse(text) : null;
    } catch {
        /* not JSON */
    }
    return { status: r.status, body: json };
}

/**
 * LF-100699: the stream service's launcher when it has no Docker socket. Every
 * Docker call goes through the internal launcher service (launch.mjs), which
 * owns the socket and decides image, network and limits itself; this side only
 * names the session.
 */
export class RemoteDockerLauncher {
    constructor({ url, key, instance = defaultInstance(), cdpPort = 9222, retryMs = 1_000, startedAt = Date.now() }) {
        if (!url || !key) throw new Error('RemoteDockerLauncher needs the launcher url and key');
        Object.assign(this, { url: String(url).replace(/\/+$/, ''), key, instance, cdpPort, retryMs, startedAt });
    }

    /**
     * Asks the launcher to remove a session container. The launcher is a separate
     * service that can be restarting, so a failure is retried: a container left
     * behind would hold its memory until its hard lifetime ends.
     */
    async remove(name, attempts = 3) {
        for (let i = 1; i <= attempts; i++) {
            const r = await launcherCall(this.url, this.key, 'DELETE', `/sessions/${name}`).catch(() => ({ status: 0 }));
            if (r.status === 204) return true;
            if (i < attempts) await new Promise((res) => setTimeout(res, this.retryMs * i));
        }
        return false;
    }

    async launch(sid) {
        const name = sessionContainerName(sid);
        let created;
        try {
            // longer than the launcher's worst case (name check, count, run, clean-up)
            created = await launcherCall(this.url, this.key, 'POST', '/sessions', { name, instance: this.instance }, 90_000);
        } catch (e) {
            created = { status: 0 };
        }
        if (created.status !== 201) {
            // `docker run -d` can create the container and still fail or time out: never leave it behind
            if (created.status === 0 || created.status >= 500) await this.remove(name);
            throw new Error(`launcher refused the session (${created.status})`);
        }
        let killed = false;
        const kill = async () => {
            if (killed) return;
            killed = true;
            await this.remove(name);
        };
        const getIp = async () => {
            const r = await launcherCall(this.url, this.key, 'GET', `/sessions/${name}/ip`);
            return r.status === 200 && typeof r.body?.ip === 'string' ? r.body.ip : null;
        };
        return connectSession({ name, getIp, kill, cdpPort: this.cdpPort });
    }

    /** Startup: the launcher removes this instance's leftovers and stuck containers. */
    async reap() {
        // Docker reports creation to the second: one second of margin, so a session
        // this process opened in its first second is never taken for a leftover
        const before = Math.floor(this.startedAt / 1000) * 1000 - 1000;
        const r = await launcherCall(this.url, this.key, 'POST', '/reap', { instance: this.instance, before });
        if (r.status !== 200) throw new Error(`launcher reap failed (${r.status})`);
        return Number(r.body?.count) || 0;
    }

    /** True when the launcher service answers its health check. */
    async healthy() {
        try {
            const r = await fetch(`${this.url}/healthz`, { signal: AbortSignal.timeout(2_000) });
            return r.ok;
        } catch {
            return false;
        }
    }
}
