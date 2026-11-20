// LF-1560 — the post-login robot: attach to a Chrome where a HUMAN already
// logged in, fetch the requested documents, log out, write a manifest.
//
// It attaches with connectOverCDP to the existing default context (the one
// holding the human's session cookies), opens ONE new tab and works there.
// It never launches or downloads a browser, never stores cookies, never
// touches a login form.
import crypto from 'node:crypto';
import fs from 'node:fs/promises';
import path from 'node:path';
import { COLLECTORS, DOC_IDS } from './collectors.mjs';
import { portalOf, resolveHosts } from './hosts.mjs';
import { checkIdentity } from './identity.mjs';
import { countPages, isPdf, makeLogger, safeErrorNote, sha256 } from './safe.mjs';

export const MANIFEST = 'manifest.json';
export const MANIFEST_SCHEMA = 'lf1560-portal-robot/1';

export const DEFAULT_TIMEOUTS = Object.freeze({
    nav: 45_000,
    element: 20_000,
    pdf: 45_000,
    ssoGrace: 6_000,
});

export function logoutUrl(portal, hosts) {
    return portal === 'ss'
        ? `${hosts.ss}/ptss/caslogout`
        : `${hosts.acesso}/logout?partID=PFIN&path=/pt/fecharSessao.action`;
}

export function parseDocs(spec) {
    const raw = String(spec || '').split(',').map((s) => s.trim()).filter(Boolean);
    const docs = raw.includes('all') ? [...DOC_IDS] : raw;
    const unknown = docs.filter((d) => !DOC_IDS.includes(d));
    if (unknown.length) throw new Error(`unknown doc id(s): ${unknown.join(', ')} (known: ${DOC_IDS.join(', ')})`);
    if (!docs.length) throw new Error('no documents requested');
    return [...new Set(docs)];
}

/**
 * @param {object} o
 * @param {string} o.cdp           ws:// or http:// CDP endpoint of the human's Chrome
 * @param {string[]} o.docs        doc ids (see DOC_IDS)
 * @param {string} o.outDir        where the PDFs and manifest.json go (created, must be empty of PDFs from another run)
 * @param {boolean} [o.allowIssue] may issue NEW certificates / SS declaration
 * @param {object} [o.hosts]       origin overrides (tests, SS EXT)
 * @param {number} [o.year]        IRS year (default: the most recent)
 * @param {boolean} [o.logout]     end the portal sessions at the end (default true)
 * @param {string} [o.expectNifHmac] HMAC-SHA256(o.identityKey, holder NIF): fetch only from the holder's own account
 * @param {string} [o.identityKey]
 * @param {Record<string, 'ok'|'failed'>} [o.logoutReport] LF-1628: filled per portal as each logout ends, so the
 *        caller knows the outcome even when the run throws half-way
 * @returns {Promise<{manifest: object, browser: object, logout: Record<string, 'ok'|'failed'>}>}
 */
