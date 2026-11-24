// LF-101108 × LF-101116 (walk, 23/11/2026) — the both-«Não» warning asks the holder's NIF when
// the answer cancels the proposal. After a NIF error (wrong, or confirmed empty) the warning
// stayed open for good: «Escolher uma forma de contacto» and a toggle change did not close it,
// and the buttons it hides («Aceito» / «Não aceito» on the insurance RGPD page, «Confirmar
// preferências» on the contact page) never came back — a dead end until a reload. The cause:
// the warning is also shown while a `contact_nif` error is there (the form's own errors and, on
// the contact page, Inertia's page errors), and closing it cleared only `contact`.
//
// Decisions pinned here (Ricardo's flow, 23/11/2026), on both pages:
//   - after a NIF error the focus is on the NIF field, so it can be corrected;
//   - «Escolher uma forma de contacto» and a toggle change close the warning, clear the NIF
//     error and the typed NIF, and the hidden buttons come back;
//   - a later both-«Não» opens a fresh warning (empty field, no error).
//   - LOW-3 (t3y + t40, #1621): on a stale page (loaded while the proposal could not be cancelled)
//     the server's NIF error turns the warning into the cancel one: the cancel sentence, the NIF
//     field and the cancel button together, never the «nothing is cancelled» sentence next to a
//     NIF field and a «cancelar a proposta» button.
//
// The real pages, bundled with esbuild, in Playwright's Chromium with the app's CSS. Inertia is a
// stand-in that records the posts and lets the test answer them as the server would: a 422 sets
// the page errors (usePage) and calls onError, as Inertia does.
//
//   node --test tests/js/refuseAllWarningNifLockIn.test.mjs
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

const dir = bundleDir('refuse-all-nif-');

