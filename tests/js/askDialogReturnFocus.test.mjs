// LF-101105 — the shared confirmation (useAskDialog / DialogShell in
// resources/js/Components/AskDialog.jsx) gives the keyboard focus back to the
// element that opened it when it closes, measured in Playwright's Chromium.
//
// Before: Radix returns the focus to a Dialog.Trigger and these dialogs have
// none, so after Esc, «Voltar»/«Cancelar», the backdrop or the confirmation the
// focus fell to <body> and the next Tab started again at the top of the page
// (WCAG 2.4.3), although the opener was still there, enabled, the same node.
//
// Decisions (Ricardo, 23/11/2026):
//   1. Every screen that uses the shared dialog: the focus goes back to the
//      element that had it when the dialog opened, if it is still on the page
//      and enabled; otherwise nothing else gets it (as before).
//   2. Chained questions (a second ask() right after the first) end on the
//      original opener — never on an older dialog's opener.
//   3. Insurance RGPD page: a wrong NIF on «Não aceito» → focus back on «Não
//      aceito»; a successful withdrawal → focus on its result, as the refusal.
//   4. (UX review) A wrong NIF on «Recusar e apagar os meus dados» (cancelled
//      proposal) → focus back on that button too; after a wrong NIF the button
//      and its error are both in view (1280×800); the dialog's focus rings
//      reach 3:1 on white (WCAG 1.4.11) — the dark ring of the page's buttons.
//
// Run: `node tests/js/askDialogReturnFocus.test.mjs`
import test from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

let chromium;
try {
    ({ chromium } = await import('playwright'));
} catch {
    console.error('ERRO: o pacote playwright não está instalado — `npm ci`. ESTE TESTE NÃO CORREU.');
    process.exit(1);
}

const dir = bundleDir('ask-dialog-focus-');

// Inertia for the insurance page, without a server: the posts wait for the
// test to finish them (`__finish`), as the server would (errors or new props).
const inertiaStub = join(dir, 'inertia.jsx');
writeFileSync(inertiaStub, `
import React from 'react';
window.__visits = [];
export const Head = () => null;
export const Link = ({ children, ...props }) => React.createElement('a', props, children);
export const usePage = () => ({ props: {} });
export const router = {
    post(url, body, options = {}) { window.__visits.push({ url, body, options }); options.onStart?.(); },
    reload() {},
    on() { return () => {}; },
};
export function useForm(initial) {
    const [data, setAll] = React.useState(initial);
    const [errors, setErrors] = React.useState({});
    return {
        data,
        setData: (field, value) => setAll((d) => ({ ...d, [field]: value })),
        post(url, options = {}) {
            window.__visits.push({ url, options: { ...options, onError: (e) => { setErrors(e); options.onError?.(e); } } });
            options.onStart?.();
        },
        processing: false,
        errors,
        setError: (e) => setErrors((x) => ({ ...x, ...e })),
        clearErrors: (field) => setErrors((x) => { const n = { ...x }; delete n[field]; return n; }),
    };
}
`);
const insurancePage = join(dir, 'insurancePage.jsx');
writeFileSync(insurancePage, `
import { useState } from 'react';
import InsuranceRgpdConsent from '@/Pages/Public/InsuranceRgpdConsent';
export default function Page() {
    const [props, setProps] = useState(window.__INITIAL_PROPS__);
    window.__setPageProps = (next) => setProps((p) => ({ ...p, ...next }));
    return <InsuranceRgpdConsent {...props} />;
}
// The server's answer to the last post: errors, or success (new props first).
window.__finish = ({ errors } = {}) => {
    const { options } = window.__visits.at(-1);
    if (errors) options.onError?.(errors);
    else options.onSuccess?.();
    options.onFinish?.();
};
`);

async function bundleOf(name, pagePath) {
    const entry = join(dir, `${name}-entry.jsx`);
    writeFileSync(
        entry,
        `import { createRoot } from 'react-dom/client';
         import Page from '${pagePath}';
         window.route = (routeName) => '/__route__/' + routeName;
         createRoot(document.getElementById('app')).render(<Page />);`,
    );
    const out = join(dir, `${name}.js`);
    await build({
        entryPoints: [entry],
        outfile: out,
        bundle: true,
        format: 'iife',
        platform: 'browser',
        jsx: 'automatic',
        logLevel: 'silent',
        define: { 'import.meta.env': '{}', 'process.env.NODE_ENV': '"production"' },
        alias: { '@': join(root, 'resources/js'), '@inertiajs/react': inertiaStub },
        loader: { '.jsx': 'jsx', '.js': 'jsx', '.png': 'dataurl', '.svg': 'dataurl' },
    });
    return readFileSync(out, 'utf8');
}
// The app's real CSS: the layout (what is in view) and the focus rings are measured.
const cssOut = join(dir, 'app.css');
execFileSync(
    join(root, 'node_modules', '.bin', 'tailwindcss'),
    ['-c', join(root, 'tailwind.config.js'), '-i', join(root, 'resources/css/app.css'), '-o', cssOut, '--minify'],
    { cwd: root, stdio: 'pipe' },
);
const css = readFileSync(cssOut, 'utf8');
const htmlOf = (js, before = '') => `<!doctype html><html><head><meta charset="utf-8"><style>${css}</style></head>
<body><div id="app"></div><script>${before}</script><script>${js}</script></body></html>`;
const fixtureJs = await bundleOf('fixture', join(root, 'tests/js/fixtures/askDialogFocusPage.jsx'));
const insuranceJs = await bundleOf('insurance', insurancePage);

