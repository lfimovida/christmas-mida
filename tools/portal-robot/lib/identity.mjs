// LF-1560 — whose portal account is this? (security review of #805, MED-2)
//
// Before any document is fetched, the robot reads the NIF of the
// authenticated account from the portal and checks it against the holder the
// documents are for. The NIF read here lives in one local variable: it is
// never logged, never written, never sent. What leaves this file is a verdict
// ('match' / 'mismatch' / 'unknown' / 'login_required') and, for the manifest,
// a salted hash the platform re-checks against the holder's NIF.
//
//  - AT: the certificate request form carries the taxpayer's NIF in a hidden
//    field (map, AT 3: form name=main, input name=nif).
//  - SS: NOT MAPPED LIVE. The page text of the SS Direta home is searched for
//    «NIF … <9 digits>»; if the real page does not show it this way, the
//    verdict is 'unknown' and nothing is fetched (fail closed). To confirm
//    with the laptop agent.
import crypto from 'node:crypto';
import { open } from './session.mjs';
import { safeErrorNote } from './safe.mjs';

export function normaliseNif(v) {
    const d = String(v ?? '').replace(/\D/g, '');
    return /^\d{9}$/.test(d) ? d : null;
}

export const identityHash = (salt, nif) => crypto.createHash('sha256').update(`${salt}:${nif}`).digest('hex');

export const nifHmac = (key, nif) => crypto.createHmac('sha256', key).update(nif).digest('hex');

function sameHex(a, b) {
    if (typeof a !== 'string' || typeof b !== 'string' || a.length !== b.length || !/^[a-f0-9]+$/.test(a)) return false;
    return crypto.timingSafeEqual(Buffer.from(a, 'hex'), Buffer.from(b, 'hex'));
}

async function readAt(ctx) {
    await open(ctx, `${ctx.hosts.www}/pt/emissaoCertidaoForm.action`);
    // The real certificate form (first live run, 05/11/2026) shows the NIF as text
    // after «Nº Contribuinte:», with no form field; the hidden field is kept as a fallback.
    // The line can be filled in after load (second live run): wait for it instead of reading once.
    const re = /N\.?\s*º\s*(?:de\s+)?Contribuinte\s*:?\s*(\d{9})\b/i;
    await ctx.page
        .waitForFunction(
            (src) => new RegExp(src, 'i').test((document.body?.innerText || '') + '\n' + (document.body?.textContent || '')),
            re.source,
            { timeout: ctx.timeouts.element },
        )
        .catch(() => {});
    const text = await ctx.page.evaluate(() => (document.body?.innerText || '') + '\n' + (document.body?.textContent || '')).catch(() => '');
    const m = re.exec(text);
    if (m) return normaliseNif(m[1]);
    const field = ctx.page.locator('form[name="main"] input[name="nif"]').first();
    if ((await field.count().catch(() => 0)) > 0) {
        const nif = normaliseNif(await field.inputValue({ timeout: ctx.timeouts.element }).catch(() => null));
        if (nif) return nif;
    }
    // What the robot saw, with no page text and no numbers: where it was and what the page had.
    let path = '';
    try {
        path = new URL(ctx.page.url()).pathname;
    } catch {
        /* closed */
    }
    ctx.log('identity_page', { step: 'at', path, label: /Contribuinte/i.test(text), nine_digit_runs: (text.match(/\d{9}/g) || []).length, chars: text.length });
    return null;
}

async function readSs(ctx) {
    // the home first: an expired session ends here as login_required, as before
    await open(ctx, `${ctx.hosts.ss}/ptss/pssd/home`);
    // Live run 05/11/2026: the home shows the NISS, never the NIF. The NIF is on
    // Perfil > Dados pessoais > «Obter comprovativo de contactos» (dados-identificacao).
    await open(ctx, `${ctx.hosts.ss}/ptss/id/contactos-base/dados-identificacao`);
    const re = /\bNIF\b\D{0,20}(\d{9})\b/;
    await ctx.page
        .waitForFunction((src) => new RegExp(src).test(document.body?.innerText || ''), re.source, { timeout: ctx.timeouts.element })
        .catch(() => {});
    const text = await ctx.page.locator('body').innerText({ timeout: ctx.timeouts.element }).catch(() => '');
    const m = re.exec(text);
    if (m) return normaliseNif(m[1]);
    let path = '';
    try {
        path = new URL(ctx.page.url()).pathname;
    } catch {
        /* closed */
    }
    ctx.log('identity_page', { step: 'ss', path, label: /\bNIF\b/.test(text), nine_digit_runs: (text.match(/\d{9}/g) || []).length, chars: text.length });
    return null;
}

/**
 * @param {object} ctx  the robot context for this portal (doc is set to 'identity')
 * @param {{salt: string, key?: string, expectedHmac?: string}} o
 *        expectedHmac = HMAC-SHA256(key, holder NIF), given by the platform
 * @returns {Promise<{verdict: 'match'|'mismatch'|'unknown'|'login_required'|'unchecked', hash: string|null}>}
 */
export async function checkIdentity(ctx, o) {
    let nif = null;
    try {
        nif = ctx.portal === 'ss' ? await readSs(ctx) : await readAt(ctx);
    } catch (e) {
        if (e && e.name === 'StopDoc' && e.status === 'login_required') return { verdict: 'login_required', hash: null, note: e.note };
        ctx.log('identity_unreadable', { step: ctx.portal, reason: safeErrorNote(e) });
        return { verdict: 'unknown', hash: null };
    }
    if (!nif) {
        ctx.log('identity_unreadable', { step: ctx.portal, reason: 'no_nif_on_page' });
        return { verdict: 'unknown', hash: null };
    }
    const hash = identityHash(o.salt, nif);
    if (!o.expectedHmac) return { verdict: 'unchecked', hash };
    const verdict = sameHex(nifHmac(o.key, nif), o.expectedHmac) ? 'match' : 'mismatch';
    ctx.log('identity', { step: ctx.portal, status: verdict });
    return { verdict, hash };
}
