// LF-1560 (review of #805) — after a session that filed part of what was
// asked, the client can ask again for what is left.
//
// Before: the offer card kept its first selection across the page reload, so
// «Obter automaticamente» also sent the document already filed and the
// platform refused the whole try («Estes documentos já não podem ser obtidos
// automaticamente»); the consent box stayed ticked from the previous try.
//
// Real component in Playwright's Chromium (never the shared Chrome).
//
// Run: `node tests/js/portalAutoFetchRetry.test.mjs`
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

const dir = bundleDir('portal-retry-');

const entry = join(dir, 'entry.jsx');
writeFileSync(
    entry,
    `import { createRoot } from 'react-dom/client';
     import Page from '${join(root, 'tests/js/fixtures/portalAutoFetchRetryPage.jsx')}';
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

async function page() {
    const p = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    await p.goto(urlBase, { waitUntil: 'load' });
    return p;
}
const CONSENT = 'Autorizo a obtenção destes documentos no Portal das Finanças em meu nome.';

await test('depois de um resultado parcial, voltar a pedir envia só o que o cartão mostra', async () => {
    const p = await page();
    // the session filed the assessment note: the reloaded offer only has the IRS
    await p.evaluate(() => window.__setDocs(['at_irs']));
    await p.getByLabel(CONSENT).check();
    await p.getByRole('button', { name: 'Obter automaticamente' }).click();
    await p.waitForFunction(() => window.__POSTS__.length === 1);
    const posts = await p.evaluate(() => window.__POSTS__);
    await p.close();
    assert.deepStrictEqual(posts[0].data.docs, ['at_irs'], JSON.stringify(posts));
});

// LF-100687 (Ricardo, 09/11/2026): the tick stays while the page is open; every start still
// sends the consent, and the platform records it per session.
await test('a autorização fica marcada depois de «Obter automaticamente» e o pedido leva-a', async () => {
    const p = await page();
    await p.getByLabel(CONSENT).check();
    await p.getByRole('button', { name: 'Obter automaticamente' }).click();
    await p.waitForFunction(() => window.__POSTS__.length === 1);
    const checked = await p.getByLabel(CONSENT).isChecked();
    const posts = await p.evaluate(() => window.__POSTS__);
    await p.close();
    assert.strictEqual(checked, true);
    assert.strictEqual(posts[0].data.consent, true, JSON.stringify(posts));
});

// LF-100687: after a partial result the offered list changes and the card is rebuilt;
// the tick must survive that, or the client has to give it again for the retry.
await test('depois de um resultado parcial a autorização continua marcada', async () => {
    const p = await page();
    await p.getByLabel(CONSENT).check();
    await p.evaluate(() => window.__setDocs(['at_irs']));
    // the rebuilt card no longer lists the assessment note
    await p.getByLabel('Nota de liquidação do IRS').waitFor({ state: 'detached' });
    const checked = await p.getByLabel(CONSENT).isChecked();
    await p.close();
    assert.strictEqual(checked, true);
});

await browser.close();
servidor.close();
console.log(`\n${passed} passed, ${failed} failed`);
process.exitCode = failed ? 1 : 0;