let browser = null;
for (const opcoes of [{}, { channel: 'chrome' }, { executablePath: '/usr/bin/google-chrome' }]) {
    try { browser = await chromium.launch(opcoes); break; } catch { /* next */ }
}
if (!browser) {
    console.error('ERRO: não há Chromium nem Chrome para correr o teste. ESTE TESTE NÃO CORREU.');
    process.exit(1);
}
test.after(() => browser.close());

async function open(html, ready) {
    const page = await browser.newPage({ viewport: { width: 1280, height: 800 } });
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.setContent(html, { waitUntil: 'load' });
    await page.waitForSelector(ready);
    page.errors = errors;
    return page;
}
const fixture = () => open(htmlOf(fixtureJs), '#confirmar');

// Opened by the keyboard, as a user without a mouse: focus on the button, Enter.
async function openFrom(page, selector) {
    await page.focus(selector);
    await page.keyboard.press('Enter');
    await page.waitForSelector('[role="dialog"]');
    await page.waitForTimeout(100); // Radix listens for Escape from an effect after the paint
}
const dialogTitle = (page) => page.locator('[role="dialog"] h2').textContent();

// Where the focus is once the dialog is gone and Radix's return (a setTimeout) ran.
async function focusAfterClose(page) {
    await page.waitForSelector('[role="dialog"]', { state: 'detached' });
    await page.waitForTimeout(150);
    return page.evaluate(() => {
        const el = document.activeElement;
        if (!el || el === document.body) return 'BODY';
        return el.id ? `#${el.id}` : `${el.tagName} «${el.textContent.trim()}»`;
    });
}

test('Esc returns the focus to the button that opened the dialog', async () => {
    const page = await fixture();
    await openFrom(page, '#confirmar');
    await page.keyboard.press('Escape');
    assert.equal(await focusAfterClose(page), '#confirmar');
    assert.equal(await page.textContent('#respostas'), '[false]', 'premise: closed as a cancel');
    await page.close();
});

test('«Cancelar» returns the focus to the opener', async () => {
    const page = await fixture();
    await openFrom(page, '#confirmar');
    await page.getByRole('button', { name: 'Cancelar' }).click();
    assert.equal(await focusAfterClose(page), '#confirmar');
    await page.close();
});

test('the backdrop returns the focus to the opener', async () => {
    const page = await fixture();
    await openFrom(page, '#confirmar');
    await page.mouse.click(5, 5);
    assert.equal(await focusAfterClose(page), '#confirmar');
    await page.close();
});

test('confirming returns the focus to the opener when it is still enabled', async () => {
    const page = await fixture();
    await openFrom(page, '#confirmar');
    await page.getByRole('button', { name: 'Remover' }).last().click();
    assert.equal(await focusAfterClose(page), '#confirmar');
    assert.equal(await page.textContent('#respostas'), '[true]');
    await page.close();
});

test('a dialog with a field (focus starts in the field): Esc and Enter return to the opener', async () => {
    const page = await fixture();
    await openFrom(page, '#com-campo');
    assert.equal(await page.evaluate(() => document.activeElement?.id), 'ask-dialog-field', 'premise: the field takes the focus');
    await page.keyboard.press('Escape');
    assert.equal(await focusAfterClose(page), '#com-campo');
    await openFrom(page, '#com-campo');
    await page.keyboard.type('123456789');
    await page.keyboard.press('Enter');
    assert.equal(await focusAfterClose(page), '#com-campo');
    assert.equal(await page.textContent('#respostas'), '[null,"123456789"]');
    await page.close();
});

test('the opener left the page: no error, and nothing else gets the focus', async () => {
    const page = await fixture();
    await openFrom(page, '#remove-se');
    await page.getByRole('button', { name: 'Apagar' }).last().click();
    assert.equal(await focusAfterClose(page), 'BODY');
    assert.equal(await page.locator('#remove-se').count(), 0, 'premise: the opener is gone');
    assert.deepEqual(page.errors, []);
    await page.close();
});

test('the opener was disabled by what it confirmed: nothing else gets the focus', async () => {
    const page = await fixture();
    await openFrom(page, '#ocupado');
    await page.getByRole('button', { name: 'Gravar' }).last().click();
    assert.equal(await focusAfterClose(page), 'BODY');
    assert.equal(await page.locator('#ocupado').isDisabled(), true, 'premise: the opener is disabled');
    await page.close();
});