export async function runRobot(o) {
    const log = o.log || makeLogger();
    const hosts = resolveHosts(o.hosts);
    const timeouts = { ...DEFAULT_TIMEOUTS, ...(o.timeouts || {}) };
    const docs = parseDocs(Array.isArray(o.docs) ? o.docs.join(',') : o.docs);
    const outDir = path.resolve(o.outDir);
    await fs.mkdir(outDir, { recursive: true });

    const { chromium } = await import('playwright-core');
    log('connect', { step: 'cdp' });
    const browser = await chromium.connectOverCDP(o.cdp, { timeout: timeouts.nav });
    const context = browser.contexts()[0];
    if (!context) throw new Error('the Chrome on that endpoint has no browsing context');
    let page = await context.newPage();

    const results = [];
    const sessionGone = { at: false, ss: false };
    const touched = new Set();
    // MED-2: whose account is logged in, checked once per portal before any document
    const identity = { salt: crypto.randomBytes(16).toString('hex') };
    const verdicts = {};
    const logout = o.logoutReport || {};

    try {
        for (const doc of docs) {
            const portal = portalOf(doc);
            if (sessionGone[portal]) {
                results.push({ doc, status: 'login_required', note: 'session_ended_earlier' });
                log('doc', { doc, status: 'login_required', reason: 'session_ended_earlier' });
                continue;
            }
            touched.add(portal);
            // Live run 05/11/2026: a document that closed the robot's tab took every later one with it.
            if (page.isClosed()) {
                page = await context.newPage();
                log('page_reopened', { doc });
            }
            const ctx = { page, context, hosts, timeouts, portal, doc, log, allowIssue: !!o.allowIssue, year: o.year || null };

            if (!(portal in verdicts)) {
                const r = await checkIdentity({ ...ctx, doc: 'identity' }, { salt: identity.salt, key: o.identityKey, expectedHmac: o.expectNifHmac });
                verdicts[portal] = r.verdict;
                if (r.note) verdicts[portal + ':note'] = r.note;
                identity[portal] = r.hash;
            }
            const verdict = verdicts[portal];
            if (verdict !== 'match' && verdict !== 'unchecked') {
                const status = verdict === 'login_required' ? 'login_required' : verdict === 'mismatch' ? 'identity_mismatch' : 'identity_unknown';
                results.push({ doc, status, note: verdicts[portal + ':note'] || 'identity_' + verdict });
                if (status === 'login_required') verdicts[portal + ':note'] = 'session_ended_earlier';
                log('doc', { doc, status, reason: 'identity' });
                if (status === 'login_required') sessionGone[portal] = true;
                continue;
            }

            let parts;
            try {
                parts = await COLLECTORS[doc](ctx);
            } catch (e) {
                parts = e && e.name === 'StopDoc' ? [{ status: e.status, note: e.note }] : [{ status: 'error', note: safeErrorNote(e) }];
            }

            const many = parts.length > 1;
            for (let i = 0; i < parts.length; i++) {
                const part = parts[i];
                const entry = { doc };
                if (many) entry.part = i + 1;
                if (part.buf) {
                    if (!isPdf(part.buf)) {
                        Object.assign(entry, { status: 'error', note: 'not_pdf' });
                    } else {
                        const file = `${doc}${many ? `_${i + 1}` : ''}.pdf`;
                        await fs.writeFile(path.join(outDir, file), part.buf, { mode: 0o600 });
                        Object.assign(entry, {
                            status: 'ok',
                            file,
                            sha256: sha256(part.buf),
                            pages: countPages(part.buf),
                            note: part.note || '',
                        });
                    }
                } else {
                    Object.assign(entry, { status: part.status, note: part.note || '' });
                }
                results.push(entry);
                log('doc', { doc, part: entry.part, status: entry.status, reason: entry.note });
                if (entry.status === 'login_required') sessionGone[portal] = true;
            }
        }
    } finally {
        if (o.logout !== false) {
            for (const portal of touched) {
                // LF-1628: the outcome goes back to the platform, which tells the client
                // whether the portal session was really ended (never «terminada» without «ok»)
                try {
                    if (page.isClosed()) page = await context.newPage();
                    await page.goto(logoutUrl(portal, hosts), { waitUntil: 'load', timeout: timeouts.nav });
                    logout[portal] = 'ok';
                    log('logout', { step: portal, path: page.url() });
                } catch (e) {
                    logout[portal] = 'failed';
                    log('logout_failed', { step: portal, reason: safeErrorNote(e) });
                }
            }
        }
        await page.close().catch(() => {});
    }

    const manifest = {
        schema: MANIFEST_SCHEMA,
        generated_at: new Date().toISOString(),
        allow_issue: !!o.allowIssue,
        // salted hashes of the portal accounts' NIFs, for the platform to re-check (never the NIF)
        identity,
        results,
    };
    await fs.writeFile(path.join(outDir, MANIFEST), JSON.stringify(manifest, null, 2) + '\n', { mode: 0o600 });
    return { manifest, browser, logout };
}
