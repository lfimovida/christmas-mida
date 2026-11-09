// LF-1560 (fatia 2) — one streamed login session, from browser launch to
// destruction.
//
//   starting → waiting   browser up, portal login page open, nobody attached
//   waiting  → login     the client's page attached (ticket checked by the server):
//                        CDP screencast frames go out, input events come in
//   login    → collecting the portal left its login page (or the client said
//                        «Já entrei»): input is CLOSED and the screencast
//                        stopped before the robot touches anything
//
// LF-100686: inside `login`, the FIRST moment the page is on the portal's
// authenticated area the screen goes dark and input closes («confirming»),
// before any frame of that page is sent; the stability check (authStable)
// still decides when the robot starts. If the portal goes back to its login
// page (and stays there), the screen and input come back. A second step on
// acesso.gov.pt (a code) is not the portal's area, so it stays on screen.
//   collecting → done    the robot (lib/robot.mjs) fetched what it could; the
//                        manifest + PDFs go to Laravel; the browser is destroyed
//   any → failed         a timeout, the client leaving, a crash, a cancel
//
// LF-1628: whatever the end, once the browser is destroyed the platform gets
// a `closed` callback — did the robot enter, was the portal session ended
// (logout ok / failed / none) — so the client is told the access is closed
// and the process history records the exit.
//
// What this file never does: read, log or keep the content of an input
// message (see input.mjs); write a screencast frame anywhere but the client's
// socket; type or click anything itself on a login page; log in again.
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { isAtLoginUrl, isSsLoginUrl } from '../hosts.mjs';
import { logoutUrl, runRobot } from '../robot.mjs';
import { safeErrorNote } from '../safe.mjs';
import { VIEWPORT, parseMessage, toCdp } from './input.mjs';

export const DEFAULT_SESSION_TIMEOUTS = Object.freeze({
    attach: 120_000, // the client's page must connect within this after creation
    login: 600_000, // the whole login phase (card: ~10 min)
    idle: 240_000, // no input at all during the login phase
    reconnect: 45_000, // socket gone during the login phase
    collect: 300_000, // the robot's whole run
    authStable: 1_500, // the portal must stay off its login page this long
    poll: 400,
});

export function loginStartUrl(portal, hosts) {
    return portal === 'ss'
        ? `${hosts.ss}/ptss/pssd/home`
        : `${hosts.acesso}/v2/loginForm?partID=PFAP&path=/geral/dashboard`;
}

/** The page is on the portal's authenticated area (never a login page or the public logout page). */
export function looksAuthenticated(url, portal, hosts) {
    let u;
    try {
        u = new URL(url);
    } catch {
        return false;
    }
    if (portal === 'ss') {
        if (isSsLoginUrl(url, hosts)) return false;
        return u.origin === hosts.ss && u.pathname.startsWith('/ptss/') && !/caslogout/i.test(u.pathname);
    }
    if (isAtLoginUrl(url, hosts)) return false;
    const atOrigins = [hosts.irs, hosts.www, hosts.sitfiscal, hosts.imoveis];
    return atOrigins.includes(u.origin) && u.pathname !== '/at/html/index.html';
}

const isLoginUrl = (url, portal, hosts) => (portal === 'ss' ? isSsLoginUrl(url, hosts) : isAtLoginUrl(url, hosts));