test('chained questions end on the original opener (all confirmed, and a cancel half-way)', async () => {
    const page = await fixture();
    await openFrom(page, '#encadeado');
    const titles = [await dialogTitle(page)];
    for (const label of ['Fechar processo', 'Continuar']) {
        await page.locator('[role="dialog"]').getByRole('button', { name: label }).click();
        await page.waitForFunction((t) => document.querySelector('[role="dialog"] h2')?.textContent !== t, titles.at(-1));
        titles.push(await dialogTitle(page));
    }
    assert.deepEqual(titles, ['Fechar o processo?', 'Passar para a etapa?', 'Mudar para a etapa?'], 'premise: three questions');
    await page.locator('[role="dialog"]').getByRole('button', { name: 'Continuar' }).click();
    assert.equal(await focusAfterClose(page), '#encadeado');
    assert.equal(await page.textContent('#respostas'), '["chain-done"]');

    await openFrom(page, '#encadeado');
    await page.locator('[role="dialog"]').getByRole('button', { name: 'Fechar processo' }).click();
    await page.waitForFunction(() => document.querySelector('[role="dialog"] h2')?.textContent === 'Passar para a etapa?');
    await page.waitForTimeout(100);
    await page.keyboard.press('Escape');
    assert.equal(await focusAfterClose(page), '#encadeado');
    assert.equal(await page.textContent('#respostas'), '["chain-done","chain-2"]');
    await page.close();
});

test('chained questions with a step in between (the first dialog unmounts first) end on the original opener', async () => {
    const page = await fixture();
    for (const [answer, expected] of [['Sim', '["await-done"]'], ['Escape', '["await-done","await-2"]']]) {
        await openFrom(page, '#encadeado-espera');
        await page.locator('[role="dialog"]').getByRole('button', { name: 'Sim' }).click();
        await page.waitForFunction(() => document.querySelector('[role="dialog"] h2')?.textContent === 'Segunda pergunta?');
        await page.waitForTimeout(100);
        if (answer === 'Escape') await page.keyboard.press('Escape');
        else await page.locator('[role="dialog"]').getByRole('button', { name: 'Sim' }).click();
        assert.equal(await focusAfterClose(page), '#encadeado-espera');
        assert.equal(await page.textContent('#respostas'), expected);
    }
    await page.close();
});

test('a dialog opened with nothing focused does not send the focus to an older opener', async () => {
    const page = await fixture();
    await openFrom(page, '#confirmar');
    await page.keyboard.press('Escape');
    assert.equal(await focusAfterClose(page), '#confirmar', 'premise: the first dialog returned its focus');
    await page.evaluate(() => document.activeElement.blur());
    await page.evaluate(() => { window.__ask({ title: 'Sem origem?' }); });
    await page.waitForSelector('[role="dialog"]');
    await page.keyboard.press('Escape');
    assert.equal(await focusAfterClose(page), 'BODY');
    await page.close();
});

test('a caller that moves the focus once the dialog closes keeps that focus', async () => {
    const page = await fixture();
    for (const close of [() => page.keyboard.press('Escape'), () => page.locator('[role="dialog"]').getByRole('button', { name: 'Continuar' }).click()]) {
        await openFrom(page, '#foca-depois');
        await close();
        assert.equal(await focusAfterClose(page), '#alvo');
    }
    await page.close();
});

test('DialogShell used directly (e.g. «Registar oferta»): Esc and its own button return to the opener', async () => {
    const page = await fixture();
    await openFrom(page, '#shell');
    await page.keyboard.press('Escape');
    assert.equal(await focusAfterClose(page), '#shell');
    await openFrom(page, '#shell');
    await page.click('#shell-cancelar');
    assert.equal(await focusAfterClose(page), '#shell');
    await page.close();
});

// The public insurance RGPD page, with the real page and the real dialog.
const insuranceProps = (state) => ({
    state,
    token: 'tok',
    clientName: 'Ana Silva',
    data: { name: 'Ana Silva', birth_date: '01/01/1990', email: 'ana@example.pt', documents: 'Cartão de Cidadão' },
    insuranceType: 'Vida',
    signedAt: state === 'accepted' ? '2026-11-20T10:00:00+00:00' : null,
});
const insurance = (state, extra = {}) => open(htmlOf(insuranceJs, `window.__INITIAL_PROPS__ = ${JSON.stringify({ ...insuranceProps(state), ...extra })};`), 'main');
// LF-1773 — «Como prefere ser contactado?» on the policyholder's link, with the answers in force.
const withContact = (answers) => ({
    contact: {
        questions: { email: 'Podemos contactá-lo por email?', whatsapp: 'Podemos contactá-lo por WhatsApp?' },
        answers,
        email: 'ana@example.pt',
        phone: '+351 912 345 678',
        proposalState: { cancellable: true },
        clientAnsweredAt: null,
        savedAt: null,
    },
});
const firstQuestion = '[aria-labelledby="rgpd-contact-q-email"] [role="radio"]';
// LF-101108 (walk, 23/11/2026) — a missing answer takes the focus to the first UNANSWERED
// question's tab stop, never to an answered one (Space there would flip that answer).
const questionTabStop = (field) => `[aria-labelledby="rgpd-contact-q-${field}"] [role="radio"][tabindex="0"]`;
const isFocused = (page, selector) => page.evaluate((sel) => document.activeElement === document.querySelector(sel), selector);
// «Não aceito» by the keyboard, a NIF, Enter.
async function refuseWithNif(page) {
    await page.getByRole('button', { name: 'Não aceito' }).focus();
    await page.keyboard.press('Enter');
    await page.waitForSelector('[role="dialog"]');
    await page.waitForTimeout(100);
    await page.keyboard.type('123456789');
    await page.keyboard.press('Enter');
}