const inertiaStub = join(dir, 'inertia.jsx');
writeFileSync(inertiaStub, `
import React from 'react';
window.__visits = [];
let pageErrors = {};
const listeners = new Set();
// The server's answer: page errors first (a new object on every response), then the callbacks.
window.__finish = ({ errors } = {}) => {
    pageErrors = errors ?? {};
    listeners.forEach((f) => f());
    const { options } = window.__visits.at(-1);
    if (errors) options.onError?.(errors);
    else options.onSuccess?.();
    options.onFinish?.();
};
export const Head = () => null;
export const Link = ({ children, ...props }) => React.createElement('a', props, children);
export function usePage() {
    const [, force] = React.useState(0);
    React.useEffect(() => {
        const f = () => force((n) => n + 1);
        listeners.add(f);
        return () => listeners.delete(f);
    }, []);
    return { props: { errors: pageErrors } };
}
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

async function bundleOf(name, pagePath) {
    const entry = join(dir, `${name}-entry.jsx`);
    writeFileSync(
        entry,
        `import { createRoot } from 'react-dom/client';
         import Page from '${pagePath}';
         window.route = (routeName) => '/__route__/' + routeName;
         createRoot(document.getElementById('app')).render(<Page {...window.__INITIAL_PROPS__} />);`,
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
        loader: { '.jsx': 'jsx', '.js': 'jsx', '.png': 'dataurl', '.svg': 'dataurl', '.webp': 'dataurl', '.jpg': 'dataurl' },
    });
    return readFileSync(out, 'utf8');
}
const cssOut = join(dir, 'app.css');
execFileSync(
    join(root, 'node_modules', '.bin', 'tailwindcss'),
    ['-c', join(root, 'tailwind.config.js'), '-i', join(root, 'resources/css/app.css'), '-o', cssOut, '--minify'],
    { cwd: root, stdio: 'pipe' },
);
const css = readFileSync(cssOut, 'utf8');
const htmlOf = (js, props) => `<!doctype html><html><head><meta charset="utf-8"><style>${css}</style></head>
<body><div id="app"></div><script>window.__INITIAL_PROPS__ = ${JSON.stringify(props)};</script><script>${js}</script></body></html>`;
const insuranceJs = await bundleOf('insurance', join(root, 'resources/js/Pages/Public/InsuranceRgpdConsent.jsx'));
const contactJs = await bundleOf('contact', join(root, 'resources/js/Pages/Public/ContactPreferences.jsx'));

let browser = null;
for (const opcoes of [{}, { channel: 'chrome' }, { executablePath: '/usr/bin/google-chrome' }]) {
    try { browser = await chromium.launch(opcoes); break; } catch { /* next */ }
}
if (!browser) {
    console.error('ERRO: nenhum Chromium disponível (`npx playwright install chromium`). ESTE TESTE NÃO CORREU.');
    process.exit(1);
}
test.after(() => browser.close());

async function open(js, props, ready) {
    const page = await browser.newPage({ viewport: { width: 1280, height: 800 } });
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.setContent(htmlOf(js, props), { waitUntil: 'load' });
    await page.waitForSelector(ready);
    page.errors = errors;
    return page;
}

const NIF_MISSING = 'Indique o seu NIF para confirmar que não quer ser contactado(a) e que a proposta é cancelada.';
const NIF_WRONG = 'O NIF não confere com o do tomador desta proposta.';
const WARNING = '[data-testid="contact-refuse-all-warning"]';
const NIF = '[data-testid="contact-refuse-all-nif"]';
const CONFIRM = 'Não escolher nenhuma e cancelar a proposta';
const activeId = (page) => page.evaluate(() => document.activeElement?.id || document.activeElement?.tagName);
const radio = (page, labelledBy, name) => page.locator(`[aria-labelledby="${labelledBy}"]`).getByRole('radio', { name });

// The two pages, with what each hides while the warning is open and how it opens it.
const PAGES = {
    'insurance RGPD page (pending)': {
        open: (cancellable = true) => open(insuranceJs, {
            state: 'pending', token: 'tok', clientName: 'Ana Silva', data: { name: 'Ana Silva' },
            contact: {
                questions: { email: 'Podemos contactá-lo por email?', whatsapp: 'Podemos contactá-lo por WhatsApp?' },
                answers: { email: true, whatsapp: false }, email: 'ana@example.pt', phone: '+351 912 345 678',
                proposalState: { cancellable }, clientAnsweredAt: null, savedAt: null,
            },
        }, 'main'),
        q: 'rgpd-contact-q',
        nifId: 'rgpd-contact-refuse-all-nif',
        cancels: 'Tem de escolher pelo menos uma forma de contacto. Se não escolher nenhuma, a sua proposta de seguro será cancelada.',
        keeps: 'Se não escolher nenhuma, deixa de receber por email e WhatsApp os avisos sobre o seu seguro.',
        hidden: [['Aceito', true], ['Não aceito', false]],
        prepare: (page) => page.check('#terms_accepted'),
        submit: (page) => page.getByRole('button', { name: 'Aceito', exact: true }).click(),
    },
    'contact page': {
        open: (cancellable = true) => open(contactJs, {
            token: 'tok', firstName: 'Ana', insuranceName: 'Seguro de Vida', email: 'ana@example.pt', phone: '+351 912 345 678',
            questions: { email: 'Podemos contactar-te por email?', whatsapp: 'Podemos contactar-te por WhatsApp?' },
            answers: { email: true, whatsapp: false }, answeredByClient: false, savedAt: null,
            proposalCancelled: false, proposalState: { cancellable, cancelled: false, policy_active: false },
        }, 'form'),
        q: 'contact-q',
        nifId: 'contact-refuse-all-nif',
        cancels: 'Tens de escolher pelo menos uma forma de contacto. Se não escolheres nenhuma, a tua proposta de seguro será cancelada.',
        keeps: 'Se não escolheres nenhuma, deixas de receber por email e WhatsApp os avisos sobre o teu seguro.',
        hidden: [['Confirmar preferências', false]],
        prepare: async () => {},
        submit: (page) => page.getByRole('button', { name: 'Confirmar preferências' }).click(),
    },
};

const hiddenVisible = (page, p) => Promise.all(p.hidden.map(([name, exact]) => page.getByRole('button', { name, exact }).isVisible()));

for (const [name, p] of Object.entries(PAGES)) {
    test(`${name}: after a NIF error the focus is on the field; «Escolher…» and a toggle close the warning, clear the NIF, bring the buttons back`, async () => {
        const page = await p.open();
        const allShown = p.hidden.map(() => true);
        const noneShown = p.hidden.map(() => false);
        await radio(page, `${p.q}-email`, 'Não').click();
        await p.prepare(page);

        // 1. Confirmed with the field empty: the server asks for the NIF.
        await p.submit(page);
        await page.waitForSelector(NIF);
        assert.deepEqual(await hiddenVisible(page, p), noneShown, 'premise: the warning\'s buttons are the only way on');
        await page.getByRole('button', { name: CONFIRM }).click();
        await page.waitForTimeout(100);
        await page.evaluate((m) => window.__finish({ errors: { contact_nif: m } }), NIF_MISSING);
        await page.waitForSelector(`#${p.nifId}-error`);
        await page.waitForTimeout(100);
        assert.equal(await activeId(page), p.nifId, 'after a NIF error the focus is on the NIF field');

        // 2. «Escolher uma forma de contacto»: closed, error gone, buttons back.
        await page.getByRole('button', { name: 'Escolher uma forma de contacto' }).click();
        await page.waitForTimeout(100);
        assert.equal(await page.locator(WARNING).count(), 0, '«Escolher…» closes the warning');
        assert.deepEqual(await hiddenVisible(page, p), allShown, 'the hidden buttons come back');

        // 3. Both «Não» still chosen, submitted again: a fresh warning.
        await p.submit(page);
        await page.waitForSelector(NIF);
        assert.equal(await page.inputValue(NIF), '', 'fresh warning: the NIF field is empty');
        assert.equal(await page.locator(`#${p.nifId}-error`).count(), 0, 'fresh warning: no old error');

        // 4. A wrong NIF, then a toggle change: closed too, and the typed NIF forgotten.
        await page.fill(NIF, '999999990');
        await page.getByRole('button', { name: CONFIRM }).click();
        await page.waitForTimeout(100);
        await page.evaluate((m) => window.__finish({ errors: { contact_nif: m } }), NIF_WRONG);
        await page.waitForSelector(`#${p.nifId}-error`);
        await page.waitForTimeout(100);
        assert.equal(await activeId(page), p.nifId, 'a wrong NIF: the focus back on the field');
        await radio(page, `${p.q}-email`, 'Sim').click();
        await page.waitForTimeout(100);
        assert.equal(await page.locator(WARNING).count(), 0, 'a toggle change closes the warning');
        assert.deepEqual(await hiddenVisible(page, p), allShown, 'the hidden buttons come back');
        await radio(page, `${p.q}-email`, 'Não').click();
        await p.submit(page);
        await page.waitForSelector(NIF);
        assert.equal(await page.inputValue(NIF), '', 'the typed NIF is not kept');
        assert.equal(page.errors.length, 0, page.errors.join('\n'));
        await page.close();
    });
}

