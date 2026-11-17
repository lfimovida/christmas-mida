// LF-100387 — every real-estate notification that reaches the bell opens its
// process when clicked, and says which process (and, for an offer, who and how
// much).
//
// Before: "RGPD assinado" and "Proposta de compra recebida" were missing from
// the page's click switch, so the click did nothing; the offer's title named no
// process and the line below repeated the title.
//
// Real page (Pages/Notifications/Index + AuthenticatedLayout) in Playwright's
// Chromium (never the shared Chrome). Inertia is the stub that records visits;
// route() here keeps its params so the test sees WHICH process is opened.
//
// Run: `node tests/js/realEstateNotificationsClick.test.mjs`
import assert from 'node:assert';
import { build } from 'esbuild';
import { readFileSync, writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { createServer } from 'node:http';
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

const dir = bundleDir('notif-imob-');

const entry = join(dir, 'entry.jsx');
writeFileSync(
    entry,
    `import { createRoot } from 'react-dom/client';
     import Page from ${JSON.stringify(join(root, 'tests/js/fixtures/realEstateNotificationsPage.jsx'))};
     window.route = (name, params) => '/__route__/' + name + (params ? '/' + JSON.stringify(params) : '');
     createRoot(document.getElementById('app')).render(<Page />);`,
);

const bundle = join(dir, 'bundle.js');
await build({
    entryPoints: [entry],
    outfile: bundle,
    bundle: true,
    format: 'iife',
    platform: 'browser',
    jsx: 'automatic',
    logLevel: 'silent',
    define: { 'import.meta.env': '{}', 'process.env.NODE_ENV': '"production"' },
    alias: {
        '@': join(root, 'resources/js'),
        '@inertiajs/react': join(root, 'tests/js/fixtures/inertiaBrowserStub.jsx'),
    },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.png': 'dataurl', '.svg': 'dataurl' },
});

const html = `<!doctype html><html><head><meta charset="utf-8"></head>
<body><div id="app"></div><script>${readFileSync(bundle, 'utf8')}</script></body></html>`;

const servidor = createServer((req, res) => {
    if (req.url === '/') {
        res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
        res.end(html);
        return;
    }
    res.writeHead(404);
    res.end();
});
await new Promise((ok) => servidor.listen(0, '127.0.0.1', ok));
const urlBase = `http://127.0.0.1:${servidor.address().port}/`;

let browser = null;
for (const opcoes of [{}, { channel: 'chrome' }, { executablePath: '/usr/bin/google-chrome' }]) {
    try {
        browser = await chromium.launch(opcoes);
        break;
    } catch {
        // try the next one
    }
}
if (!browser) {
    console.error('ERRO: não há Chromium nem Chrome. ESTE TESTE NÃO CORREU.');
    servidor.close();
    process.exit(1);
}

let passed = 0;
let failed = 0;
async function test(name, fn) {
    try {
        await fn();
        passed++;
        console.log('  ok -', name);
    } catch (e) {
        failed++;
        console.log('  FAIL -', name, '\n        ', e.message.split('\n').slice(0, 3).join('\n         '));
    }
}

async function clickOn(title) {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    await page.goto(urlBase, { waitUntil: 'load' });
    await page.getByRole('heading', { name: title }).click();
    const visits = await page.evaluate(() => window.__VISITS__ || []);
    await page.close();
    return visits;
}

const detail = (id) => `/__route__/real-estate.process.detail/${JSON.stringify({ id })}`;

// Control: the one that already worked keeps working.
await test('«o proprietário enviou documentos» abre o processo (controlo)', async () => {
    const visits = await clickOn('Imobiliário: o proprietário enviou documentos — Processo LFI.09.010');
    assert.deepStrictEqual(visits.map((v) => v.url), [detail(15)]);
});

await test('«RGPD» (assinado ou recusado) abre o processo', async () => {
    const visits = await clickOn('Imobiliário: o proprietário recusou o RGPD — Processo LFI.09.009');
    assert.deepStrictEqual(visits.map((v) => v.url), [detail(14)], `visitas: ${JSON.stringify(visits)}`);
});

await test('«Proposta de compra recebida» abre o processo', async () => {
    const visits = await clickOn('Imobiliário: proposta de compra recebida — Processo LFI.09.009');
    assert.deepStrictEqual(visits.map((v) => v.url), [detail(14)], `visitas: ${JSON.stringify(visits)}`);
});

await test('a linha por baixo diz quem, quanto e o que aconteceu, em vez de repetir o título', async () => {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    await page.goto(urlBase, { waitUntil: 'load' });
    const text = (await page.locator('main').innerText()).replace(/\s+/g, ' ');
    await page.close();
    assert.ok(text.includes('Proposta de compra de Ana Teste por 230 000,00 €, por registar — Processo LFI.09.009'), text.slice(0, 800));
    assert.ok(text.includes('Manuel Sousa Pinto recusou o RGPD — Processo LFI.09.009'), text.slice(0, 800));
});

await test('a notificação financeira abre a proposta persistida', async () => {
    const visits = await clickOn('Alteração de variável financeira');
    assert.deepStrictEqual(visits.map(v => v.url), ['/__route__/admin.dynamic-settings.index/{"proposal":79}']);
});

await test('a notificação distingue a Euribor de Vida Habitação', async () => {
    const page = await browser.newPage();
    await page.goto(urlBase, { waitUntil: 'load' });
    assert.ok((await page.locator('main').innerText()).includes('Euribor padrão — Vida Habitação: 2.217% → 2.954%'));
    await page.close();
});

await test('as notificações de tickets da main continuam a abrir o ticket', async () => {
    for (const title of ['Novo Ticket', 'Nova Resposta num Ticket', 'Estado do Ticket Alterado']) {
        const visits = await clickOn(title);
        assert.deepStrictEqual(visits.map(v => v.url), ['/__route__/tickets.show/42']);
    }
});

await browser.close();
servidor.close();
console.log(`\n${passed} passed, ${failed} failed`);
process.exitCode = failed ? 1 : 0;