test('insurance page: «Voltar» and Esc on «Não aceito» return to «Não aceito»', async () => {
    const page = await insurance('pending');
    const refuse = page.getByRole('button', { name: 'Não aceito' });
    for (const close of [() => page.getByRole('button', { name: 'Voltar' }).click(), () => page.keyboard.press('Escape')]) {
        await refuse.focus();
        await page.keyboard.press('Enter');
        await page.waitForSelector('[role="dialog"]');
        await page.waitForTimeout(100);
        await close();
        assert.equal(await focusAfterClose(page), 'BUTTON «Não aceito»');
    }
    await page.close();
});

test('insurance page: a wrong NIF on «Não aceito» brings the focus back to «Não aceito», enabled again', async () => {
    const page = await insurance('pending');
    await page.getByRole('button', { name: 'Não aceito' }).focus();
    await page.keyboard.press('Enter');
    await page.waitForSelector('[role="dialog"]');
    await page.keyboard.type('999999990');
    await page.keyboard.press('Enter');
    await page.waitForSelector('[role="dialog"]', { state: 'detached' });
    assert.equal(await page.evaluate(() => window.__visits.at(-1).url), '/__route__/public.insurance-rgpd.reject', 'premise: the refusal was posted');
    await page.waitForTimeout(150);
    await page.evaluate(() => window.__finish({ errors: { nif: 'O NIF não confere com o da pessoa deste consentimento.' } }));
    await page.waitForSelector('#reject_nif_error');
    assert.equal(await focusAfterClose(page), 'BUTTON «Não aceito»');
    assert.equal(await page.getByRole('button', { name: 'Não aceito' }).isEnabled(), true);
    await page.close();
});

test('insurance page: a successful withdrawal focuses its result', async () => {
    const page = await insurance('accepted');
    await page.fill('#withdraw_nif', '123456789');
    await page.getByRole('button', { name: 'Retirar o consentimento' }).focus();
    await page.keyboard.press('Enter');
    await page.waitForSelector('[role="dialog"]');
    await page.locator('[role="dialog"]').getByRole('button', { name: 'Retirar o consentimento' }).click();
    await page.waitForSelector('[role="dialog"]', { state: 'detached' });
    assert.equal(await page.evaluate(() => window.__visits.at(-1).url), '/__route__/public.insurance-rgpd.withdraw', 'premise: the withdrawal was posted');
    await page.waitForTimeout(150);
    // Inertia swaps the page's props first, then calls onSuccess and onFinish.
    await page.evaluate(() => window.__setPageProps({ state: 'withdrawn', rejectedAt: '2026-11-23T10:00:00+00:00', data: null }));
    await page.waitForSelector('#insurance-rgpd-result h1');
    await page.evaluate(() => window.__finish());
    assert.equal(await focusAfterClose(page), '#insurance-rgpd-result');
    // LF-101107 — a withdrawal has its own heading, not the refusal's «Resposta registada».
    assert.match(await page.textContent('#insurance-rgpd-result'), /Consentimento retirado.*Retirou o consentimento a /s);
    await page.close();
});

test('insurance page: a wrong NIF on the withdrawal still focuses the NIF field (unchanged)', async () => {
    const page = await insurance('accepted');
    await page.fill('#withdraw_nif', '999999990');
    await page.getByRole('button', { name: 'Retirar o consentimento' }).focus();
    await page.keyboard.press('Enter');
    await page.waitForSelector('[role="dialog"]');
    await page.locator('[role="dialog"]').getByRole('button', { name: 'Retirar o consentimento' }).click();
    await page.waitForSelector('[role="dialog"]', { state: 'detached' });
    await page.waitForTimeout(150);
    await page.evaluate(() => window.__finish({ errors: { nif: 'O NIF não confere com o da pessoa deste consentimento.' } }));
    await page.waitForSelector('#withdraw_nif_error');
    assert.equal(await focusAfterClose(page), '#withdraw_nif');
    await page.close();
});

