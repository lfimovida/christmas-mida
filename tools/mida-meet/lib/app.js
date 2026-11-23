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
import { requireAuthorization, authorizationValid, mediaAuthorized, syntheticAuthorization, PROVIDER_CAPTURE_HOLD } from './authorization.js';
import { bestTranscript, transcriptText, reportMarkdown } from './report.js';
import { kbSize, reloadKb } from './kb.js';
import { legacyAdminRouter } from './legacy-admin.js';
import { assetAvailability, THREE_FILES } from './assets.js';
import { createRecallPurge } from './recall-purge.js';

const here = path.dirname(fileURLToPath(import.meta.url));
const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const ACTIONS = ['mute', 'unmute', 'suggestions_on', 'suggestions_off', 'leave', 'say', 'simulate', 'retry_minutes', 'start_capture', 'stop_capture'];
const ARTIFACTS = ['recording', 'transcript', 'minutes'];
const GENERATION_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
/** A JSON scalar as a string; objects and arrays read as absent instead of being coerced (String() can throw). */
const scalar = (v) => (v == null || typeof v === 'object' ? '' : String(v));
/** Express 4 does not catch async rejections: hand them to the error handler instead of ending the process. */
const safe = (fn) => (req, res, next) => Promise.resolve(fn(req, res, next)).catch(next);

export function recallSignatureOk(req, raw = Buffer.from(JSON.stringify(req.body || {}))) {
    const id = req.headers['webhook-id'];
    const ts = req.headers['webhook-timestamp'];
    const sig = req.headers['webhook-signature'];
    if (typeof id !== 'string' || !/^[A-Za-z0-9_-]{1,200}$/.test(id)
        || typeof ts !== 'string' || !/^\d+$/.test(ts) || typeof sig !== 'string' || !sig) return false;
    const seconds = Number(ts);
    if (!Number.isFinite(seconds) || Math.abs(Date.now() / 1000 - seconds) > 300) return false;
    const secret = String(config.webhookSecret || '');
    if (!secret.startsWith('whsec_')) return false;
    if (!/^[A-Za-z0-9+/]+={0,2}$/.test(secret.slice(6))) return false;
    const key = Buffer.from(secret.slice(6), 'base64');
    if (key.length < 16) return false;
    const expected = crypto.createHmac('sha256', key).update(`${id}.${ts}.${raw.toString()}`).digest('base64');
    return sig.split(/\s+/).some((v) => { if (!/^v1,[A-Za-z0-9+/]+={0,2}$/.test(v)) return false; const b = Buffer.from(v.slice(3), 'base64'); const e = Buffer.from(expected, 'base64'); return b.length === e.length && crypto.timingSafeEqual(b, e); });
}

/** The platform's meeting uuid is the key; on disk it becomes the sid (hex, no dashes). */
export const sidForUuid = (uuid) => String(uuid).toLowerCase().replace(/-/g, '');

/** Constant-time compare (hashing first so neither the content nor the length leaks through timing). */
export const safeEq = (a, b) => {
    const h = (v) => crypto.createHash('sha256').update(String(v ?? '')).digest();
    const same = crypto.timingSafeEqual(h(a), h(b));
    return same && a != null && String(a) !== ''; // an unset secret never matches
};
export const unsignedRecallAllowed = () => config.allowUnsignedRecall && /^https?:\/\/(localhost|127\.0\.0\.1)(:\d+)?$/i.test(config.publicUrl);
function recallReplay(id, raw, commit = true) {
    if (typeof id !== 'string' || !/^[A-Za-z0-9_-]{1,200}$/.test(id)) return false;
    const p = path.join(config.dataDir, 'recall-deliveries.json'); const now = Date.now(); let map;
    try { map = JSON.parse(fs.readFileSync(p, 'utf8')); if (!map || typeof map !== 'object' || Array.isArray(map)) throw new Error('invalid replay cache'); }
    catch { if (fs.existsSync(p)) { console.error('Recall replay cache unavailable'); return false; } map = {}; }
    for (const [k, v] of Object.entries(map)) if (!v || v.expiresAt <= now) delete map[k];
    const hash = crypto.createHash('sha256').update(raw).digest('hex');
    if (map[id] && map[id].hash !== hash) return false;
    if (map[id]) return { duplicate: true };
    if (Object.keys(map).length >= 10000) return false;
    if (!commit) return { duplicate: false };
    map[id] = { hash, expiresAt: now + 300000 }; fs.mkdirSync(config.dataDir, { recursive: true }); store.writeFileAtomic(p, JSON.stringify(map)); return { duplicate: false };
}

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

