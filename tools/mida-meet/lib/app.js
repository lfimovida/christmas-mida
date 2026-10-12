// The worker as a value: Express app + HTTP server + websockets + the meeting registry.
// server.js runs it for real; tests build it with fake Recall/Azure deps and drive polling by hand.
//   /api/meetings…       platform API (bearer MIDA_MEET_WORKER_TOKEN)      /healthz   liveness + meeting counts
//   /webhook/recall      Recall realtime webhook                          /ws/recall Recall realtime websocket
//   /avatar?s=&t=        Recall output-media page (per-meeting token)     /ws/avatar avatar page <-> worker
//   /                    legacy admin panel, only with MIDA_MEET_LEGACY_ADMIN=1 (basic auth)
import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { fileURLToPath } from 'node:url';
import express from 'express';
import { WebSocketServer } from 'ws';
import { config } from './config.js';
import * as store from './store.js';
import { VARIANTS, buildCreateBotPayload, lastStatus } from './recall.js';
import { Meeting, newSid, newToken, defaultDeps, platformStatus } from './meeting.js';
import { bestTranscript, transcriptText, reportMarkdown } from './report.js';
import { kbSize, reloadKb } from './kb.js';
import { legacyAdminRouter } from './legacy-admin.js';

const here = path.dirname(fileURLToPath(import.meta.url));
const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const ACTIONS = ['mute', 'unmute', 'suggestions_on', 'suggestions_off', 'leave', 'say', 'simulate'];
const ARTIFACTS = ['recording', 'transcript', 'minutes'];

/** The platform's meeting uuid is the key; on disk it becomes the sid (hex, no dashes). */
export const sidForUuid = (uuid) => String(uuid).toLowerCase().replace(/-/g, '');

/** Constant-time compare (hashing first so neither the content nor the length leaks through timing). */
export const safeEq = (a, b) => {
    const h = (v) => crypto.createHash('sha256').update(String(v ?? '')).digest();
    const same = crypto.timingSafeEqual(h(a), h(b));
    return same && a != null && String(a) !== ''; // an unset secret never matches
};