test('insurance page: «Não aceito» with a contact answer missing ends on the unanswered question, with its error, as «Aceito» does', async () => {
    // Email changed to «Não», WhatsApp still unanswered.
    const page = await insurance('pending', withContact({ email: true, whatsapp: null }));
    await page.locator('[aria-labelledby="rgpd-contact-q-email"]').getByRole('radio', { name: 'Não' }).click();
    await refuseWithNif(page);
    await focusAfterClose(page);
    assert.ok(await page.isVisible('#rgpd-contact-error'), 'the missing answer is said');
    assert.ok(await isFocused(page, questionTabStop('whatsapp')), `focus on the unanswered WhatsApp question, not ${await page.evaluate(() => document.activeElement?.closest('[role="radiogroup"]')?.getAttribute('aria-labelledby') || document.activeElement?.tagName)}`);
    assert.deepEqual(await page.evaluate(() => window.__visits.map((v) => v.url)), [], 'nothing posted');

    // The same answer missing on «Aceito» (no dialog): the same place.
    await page.evaluate(() => document.activeElement.blur());
    await page.check('#terms_accepted');
    await page.getByRole('button', { name: 'Aceito', exact: true }).click();
    await page.waitForTimeout(150);
    assert.ok(await isFocused(page, questionTabStop('whatsapp')), '«Aceito» ends on the unanswered WhatsApp question too');
    await page.close();
});

test('insurance page: «Não aceito» with both contact answers «Não» ends on the warning\'s safe choice', async () => {
    const page = await insurance('pending', withContact({ email: true, whatsapp: false }));
    await page.locator('[aria-labelledby="rgpd-contact-q-email"]').getByRole('radio', { name: 'Não' }).click();
    await refuseWithNif(page);
    await page.waitForSelector('[data-testid="contact-refuse-all-warning"]');
    assert.equal(await focusAfterClose(page), 'BUTTON «Escolher uma forma de contacto»');
    assert.deepEqual(await page.evaluate(() => window.__visits.map((v) => v.url)), [], 'nothing posted before the warning is answered');
    await page.close();
});

test('insurance page, cancelled proposal: a wrong NIF on «Recusar e apagar os meus dados» brings the focus back to it, error described', async () => {
    const page = await insurance('pending', { proposalCancelled: true, refusalErases: true });
    const refuse = page.getByRole('button', { name: 'Recusar e apagar os meus dados' });
    await refuse.focus();
    await page.keyboard.press('Enter');
    await page.waitForSelector('[role="dialog"]');
    await page.waitForTimeout(100);
    await page.keyboard.type('999999990');
    await page.keyboard.press('Enter');
    await page.waitForSelector('[role="dialog"]', { state: 'detached' });
    assert.equal(await page.evaluate(() => window.__visits.at(-1).url), '/__route__/public.insurance-rgpd.reject', 'premise: the refusal was posted');
    await page.waitForTimeout(150);
    await page.evaluate(() => window.__finish({ errors: { nif: 'O NIF não confere com o da pessoa deste consentimento.' } }));
    await page.waitForSelector('#reject_nif_error');
    assert.equal(await focusAfterClose(page), 'BUTTON «Recusar e apagar os meus dados»');
    assert.equal(await refuse.getAttribute('aria-describedby'), 'reject_nif_error');
    assert.equal(await page.getAttribute('#reject_nif_error', 'role'), 'alert');
    await page.close();
});

test('insurance page, cancelled proposal: a successful refusal still focuses its result', async () => {
    const page = await insurance('pending', { proposalCancelled: true, refusalErases: true });
    await page.getByRole('button', { name: 'Recusar e apagar os meus dados' }).focus();
    await page.keyboard.press('Enter');
    await page.waitForSelector('[role="dialog"]');
    await page.keyboard.type('123456789');
    await page.keyboard.press('Enter');
    await page.waitForSelector('[role="dialog"]', { state: 'detached' });
    await page.waitForTimeout(150);
    await page.evaluate(() => window.__setPageProps({ state: 'rejected', rejectedAt: '2026-11-23T10:00:00+00:00', data: null, proposalCancelled: false, erasurePending: true, refusalErases: false }));
    await page.waitForSelector('#insurance-rgpd-result h1');
    await page.evaluate(() => window.__finish());
    assert.equal(await focusAfterClose(page), '#insurance-rgpd-result');
    assert.match(await page.textContent('#insurance-rgpd-result'), /Resposta registada/);
    await page.close();
});

// Fully inside the viewport (1280×800).
const inView = (page, selector) => page.evaluate((sel) => {
    const r = document.querySelector(sel).getBoundingClientRect();
    return r.top >= 0 && r.bottom <= window.innerHeight;
}, selector);

for (const [name, extra, label] of [
    ['«Não aceito»', {}, 'Não aceito'],
    ['«Recusar e apagar os meus dados»', { proposalCancelled: true, refusalErases: true }, 'Recusar e apagar os meus dados'],
]) {
    test(`insurance page, 1280×800: after a wrong NIF on ${name} the button and its error are both in view`, async () => {
        // A full page (a wizard CC reading, health data), reached by Tab from above:
        // the button sits at the bottom edge of the viewport, as in the review.
        const page = await insurance('pending', { ...extra, healthData: true, ccRead: { date: '20/11/2026', consultant: 'Rui Costa', copyKept: true } });
        await page.getByRole('button', { name: label }).evaluate((b) => b.scrollIntoView({ block: 'end' }));
        await page.getByRole('button', { name: label }).focus();
        await page.keyboard.press('Enter');
        await page.waitForSelector('[role="dialog"]');
        await page.keyboard.type('999999990');
        await page.keyboard.press('Enter');
        await page.waitForSelector('[role="dialog"]', { state: 'detached' });
        await page.waitForTimeout(150);
        await page.evaluate(() => window.__finish({ errors: { nif: 'O NIF não confere com o da pessoa deste consentimento.' } }));
        await page.waitForSelector('#reject_nif_error');
        assert.equal(await focusAfterClose(page), `BUTTON «${label}»`);
        await page.evaluate(() => document.activeElement.setAttribute('data-focused', ''));
        assert.ok(await inView(page, '[data-focused]'), 'the button is in view');
        assert.ok(await inView(page, '#reject_nif_error'), 'its error is in view');
        await page.close();
    });
}

