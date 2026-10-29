// LF-1409 — the monthly simulator-rates reminder in the bell says what to do
// and, for whoever can open the settings, opens «Simulador de Crédito —
// Valores» when clicked.
//
// Before: the line under the title repeated the title, and the click did
// nothing (pointer cursor, no navigation) for every role.
//
// Real page (Pages/Notifications/Index + AuthenticatedLayout) in Playwright's
// Chromium (never the shared Chrome). Inertia is the stub that records visits.
//
// Run: `node tests/js/simulatorRatesNotificationClick.test.mjs`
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

const dir = bundleDir('notif-taxas-');

const entry = join(dir, 'entry.jsx');
writeFileSync(
    entry,
    `import { createRoot } from 'react-dom/client';
     import Page from '${join(root, 'tests/js/fixtures/simulatorRatesNotificationPage.jsx')}';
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

async function clickOn(title, roles) {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    await page.addInitScript((r) => { window.__ROLES__ = r; }, roles);
    await page.goto(urlBase, { waitUntil: 'load' });
    await page.getByRole('heading', { name: title }).click();
    const visits = await page.evaluate(() => window.__VISITS__ || []);
    await page.close();
    return visits;
}

const TITLE = 'Lembrete: atualizar Euribor, TAEG e Imposto do Selo — outubro de 2026';

await test('o CEO abre «Simulador de Crédito — Valores» ao clicar', async () => {
    const visits = await clickOn(TITLE, ['CEO']);
    assert.deepStrictEqual(visits.map((v) => v.url), ['/__route__/admin.credit-simulator-settings.index'], `visitas: ${JSON.stringify(visits)}`);
});

await test('o SuperAdmin também', async () => {
    const visits = await clickOn(TITLE, [{ name: 'SuperAdmin' }]);
    assert.deepStrictEqual(visits.map((v) => v.url), ['/__route__/admin.credit-simulator-settings.index'], `visitas: ${JSON.stringify(visits)}`);
});

await test('a Diretora Financeira, que não abre a página, fica onde está', async () => {
    const visits = await clickOn(TITLE, ['FinancialDirector']);
    assert.deepStrictEqual(visits, []);
});

await test('a linha por baixo diz o que rever, em vez de repetir o título', async () => {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    await page.goto(urlBase, { waitUntil: 'load' });
    const text = (await page.locator('main').innerText()).replace(/\s+/g, ' ');
    await page.close();
    assert.ok(text.includes('Rever os valores dos simuladores: a Euribor do Vida Habitação, o Imposto do Selo e a TAEG.'), text.slice(0, 800));
    assert.strictEqual(text.split('Lembrete: atualizar Euribor').length - 1, 1, text.slice(0, 800));
});

await browser.close();
servidor.close();
console.log(`\n${passed} passed, ${failed} failed`);
process.exitCode = failed ? 1 : 0;