export class StreamSession {
    /**
     * @param {object} o
     * @param {string} o.sid
     * @param {'at'|'ss'} o.portal
     * @param {string[]} o.docs
     * @param {boolean} o.allowIssue
     * @param {object} o.hosts       resolveHosts() map
     * @param {{launch(sid): Promise<{cdp:string, kill():Promise<void>}>}} o.launcher
     * @param {(kind:string, payload:object) => Promise<void>} o.notify  signed callbacks to Laravel
     * @param {Function} o.log       makeLogger() logger
     * @param {object} [o.timeouts]
     * @param {object} [o.robotTimeouts]
     * @param {(s: StreamSession) => void} [o.onEnd]
     */
    constructor(o) {
        Object.assign(this, {
            sid: o.sid,
            portal: o.portal,
            docs: o.docs,
            allowIssue: !!o.allowIssue,
            hosts: o.hosts,
            launcher: o.launcher,
            notify: o.notify,
            log: o.log,
            onEnd: o.onEnd || (() => {}),
            robotTimeouts: o.robotTimeouts,
            year: o.year || null,
            // MED-2: HMAC of the holder's NIF (from the platform) and its key; the portal NIF is compared in identity.mjs
            expectNifHmac: o.expectNifHmac,
            identityKey: o.identityKey,
        });
        this.timeouts = { ...DEFAULT_SESSION_TIMEOUTS, ...(o.timeouts || {}) };
        this.state = 'starting';
        this.ws = null;
        this.timers = new Set();
        this.inputCount = 0;
        this.sawLogin = false;
        this.offLoginSince = null;
        this.confirming = false; // LF-100686: logged in as far as we can tell, screen dark, input closed
        this.backSince = null; // LF-100686: since when a confirming page is off the portal's area again
        this.postLoginPages = 0; // LF-100686: how many post-login pages were logged (capped)
        this.ended = null;
        this.tab = null; // MED-1: the tab that attached first; only it may come back
        this.entered = false; // LF-1628: the robot started working inside the portal
        this.logout = {}; // LF-1628: portal → 'ok' | 'failed', filled by the robot or by end()
    }

    later(ms, fn) {
        const t = setTimeout(() => {
            this.timers.delete(t);
            fn();
        }, ms);
        t.unref?.();
        this.timers.add(t);
        return t;
    }

    clear(t) {
        if (!t) return;
        clearTimeout(t);
        this.timers.delete(t);
    }

    async start() {
        const { chromium } = await import('playwright-core');
        this.browserHandle = await this.launcher.launch(this.sid);
        this.browser = await chromium.connectOverCDP(this.browserHandle.cdp, { timeout: 20_000 });
        this.context = this.browser.contexts()[0];
        this.page = this.context.pages()[0] || (await this.context.newPage());
        this.cdp = await this.context.newCDPSession(this.page);
        await this.cdp.send('Emulation.setDeviceMetricsOverride', { width: VIEWPORT.width, height: VIEWPORT.height, deviceScaleFactor: 1, mobile: false });
        // the login phase shows ONE tab: anything else the portal opens is closed
        this.context.on('page', (p) => {
            if (this.state === 'waiting' || this.state === 'login') {
                this.log('popup_closed', { sid: this.sid, phase: this.state });
                p.close().catch(() => {});
            }
        });
        this.cdp.on('Page.screencastFrame', (f) => this.onFrame(f));
        // LF-100686: a new page is judged when it commits, not at the next poll
        this.page.on('framenavigated', (f) => {
            if (f === this.page.mainFrame()) this.watchLogin();
        });
        this.page.on('response', (r) => this.logPostLoginPage(r));
        await this.page.goto(loginStartUrl(this.portal, this.hosts), { waitUntil: 'load', timeout: 30_000 }).catch((e) => {
            this.log('login_page_slow', { sid: this.sid, reason: safeErrorNote(e) });
        });
        this.state = 'waiting';
        this.log('session_ready', { sid: this.sid, step: this.portal });
        this.attachTimer = this.later(this.timeouts.attach, () => this.fail('client_never_connected'));
        this.loginTimer = this.later(this.timeouts.login, () => this.fail('login_timeout'));
        this.watchTimer = setInterval(() => this.watchLogin(), this.timeouts.poll);
        this.watchTimer.unref?.();
    }