// Hosts a callback or join URL must never point at (cloud metadata, link-local).
const BLOCKED_HOST = /^(169\.254\.\d+\.\d+|\[?fe80:.*|\[?fd00:ec2::254\]?|100\.100\.100\.200|metadata(\.google\.internal)?|metadata\.azure\.com)$/i;
const LOCAL_HOST = /^(127\.0\.0\.1|localhost|\[::1\])$/i;

/** https only; http only for 127.0.0.1/localhost with MIDA_MEET_ALLOW_HTTP=1; never link-local/metadata. */
export function urlProblem(value) {
    if (typeof value !== 'string' || value.length > 2000 || /\s/.test(value)) return 'url required';
    let u;
    try { u = new URL(value); } catch { return 'not a url'; }
    if (u.username || u.password) return 'no credentials in the url';
    if (BLOCKED_HOST.test(u.hostname)) return 'host not allowed';
    if (u.protocol === 'https:') return null;
    if (u.protocol === 'http:' && config.allowHttp && LOCAL_HOST.test(u.hostname)) return null;
    return 'https required';
}

export function createWorker({ deps = defaultDeps(), invites = null } = {}) {
    const meetings = new Map(store.loadAllMetas().map((m) => [m.sid, new Meeting(m, deps)]));
    // Never match a missing bot id: an event without one must not land on a meeting whose bot failed.
    const findByBot = (botId) => (botId ? [...meetings.values()].find((m) => m.meta.botId === botId) : null);
    const avatarUrlFor = (meta) => `${config.publicUrl}/avatar?s=${meta.sid}&t=${meta.avatarToken}${meta.gpu ? '' : '&mode=2d'}`;

    /** Create a Meeting and its Recall bot (now, or scheduled when joinAt is > 10 min ahead). */
    async function launchMeeting({ meetingUrl, gpu, proactive, joinAt = null, invite = null, platform = null }) {
        const sid = platform ? sidForUuid(platform.uuid) : newSid();
        const meta = {
            sid, meetingUrl, createdAt: new Date().toISOString(), avatarToken: newToken(),
            gpu, proactive, muted: false, status: 'created', joinAt, invite,
        };
        if (platform) {
            Object.assign(meta, {
                uuid: platform.uuid.toLowerCase(), title: platform.title, platform: platform.platform, language: platform.language,
                callbackUrl: platform.callbackUrl, callbackToken: platform.callbackToken, muted: !!platform.muted,
            });
        }
        const previous = meetings.get(sid);
        if (previous) {
            // A new bot for a uuid whose meeting failed: the old session's files move to sessions/<n>/ so the
            // artifacts and minutes of the new session never mix with the old ones (the outbox stays).
            previous.close();
            const n = store.archiveSession(sid);
            console.log(`[${sid}] previous session archived as sessions/${n}`);
        }
        store.undelete(sid);
        const m = new Meeting(meta, deps);
        meetings.set(sid, m);
        meta.creating = true;
        try {
            const bot = await deps.recall.createBot(buildCreateBotPayload({ meetingUrl, sid, avatarUrl: avatarUrlFor(meta), gpu, joinAt }));
            delete meta.creating;
            meta.botId = bot.id;
            console.log(`[${sid}] bot created ${bot.id}${joinAt ? ' join_at ' + joinAt : ''}`);
            m.onStatus(lastStatus(bot)?.code || (joinAt ? 'scheduled' : 'ready'));
        } catch (e) {
            delete meta.creating;
            meta.error = e.message.slice(0, 500);
            console.error(`[${sid}] create bot failed: ${e.message}`);
            m.error('create bot failed: ' + e.message);
            m.onStatus('error');
        }
        return m;
    }

    /** Cancel a not-yet-joined bot (scheduled bots can be deleted; a bot already in a call is told to leave). */
    async function cancelMeeting(sid, reason) {
        const m = meetings.get(sid);
        if (!m || !m.meta.botId || ['done', 'fatal', 'error', 'cancelled'].includes(m.meta.status)) return;
        try {
            await deps.recall.deleteBot(m.meta.botId);
        } catch (e) {
            try { await deps.recall.leaveCall(m.meta.botId); } catch { /* bot already gone */ }
        }
        m.meta.error = reason;
        m.onStatus('cancelled');
        console.log(`[${sid}] bot cancelled: ${reason}`);
    }

    const app = express();
    app.disable('x-powered-by');
    app.set('trust proxy', true);
    app.use((req, res, next) => { res.set('X-Robots-Tag', 'noindex, nofollow'); next(); });

    /** Meetings holding a bot now (scheduled ones more than 10 min ahead do not count). */
    const activeCount = (except = null) => [...meetings.values()].filter((m) => m !== except
        && ['joining', 'live'].includes(platformStatus(m.meta.status))
        && !(m.meta.joinAt && Date.parse(m.meta.joinAt) - Date.now() > 10 * 60 * 1000)).length;

    function deleteMeeting(m, why) {
        m.dispose();
        meetings.delete(m.sid);
        store.remove(m.sid);
        console.log(`[${m.sid}] deleted (${why})`);
    }

    /** Retention: meetings ended|failed for longer than MIDA_MEET_RETENTION_DAYS lose their files. */
    function sweep(now = Date.now()) {
        const limit = config.retentionDays * 86400000;
        let n = 0;
        for (const m of [...meetings.values()]) {
            if (!['ended', 'failed'].includes(platformStatus(m.meta.status))) continue;
            const since = Date.parse(m.meta.endedAt || m.meta.statusAt || m.meta.createdAt || '');
            if (Number.isNaN(since) || now - since < limit) continue;
            deleteMeeting(m, `retention ${config.retentionDays} days`);
            n++;
        }
        return n;
    }

    app.get('/healthz', (req, res) => {
        const statuses = [...meetings.values()].map((m) => platformStatus(m.meta.status));
        const kb = kbSize();
        res.json({
            ok: true,
            kb_chunks: kb,
            kb_empty: kb === 0,
            meetings: {
                live: statuses.filter((s) => s === 'live').length,
                joining: statuses.filter((s) => s === 'joining').length,
                total: statuses.length,
            },
        });
    });

    // ---------- platform API (bearer) ----------
    const api = express.Router();
    api.use((req, res, next) => {
        const [scheme, token] = (req.headers.authorization || '').split(' ');
        if (config.workerToken && scheme === 'Bearer' && safeEq(token, config.workerToken)) return next();
        res.set('WWW-Authenticate', 'Bearer realm="mida-meet"').status(401).json({ error: 'unauthorized' });
    });
    api.use(express.json({ limit: '256kb' }));

    const byUuid = (req, res) => {
        const uuid = String(req.params.uuid || '');
        const m = UUID_RE.test(uuid) ? meetings.get(sidForUuid(uuid)) : null;
        if (!m || !m.meta.uuid) res.status(404).json({ error: 'meeting not found' });
        return m && m.meta.uuid ? m : null;
    };

    api.post('/meetings', async (req, res) => {
        const b = req.body || {};
        const o = b.options || {};
        const errors = {};
        if (!UUID_RE.test(String(b.uuid || ''))) errors.uuid = 'uuid required';
        const joinProblem = typeof b.join_url === 'string' && !b.join_url.startsWith('https://') ? 'https required' : urlProblem(b.join_url);
        if (joinProblem) errors.join_url = joinProblem; // meeting links are always https, even in local dev
        if (!VARIANTS.includes(b.variant)) errors.variant = `one of ${VARIANTS.join(', ')}`;
        const cbProblem = urlProblem(b.callback_url);
        if (cbProblem) errors.callback_url = cbProblem;
        if (typeof b.callback_token !== 'string' || !b.callback_token) errors.callback_token = 'required';
        if (b.language != null && !/^[a-z]{2}-[A-Z]{2}$/.test(String(b.language))) errors.language = 'like pt-PT';
        if (b.title != null && (typeof b.title !== 'string' || b.title.length > 200)) errors.title = 'string, max 200';
        if (b.join_at != null && Number.isNaN(Date.parse(b.join_at))) errors.join_at = 'ISO date';
        if (Object.keys(errors).length) return res.status(422).json({ error: 'invalid', errors });

        const existing = meetings.get(sidForUuid(b.uuid));
        if (existing && platformStatus(existing.meta.status) !== 'failed') {
            if (existing.meta.meetingUrl !== b.join_url) return res.status(409).json({ error: 'uuid already used for another join_url' });
            // Idempotent retry from the platform: no second bot. The platform may have rotated its callback
            // token (or URL) since: the retry carries the current ones.
            existing.updateCallback(b.callback_url, b.callback_token);
            // Recall still creating the bot (e.g. waiting out a 507): not known yet, ask again later.
            if (existing.meta.creating) return res.status(202).json({ status: 'joining', bot_id: null, existing: true });
            return res.status(201).json({ bot_id: existing.meta.botId || null, avatar_url: avatarUrlFor(existing.meta), existing: true });
        }
        if (activeCount(existing) >= config.maxMeetings) {
            return res.status(503).set('Retry-After', '60').json({ error: `worker busy: ${config.maxMeetings} meetings already joining or live` });
        }
        const m = await launchMeeting({
            meetingUrl: b.join_url, gpu: b.variant === 'web_gpu', proactive: o.proactive_chat !== false,
            joinAt: b.join_at ? new Date(b.join_at).toISOString() : null,
            platform: {
                uuid: b.uuid, title: b.title || null, platform: b.platform || null, language: b.language || config.speech.sttLanguage,
                callbackUrl: b.callback_url, callbackToken: b.callback_token, muted: o.mute === true,
            },
        });
        if (!m.meta.botId) return res.status(502).json({ error: 'recall: ' + (m.meta.error || 'create bot failed'), status: 'failed' });
        res.status(201).json({ bot_id: m.meta.botId, avatar_url: avatarUrlFor(m.meta) });
    });

    // Retention, platform side: once the platform copied the artifacts it deletes the worker's copy.
    api.delete('/meetings/:uuid', (req, res) => {
        const m = byUuid(req, res);
        if (!m) return;
        if (!['ended', 'failed'].includes(platformStatus(m.meta.status))) {
            return res.status(409).json({ error: 'meeting still joining or live: leave first' });
        }
        deleteMeeting(m, 'platform DELETE');
        res.status(204).end();
    });

    api.post('/kb/reload', (req, res) => {
        try {
            res.json({ ok: true, kb_chunks: reloadKb() });
        } catch (e) {
            res.status(500).json({ error: 'kb.json unreadable: ' + e.message.slice(0, 200), kb_chunks: kbSize() });
        }
    });

    api.get('/meetings/:uuid', (req, res) => {
        const m = byUuid(req, res);
        if (m) res.json(m.state());
    });

    api.post('/meetings/:uuid/actions', async (req, res) => {
        const m = byUuid(req, res);
        if (!m) return;
        const action = String(req.body?.action || '');
        const text = String(req.body?.text || '').trim().slice(0, 600);
        if (!ACTIONS.includes(action)) return res.status(422).json({ error: `action must be one of ${ACTIONS.join(', ')}` });
        if ((action === 'say' || action === 'simulate') && !text) return res.status(422).json({ error: 'text required' });
        try {
            switch (action) {
                case 'mute': if (!m.meta.muted) m.silence('plataforma'); break;
                case 'unmute': if (m.meta.muted) m.resume('plataforma'); break;
                case 'suggestions_on': m.setSuggestions(true, 'plataforma'); break;
                case 'suggestions_off': m.setSuggestions(false, 'plataforma'); break;
                case 'leave': await m.leave(); break;
                case 'say': m.enqueueSpeak(text); break;
                // Feeds a "heard" utterance through exactly the same decision path as live STT.
                case 'simulate': await m.handleUtterance(String(req.body?.speaker || 'Teste').trim().slice(0, 60), text); break;
                default: break;
            }
        } catch (e) {
            return res.status(502).json({ error: e.message.slice(0, 300) });
        }
        res.json({ ok: true, state: m.state() });
    });

    api.get('/meetings/:uuid/artifacts/:kind', (req, res) => {
        const m = byUuid(req, res);
        if (!m) return;
        const kind = req.params.kind;
        if (!ARTIFACTS.includes(kind)) return res.status(404).json({ error: 'unknown artifact' });
        res.set('Cache-Control', 'no-store');
        if (kind === 'recording') {
            const p = m.meta.recording && store.file(m.sid, m.meta.recording);
            if (!p || !fs.existsSync(p)) return res.status(404).json({ error: 'no recording yet' });
            return res.type('video/mp4').sendFile(path.resolve(p));
        }
        if (kind === 'transcript') {
            const { lines, source } = bestTranscript(m.sid, m.meta);
            if (!lines.length) return res.status(404).json({ error: 'no transcript yet' });
            return res.set('X-Transcript-Source', encodeURIComponent(source)).type('text/plain; charset=utf-8').send(transcriptText(lines));
        }
        const r = store.readJson(m.sid, 'report.json');
        if (!r) return res.status(404).json({ error: 'no minutes yet' });
        res.type('text/markdown; charset=utf-8').send(reportMarkdown(r, m.meta));
    });

    app.use('/api', api);

    // ---------- public: Recall webhooks ----------
    app.post('/webhook/recall', express.json({ limit: '5mb' }), (req, res) => {
        // Recall does not sign these: the secret in the URL is the gate.
        if (!safeEq(req.query.token, config.webhookSecret)) return res.status(401).send('unauthorized');
        res.sendStatus(200);
        const msg = req.body || {};
        const m = findByBot(msg.data?.bot?.id) || meetings.get(String(req.query.sid || ''));
        if (m) {
            try { m.onRecallEvent(msg); } catch (e) { console.error('webhook handler', e.message); }
        }
    });

    // ---------- public, token-gated: avatar page + its static assets ----------
    const avatarOk = (q) => {
        const m = meetings.get(String(q.s || ''));
        return m && m.avatarAllowed() && safeEq(q.t, m.meta.avatarToken) ? m : null;
    };
    app.get('/avatar', (req, res) => {
        if (!avatarOk(req.query)) return res.status(403).send('forbidden');
        res.set('Cache-Control', 'no-store');
        res.sendFile(path.join(here, '..', 'public', 'avatar.html'));
    });
    app.use('/static', express.static(path.join(here, '..', 'public'), { maxAge: '1h', index: false }));
    app.use('/vendor/three', express.static(path.join(here, '..', 'node_modules', 'three'), { maxAge: '7d', index: false }));
    app.use('/assets', express.static(config.assetsDir, { maxAge: '1h', index: false }));

    // ---------- legacy admin panel (prototype UI), off unless MIDA_MEET_LEGACY_ADMIN=1 ----------
    if (config.legacyAdmin) {
        app.use(legacyAdminRouter({ meetings, launchMeeting, invites: () => worker.invites }));
    }

    // ---------- websockets ----------
    const server = http.createServer(app);
    const wss = new WebSocketServer({ noServer: true, maxPayload: 8 * 1024 * 1024 });

    server.on('upgrade', (req, socket, head) => {
        const url = new URL(req.url, 'http://x');
        const q = Object.fromEntries(url.searchParams);
        let kind = null, meeting = null;
        if (url.pathname === '/ws/recall' && safeEq(q.token, config.webhookSecret)) {
            kind = 'recall';
            meeting = meetings.get(q.sid || '') || null;
        } else if (url.pathname === '/ws/avatar' && (meeting = avatarOk(q))) {
            kind = 'avatar';
        }
        if (!kind) {
            socket.write('HTTP/1.1 401 Unauthorized\r\nConnection: close\r\n\r\n');
            return socket.destroy();
        }
        wss.handleUpgrade(req, socket, head, (ws) => {
            if (kind === 'recall') {
                console.log(`[${q.sid}] recall websocket connected`);
                ws.on('message', (raw) => {
                    let msg;
                    try { msg = JSON.parse(raw.toString()); } catch { return; }
                    const m = findByBot(msg.data?.bot?.id) || meeting;
                    if (m) {
                        try { m.onRecallEvent(msg); } catch (e) { console.error('recall ws handler', e.message); }
                    }
                });
                ws.on('close', () => console.log(`[${q.sid}] recall websocket closed`));
            } else {
                meeting.addAvatar(ws);
                ws.on('message', (raw) => {
                    try { meeting.onAvatarMessage(JSON.parse(raw.toString())); } catch { /* ignore junk */ }
                });
                ws.on('close', () => meeting.removeAvatar(ws));
                const ping = setInterval(() => ws.readyState === 1 && ws.ping(), 20000);
                ws.on('close', () => clearInterval(ping));
            }
        });
    });

    // ---------- lifecycle polling: each meeting on its own, so a slow one never holds the others ----------
    function pollAll() {
        const runs = [];
        for (const m of meetings.values()) {
            if (m.polling) continue;
            m.polling = m.poll()
                .catch((e) => console.error(`[${m.sid}] poll: ${e.message.slice(0, 200)}`))
                .finally(() => { m.polling = null; });
            runs.push(m.polling);
        }
        return Promise.all(runs);
    }
    let pollTimer = null;
    if (config.pollMs > 0) pollTimer = setInterval(pollAll, config.pollMs);
    let sweepTimer = null;
    if (config.pollMs > 0) {
        sweep();
        sweepTimer = setInterval(() => sweep(), 24 * 60 * 60 * 1000);
        sweepTimer.unref?.();
    }

    const worker = {
        app, server, meetings, launchMeeting, cancelMeeting, pollAll, sweep, invites,
        byUuid: (uuid) => meetings.get(sidForUuid(uuid)),
        listen: (port = config.port) => new Promise((r) => server.listen(port, () => r(server.address().port))),
        async close() {
            if (pollTimer) clearInterval(pollTimer);
            if (sweepTimer) clearInterval(sweepTimer);
            for (const m of meetings.values()) m.close();
            for (const c of wss.clients) c.terminate();
            await new Promise((r) => server.close(() => r()));
        },
    };
    return worker;
}
