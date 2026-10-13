// Auto-join by invitation: poll the explicitly configured mailbox over IMAP, read meeting invitations
// (text/calendar REQUEST/CANCEL, or a bare join link sent "now"), and schedule / reschedule / cancel
// Recall bots. Only allowlisted organizers/senders. Never sends mail, never RSVPs.
import fs from 'node:fs';
import path from 'node:path';
import { ImapFlow } from 'imapflow';
import { simpleParser } from 'mailparser';
import { config } from './config.js';
import { ImapLoginGuard } from './imap-login-guard.js';
import { parseIcs, findJoinLink, allowed } from './ics.js';

const JOIN_BEFORE_MS = 2 * 60 * 1000; // bot joins 2 min before the start
const SCHEDULE_MIN_LEAD_MS = 10 * 60 * 1000; // Recall: join_at > 10 min ahead = guaranteed scheduled bot
const BARE_LINK_MAX_AGE_MS = 15 * 60 * 1000; // a link without a time means "join now", only if fresh
const DEFAULT_DURATION_MS = 60 * 60 * 1000;
const LOOKBACK_DAYS = 14;
const FLAG = '$MidaProcessed';

const statePath = () => path.join(config.dataDir, 'invites.json');
const log = (msg) => console.log(`[${new Date().toISOString()}] [invites] ${msg}`);

export function loadState() {
    try {
        return { invites: {}, processed: {}, imap: {}, log: [], ...JSON.parse(fs.readFileSync(statePath(), 'utf8')) };
    } catch {
        return { invites: {}, processed: {}, imap: {}, log: [] };
    }
}

export function saveState(st) {
    st.log = st.log.slice(-200);
    fs.writeFileSync(statePath() + '.tmp', JSON.stringify(st, null, 2));
    fs.renameSync(statePath() + '.tmp', statePath());
}

export const allowlist = () => (process.env.MIDA_INVITE_ALLOWLIST || '*@lfimovida.pt,global@outsmartis.com').split(',').map((s) => s.trim()).filter(Boolean);

function authVerdict(mail) {
    // Mailcow/rspamd stamp Authentication-Results; a DMARC fail means the From was forged.
    const ar = [].concat(mail.headers?.get('authentication-results') || []).join(' ').toLowerCase();
    if (/dmarc=fail/.test(ar)) return { ok: false, why: 'DMARC fail' };
    if (ar && /spf=fail/.test(ar) && !/dkim=pass/.test(ar)) return { ok: false, why: 'SPF fail without DKIM' };
    return { ok: true, why: ar ? 'auth ok' : 'no Authentication-Results' };
}

function calendarTexts(mail) {
    const out = [];
    for (const a of mail.attachments || []) {
        if (/text\/calendar|application\/ics/i.test(a.contentType) || /\.ics$/i.test(a.filename || '')) out.push(a.content.toString('utf8'));
    }
    // Some clients paste the calendar into the plain-text body instead of a text/calendar part.
    if (!out.length && /BEGIN:VCALENDAR/.test(mail.text || '')) out.push(mail.text);
    return out;
}

/**
 * Pure decision for one parsed message. Returns actions without side effects:
 *   { type: 'schedule', key, invite } | { type: 'cancel', key, reason } | { type: 'ignore', reason }
 */