// WCAG contrast of an rgb() colour against white.
const contrastOnWhite = (rgb) => {
    const lum = rgb.map((v) => v / 255).map((c) => (c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));
    return 1.05 / (0.2126 * lum[0] + 0.7152 * lum[1] + 0.0722 * lum[2] + 0.05);
};
// The ring colour: the last non-transparent, non-white colour of the focus box-shadow.
const ringColour = (page) => page.evaluate(() => {
    const colours = [...getComputedStyle(document.activeElement).boxShadow.matchAll(/rgba?\(([^)]+)\)/g)]
        .map((m) => m[1].split(',').map((v) => parseFloat(v)))
        .filter((c) => (c[3] ?? 1) > 0 && !(c[0] === 255 && c[1] === 255 && c[2] === 255));
    return colours.at(-1)?.slice(0, 3) ?? null;
});

test('the dialog\'s focus rings (buttons by keyboard, the field) reach 3:1 on white', async () => {
    const page = await fixture();
    await openFrom(page, '#com-campo');
    await page.keyboard.type('1');
    const seen = [];
    for (let i = 0; i < 3; i++) {
        const what = await page.evaluate(() => document.activeElement.textContent || document.activeElement.id);
        const ring = await ringColour(page);
        assert.ok(ring, `${what}: a focus ring is drawn`);
        seen.push(what);
        assert.ok(contrastOnWhite(ring) >= 3, `${what}: ring rgb(${ring}) is ${contrastOnWhite(ring).toFixed(2)}:1 on white`);
        await page.keyboard.press('Tab');
    }
    assert.deepEqual(seen, ['ask-dialog-field', 'Cancelar', 'Recusar'], 'premise: field, then both buttons');
    await page.close();
});

test('insurance page: a wrong NIF on «Não aceito», then «Aceito»: the withdrawal field starts clean', async () => {
    const page = await insurance('pending');
    await page.getByRole('button', { name: 'Não aceito' }).focus();
    await page.keyboard.press('Enter');
    await page.waitForSelector('[role="dialog"]');
    await page.keyboard.type('999999990');
    await page.keyboard.press('Enter');
    await page.waitForSelector('[role="dialog"]', { state: 'detached' });
    await page.waitForTimeout(150);
    await page.evaluate(() => window.__finish({ errors: { nif: 'O NIF não confere com o da pessoa deste consentimento.' } }));
    await page.waitForSelector('#reject_nif_error');
    // Changes their mind: «Aceito» goes through and the page stays mounted (preserveState).
    await page.check('#terms_accepted');
    await page.getByRole('button', { name: 'Aceito', exact: true }).click();
    assert.equal(await page.evaluate(() => window.__visits.at(-1).url), '/__route__/public.insurance-rgpd.accept', 'premise: «Aceito» was posted');
    await page.evaluate(() => window.__setPageProps({ state: 'accepted', signedAt: '2026-11-23T10:00:00+00:00' }));
    await page.waitForSelector('#withdraw_nif');
    await page.evaluate(() => window.__finish());
    await page.waitForTimeout(100);
    assert.equal(await page.locator('#withdraw_nif_error').count(), 0, 'no old NIF error under the withdrawal field');
    assert.equal(await page.getAttribute('#withdraw_nif', 'aria-invalid'), null, 'the withdrawal field is not marked invalid');

    // A real withdrawal error still shows, as before.
    await page.fill('#withdraw_nif', '999999990');
    await page.getByRole('button', { name: 'Retirar o consentimento' }).click();
    await page.locator('[role="dialog"]').getByRole('button', { name: 'Retirar o consentimento' }).click();
    await page.waitForSelector('[role="dialog"]', { state: 'detached' });
    await page.evaluate(() => window.__finish({ errors: { nif: 'O NIF não confere com o da pessoa deste consentimento.' } }));
    await page.waitForSelector('#withdraw_nif_error');
    assert.equal(await page.getAttribute('#withdraw_nif', 'aria-invalid'), 'true');
    await page.close();
});

// LF-101108 UX review (23/11/2026) — the both-«Não» warning now opens inside the answer form, right
// above «Aceito» / «Não aceito»: while it is open its two buttons are the only way on, as the
// section already did with «Guardar». The row comes back when it closes, with the focus as before.
const answerRowVisible = async (page) => [
    await page.getByRole('button', { name: 'Aceito', exact: true }).isVisible(),
    await page.getByRole('button', { name: 'Não aceito' }).isVisible(),
];

