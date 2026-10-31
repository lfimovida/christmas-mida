// #691 F7 — what Admin → Variáveis dinâmicas shows to the person deciding:
// percentages and numbers in pt-PT, timestamps in Lisbon (dd/mm/aaaa hh:mm),
// and a structured value (e.g. IMT brackets) as readable «chave: valor» lines,
// never a raw JSON blob — with JSON only as the last fallback.
//
// Numbers go through formatNumberPt (en-US grouping with swapped separators):
// Intl pt-PT does NOT group 4-digit numbers (minimumGroupingDigits: 2).
// Relative with extension so the node tests can import this file directly.
import { formatNumberPt } from './formatPt.js';

const EM_DASH = '—';
const TZ = 'Europe/Lisbon';

const pad = (n) => String(n).padStart(2, '0');

/** «2026-09-28» (or a timestamp) → «28/09/2026». A plain date is never shifted by a time zone. */
export function formatDayPt(value) {
    if (!value) return EM_DASH;
    const plain = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value));
    if (plain) return `${plain[3]}/${plain[2]}/${plain[1]}`;
    return formatDateTimePt(value, { dateOnly: true });
}

const lisbonParts = (date) => {
    const parts = Object.fromEntries(new Intl.DateTimeFormat('en-GB', {
        timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    }).formatToParts(date).map((p) => [p.type, p.value]));
    return parts;
};

/**
 * An instant → «07/10/2026 16:00» in Lisbon. ISO strings with a zone (what
 * Laravel serialises, «…T15:00:00.000000Z») are converted; a zone-less
 * «2026-10-07 16:00:00» is already Lisbon wall-clock (APP_TIMEZONE) and is
 * shown as is. Anything unparseable is returned as text rather than hidden.
 */
export function formatDateTimePt(value, { dateOnly = false } = {}) {
    if (!value) return EM_DASH;
    const text = String(value);
    const wall = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::\d{2}(?:\.\d+)?)?$/.exec(text);
    if (wall) return dateOnly ? `${wall[3]}/${wall[2]}/${wall[1]}` : `${wall[3]}/${wall[2]}/${wall[1]} ${wall[4]}:${wall[5]}`;
    // JS Date takes at most milliseconds: trim PHP's microseconds.
    const date = new Date(text.replace(/(\.\d{3})\d+/, '$1'));
    if (Number.isNaN(date.getTime())) return text;
    const p = lisbonParts(date);
    const day = `${p.day}/${p.month}/${p.year}`;
    return dateOnly ? day : `${day} ${pad(p.hour)}:${p.minute}`;
}

const isNumeric = (v) => (typeof v === 'number' && Number.isFinite(v))
    || (typeof v === 'string' && v.trim() !== '' && Number.isFinite(Number(v)));

/** 2.123 with unit «percent» → «2,123 %»; up to 6 decimals so an approver never sees a rounded rate. */
export function formatSettingNumber(value, { percent = false } = {}) {
    const text = formatNumberPt(Number(value), { min: 0, max: 6 });
    return percent ? `${text} %` : text;
}

const keyLabel = (key) => String(key).replace(/_/g, ' ');

/**
 * Any value a proposal carries, as text: null → «—», a number (percent when the
 * observation's unit says so, or the key has a pct/percent/taxa part (selo: credito_pct_ate_5_anos)), a flat object as
 * «chave: valor» lines, anything deeper as indented JSON.
 */
export function formatSettingValue(value, { percent = false } = {}) {
    if (value === null || value === undefined || value === '') return EM_DASH;
    if (isNumeric(value)) return formatSettingNumber(value, { percent });
    if (typeof value === 'boolean') return value ? 'Sim' : 'Não';
    if (typeof value === 'object') {
        const entries = Array.isArray(value) ? null : Object.entries(value);
        if (entries && entries.length && entries.every(([, v]) => v === null || ['number', 'string', 'boolean'].includes(typeof v))) {
            return entries.map(([k, v]) => `${keyLabel(k)}: ${formatSettingValue(v, { percent: percent || /(^|_)(pct|percent|taxa)(_|$)/.test(k) })}`).join('\n');
        }
        try {
            return JSON.stringify(value, null, 2);
        } catch {
            return String(value);
        }
    }
    return String(value);
}
