// Prototype admin panel (LF-100505) behind HTTP basic auth. Mounted only with MIDA_MEET_LEGACY_ADMIN=1:
// in LF-100512 the platform is the UI (Mida → Reuniões) and this panel is kept only as a fallback.
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import express from 'express';
import { config } from './config.js';
import * as store from './store.js';
import { homePage, meetingPage } from './admin.js';
import { bestTranscript, transcriptText, reportMarkdown } from './report.js';
import { kbSize } from './kb.js';

const safeEq = (a, b) => {
    const x = Buffer.from(String(a ?? '')), y = Buffer.from(String(b ?? ''));
    return x.length === y.length && crypto.timingSafeEqual(x, y);
};

// Express 4 does not catch async rejections: hand them to Express instead of ending the process.
const safe = (fn) => (req, res, next) => Promise.resolve(fn(req, res, next)).catch(next);

export function legacyAdminRouter({ meetings, launchMeeting, invites }) {
    const adminAuth = (req, res, next) => {
        const [scheme, b64] = (req.headers.authorization || '').split(' ');
        if (scheme === 'Basic' && b64 && config.admin.password) {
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
    const inv = () => invites() || { enabled: () => false, state: {}, cancelByKey: async () => {} };

    admin.get('/', (req, res) => res.send(homePage([...meetings.values()].map((m) => m.meta), store.loadSettings(), kbSize(), {
        enabled: inv().enabled(), state: inv().state, meetings: Object.fromEntries([...meetings].map(([k, m]) => [k, m.meta])),
    })));

    admin.post('/invites/cancel', safe(async (req, res) => {
        await inv().cancelByKey(String(req.body.key || ''));
        res.redirect(303, '/');
    }));

    admin.post('/invites/resume', (req, res) => {
        res.status(409).send('O bloqueio IMAP não pode ser limpo no painel. É necessária uma credencial diferente e persistência válida.');
    });

    admin.post('/settings', (req, res) => {
        store.saveSettings({ ...store.loadSettings(), proactiveDefault: req.body.proactiveDefault === '1' });
        res.redirect(303, '/');
    });

    admin.post('/meetings', safe(async (req, res) => {
        const meetingUrl = String(req.body.meetingUrl || '').trim();
        if (!/^https:\/\/\S+$/.test(meetingUrl)) return res.status(400).send('Link inválido');
        try {
            const m = await launchMeeting({ meetingUrl, gpu: req.body.gpu === '1', proactive: req.body.proactive === '1' });
            res.redirect(303, `/meetings/${m.sid}`);
        } catch (e) { res.status(e.status === 423 ? 423 : 502).send('Criação bloqueada: autorização e mecanismo pré-captação por verificar.'); }
    }));

    admin.get('/meetings/:sid', (req, res) => { const m = getMeeting(req, res); if (m) res.send(meetingPage(m.meta)); });

    admin.post('/meetings/:sid/report', safe(async (req, res) => {
        const m = getMeeting(req, res); if (!m) return;
        await m.makeReport('manual (Gerar ata agora)');
        res.redirect(303, `/meetings/${m.sid}`);
    }));

    admin.post('/meetings/:sid/leave', safe(async (req, res) => {
        const m = getMeeting(req, res); if (!m) return;
        try { await m.leave(); } catch (e) { m.meta.error = e.message; m.save(); }
        res.redirect(303, `/meetings/${m.sid}`);
    }));

    admin.post('/meetings/:sid/mute', (req, res) => {
        const m = getMeeting(req, res); if (!m) return;
        if (m.meta.muted) m.resume('admin'); else m.silence('admin');
        res.redirect(303, `/meetings/${m.sid}`);
    });

    admin.post('/meetings/:sid/proactive', (req, res) => {
        const m = getMeeting(req, res); if (!m) return;
        m.setSuggestions(!m.meta.proactive, 'admin');
        res.redirect(303, `/meetings/${m.sid}`);
    });

    admin.post('/meetings/:sid/say', (req, res) => {
        const m = getMeeting(req, res); if (!m) return;
        const text = String(req.body.text || '').trim().slice(0, 600);
        if (text) m.enqueueSpeak(text);
        if (req.is('json')) return res.json({ queued: !!text, avatars: m.avatars.size });
        res.redirect(303, `/meetings/${m.sid}`);
    });

    admin.post('/meetings/:sid/simulate', safe(async (req, res) => {
        const m = getMeeting(req, res); if (!m) return;
        const text = String(req.body.text || '').trim().slice(0, 600);
        const speaker = String(req.body.speaker || 'Teste').trim().slice(0, 60);
        if (text) await m.handleUtterance(speaker, text);
        if (req.is('json')) return res.json({ ok: true });
        res.redirect(303, `/meetings/${m.sid}`);
    }));

    admin.get('/meetings/:sid/meta.json', (req, res) => {
        const m = getMeeting(req, res); if (!m) return;
        const { avatarToken, callbackToken, ...safe } = m.meta;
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
        res.sendFile(path.resolve(p));
    });

    return admin;
}
