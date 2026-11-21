// LF-100390 — who may call and for how long. Fails closed: unknown numbers are rejected
// before answering (no audio of them is processed), and the daily minute cap is kept on disk
// so a restart does not reset it. The Azure budget (50 €/month) only alerts; this stops.
import fs from 'node:fs';
import path from 'node:path';
import { normalizePhone } from './config.js';

export class CallGuard {
    constructor({ allowlist, dailyMinutes, maxCallSeconds, dataDir, maxPinFailuresPerDay = 3, now = () => new Date() }) {
        this.maxPinFailures = maxPinFailuresPerDay;
        this.allow = new Set(allowlist);
        this.dailySeconds = dailyMinutes * 60;
        this.maxCallSeconds = maxCallSeconds;
        this.file = path.join(dataDir, 'usage.json');
        this.now = now;
        fs.mkdirSync(dataDir, { recursive: true });
        this.state = this.read();
    }

    day() {
        // Lisbon calendar day: the cap resets at local midnight.
        return new Intl.DateTimeFormat('en-CA', { timeZone: 'Europe/Lisbon', year: 'numeric', month: '2-digit', day: '2-digit' }).format(this.now());
    }

    read() {
        try {
            const s = JSON.parse(fs.readFileSync(this.file, 'utf8'));
            if (typeof s.day === 'string' && Number.isFinite(s.seconds)) return { pinFailures: {}, ...s };
        } catch { /* first run or unreadable: start at zero for today */ }
        return { day: this.day(), seconds: 0, pinFailures: {} };
    }

    roll() {
        const d = this.day();
        if (this.state.day !== d) this.state = { day: d, seconds: 0, pinFailures: {} };
    }

    save() {
        const tmp = `${this.file}.tmp`;
        fs.writeFileSync(tmp, JSON.stringify(this.state));
        fs.renameSync(tmp, this.file);
    }

    /** One wrong PIN for this number, kept on disk; true when the number is now locked for today. */
    pinFailed(number) {
        this.roll();
        this.state.pinFailures[number] = (this.state.pinFailures[number] ?? 0) + 1;
        this.save();
        return this.pinLocked(number);
    }

    pinLocked(number) {
        this.roll();
        return (this.state.pinFailures[number] ?? 0) >= this.maxPinFailures;
    }

    /**
     * → { ok:true, number, kind: 'staff'|'client' } | { ok:false, reason } for an IncomingCall `from`.
     * `clients` (LF-101089): a number outside the allowlist is a possible client, answered on the
     * client path (the platform decides what, if anything, it may hear); otherwise it is rejected.
     */
    admit(from, fromKind = 'phoneNumber', { clients = false } = {}) {
        if (fromKind && fromKind !== 'phoneNumber') return { ok: false, reason: 'not_a_phone' };
        const number = normalizePhone(from ?? '');
        if (!number) return { ok: false, reason: 'no_caller_id' };
        const staff = this.allow.has(number);
        if (!staff && !clients) return { ok: false, reason: 'not_allowlisted' };
        this.roll();
        if (staff && this.pinLocked(number)) return { ok: false, reason: 'pin_locked' };
        if (this.remainingSeconds() < 30) return { ok: false, reason: 'daily_cap' };
        return { ok: true, number, kind: staff ? 'staff' : 'client' };
    }

    remainingSeconds() {
        this.roll();
        return Math.max(0, this.dailySeconds - this.state.seconds);
    }

    /** Seconds this call may still last: the shorter of the per-call max and today's remainder. */
    budgetForCall() {
        return Math.min(this.maxCallSeconds, this.remainingSeconds());
    }

    record(seconds) {
        this.roll();
        this.state.seconds += Math.max(0, Math.ceil(seconds));
        this.save();
    }
}

/** Last 3 digits only, for logs: the full number is personal data. */
export const maskNumber = (n) => (typeof n === 'string' && n.length > 4 ? `…${n.slice(-3)}` : '…');