export function planFromMail(mail, invites, now = Date.now(), list = allowlist()) {
    const from = mail.from?.value?.[0]?.address?.toLowerCase() || null;
    const subject = mail.subject || '(sem assunto)';
    const auth = authVerdict(mail);
    const msgDate = mail.date ? mail.date.getTime() : now;
    const actions = [];
    const cals = calendarTexts(mail);

    if (!auth.ok) return [{ type: 'ignore', reason: `remetente não autenticado (${auth.why}) de ${from}` }];

    if (!cals.length) {
        const link = findJoinLink(`${mail.text || ''}\n${mail.html || ''}`);
        if (!link) return [{ type: 'ignore', reason: 'sem convite nem link de reunião' }];
        if (!allowed(from, list)) return [{ type: 'ignore', reason: `remetente fora da allowlist: ${from}` }];
        if (now - msgDate > BARE_LINK_MAX_AGE_MS) return [{ type: 'ignore', reason: `link sem hora e email com mais de 15 min (${link.platform})` }];
        return [{
            type: 'schedule', key: `msg:${mail.messageId || msgDate}`,
            invite: { subject, organizer: from, from, platform: link.platform, url: link.url, start: new Date(msgDate).toISOString(), end: new Date(msgDate + DEFAULT_DURATION_MS).toISOString(), sequence: 0, messageId: mail.messageId, kind: 'link' },
        }];
    }

    for (const text of cals) {
        const { method, events } = parseIcs(text);
        for (const ev of events) {
            const key = `${ev.uid || mail.messageId}${ev.recurrenceId ? '#' + ev.recurrenceId : ''}`;
            const organizer = ev.organizer?.email || null;
            if (!allowed(organizer, list) && !allowed(from, list)) {
                actions.push({ type: 'ignore', reason: `organizador/remetente fora da allowlist: ${organizer || '?'} / ${from || '?'}` });
                continue;
            }
            const prev = invites[key];
            const seq = ev.sequence ?? 0;
            if (prev && seq < (prev.sequence ?? 0)) {
                actions.push({ type: 'ignore', reason: `versão antiga do convite (sequence ${seq} < ${prev.sequence})` });
                continue;
            }
            if (method === 'CANCEL' || ev.status === 'CANCELLED') {
                actions.push(prev ? { type: 'cancel', key, reason: `cancelado pelo organizador (${subject})` } : { type: 'ignore', reason: 'cancelamento de reunião que não estava agendada' });
                continue;
            }
            if (method && method !== 'REQUEST' && method !== 'PUBLISH') {
                actions.push({ type: 'ignore', reason: `METHOD ${method} (resposta/contraproposta, não é convite)` });
                continue;
            }
            if (!ev.start || ev.start.allDay) {
                actions.push({ type: 'ignore', reason: 'evento sem hora de início (dia inteiro?)' });
                continue;
            }
            const link = findJoinLink([ev.location, ev.url, ...(ev.xUrls || []), ev.description, mail.text, mail.html].filter(Boolean).join('\n'));
            if (!link) {
                actions.push({ type: 'ignore', reason: `convite sem link Zoom/Meet/Teams/Webex: ${subject}` });
                continue;
            }
            const start = ev.start.date.getTime();
            const end = ev.end?.date ? ev.end.date.getTime() : start + DEFAULT_DURATION_MS;
            if (end <= now) {
                actions.push({ type: 'ignore', reason: `reunião já terminou (${new Date(start).toISOString()})${ev.rrule ? '; série recorrente: só a 1.ª ocorrência é suportada' : ''}` });
                continue;
            }
            if (prev && prev.status !== 'cancelled' && prev.start === new Date(start).toISOString() && prev.url === link.url && seq === (prev.sequence ?? 0)) {
                actions.push({ type: 'ignore', reason: 'convite repetido, sem alterações' });
                continue;
            }
            actions.push({
                type: 'schedule', key,
                invite: { subject: ev.summary || subject, organizer: organizer || from, from, platform: link.platform, url: link.url, start: new Date(start).toISOString(), end: new Date(end).toISOString(), sequence: seq, messageId: mail.messageId, kind: 'ics', recurring: !!ev.rrule, reschedule: !!prev },
            });
        }
    }
    return actions.length ? actions : [{ type: 'ignore', reason: 'calendário sem eventos' }];
}

/** When should the bot join? null = not yet creatable (we wait), otherwise { joinAt|null }. */
export function joinPlan(inv, now = Date.now()) {
    const joinMs = Date.parse(inv.start) - JOIN_BEFORE_MS;
    if (joinMs - now > SCHEDULE_MIN_LEAD_MS) return { create: true, joinAt: new Date(joinMs).toISOString() };
    if (joinMs <= now) return { create: true, joinAt: null }; // starting now / ongoing: ad-hoc bot
    return { create: false }; // 0-10 min away: create an ad-hoc bot when joinAt arrives (next polls)
}

export class InvitePoller {
    /** deps: { launch({meetingUrl,gpu,proactive,joinAt,invite}) → Meeting, cancel(sid, reason), settings() } */
    constructor(deps) {
        this.deps = deps;
        this.state = loadState();
        this.running = false;
        this.loginGuard = new ImapLoginGuard(config.dataDir);
    }

    enabled() {
        return config.invites && !!(process.env.MIDA_IMAP_HOST && process.env.MIDA_IMAP_USER && process.env.MIDA_IMAP_PASSWORD);
    }

    note(kind, reason, extra = {}) {
        this.state.log.push({ at: new Date().toISOString(), kind, reason, ...extra });
        log(`${kind}: ${reason}`);
    }

    async tick() {
        if (this.running) return;
        this.running = true;
        try {
            if (this.enabled()) await this.pollImap();
            await this.createDue();
        } finally {
            this.running = false;
            saveState(this.state);
        }
    }