    /**
     * The server checked the ticket. MED-1 (review of #805): ONE socket per
     * session — a second one is refused while the first is open (it never
     * replaces it), and once a tab has attached only tickets minted for that
     * same tab (its per-tab secret, which only the tab that started the
     * session holds) can come back after a disconnect.
     */
    attach(ws, tab) {
        if (this.state !== 'waiting' && this.state !== 'login') {
            ws.close(4410, 'session_over');
            return false;
        }
        if (this.ws && this.ws.readyState <= 1) {
            this.log('attach_refused', { sid: this.sid, reason: 'in_use' });
            ws.close(4409, 'in_use');
            return false;
        }
        if (typeof tab !== 'string' || !/^[a-f0-9]{16,64}$/.test(tab) || (this.tab !== null && tab !== this.tab)) {
            this.log('attach_refused', { sid: this.sid, reason: 'other_tab' });
            ws.close(4403, 'other_tab');
            return false;
        }
        this.tab = tab;
        this.ws = ws;
        this.clear(this.attachTimer);
        this.clear(this.reconnectTimer);
        const first = this.state === 'waiting';
        this.state = 'login';
        this.send({ type: 'viewport', width: VIEWPORT.width, height: VIEWPORT.height });
        // LF-100686: a client coming back while the login is being confirmed gets no screen
        this.send(this.confirming ? { type: 'phase', phase: 'confirming' } : { type: 'phase', phase: 'login', portal: this.portal });
        ws.on('message', (data, isBinary) => this.onMessage(data, isBinary));
        ws.on('close', () => this.onSocketClose(ws));
        ws.on('error', () => {});
        this.touch();
        if (!this.confirming) this.startScreencast();
        if (first) this.notify('streaming', {}).catch(() => {});
        this.log('client_attached', { sid: this.sid });
        return true;
    }

    startScreencast() {
        this.cdp
            .send('Page.startScreencast', { format: 'jpeg', quality: 60, maxWidth: VIEWPORT.width, maxHeight: VIEWPORT.height, everyNthFrame: 1 })
            .catch(() => {});
    }

    send(obj) {
        if (this.ws && this.ws.readyState === 1) this.ws.send(JSON.stringify(obj));
    }

    onFrame({ data, sessionId }) {
        // LF-100686: the page may have moved on since the last check; judge it now, before any frame goes
        if (this.state === 'login' && !this.confirming) this.watchLogin();
        // forwarded and dropped: a frame is never written anywhere
        if (this.state === 'login' && !this.confirming && this.ws && this.ws.readyState === 1 && this.ws.bufferedAmount < 4 * 1024 * 1024) {
            this.ws.send(Buffer.from(data, 'base64'), { binary: true });
        }
        this.cdp.send('Page.screencastFrameAck', { sessionId }).catch(() => {});
    }

    touch() {
        this.clear(this.idleTimer);
        this.idleTimer = this.later(this.timeouts.idle, () => this.fail('idle_timeout'));
    }

    onMessage(data, isBinary) {
        if (isBinary || this.state !== 'login') return; // input is closed outside the login phase
        const msg = parseMessage(data);
        if (!msg) return;
        // LF-100686: while the login is being confirmed the client can only cancel or say «Já entrei»
        if (this.confirming && msg.t !== 'cancel' && msg.t !== 'done') return;
        if (msg.t === 'done') {
            // LOW-6: only once the portal really left its login page
            let url = '';
            try {
                url = this.page.url();
            } catch {
                /* closed */
            }
            if (!this.sawLogin || isLoginUrl(url, this.portal, this.hosts) || !looksAuthenticated(url, this.portal, this.hosts)) {
                this.log('client_says_logged_in_refused', { sid: this.sid });
                this.send({ type: 'notice', reason: 'still_on_login' });
                return;
            }
            this.log('client_says_logged_in', { sid: this.sid });
            this.beginCollect('client');
            return;
        }
        if (msg.t === 'cancel') {
            this.fail('cancelled_by_client');
            return;
        }
        const cmds = toCdp(msg);
        if (!cmds) return;
        this.inputCount += 1; // a count, never the content
        this.touch();
        for (const [method, params] of cmds) this.cdp.send(method, params).catch(() => {});
    }

    onSocketClose(ws) {
        if (ws !== this.ws) return;
        this.ws = null;
        if (this.state === 'login') {
            this.cdp.send('Page.stopScreencast').catch(() => {});
            this.reconnectTimer = this.later(this.timeouts.reconnect, () => this.fail('client_left'));
        }
    }

