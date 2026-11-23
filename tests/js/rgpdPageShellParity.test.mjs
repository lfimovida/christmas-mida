// LF-1924 — the public insurance RGPD page uses the same page shell as the
// credit and real estate RGPD pages (Ricardo, 20/11/2026): the grey background,
// the gold flame behind the card and the wide white card. Before, it was a
// narrow `max-w-md` column with a dark «L&F Seguros» band, edge to edge on a
// phone.
//
// Decisions pinned here (Ricardo, 20/11/2026):
//   - no dark «L&F Seguros» header band (the other two pages have none);
//   - «Aceito» and «Não aceito» are both buttons, side by side from `sm`,
//     stacked on a phone (refusing stays as visible as accepting).
//
// The shell is read from the page sources, so a change to one page's shell that
// is not made to the others fails here.
//
//   node --test tests/js/rgpdPageShellParity.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const read = (name) => readFileSync(join(root, 'resources/js/Pages/Public', name), 'utf8');

const PAGES = {
    credit: read('RgpdConsent.jsx'),
    realEstate: read('RealEstateRgpdConsent.jsx'),
    insurance: read('InsuranceRgpdConsent.jsx'),
};

function shell(source, page) {
    const pick = (re, what) => {
        const m = source.match(re);
        assert.ok(m, `${page}: ${what} not found`);
        return m[1];
    };
    return {
        background: pick(/className="([^"]*\bmin-h-screen\b[^"]*)"/, 'page background'),
        flame: pick(/src="\/img\/rgpd-flame\.webp"[^>]*?className="([^"]*)"/, 'flame illustration'),
        card: pick(/className="([^"]*\bmax-w-5xl\b[^"]*)"/, 'white card'),
    };
}

test('the insurance page has the same background, flame and card as the credit page', () => {
    assert.deepEqual(shell(PAGES.insurance, 'insurance'), shell(PAGES.credit, 'credit'));
});

test('the real estate page keeps the same shell too', () => {
    assert.deepEqual(shell(PAGES.realEstate, 'realEstate'), shell(PAGES.credit, 'credit'));
});

test('the insurance page drops the narrow column and the dark «L&F Seguros» band', () => {
    assert.doesNotMatch(PAGES.insurance, /\bmax-w-md\b/);
    assert.doesNotMatch(PAGES.insurance, /F Seguros/);
    assert.doesNotMatch(PAGES.insurance, /bg-neutral-900/);
});

test('«Aceito» and «Não aceito» are two buttons, side by side from sm and stacked on a phone', () => {
    // A plain class string since LF-101108 (no conditional margin once the sentence above it went).
    const m = PAGES.insurance.match(/<div className=(?:"|\{`)[^"`]*\bflex flex-col\b[^"`]*\bsm:flex-row\b[^"`]*(?:"|`\})>([\s\S]*?)<\/div>/);
    assert.ok(m, 'answer buttons row not found');
    const buttons = [...m[1].matchAll(/<Button\b[^>]*>([\s\S]*?)<\/Button>/g)].map((b) => b[1]);
    assert.equal(buttons.length, 2);
    assert.match(buttons[0], /Aceito/);
    assert.match(buttons[1], /Não aceito/);
});