    async pollImap() {
        if (!this.enabled()) return;
        const imap = this.state.imap;
        const options = {
            host: process.env.MIDA_IMAP_HOST, port: Number(process.env.MIDA_IMAP_PORT || 993), secure: true,
            auth: { user: process.env.MIDA_IMAP_USER, pass: process.env.MIDA_IMAP_PASSWORD, loginMethod: 'LOGIN' },
            logger: false, socketTimeout: 60000, connectionTimeout: 30000, greetingTimeout: 15000,
        };
        const status = await this.loginGuard.run({ host: options.host, password: options.auth.pass }, async (attempt) => {
            const client = this.deps.imapClient ? this.deps.imapClient(options) : new ImapFlow(options);
            // ImapFlow 2.2.10: intercept dispatch to observe AUTH and forbid any second mechanism.
            const run = client.run.bind(client);
            client.run = async (command, ...args) => {
                if (command === 'LOGIN' || command === 'AUTHENTICATE') attempt.beforeAuth();
                return run(command, ...args);
            };
            // Socket errors can also arrive as events; connect()/commands provide the caught failure.
            client.on('error', () => {});
            imap.lastPollAt = new Date().toISOString();
            try {
                await client.connect();
                attempt.authenticated();
                const lock = await client.getMailboxLock('INBOX');
                try {
                    const box = client.mailbox;
                    const canFlag = (box.permanentFlags || new Set()).has('\\*');
                    const since = new Date(Date.now() - LOOKBACK_DAYS * 86400000);
                    const uids = (await client.search({ since }, { uid: true })) || [];
                    for (const uid of uids) {
                        const pkey = `${box.uidValidity}:${uid}`;
                        if (this.state.processed[pkey]) continue;
                        const msg = await client.fetchOne(String(uid), { source: true, flags: true }, { uid: true });
                        if (!msg?.source) continue;
                        const mail = await simpleParser(msg.source);
                        await this.handleMail(mail);
                        this.state.processed[pkey] = new Date().toISOString();
                        if (canFlag && !msg.flags?.has(FLAG)) await client.messageFlagsAdd(String(uid), [FLAG], { uid: true }).catch(() => {});
                    }
                    imap.lastOk = new Date().toISOString();
                    imap.lastError = null;
                    imap.messagesSeen = uids.length;
                } finally {
                    lock.release();
                }
                await client.logout();
            } finally {
                try { client.close(); } catch { /* already closed */ }
            }
        });
        Object.assign(imap, status, { lastError: status.reason === 'poll-ok' ? null : status.reason });
    }

    async handleMail(mail) {
        const from = mail.from?.value?.[0]?.address || '?';
        let actions;
        try {
            actions = planFromMail(mail, this.state.invites);
        } catch (e) {
            this.note('error', `falha a ler email de ${from}: ${e.message}`);
            return;
        }
        for (const a of actions) await this.apply(a, { subject: mail.subject, from });
    }

    async apply(a, ctx) {
        const invites = this.state.invites;
        if (a.type === 'ignore') return this.note('ignored', a.reason, { subject: ctx.subject, from: ctx.from });
        if (a.type === 'cancel') {
            const inv = invites[a.key];
            if (inv?.sid) await this.deps.cancel(inv.sid, a.reason);
            inv.status = 'cancelled';
            return this.note('cancelled', a.reason, { subject: inv.subject });
        }
        // schedule (new or changed)
        const prev = invites[a.key];
        if (prev?.sid && prev.status !== 'cancelled') await this.deps.cancel(prev.sid, 'convite alterado: reagendado');
        invites[a.key] = { ...a.invite, key: a.key, status: 'pending', sid: null, receivedAt: new Date().toISOString() };
        this.note(a.invite.reschedule ? 'rescheduled' : 'accepted', `${a.invite.platform} «${a.invite.subject}» de ${a.invite.organizer} às ${a.invite.start}`);
        await this.createDue();
    }

    /** Create bots for pending invites whose time has come (scheduled > 10 min ahead, or ad-hoc at join time). */
    async createDue(now = Date.now()) {
        for (const inv of Object.values(this.state.invites)) {
            if (inv.status !== 'pending') continue;
            if (Date.parse(inv.end) <= now) { inv.status = 'expired'; continue; }
            const plan = joinPlan(inv, now);
            if (!plan.create) continue;
            const s = this.deps.settings();
            const m = await this.deps.launch({ meetingUrl: inv.url, gpu: true, proactive: s.proactiveDefault, joinAt: plan.joinAt, invite: { key: inv.key, subject: inv.subject, organizer: inv.organizer, start: inv.start } });
            inv.sid = m.sid;
            inv.status = m.meta.status === 'error' ? 'error' : plan.joinAt ? 'scheduled' : 'joining';
            inv.error = m.meta.error || null;
            this.note(inv.status, `bot ${plan.joinAt ? 'agendado para ' + plan.joinAt : 'a entrar agora'}: «${inv.subject}»`);
        }
    }

    async cancelByKey(key) {
        const inv = this.state.invites[key];
        if (!inv) return;
        if (inv.sid) await this.deps.cancel(inv.sid, 'cancelado no painel');
        inv.status = 'cancelled';
        this.note('cancelled', `cancelado no painel: «${inv.subject}»`);
        saveState(this.state);
    }
}