test('insurance page: while the both-«Não» warning is open «Aceito» / «Não aceito» are not shown; back on «Escolher…», a wrong NIF after confirming returns to «Não aceito»', async () => {
    const page = await insurance('pending', withContact({ email: true, whatsapp: false }));
    // From «Aceito».
    await page.locator('[aria-labelledby="rgpd-contact-q-email"]').getByRole('radio', { name: 'Não' }).click();
    await page.check('#terms_accepted');
    await page.getByRole('button', { name: 'Aceito', exact: true }).click();
    await page.waitForSelector('[data-testid="contact-refuse-all-warning"]');
    assert.deepEqual(await answerRowVisible(page), [false, false], '«Aceito»: the warning\'s buttons are the only way on');
    await page.getByRole('button', { name: 'Escolher uma forma de contacto' }).click();
    await page.waitForTimeout(100);
    assert.deepEqual(await answerRowVisible(page), [true, true], 'back: the row is there again');
    assert.ok(await isFocused(page, firstQuestion), 'focus on the first question, as before');

    // From «Não aceito» (after the NIF dialog), then confirmed and refused by the server.
    await refuseWithNif(page);
    await page.waitForSelector('[data-testid="contact-refuse-all-warning"]');
    assert.deepEqual(await answerRowVisible(page), [false, false], '«Não aceito»: the same');
    await page.getByRole('button', { name: 'Não escolher nenhuma e cancelar a proposta' }).click();
    await page.waitForSelector('[data-testid="contact-refuse-all-warning"]', { state: 'detached' });
    assert.equal(await page.evaluate(() => window.__visits.at(-1).url), '/__route__/public.insurance-rgpd.reject', 'premise: the refusal was posted');
    await page.waitForTimeout(150);
    await page.evaluate(() => window.__finish({ errors: { nif: 'O NIF não confere com o da pessoa deste consentimento.' } }));
    await page.waitForSelector('#reject_nif_error');
    assert.deepEqual(await answerRowVisible(page), [true, true]);
    assert.equal(await focusAfterClose(page), 'BUTTON «Não aceito»', 'focus back on «Não aceito», the same button as before the warning');
    await page.close();
});

test('insurance page: a missing answer focuses the first unanswered question — email unanswered on «Aceito», WhatsApp unanswered on «Guardar preferências»', async () => {
    // Pending, email unanswered, WhatsApp changed: «Aceito» ends on the email question's tab stop.
    const pending = await insurance('pending', withContact({ email: null, whatsapp: true }));
    await pending.locator('[aria-labelledby="rgpd-contact-q-whatsapp"]').getByRole('radio', { name: 'Não' }).click();
    await pending.check('#terms_accepted');
    await pending.getByRole('button', { name: 'Aceito', exact: true }).click();
    await pending.waitForSelector('#rgpd-contact-error');
    await pending.waitForTimeout(100);
    assert.ok(await isFocused(pending, questionTabStop('email')), 'focus on the unanswered email question');
    assert.deepEqual(await pending.evaluate(() => window.__visits.map((v) => v.url)), [], 'nothing posted');
    await pending.close();

    // Answered: email changed to «Não», WhatsApp unanswered, «Guardar preferências».
    const answered = await insurance('accepted', withContact({ email: true, whatsapp: null }));
    await answered.locator('[aria-labelledby="rgpd-contact-q-email"]').getByRole('radio', { name: 'Não' }).click();
    await answered.getByRole('button', { name: 'Guardar preferências' }).click();
    await answered.waitForSelector('#rgpd-contact-error');
    await answered.waitForTimeout(100);
    assert.equal((await answered.textContent('#rgpd-contact-error')).trim(), 'Responda às duas perguntas para guardar.');
    assert.ok(await isFocused(answered, questionTabStop('whatsapp')), '«Guardar»: focus on the unanswered WhatsApp question');
    await answered.close();
});

