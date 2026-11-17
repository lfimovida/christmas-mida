// LF-100519: all pollers sharing an egress IP must use the same durable DATA_DIR.
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';

const DELAYS = [5, 15, 30, 60].map((minutes) => minutes * 60000);
const REASONS = ['ready', 'authentication-refused', 'authentication-outcome-unknown', 'legacy-block', 'connection-failed', 'poll-ok'];
const digest = (value) => /^[a-f0-9]{64}$/.test(value);
const connectionFailure = (e) => ['ECONNREFUSED', 'ECONNRESET', 'EPIPE', 'ENOTFOUND', 'EAI_AGAIN', 'ETIMEDOUT', 'ETIMEOUT', 'EHOSTUNREACH', 'ENETUNREACH'].includes(e?.code);
const refusal = (e) => e?.authenticationFailed || /AUTHENTICATIONFAILED|AUTHORIZATIONFAILED|EXPIRED|UNAVAILABLE|\bauth(?:entication)?\b.*(?:fail|refus|denied)|invalid credentials/i.test([e?.serverResponseCode, e?.responseStatus, e?.responseText, e?.response, e?.message].join(' '));

export class ImapLoginGuard {
    constructor(dataDir, { now = Date.now, io = fs, log = (status) => console.log('[imap]', JSON.stringify(status)) } = {}) {
        this.dir = dataDir;
        this.io = io;
        this.now = now;
        this.log = log;
        this.failed = false;
        this.file = path.join(dataDir, 'imap-login-guard.json');
        this.keyFile = path.join(dataDir, 'imap-login-guard.key');
        this.lock = path.join(dataDir, 'imap-login-guard.lock');
    }

    syncDir() {
        if (process.platform === 'win32') return; // Windows cannot open directories for fsync.
        const fd = this.io.openSync(this.dir, 'r');
        try { this.io.fsyncSync(fd); } finally { this.io.closeSync(fd); }
    }

    write(file, contents) {
        const fd = this.io.openSync(file, 'wx', 0o600);
        try {
            this.io.writeFileSync(fd, contents);
            this.io.fsyncSync(fd);
        } finally { this.io.closeSync(fd); }
    }

    persist(state) {
        const tmp = this.file + '.' + crypto.randomUUID() + '.tmp';
        try {
            this.write(tmp, JSON.stringify(state));
            this.io.renameSync(tmp, this.file);
            this.syncDir();
        } finally {
            if (this.io.existsSync(tmp)) this.io.unlinkSync(tmp);
        }
    }

    read(password) {
        const hasState = this.io.existsSync(this.file), hasKey = this.io.existsSync(this.keyFile);
        if (hasState !== hasKey) throw new Error('Incomplete guard storage');
        let state;
        if (!hasState) {
            // Upgrade conservatively: the old poller tolerated refusals and could reset its counter.
            const legacyFile = path.join(this.dir, 'invites.json');
            const legacy = this.io.existsSync(legacyFile) ? JSON.parse(this.io.readFileSync(legacyFile, 'utf8')).imap : null;
            const key = crypto.randomBytes(32);
            this.write(this.keyFile, key);
            state = { version: 1, keyId: crypto.createHash('sha256').update(key).digest('hex'), blockedCredentials: [], stopped: false, failures: 0, nextAttempt: null, reason: 'ready' };
            if (legacy?.stopped || legacy?.authFailures > 0 || legacy?.lastError) {
                state.blockedCredentials.push(crypto.createHmac('sha256', key).update(password).digest('hex'));
                state.stopped = true;
                state.reason = 'legacy-block';
            }
            this.persist(state);
        } else {
            state = JSON.parse(this.io.readFileSync(this.file, 'utf8'));
        }
        const key = this.io.readFileSync(this.keyFile);
        if (key.length !== 32 || state.version !== 1 || state.keyId !== crypto.createHash('sha256').update(key).digest('hex') ||
            !Array.isArray(state.blockedCredentials) || !state.blockedCredentials.every(digest) || typeof state.stopped !== 'boolean' ||
            !Number.isSafeInteger(state.failures) || state.failures < 0 || !REASONS.includes(state.reason) ||
            !(state.nextAttempt === null || (Number.isSafeInteger(state.nextAttempt) && state.nextAttempt >= 0))) {
            throw new Error('Invalid guard storage');
        }
        return { state, tag: crypto.createHmac('sha256', key).update(password).digest('hex') };
    }

    status(host, reason, stopped = true, nextAttempt = null) {
        // Never include exception text, user, credential tags or IMAP protocol/debug output.
        const status = { host, reason, stopped, nextAttempt: nextAttempt === null ? null : new Date(nextAttempt).toISOString() };
        this.log(status);
        return status;
    }

    async run({ host, password }, poll) {
        host = /^[a-zA-Z0-9.:[\]-]+$/.test(host || '') ? host : '(invalid-host)';
        if (this.failed) return this.status(host, 'persistence-failed');
        try { this.io.mkdirSync(this.lock, { mode: 0o700 }); }
        catch (e) {
            if (e.code === 'EEXIST') return this.status(host, 'concurrent-or-interrupted-poll');
            this.failed = true;
            return this.status(host, 'persistence-failed');
        }
        let result;
        try {
            const { state, tag } = this.read(password);
            if (state.blockedCredentials.includes(tag)) {
                result = this.status(host, state.stopped ? state.reason : 'authentication-refused');
            } else if (state.nextAttempt > this.now()) {
                result = this.status(host, state.reason, false, state.nextAttempt);
            } else {
                // Commit an uncertain outcome BEFORE any connection/AUTH, including abrupt termination.
                state.blockedCredentials.push(tag);
                state.stopped = true;
                state.reason = 'authentication-outcome-unknown';
                state.nextAttempt = null;
                this.persist(state);
                let authCount = 0, authenticated = false;
                try {
                    await poll({
                        beforeAuth: () => {
                            if (++authCount > 1) throw new Error('Second IMAP authentication refused locally');
                        },
                        authenticated: () => { authenticated = true; },
                    });
                    if (authCount > 1) throw new Error('Multiple authentication mechanisms attempted');
                    state.reason = 'poll-ok';
                    state.failures = 0;
                    state.nextAttempt = this.now() + 60000;
                    state.stopped = false;
                } catch (e) {
                    if (refusal(e)) state.reason = 'authentication-refused';
                    else if (connectionFailure(e) && (authCount === 0 || authenticated) && authCount <= 1) {
                        state.reason = 'connection-failed';
                        state.nextAttempt = this.now() + DELAYS[Math.min(state.failures, DELAYS.length - 1)];
                        state.failures++;
                        state.stopped = false;
                    }
                    // Any other outcome retains the durable block, regardless of restart or elapsed time.
                }
                if (!state.stopped) state.blockedCredentials = state.blockedCredentials.filter((value) => value !== tag);
                this.persist(state);
                result = this.status(host, state.reason, state.stopped, state.nextAttempt);
            }
        } catch {
            this.failed = true;
            result = this.status(host, 'persistence-failed');
        } finally {
            // Keep the lock after a storage failure: restart must not trust a possibly partial write.
            try { if (!this.failed) this.io.rmdirSync(this.lock); }
            catch { this.failed = true; result = this.status(host, 'persistence-failed'); }
        }
        return result;
    }
}