export function callbackUrlProblem(value) {
    const problem = urlProblem(value);
    if (problem) return problem;
    const u = new URL(value);
    if (u.protocol === 'http:' && config.allowHttp && LOCAL_HOST.test(u.hostname)) return null;
    if (u.protocol !== 'https:' || !config.callbackOrigins.includes(u.origin)) return 'callback origin not allowed';
    return null;
}

export function createWorker({ deps = defaultDeps(), invites = null } = {}) {
    const meetings = new Map(store.loadAllMetas().map((m) => {
        if (!m.botId && m.creation?.status === 'pending') { m.creation = { ...m.creation, status: 'creation_unknown', recoveredAt: new Date().toISOString() }; m.status = 'created'; store.saveMeta(m); }
        return [m.sid, new Meeting(m, deps)];
    }));
    // Never match a missing bot id: an event without one must not land on a meeting whose bot failed.
    const findByBot = (botId) => (botId ? [...meetings.values()].find((m) => m.meta.botId === botId) : null);
    const avatarUrlFor = (meta) => `${config.publicUrl}/avatar?s=${meta.sid}&t=${meta.avatarToken}${meta.gpu ? '' : '&mode=2d'}`;

    /** Create a Meeting and its Recall bot (now, or scheduled when joinAt is > 10 min ahead). */
    async function launchMeeting({ meetingUrl, gpu, proactive, joinAt = null, invite = null, platform = null }) {
        const controlled = deps.syntheticOnly !== true || platform?.captureMode === 'controlled';
        if (controlled && (!platform || typeof deps.verifyCaptureAuthority !== 'function')) requireAuthorization({});
        const sid = platform ? sidForUuid(platform.uuid) : newSid();
        const meta = {
            sid, meetingUrl, createdAt: new Date().toISOString(), avatarToken: newToken(),
            gpu, proactive, muted: false, status: 'created', joinAt, invite,
            generation: platform?.generation || crypto.randomUUID(), creation: { status: 'pending', generation: platform?.generation || null, requestedAt: new Date().toISOString() },
        };
        if (deps.syntheticOnly === true) meta.authorization = syntheticAuthorization(meta.generation);
        if (!controlled) requireAuthorization(meta, { syntheticOnly: !!deps.syntheticOnly });
        if (platform) {
            Object.assign(meta, {
                uuid: platform.uuid.toLowerCase(), title: platform.title, platform: platform.platform, language: platform.language,
                callbackUrl: platform.callbackUrl, callbackToken: platform.callbackToken, muted: !!platform.muted,
            });
        }
        if (controlled) meta.captureMode = 'controlled';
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
        store.saveMeta(meta); // durable intent exists before the external side effect
        try {
            const permit = m.captureControl ? await m.captureControl.prepareJoin() : undefined;
            const bot = await deps.recall.createBot(buildCreateBotPayload({ meetingUrl, sid, avatarUrl: avatarUrlFor(meta), gpu, joinAt, generation: meta.generation }), permit);
            delete meta.creating;
            meta.botId = bot.id;
            meta.creation = { status: 'created', generation: meta.generation, botId: bot.id, createdAt: new Date().toISOString() };
            console.log(`[${sid}] bot created ${bot.id}${joinAt ? ' join_at ' + joinAt : ''}`);
            m.onStatus(lastStatus(bot)?.code || (joinAt ? 'scheduled' : 'ready'));
        } catch (e) {
            delete meta.creating;
            meta.error = e.message.slice(0, 500);
            const unknown = !e.status || e.status >= 500 || e.status === 'timeout';
            meta.creation = { status: unknown ? 'creation_unknown' : 'failed', generation: meta.generation, error: meta.error, at: new Date().toISOString() };
            if (!unknown && !meta.botId) {
                meta.artifacts = Object.fromEntries(ARTIFACTS.map((kind) => [kind, { status: 'not_produced', reason: 'bot_creation_rejected' }]));
            }
            console.error(`[${sid}] create bot failed (${meta.creation.status})`);
            m.error('create bot failed: ' + e.message);
            if (unknown) { meta.status = 'created'; m.save(); m.sendState(); }
            else m.onStatus('error');
            if (e.status === 423) throw e;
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
    const threeRoot = path.join(here, '..', 'node_modules', 'three');
    app.disable('x-powered-by');
    app.set('trust proxy', true);
    app.use((req, res, next) => { res.set('X-Robots-Tag', 'noindex, nofollow'); next(); });

    /** Meetings holding a bot now (scheduled ones more than 10 min ahead do not count). */
    const activeCount = (except = null) => [...meetings.values()].filter((m) => m !== except
        && ['joining', 'live'].includes(platformStatus(m.meta.status))
        && !(m.meta.joinAt && Date.parse(m.meta.joinAt) - Date.now() > 10 * 60 * 1000)).length;

    // LF-1845: Recall's copy goes once the platform holds a verified copy (artifact ACK, ended/failed).
    const recallPurge = createRecallPurge({ dir: config.dataDir, deleteMedia: (id) => deps.recall.deleteMedia(id) });
    function purgeAtRecall(m) {
        if (!config.recallDeleteMedia || !m.meta.botId || typeof deps.recall?.deleteMedia !== 'function' || !m.canDelete()) return;
        if (recallPurge.enqueue(m.meta.botId, m.sid)) recallPurge.runOnce();
    }

    function deleteMeeting(m, why) {
        purgeAtRecall(m);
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
            if (!m.canDelete()) {
                if (!m.meta.retentionBlockedAt) { m.meta.retentionBlockedAt = new Date(now).toISOString(); m.save(); console.warn(`[${m.sid}] retention blocked: artifact ACK incomplete`); }
                continue;
            }
            store.releaseReceipt(m.meta.uuid, m.meta.generation, m.meta.artifactAck);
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
            capture: { mode: deps.syntheticOnly === true ? 'synthetic' : 'held', reason: deps.syntheticOnly === true ? null : PROVIDER_CAPTURE_HOLD },
            kb_chunks: kb,
            kb_empty: kb === 0,
            meetings: {
                live: statuses.filter((s) => s === 'live').length,
                joining: statuses.filter((s) => s === 'joining').length,
                total: statuses.length,
            },
            // LF-1845: counts only (no bot ids / sids). failed > 0 = Recall media to delete by hand.
            recall_purge: { queued: Object.keys(recallPurge.pending()).length, failed: Object.keys(recallPurge.failed()).length },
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
    const generationGuard = (m, req, res) => {
        const g = req.body?.generation || req.query?.generation;
        if (typeof g !== 'string' || !GENERATION_RE.test(g) || g !== m.meta.generation) { res.status(409).json({ error: 'generation mismatch' }); return false; }
        return true;
    };

    api.post('/meetings', safe(async (req, res) => {
        const b = req.body || {};
        const o = b.options || {};
        const errors = {};
        if (!UUID_RE.test(scalar(b.uuid))) errors.uuid = 'uuid required';
        const joinProblem = typeof b.join_url === 'string' && !b.join_url.startsWith('https://') ? 'https required' : urlProblem(b.join_url);
        if (joinProblem) errors.join_url = joinProblem; // meeting links are always https, even in local dev
        if (!VARIANTS.includes(b.variant)) errors.variant = `one of ${VARIANTS.join(', ')}`;
        const cbProblem = callbackUrlProblem(b.callback_url);
        if (cbProblem) errors.callback_url = cbProblem;
        if (typeof b.callback_token !== 'string' || !b.callback_token) errors.callback_token = 'required';
        if (b.language != null && !/^[a-z]{2}-[A-Z]{2}$/.test(scalar(b.language))) errors.language = 'like pt-PT';
        if (b.title != null && (typeof b.title !== 'string' || b.title.length > 200)) errors.title = 'string, max 200';
        if (b.join_at != null && (typeof b.join_at !== 'string' || Number.isNaN(Date.parse(b.join_at)))) errors.join_at = 'ISO date';
        if (b.platform != null && typeof b.platform !== 'string') errors.platform = 'string';
        if (Object.keys(errors).length) return res.status(422).json({ error: 'invalid', errors });

        const existing = meetings.get(sidForUuid(b.uuid));
        const generation = scalar(b.generation);
        if (!GENERATION_RE.test(generation)) return res.status(422).json({ error: 'generation UUID required' });
        // Check before idempotent retries too: stored metadata cannot authorize real capture.
        const controlled = deps.syntheticOnly !== true || b.capture_mode === 'controlled' || !!existing?.captureControl;
        try {
            if (controlled) {
                if (typeof deps.verifyCaptureAuthority !== 'function' || existing?.captureControl?.snapshot().state === 'blocked') requireAuthorization({});
            } else requireAuthorization(existing?.meta || { generation, authorization: syntheticAuthorization(generation) }, deps);
        }
        catch (e) { return res.status(423).json({ error: e.message, error_code: e.code, authorization_status: existing?.meta.authorization?.status || 'pending' }); }
        if (store.readRelease(b.uuid.toLowerCase())) return res.status(409).json({ error_code: 'uuid_already_released' });
        if (!existing && store.hasMeta(sidForUuid(b.uuid))) return res.status(409).json({ error_code: 'stored_metadata_unavailable' });
        try {
            if (store.archivedGeneration(sidForUuid(b.uuid), generation)) return res.status(409).json({ error_code: 'generation_already_used' });
        } catch { return res.status(409).json({ error_code: 'stored_metadata_unavailable' }); }
        if (existing?.meta.generation === generation && platformStatus(existing.meta.status) === 'failed') {
            return res.status(409).json({ error_code: 'generation_already_failed' });
        }
        if (existing && existing.meta.generation !== generation && !existing.canDelete()) {
            return res.status(409).json({ error_code: 'previous_generation_not_acknowledged' });
        }
        if (existing && platformStatus(existing.meta.status) !== 'failed') {
            if (existing.meta.creation?.status === 'creation_unknown') return res.status(409).json({ error_code: 'creation_unknown' });
            if (existing.meta.generation !== generation) return res.status(409).json({ error_code: 'generation_already_used' });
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
        let m;
        try { m = await launchMeeting({
            meetingUrl: b.join_url, gpu: b.variant === 'web_gpu', proactive: o.proactive_chat !== false,
            joinAt: b.join_at ? new Date(b.join_at).toISOString() : null,
            platform: {
                uuid: b.uuid, title: b.title || null, platform: b.platform || null, language: b.language || config.speech.sttLanguage,
                callbackUrl: b.callback_url, callbackToken: b.callback_token, muted: o.mute === true,
                generation,
                captureMode: controlled ? 'controlled' : null,
            },
        }); } catch (e) { return res.status(e.status === 423 ? 423 : 502).json({ error: 'Admission not verified', error_code: e.code || PROVIDER_CAPTURE_HOLD }); }
        if (!m.meta.botId) return res.status(m.meta.creation?.status === 'creation_unknown' ? 503 : 502).json({ error_code: m.meta.creation?.status === 'creation_unknown' ? 'creation_unknown' : 'creation_failed', error: 'recall unavailable', status: 'failed' });
        res.status(201).json({ bot_id: m.meta.botId, avatar_url: avatarUrlFor(m.meta) });
    }));

    // Retention, platform side: once the platform copied the artifacts it deletes the worker's copy.
    api.delete('/meetings/:uuid', (req, res) => {
        const receipt = store.readRelease(req.params.uuid);
        const requestedGeneration = req.body?.generation || req.query.generation;
        if (receipt && receipt.generation === requestedGeneration) return res.status(204).end();
        const m = byUuid(req, res);
        if (!m) return;
        if (!generationGuard(m, req, res)) return;
        if (!['ended', 'failed'].includes(platformStatus(m.meta.status))) {
            return res.status(409).json({ error: 'meeting still joining or live: leave first' });
        }
        if (!m.canDelete()) return res.status(409).json({ error: 'artifacts not acknowledged for current generation' });
        store.releaseReceipt(m.meta.uuid, m.meta.generation, m.meta.artifactAck);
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

    api.post('/meetings/:uuid/reconcile', safe(async (req, res) => {
        const m = byUuid(req, res); if (!m) return;
        try { if (!m.captureControl) requireAuthorization(m.meta, deps); }
        catch (e) { return res.status(423).json({ error: e.message, error_code: e.code }); }
        if (m.meta.creation?.status !== 'creation_unknown') return res.status(409).json({ error_code: 'not_creation_unknown' });
        if (req.body?.generation !== m.meta.generation || !GENERATION_RE.test(String(req.body?.generation || ''))) return res.status(409).json({ error_code: 'generation_mismatch' });
        if (typeof req.body?.bot_id !== 'string' || !req.body.bot_id) return res.status(422).json({ error: 'bot_id required' });
        try {
            const bot = await deps.recall.getBot(req.body.bot_id);
            const md = bot?.metadata || {};
            if (md.app !== 'mida-meet' || md.sid !== m.sid || md.generation !== m.meta.generation) return res.status(409).json({ error_code: 'bot_identity_mismatch' });
            const bound = [...meetings.values()].find((x) => x !== m && x.meta.botId === req.body.bot_id);
            if (bound) return res.status(409).json({ error_code: 'bot_already_bound' });
            m.meta.botId = req.body.bot_id; m.meta.creation = { status: 'reconciled', generation: m.meta.generation, botId: req.body.bot_id, reconciledAt: new Date().toISOString() }; delete m.meta.creating; m.save();
            if (m.captureControl) {
                if (!Array.isArray(bot.recordings) || bot.recordings.length || lastStatus(bot)?.code === 'in_call_recording') {
                    m.captureControl.fail('unexpected_provider_capture');
                    m.sendState();
                    return res.status(409).json({ error_code: 'unexpected_provider_capture' });
                }
                // Reconcile identity, never grant capture or repeat creation.
                m.onStatus(lastStatus(bot)?.code || 'ready');
            }
            return res.json({ ok: true, bot_id: req.body.bot_id, state: m.state() });
        } catch (e) { return res.status(409).json({ error_code: 'bot_unavailable' }); }
    }));

    api.get('/meetings/:uuid', (req, res) => {
        const m = byUuid(req, res);
        if (m && generationGuard(m, req, res)) res.json(m.state());
    });

    api.get('/meetings/:uuid/manifest', (req, res) => {
        const m = byUuid(req, res); if (!m) return;
        if (!generationGuard(m, req, res)) return;
        res.json(m.manifest());
    });

    api.post('/meetings/:uuid/ack', (req, res) => {
        const m = byUuid(req, res); if (!m) return;
        try { m.ackManifest(req.body || {}); purgeAtRecall(m); res.json({ ok: true, manifest: m.manifest() }); }
        catch (e) { res.status(422).json({ error: e.message }); }
    });

    api.post('/meetings/:uuid/actions', safe(async (req, res) => {
        const m = byUuid(req, res);
        if (!m) return;
        if (!generationGuard(m, req, res)) return;
        const action = scalar(req.body?.action);
        if (!['mute', 'unmute', 'leave', 'start_capture', 'stop_capture'].includes(action)) {
            try {
                if (action !== 'retry_minutes' && !mediaAuthorized(m.meta, deps)) requireAuthorization({});
                requireAuthorization(m.meta, deps);
            }
            catch (e) { return res.status(423).json({ error: e.message, error_code: e.code }); }
        }
        const text = scalar(req.body?.text).trim().slice(0, 600);
        if (!ACTIONS.includes(action)) return res.status(422).json({ error: `action must be one of ${ACTIONS.join(', ')}` });
        if ((action === 'say' || action === 'simulate') && !text) return res.status(422).json({ error: 'text required' });
        if (action === 'retry_minutes' && req.body?.request_id != null && !/^[a-zA-Z0-9_-]{1,100}$/.test(scalar(req.body.request_id))) return res.status(422).json({ error: 'invalid request_id' });
        let retry;
        try {
            switch (action) {
                case 'start_capture':
                case 'stop_capture': {
                    if (!m.captureControl) return res.status(423).json({ error_code: PROVIDER_CAPTURE_HOLD });
                    if (action === 'start_capture') await m.captureControl.start(req.body);
                    else await m.captureControl.stop({ generation: req.body.generation, request_id: req.body.request_id });
                    m.sendState();
                    break;
                }
                case 'mute': if (!m.meta.muted) m.silence('plataforma'); break;
                case 'unmute': if (m.meta.muted) m.resume('plataforma'); break;
                case 'suggestions_on': m.setSuggestions(true, 'plataforma'); break;
                case 'suggestions_off': m.setSuggestions(false, 'plataforma'); break;
                case 'leave': await m.leave(); break;
                case 'say': m.enqueueSpeak(text); break;
                // Feeds a "heard" utterance through exactly the same decision path as live STT.
                case 'simulate': await m.handleUtterance((scalar(req.body?.speaker) || 'Teste').trim().slice(0, 60), text); break;
                case 'retry_minutes': retry = await m.retryMinutes(req.body?.request_id || null); break;
                default: break;
            }
        } catch (e) {
            return res.status([409, 422, 423].includes(e.status) ? e.status : 502).json({ error: e.message.slice(0, 300), error_code: e.code || 'worker_action_failed' });
        }
        res.json({ ok: true, state: m.state(), ...(retry ? { retry } : {}) });
    }));

    api.get('/meetings/:uuid/artifacts/:kind', (req, res) => {
        const m = byUuid(req, res);
        if (!m) return;
        if (!generationGuard(m, req, res)) return;
        const kind = req.params.kind;
        if (!ARTIFACTS.includes(kind)) return res.status(404).json({ error: 'unknown artifact' });
        res.set('Cache-Control', 'no-store');
        if (kind === 'recording') {
            const p = m.meta.recording && store.file(m.sid, m.meta.recording);
            if (!p || !fs.existsSync(p)) return res.status(404).json({ error: 'no recording yet' });
            return res.type(m.meta.recording.toLowerCase().endsWith('.mp3') ? 'audio/mpeg' : 'video/mp4').sendFile(path.resolve(p));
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

    // Last resort for an unexpected handler failure: a JSON 500 for this request, never a crash for all meetings.
    api.use((err, req, res, next) => {
        if (res.headersSent || err.status) return next(err); // body-parser 4xx keep their current reply
        console.error(`api ${req.method} ${req.path} failed: ${String(err.message).slice(0, 200)}`);
        res.status(500).json({ error: 'worker request failed', error_code: 'worker_request_failed' });
    });
    app.use('/api', api);

    // ---------- public: Recall webhooks ----------
    app.post('/webhook/recall', express.json({ limit: '5mb', verify: (req, _res, buf) => { req.rawBody = Buffer.from(buf); } }), (req, res) => {
        // Verify the raw body before dispatch; local unsigned mode is explicitly opt-in.
        const signed = recallSignatureOk(req, req.rawBody);
        if (!signed && !(unsignedRecallAllowed() && safeEq(req.query.token, config.webhookSecret))) return res.status(401).send('unauthorized');
        const msg = req.body || {};
        const m = findByBot(msg.data?.bot?.id);
        if (!m || String(req.query.sid || '') !== m.sid || req.query.generation !== m.meta.generation) return res.status(400).send('binding mismatch');
        if (signed) { const replay = recallReplay(req.headers['webhook-id'], req.rawBody || Buffer.alloc(0), false); if (!replay) return res.status(401).send('unauthorized'); if (replay.duplicate) return res.sendStatus(200); }
        try {
            m.onRecallEvent(msg);
            // The handler is synchronous: failed dispatches remain retryable.
            if (signed) recallReplay(req.headers['webhook-id'], req.rawBody || Buffer.alloc(0));
        } catch { return res.sendStatus(500); }
        res.sendStatus(200);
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
    app.use('/vendor/three', (req, res, next) => {
        if (!THREE_FILES.includes(req.path.slice(1))) return res.status(404).end();
        if (!assetAvailability(config.assetsDir, threeRoot).three) return res.status(404).end();
        res.set('Cache-Control', 'no-store');
        next();
    }, express.static(threeRoot, { maxAge: 0, index: false }));
    app.use('/assets', (req, res, next) => {
        // Test the path first: an unknown /assets path must not trigger any file read.
        if (req.path !== '/mida.glb' && req.path !== '/mida-fallback.png') return res.status(404).end();
        const available = assetAvailability(config.assetsDir, threeRoot);
        if (req.path === '/mida.glb' ? !available.three : !available.fallback) return res.status(404).end();
        res.set('Cache-Control', 'no-store');
        next();
    }, express.static(config.assetsDir, { maxAge: 0, index: false }));

    // ---------- legacy admin panel (prototype UI), off unless MIDA_MEET_LEGACY_ADMIN=1 ----------
    if (config.legacyAdmin) {
        app.use(legacyAdminRouter({ meetings, launchMeeting, invites: () => worker.invites }));
    }

    // ---------- websockets ----------
    const server = http.createServer(app);
    const wss = new WebSocketServer({ noServer: true, maxPayload: 8 * 1024 * 1024 });

    server.on('upgrade', (req, socket, head) => {
        // Node drops its socket error listener on upgrade; a client RST during our reply would crash the process.
        socket.on('error', () => {});
        let url;
        try { url = new URL(req.url, 'http://x'); } catch {
            return socket.end('HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Length: 0\r\nCache-Control: no-store\r\n\r\n');
        }
        const q = Object.fromEntries(url.searchParams);
        let kind = null, meeting = null, why = 'unknown path';
        const signedWs = url.pathname === '/ws/recall' && recallSignatureOk({ headers: req.headers }, Buffer.alloc(0));
        if (url.pathname === '/ws/recall' && (signedWs || (unsignedRecallAllowed() && safeEq(q.token, config.webhookSecret)))) {
            meeting = meetings.get(q.sid || '') || null;
            if (!meeting) why = 'no meeting for sid';
            else if (q.generation !== meeting.meta.generation) why = 'generation mismatch';
            else if (!mediaAuthorized(meeting.meta, deps)) why = 'media not authorized (capture not confirmed)';
            else {
                const replay = signedWs ? recallReplay(req.headers['webhook-id'], Buffer.alloc(0)) : { duplicate: false };
                if (replay && !replay.duplicate) kind = 'recall';
                else why = 'replayed or invalid webhook-id';
            }
        } else if (url.pathname === '/ws/recall') {
            why = `bad signature/token (signed=${signedWs}, unsignedAllowed=${!!unsignedRecallAllowed()})`;
        } else if (url.pathname === '/ws/avatar' && (meeting = avatarOk(q))) {
            kind = 'avatar';
        }
        if (!kind) {
            console.log(`[${String(q.sid || '-').slice(0, 40).replace(/[^ -~]/g, '?')}] ws upgrade rejected ${url.pathname.replace(/[^ -~]/g, '?')}: ${why}`);
            // Finish a complete HTTP rejection before closing. Destroying the
            // socket immediately after write can truncate it at an upstream proxy.
            return socket.end('HTTP/1.1 401 Unauthorized\r\nConnection: close\r\nContent-Length: 0\r\nCache-Control: no-store\r\n\r\n');
        }
        wss.handleUpgrade(req, socket, head, (ws) => {
            // A malformed frame (reserved bit, oversize) emits 'error'; without a listener it kills the process.
            ws.on('error', () => {});
            if (kind === 'recall') {
                meeting.audioConnected(ws);
                console.log(`[${q.sid}] recall websocket connected`);
                ws.on('message', (raw) => {
                    let msg;
                    try { msg = JSON.parse(raw.toString()); } catch { return; }
                    // A websocket URL identifies an expected sid, but payload bot binding is authoritative.
                    // Never let a missing/foreign bot id fall back into this meeting.
                    const m = msg && typeof msg === 'object' ? findByBot(msg.data?.bot?.id) : null;
                    if (m && m === meeting && q.generation === m.meta.generation && mediaAuthorized(m.meta, deps)) {
                        try { m.onRecallEvent(msg); } catch { console.error('recall websocket event failed'); }
                    }
                });
                ws.on('close', () => { meeting.audioClosed(ws); console.log(`[${q.sid}] recall websocket closed`); });
            } else {
                meeting.addAvatar(ws);
                ws.on('message', (raw) => {
                    try { meeting.onAvatarMessage(JSON.parse(raw.toString()), ws); } catch { /* ignore junk */ }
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
                .catch(() => console.error(`[${m.sid}] polling failed`))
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
    // Retries of the Recall media deletion (the queue survives restarts).
    let purgeTimer = null;
    if (config.pollMs > 0 && config.recallDeleteMedia) {
        recallPurge.runOnce();
        purgeTimer = setInterval(() => recallPurge.runOnce(), 10 * 60 * 1000);
        purgeTimer.unref?.();
    }

    const worker = {
        app, server, meetings, launchMeeting, cancelMeeting, pollAll, sweep, invites, recallPurge,
        byUuid: (uuid) => meetings.get(sidForUuid(uuid)),
        listen: (port = config.port, host = undefined) => new Promise((r) => server.listen(port, host, () => r(server.address().port))),
        async close() {
            if (pollTimer) clearInterval(pollTimer);
            if (sweepTimer) clearInterval(sweepTimer);
            if (purgeTimer) clearInterval(purgeTimer);
            for (const m of meetings.values()) m.close();
            await Promise.all([...meetings.values()].map(m => m.captureControl?.safetyTask).filter(Boolean));
            for (const c of wss.clients) c.terminate();
            await new Promise((r) => server.close(() => r()));
        },
    };
    return worker;
}