for (const [name, p] of Object.entries(PAGES)) {
    test(`${name}: stale page (not cancellable when loaded) — the server's NIF error turns the warning into the cancel one, sentence included (LOW-3)`, async () => {
        const page = await p.open(false);
        const KEEP_LABEL = 'Não quero ser contactado(a)';
        const sentence = () => page.locator(`${WARNING} p.font-bold`).first().textContent();
        await radio(page, `${p.q}-email`, 'Não').click();
        await p.prepare(page);

        // As loaded: nothing is cancelled, so no NIF and the «keeps» sentence.
        await p.submit(page);
        await page.waitForSelector(WARNING);
        assert.equal(await sentence(), p.keeps, 'premise: the stale page warns that nothing is cancelled');
        assert.equal(await page.locator(NIF).count(), 0, 'premise: no NIF field');
        await page.getByRole('button', { name: KEEP_LABEL }).click();
        await page.waitForTimeout(100);

        // The server now says the answer cancels the proposal: it asks for the NIF.
        await page.evaluate((m) => window.__finish({ errors: { contact_nif: m } }), NIF_MISSING);
        await page.waitForSelector(NIF);
        await page.waitForTimeout(100);
        assert.equal(await sentence(), p.cancels, 'with the NIF asked, the warning says the proposal is cancelled');
        assert.equal(await page.getByRole('button', { name: CONFIRM }).count(), 1, 'the cancel button');
        assert.equal(await page.getByRole('button', { name: KEEP_LABEL }).count(), 0, 'no «keeps» button');
        assert.equal(page.errors.length, 0, page.errors.join('\n'));
        await page.close();
    });
}
