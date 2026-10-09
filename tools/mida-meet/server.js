// mida-meet: LF-100505 prototype. Express + ws on one port behind Traefik (https://mida-meet.outsmartis.dev).
//   /                    admin (basic auth)          /avatar?s=&t=   Recall output-media page (per-meeting token)
//   /webhook/recall      Recall realtime webhook      /ws/recall      Recall realtime websocket (raw audio + speech events)
//   /ws/avatar           avatar page <-> server       (webhook + ws/recall need ?token=WEBHOOK_SECRET)
import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { fileURLToPath } from 'node:url';
import express from 'express';
import { WebSocketServer } from 'ws';
import { config, assertConfig } from './lib/config.js';
import * as store from './lib/store.js';
import * as recall from './lib/recall.js';
import { Meeting, newSid, newToken } from './lib/meeting.js';
import { homePage, meetingPage } from './lib/admin.js';
import { bestTranscript, transcriptText, reportMarkdown } from './lib/report.js';
import { kbSize } from './lib/kb.js';
import { InvitePoller } from './lib/invites.js';

assertConfig();
const here = path.dirname(fileURLToPath(import.meta.url));
const meetings = new Map(store.loadAllMetas().map((m) => [m.sid, new Meeting(m)]));

/** Create a Meeting and its Recall bot (now, or scheduled when joinAt is > 10 min ahead). Shared by the form and invites. */
async function launchMeeting({ meetingUrl, gpu, proactive, joinAt = null, invite = null }) {
    const sid = newSid();
    const meta = {
        sid, meetingUrl, createdAt: new Date().toISOString(), avatarToken: newToken(),
        gpu, proactive, muted: false, status: 'created', joinAt, invite,
    };
    const m = new Meeting(meta);
    meetings.set(sid, m);
    const avatarUrl = `${config.publicUrl}/avatar?s=${sid}&t=${meta.avatarToken}${meta.gpu ? '' : '&mode=2d'}`;
    try {
        const bot = await recall.createBot(recall.buildCreateBotPayload({ meetingUrl, sid, avatarUrl, gpu, joinAt }));
        meta.botId = bot.id;
        meta.status = recall.lastStatus(bot)?.code || (joinAt ? 'scheduled' : 'ready');
        console.log(`[${sid}] bot created ${bot.id}${joinAt ? ' join_at ' + joinAt : ''}`);
    } catch (e) {
        meta.status = 'error';
        meta.error = e.message;
        console.error(`[${sid}] create bot failed: ${e.message}`);
    }
    m.save();
    return m;
}

/** Cancel a not-yet-joined bot (scheduled bots can be deleted; a bot already in a call is told to leave). */
async function cancelMeeting(sid, reason) {
    const m = meetings.get(sid);
    if (!m || !m.meta.botId || ['done', 'fatal', 'error', 'cancelled'].includes(m.meta.status)) return;
    try {
        await recall.deleteBot(m.meta.botId);
    } catch (e) {
        try { await recall.leaveCall(m.meta.botId); } catch { /* bot already gone */ }
    }
    m.meta.status = 'cancelled';
    m.meta.error = reason;
    m.save();
    console.log(`[${sid}] bot cancelled: ${reason}`);
}

const invites = new InvitePoller({ launch: launchMeeting, cancel: cancelMeeting, settings: store.loadSettings });

const findByBot = (botId) => [...meetings.values()].find((m) => m.meta.botId === botId);

const safeEq = (a, b) => {
    const x = Buffer.from(String(a ?? '')), y = Buffer.from(String(b ?? ''));
    return x.length === y.length && crypto.timingSafeEqual(x, y);
};

const app = express();
app.disable('x-powered-by');
app.set('trust proxy', true);
app.use((req, res, next) => { res.set('X-Robots-Tag', 'noindex, nofollow'); next(); });

app.get('/healthz', (req, res) => res.json({ ok: true }));