// LF-101108 (walk, 23/11/2026) — «Confira os seus dados» at 320 px: a value never breaks inside a
// word that fits (the date «10/03/1985» split as «10/03/19 | 85»); only an email longer than the
// row may break, and nothing scrolls sideways.
test('insurance page, 320 px: «Confira os seus dados» keeps short values whole; a long email breaks inside the row', async () => {
    const page = await insurance('pending', {
        data: { name: 'Ana Maria Silva', birth_date: '10/03/1985', email: 'ana.maria.silva.albuquerque.longo@exemplo-dominio.pt', documents: 'Cartão de Cidadão' },
    });
    await page.setViewportSize({ width: 320, height: 800 });
    await page.waitForTimeout(100);
    const measured = await page.evaluate(() => {
        const span = (text) => [...document.querySelectorAll('main span')].find((s) => s.textContent === text);
        // Distinct line tops of a word inside a span: 1 = the word is not split.
        const linesOf = (el, word) => {
            const node = el.firstChild;
            const start = node.textContent.indexOf(word);
            const range = document.createRange();
            range.setStart(node, start);
            range.setEnd(node, start + word.length);
            return new Set([...range.getClientRects()].map((r) => Math.round(r.top))).size;
        };
        const date = span('10/03/1985');
        const docs = span('Cartão de Cidadão');
        const email = span('ana.maria.silva.albuquerque.longo@exemplo-dominio.pt');
        const row = email.parentElement.getBoundingClientRect();
        return {
            found: !!(date && docs && email),
            date: linesOf(date, '10/03/1985'),
            words: ['Cartão', 'de', 'Cidadão'].map((w) => linesOf(docs, w)),
            emailInside: email.getBoundingClientRect().right <= row.right + 0.5,
            scroll: document.documentElement.scrollWidth - window.innerWidth,
        };
    });
    assert.ok(measured.found, 'premise: the values are shown');
    assert.equal(measured.date, 1, 'the date on one line, not «10/03/19 | 85»');
    assert.deepEqual(measured.words, [1, 1, 1], 'words wrap whole');
    assert.ok(measured.emailInside, 'the long email stays inside its row');
    assert.ok(measured.scroll <= 0, `no horizontal scroll (${measured.scroll} px)`);
    await page.close();
});

// LF-101108 × LF-101116 (23/11/2026) — while pending the both-«Não» warning sits inside the RGPD
// answer form, and on a cancellable proposal it asks the holder's NIF in a text field. Enter in
// that field is the warning's confirmation (as its button), never an implicit submission of the
// answer form. A wrong NIF comes back in the warning, the answer row stays hidden, nothing is signed.
async function bothNoAcceptWithNifField(page) {
    await page.locator('[aria-labelledby="rgpd-contact-q-email"]').getByRole('radio', { name: 'Não' }).click();
    await page.check('#terms_accepted');
    await page.getByRole('button', { name: 'Aceito', exact: true }).click();
    await page.waitForSelector('[data-testid="contact-refuse-all-nif"]');
    assert.deepEqual(await page.evaluate(() => window.__visits.map((v) => v.url)), [], 'premise: nothing posted before the confirmation');
}

test('insurance page: Enter in the both-«Não» warning\'s NIF field confirms the warning, as its button', async () => {
    const page = await insurance('pending', withContact({ email: true, whatsapp: false }));
    await bothNoAcceptWithNifField(page);
    await page.fill('[data-testid="contact-refuse-all-nif"]', '123456789');
    await page.press('[data-testid="contact-refuse-all-nif"]', 'Enter');
    await page.waitForTimeout(150);
    const visits = await page.evaluate(() => window.__visits.map((v) => ({ url: v.url, body: v.body })));
    assert.deepEqual(visits, [{
        url: '/__route__/public.insurance-rgpd.accept',
        body: { terms_accepted: true, contact: { email: false, whatsapp: false, confirm_none: true, nif: '123456789' } },
    }], 'one post: «Aceito» continued with the NIF, exactly as the confirm button');
    assert.equal(page.errors.length, 0, page.errors.join('\n'));
    await page.close();
});

test('insurance page: both «Não» on a cancellable proposal — a wrong NIF stays in the warning (row hidden, nothing signed); the right one goes', async () => {
    const page = await insurance('pending', withContact({ email: true, whatsapp: false }));
    await bothNoAcceptWithNifField(page);
    await page.fill('[data-testid="contact-refuse-all-nif"]', '999999990');
    await page.getByRole('button', { name: 'Não escolher nenhuma e cancelar a proposta' }).click();
    await page.waitForTimeout(150);
    assert.equal(await page.evaluate(() => window.__visits.at(-1).body.contact.nif), '999999990');
    await page.evaluate(() => window.__finish({ errors: { contact_nif: 'O NIF não confere com o do tomador desta proposta.' } }));
    await page.waitForSelector('#rgpd-contact-refuse-all-nif-error');
    assert.equal((await page.textContent('#rgpd-contact-refuse-all-nif-error')).trim(), 'O NIF não confere com o do tomador desta proposta.');
    assert.equal(await page.getAttribute('[data-testid="contact-refuse-all-nif"]', 'aria-invalid'), 'true');
    assert.deepEqual(await answerRowVisible(page), [false, false], 'the row stays hidden while the warning is open');
    assert.ok(await page.isVisible('#terms_accepted'), 'still the answer form: nothing signed');
    assert.equal(await page.locator('#insurance-rgpd-result').count(), 0, 'no result');

    // The right NIF: the cancellation goes (the server cancels the proposal — InsuranceContactConsentWizardTest).
    await page.fill('[data-testid="contact-refuse-all-nif"]', '123456789');
    await page.getByRole('button', { name: 'Não escolher nenhuma e cancelar a proposta' }).click();
    await page.waitForTimeout(150);
    const last = await page.evaluate(() => window.__visits.at(-1).body);
    assert.deepEqual({ email: last.email, whatsapp: last.whatsapp, confirm_none: last.confirm_none, nif: last.nif }, { email: false, whatsapp: false, confirm_none: true, nif: '123456789' });
    await page.close();
});