    watchLogin() {
        if (this.state !== 'waiting' && this.state !== 'login') return;
        let url;
        try {
            url = this.page.url();
        } catch {
            return;
        }
        const onLogin = isLoginUrl(url, this.portal, this.hosts);
        if (onLogin) this.sawLogin = true;
        // only a session that went THROUGH the login page counts as logged in
        if (onLogin || this.state !== 'login' || !this.sawLogin || !looksAuthenticated(url, this.portal, this.hosts)) {
            this.offLoginSince = null;
            // LF-100686: back on the login page for a while → the client takes over again. A short SSO
            // bounce (checkStatus) comes back on its own and does not flash the screen; any other page
            // off the portal's area stays covered.
            if (this.confirming && onLogin) {
                if (this.backSince === null) this.backSince = Date.now();
                else if (Date.now() - this.backSince >= this.timeouts.authStable) this.resumeLogin();
            } else {
                this.backSince = null;
            }
            return;
        }
        this.backSince = null;
        this.enterConfirming();
        if (this.offLoginSince === null) {
            this.offLoginSince = Date.now();
            return;
        }
        if (Date.now() - this.offLoginSince >= this.timeouts.authStable) this.beginCollect('detected');
    }

    /** LF-100686: the first moment on the portal's area: screen dark and input closed, before any frame of it goes. */
    enterConfirming() {
        if (this.confirming || this.state !== 'login') return;
        this.confirming = true;
        this.cdp.send('Page.stopScreencast').catch(() => {});
        this.send({ type: 'phase', phase: 'confirming' });
        this.log('login_confirming', { sid: this.sid });
    }

    /** LF-100686: the portal went back to its login page: the screen and input come back. */
    resumeLogin() {
        if (!this.confirming || this.state !== 'login') return;
        this.confirming = false;
        this.backSince = null;
        this.send({ type: 'phase', phase: 'login', portal: this.portal });
        if (this.ws) this.startScreencast();
        this.touch();
        this.log('login_resumed', { sid: this.sid });
    }

    /**
     * LF-100686: the pages the portal lands on after the login (the AT's own error page included):
     * a page on the portal's area, or any page that answered with an error status. Host + path +
     * HTTP status, never the query string (safePath). Pages the client walks through before the
     * login (other ways in, redirect hops) are not logged, so they cannot use up the cap.
     */
    logPostLoginPage(resp) {
        if (!this.sawLogin || this.postLoginPages >= 5 || (this.state !== 'waiting' && this.state !== 'login')) return;
        try {
            const req = resp.request();
            if (!req.isNavigationRequest() || req.frame() !== this.page.mainFrame()) return;
            const url = resp.url();
            if (isLoginUrl(url, this.portal, this.hosts)) return;
            if (!looksAuthenticated(url, this.portal, this.hosts) && resp.status() < 400) return;
            this.postLoginPages += 1;
            this.log('post_login_page', { sid: this.sid, path: url, status: resp.status() });
        } catch {
            /* a page that went away */
        }
    }