// ---------- public: Recall webhooks ----------
app.post('/webhook/recall', express.json({ limit: '5mb' }), (req, res) => {
    if (!safeEq(req.query.token, config.webhookSecret)) return res.status(403).send('forbidden');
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
    return m && safeEq(q.t, m.meta.avatarToken) ? m : null;
};
app.get('/avatar', (req, res) => {
    if (!avatarOk(req.query)) return res.status(403).send('forbidden');
    res.set('Cache-Control', 'no-store');
    res.sendFile(path.join(here, 'public', 'avatar.html'));
});
app.use('/static', express.static(path.join(here, 'public'), { maxAge: '1h', index: false }));
app.use('/vendor/three', express.static(path.join(here, 'node_modules', 'three'), { maxAge: '7d', index: false }));
app.use('/assets', express.static(config.assetsDir, { maxAge: '1h', index: false }));

// ---------- admin (HTTP basic auth) ----------
const adminAuth = (req, res, next) => {
    const [scheme, b64] = (req.headers.authorization || '').split(' ');
    if (scheme === 'Basic' && b64) {
        const [u, ...rest] = Buffer.from(b64, 'base64').toString().split(':');
        if (safeEq(u, config.admin.user) && safeEq(rest.join(':'), config.admin.password)) return next();
    }
    res.set('WWW-Authenticate', 'Basic realm="Mida nas reunioes", charset="UTF-8"').status(401).send('Autenticação necessária');
};
const admin = express.Router();
admin.use(adminAuth, express.urlencoded({ extended: false }), express.json());

const getMeeting = (req, res) => {
    const m = meetings.get(req.params.sid);
    if (!m) res.status(404).send('Reunião não encontrada');
    return m;
};

admin.get('/', (req, res) => res.send(homePage([...meetings.values()].map((m) => m.meta), store.loadSettings(), kbSize(), {
    enabled: invites.enabled(), state: invites.state, meetings: Object.fromEntries([...meetings].map(([k, m]) => [k, m.meta])),
})));

admin.post('/invites/cancel', async (req, res) => {
    await invites.cancelByKey(String(req.body.key || ''));
    res.redirect(303, '/');
});

admin.post('/invites/resume', (req, res) => {
    invites.resume();
    res.redirect(303, '/');
});

admin.post('/settings', (req, res) => {
    store.saveSettings({ ...store.loadSettings(), proactiveDefault: req.body.proactiveDefault === '1' });
    res.redirect(303, '/');
});

admin.post('/meetings', async (req, res) => {
    const meetingUrl = String(req.body.meetingUrl || '').trim();
    if (!/^https:\/\/\S+$/.test(meetingUrl)) return res.status(400).send('Link inválido');
    const m = await launchMeeting({ meetingUrl, gpu: req.body.gpu === '1', proactive: req.body.proactive === '1' });
    res.redirect(303, `/meetings/${m.sid}`);
});

admin.get('/meetings/:sid', (req, res) => { const m = getMeeting(req, res); if (m) res.send(meetingPage(m.meta)); });

admin.post('/meetings/:sid/report', async (req, res) => {
    const m = getMeeting(req, res); if (!m) return;
    await m.makeReport('manual (Gerar ata agora)');
    res.redirect(303, `/meetings/${m.sid}`);
});

admin.post('/meetings/:sid/leave', async (req, res) => {
    const m = getMeeting(req, res); if (!m) return;
    try { await recall.leaveCall(m.meta.botId); } catch (e) { m.meta.error = e.message; m.save(); }
    res.redirect(303, `/meetings/${m.sid}`);
});

admin.post('/meetings/:sid/mute', (req, res) => {
    const m = getMeeting(req, res); if (!m) return;
    if (m.meta.muted) m.resume('admin'); else m.silence('admin');
    res.redirect(303, `/meetings/${m.sid}`);
});

admin.post('/meetings/:sid/proactive', (req, res) => {
    const m = getMeeting(req, res); if (!m) return;
    m.meta.proactive = !m.meta.proactive;
    m.save();
    res.redirect(303, `/meetings/${m.sid}`);
});

admin.post('/meetings/:sid/say', (req, res) => {
    const m = getMeeting(req, res); if (!m) return;
    const text = String(req.body.text || '').trim().slice(0, 600);
    if (text) m.enqueueSpeak(text);
    if (req.is('json')) return res.json({ queued: !!text, avatars: m.avatars.size });
    res.redirect(303, `/meetings/${m.sid}`);
});

// Feeds a "heard" utterance through exactly the same decision path as live STT (testing without a call).
admin.post('/meetings/:sid/simulate', async (req, res) => {
    const m = getMeeting(req, res); if (!m) return;
    const text = String(req.body.text || '').trim().slice(0, 600);
    const speaker = String(req.body.speaker || 'Teste').trim().slice(0, 60);
    if (text) await m.handleUtterance(speaker, text);
    if (req.is('json')) return res.json({ ok: true });
    res.redirect(303, `/meetings/${m.sid}`);
});

admin.get('/meetings/:sid/meta.json', (req, res) => {
    const m = getMeeting(req, res); if (!m) return;
    const { avatarToken, ...safe } = m.meta;
    res.json({ ...safe, avatars: m.avatars.size, stt: !!m.recognizer });
});

admin.get('/meetings/:sid/decisions.json', (req, res) => {
    const m = getMeeting(req, res); if (m) res.json(store.readJsonl(m.sid, 'decisions.jsonl'));
});

admin.get('/meetings/:sid/transcript.txt', (req, res) => {
    const m = getMeeting(req, res); if (!m) return;
    res.type('text/plain; charset=utf-8').attachment(`transcricao-${m.sid}.txt`).send(transcriptText(bestTranscript(m.sid, m.meta).lines));
});

admin.get('/meetings/:sid/ata.md', (req, res) => {
    const m = getMeeting(req, res); if (!m) return;
    const r = store.readJson(m.sid, 'report.json');
    if (!r) return res.status(404).send('Ainda sem ata');
    res.type('text/markdown; charset=utf-8').attachment(`ata-${m.sid}.md`).send(reportMarkdown(r, m.meta));
});

admin.get('/meetings/:sid/recording', (req, res) => {
    const m = getMeeting(req, res); if (!m) return;
    const p = m.meta.recording && store.file(m.sid, m.meta.recording);
    if (!p || !fs.existsSync(p)) return res.status(404).send('Sem gravação');
    res.sendFile(p);
});

app.use(admin);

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
        socket.write('HTTP/1.1 403 Forbidden\r\nConnection: close\r\n\r\n');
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

// ---------- lifecycle polling (no dashboard webhook needed) ----------
setInterval(async () => {
    for (const m of meetings.values()) {
        try { await m.poll(); } catch (e) { console.error(`[${m.sid}] poll: ${e.message.slice(0, 200)}`); }
    }
}, 20000);

// ---------- invitations inbox (every 60 s; first run shortly after boot) ----------
if (invites.enabled()) {
    setTimeout(() => invites.tick().catch((e) => console.error('invites', e.message)), 5000);
    setInterval(() => invites.tick().catch((e) => console.error('invites', e.message)), 60000);
}

server.listen(config.port, () => console.log(`mida-meet listening on ${config.port}; ${meetings.size} meetings; kb ${kbSize()} chunks`));
