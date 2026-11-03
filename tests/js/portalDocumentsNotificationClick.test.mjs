// LF-1560 — the portal robot's bell («Documentos obtidos automaticamente…»)
// opens the process when clicked, like «Documentos em validação».
//
// Before: the type was missing from the page's switch, so the click only
// marked it read and left the credit manager on the notifications page.
//
// Real page (Pages/Notifications/Index + AuthenticatedLayout) in Playwright's
// Chromium (never the shared Chrome). Inertia is the stub that records visits.
//
// Run: `node tests/js/portalDocumentsNotificationClick.test.mjs`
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

const dir = bundleDir('notif-portal-');

const entry = join(dir, 'entry.jsx');
writeFileSync(
    entry,
    `import { createRoot } from 'react-dom/client';
     import Page from '${join(root, 'tests/js/fixtures/portalDocumentsNotificationPage.jsx')}';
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

const TITLE = 'Documentos obtidos automaticamente para o processo N.º 5037';

await test('a gestora abre o processo ao clicar no aviso do robô', async () => {
    const visits = await clickOn(TITLE, ['CreditManager']);
    assert.deepStrictEqual(visits.map((v) => v.url), ['/__route__/process.detail.by-id/{"id":243}'], `visitas: ${JSON.stringify(visits)}`);
});

await browser.close();
servidor.close();
console.log(`\n${passed} passed, ${failed} failed`);
process.exitCode = failed ? 1 : 0;
