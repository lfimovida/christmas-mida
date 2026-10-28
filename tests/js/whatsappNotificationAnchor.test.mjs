// LF-100571 — the «Mensagem de WhatsApp» notification opens the process ON the
// conversation (#conversa-whatsapp, LF-1462).
//
// Before: since LF-100373 the click went through /processos/por-id/{id}, which
// answers a redirect to /processos/detalhe/{number}. Inertia only puts the
// requested hash back when the response URL equals the requested one, so the
// anchor was dropped and the process opened on «Resumo», at the top.
//
// Real page (Pages/Notifications/Index) in Playwright's Chromium (never the
// shared Chrome). Inertia is the stub that records visits; route() here keeps
// its params so the test sees WHICH route and key are opened.
//
// Run: `node tests/js/whatsappNotificationAnchor.test.mjs`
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

const dir = bundleDir('notif-whatsapp-');

const entry = join(dir, 'entry.jsx');
writeFileSync(
    entry,
    `import { createRoot } from 'react-dom/client';
     import Page from '${join(root, 'tests/js/fixtures/whatsappNotificationPage.jsx')}';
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

async function clickOn(text) {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    await page.goto(urlBase, { waitUntil: 'load' });
    await page.getByText(text, { exact: false }).click();
    const visits = await page.evaluate(() => window.__VISITS__ || []);
    await page.close();
    return visits.map((v) => v.url);
}

const detail = (params) => `/__route__/process.detail/${JSON.stringify(params)}`;
const byId = (id) => `/__route__/process.detail.by-id/${JSON.stringify({ id })}`;

// LF-100571 (DEV rehearsal): the number link also carries the id it was
// issued for, so a number reused after a deletion is refused (404) instead of
// opening the process that inherited it.
await test('WhatsApp com número: vai direto ao detalhe pelo número e pelo id do processo, com a âncora da conversa', async () => {
    const visits = await clickOn('processo nº 5066');
    assert.deepStrictEqual(visits, [detail({ processId: '5066', id: 333 }) + '#conversa-whatsapp'], `visitas: ${JSON.stringify(visits)}`);
});

await test('WhatsApp sem número (etiqueta «GC <id>»): nunca usa a etiqueta como chave, abre pelo id', async () => {
    const visits = await clickOn('processo nº GC 412');
    assert.deepStrictEqual(visits, [byId(412) + '#conversa-whatsapp'], `visitas: ${JSON.stringify(visits)}`);
});

// Control: the other process notifications carry no anchor and keep going
// through the by-id entry.
await test('mudança de etapa continua a abrir pelo id (controlo)', async () => {
    const visits = await clickOn('Financiamento 5029 mudou para');
    assert.deepStrictEqual(visits, [byId(192)], `visitas: ${JSON.stringify(visits)}`);
});

await browser.close();
servidor.close();
console.log(`\n${passed} passed, ${failed} failed`);
process.exitCode = failed ? 1 : 0;