    async beginCollect(how) {
        if (this.state !== 'login') return;
        this.state = 'collecting';
        this.entered = true;
        // input closed and screen dark BEFORE the robot moves
        for (const t of [this.idleTimer, this.loginTimer, this.reconnectTimer]) this.clear(t);
        clearInterval(this.watchTimer);
        await this.cdp.send('Page.stopScreencast').catch(() => {});
        this.send({ type: 'phase', phase: 'collecting' });
        this.log('authenticated', { sid: this.sid, reason: how, count: this.inputCount });
        this.notify('authenticated', { how }).catch(() => {});
        this.collectTimer = this.later(this.timeouts.collect, () => this.fail('collect_timeout'));

        let outDir;
        try {
            outDir = await fs.mkdtemp(path.join(os.tmpdir(), `lf1560-out-${process.pid}-`));
            await fs.chmod(outDir, 0o700);
            this.outDir = outDir;
            const { manifest, browser } = await runRobot({
                cdp: this.browserHandle.cdp,
                docs: this.docs,
                outDir,
                allowIssue: this.allowIssue,
                hosts: this.hosts,
                timeouts: this.robotTimeouts,
                year: this.year,
                log: this.log,
                expectNifHmac: this.expectNifHmac,
                identityKey: this.identityKey,
                logoutReport: this.logout,
            });
            await browser.close().catch(() => {});
            if (this.state !== 'collecting') return; // timed out meanwhile
            // LOW-4: the robot is done; a late collect timer must never discard this result
            this.clear(this.collectTimer);
            this.state = 'delivering';
            const files = {};
            for (const r of manifest.results) {
                if (r.status === 'ok' && r.file) files[r.file] = (await fs.readFile(path.join(outDir, r.file))).toString('base64');
            }
            const summary = manifest.results.map((r) => ({ doc: r.doc, part: r.part ?? null, status: r.status }));
            await this.notify('result', { manifest, files });
            this.send({ type: 'phase', phase: 'done', results: summary });
            await this.end('done', null);
        } catch (e) {
            if (this.state === 'collecting' || this.state === 'delivering') await this.fail(this.state === 'delivering' ? 'result_not_delivered' : 'robot_error', safeErrorNote(e));
        }
    }

    async fail(reason, detail = null) {
        if (this.ended) return this.ended;
        const phase = this.state;
        this.log('session_failed', { sid: this.sid, reason, phase, step: detail || undefined });
        this.send({ type: 'phase', phase: 'ended', reason });
        await this.notify('failed', { reason, phase }).catch(() => {});
        return this.end('failed', reason);
    }

    /**
     * LF-1628: before the browser goes, end the portal session when the robot
     * entered but did not log out (a collect timeout, a crash) or when the
     * client got in and the session ended before the robot started (a login
     * timeout right after the login). At most 10 s; the outcome goes to the
     * platform in the `closed` callback.
     */
    async ensureLoggedOut() {
        if (this.portal in this.logout || !this.page || !this.context) return;
        let url = '';
        try {
            url = this.page.isClosed() ? '' : this.page.url();
        } catch {
            /* closed */
        }
        // as in watchLogin: only a page that went THROUGH the login counts as logged in
        if (!this.entered && !(this.sawLogin && looksAuthenticated(url, this.portal, this.hosts))) return;
        try {
            if (this.page.isClosed()) this.page = await this.context.newPage();
            await this.page.goto(logoutUrl(this.portal, this.hosts), { waitUntil: 'load', timeout: 10_000 });
            this.logout[this.portal] = 'ok';
            this.log('logout', { sid: this.sid, step: this.portal, reason: 'on_end' });
        } catch (e) {
            this.logout[this.portal] = 'failed';
            this.log('logout_failed', { sid: this.sid, step: this.portal, reason: safeErrorNote(e) });
        }
    }

    /** Destroys everything; idempotent. */
    end(state, reason) {
        if (this.ended) return this.ended;
        this.ended = (async () => {
            const was = this.state;
            this.state = state;
            for (const t of [...this.timers]) this.clear(t);
            clearInterval(this.watchTimer);
            if (this.ws) {
                try {
                    this.ws.close(1000, state);
                } catch {
                    /* closed */
                }
            }
            this.ws = null;
            await this.ensureLoggedOut().catch(() => {});
            await this.browser?.close().catch(() => {});
            await this.browserHandle?.kill().catch(() => {});
            if (this.outDir) await fs.rm(this.outDir, { recursive: true, force: true }).catch(() => {});
            this.log('session_destroyed', { sid: this.sid, phase: was, reason: reason || state, count: this.inputCount });
            // the slot is free before the (retried) callback: a slow platform never keeps the service busy
            this.onEnd(this);
            await this.notify('closed', {
                state,
                reason: reason || null,
                entered: this.entered,
                logout: this.logout[this.portal] || 'none',
            }).catch(() => {});
        })();
        return this.ended;
    }
}
