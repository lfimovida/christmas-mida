// LF-1629 — «em segundo plano»: depois do login o cliente pode fechar o
// modal (ou a página) e o robô continua; a página vai relendo a sessão e,
// quando ela acaba, recarrega para mostrar os documentos arquivados.
// Antes do login o modal não fecha (o login é ao vivo, LF-1560).
//
// Real component in Playwright's Chromium (never the shared Chrome).
//
// Run: `node tests/js/portalAutoFetchBackground.test.mjs`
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

const dir = bundleDir('portal-background-');

const entry = join(dir, 'entry.jsx');
writeFileSync(
    entry,
    `import { createRoot } from 'react-dom/client';
     import Page from '${join(root, 'tests/js/fixtures/portalAutoFetchBackgroundPage.jsx')}';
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

async function page() {
    const p = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    await p.goto(urlBase, { waitUntil: 'load' });
    return p;
}
const CONSENT = 'Autorizo a obtenção destes documentos no Portal das Finanças em meu nome.';
const BACKGROUND = 'Fechar — continua em segundo plano';

async function openSession(p) {
    await p.getByLabel(CONSENT).check();
    await p.getByRole('button', { name: 'Obter automaticamente' }).click();
    await p.getByRole('dialog').waitFor();
    await p.waitForFunction(() => window.__SOCKET__ && window.__SOCKET__.readyState === 1);
}

await test('no login o modal não fecha: nem botão de segundo plano, nem Esc', async () => {
    const p = await page();
    await openSession(p);
    assert.strictEqual(await p.getByRole('button', { name: BACKGROUND }).count(), 0);
    await p.keyboard.press('Escape');
    await p.waitForTimeout(300);
    assert.strictEqual(await p.getByRole('dialog').count(), 1, 'still open during the login');
    await p.close();
});

await test('depois de entrar: diz que pode fechar, e fechar não cancela nada', async () => {
    const p = await page();
    await openSession(p);
    await p.evaluate(() => window.__toCollecting());
    await p.getByText('Já podes fechar esta página.').waitFor();
    const text = await p.getByRole('dialog').innerText();
    assert.ok(text.includes('enviamos-te um email com os documentos obtidos e a confirmação de que o acesso ao portal foi encerrado'), text);
    assert.ok(!text.includes('Não feches esta página'), text);
    await p.getByRole('button', { name: BACKGROUND }).click();
    await p.getByRole('dialog').waitFor({ state: 'detached' });
    const reloads = await p.evaluate(() => window.__RELOADS__);
    const posts = await p.evaluate(() => window.__POSTS__);
    await p.close();
    assert.ok(reloads.length >= 1, 'the page re-reads its sessions');
    assert.ok(!posts.some((u) => u.includes('portal.cancel')), 'closing never cancels: ' + JSON.stringify(posts));
});

await test('com o modal fechado, a sessão a decorrer é relida de 5 em 5 s e o fim recarrega a página uma vez', async () => {
    const p = await page();
    await p.evaluate(() => window.__setSessions([{ holder_id: 1, portal: 'at', portal_label: 'Portal das Finanças', status: 'collecting', active: true, reason_label: null, documents: [{ doc: 'at_irs', label: 'Comprovativo de entrega do IRS', state: 'pending', note: null }] }]));
    await p.getByText('Podes fechar esta página: enviamos-te um email quando terminarmos.').waitFor();
    await p.waitForFunction(() => window.__RELOADS__.length >= 1, null, { timeout: 7000 });
    const partial = await p.evaluate(() => window.__RELOADS__[0]);
    assert.deepStrictEqual(partial.only, ['portalRobot']);
    await p.evaluate(() => { window.__RELOADS__ = []; window.__setSessions([{ holder_id: 1, portal: 'at', portal_label: 'Portal das Finanças', status: 'done', active: false, reason_label: null, documents: [{ doc: 'at_irs', label: 'Comprovativo de entrega do IRS', state: 'filed', note: null }] }]); });
    await p.waitForFunction(() => window.__RELOADS__.length >= 1);
    await p.waitForTimeout(5500);
    const after = await p.evaluate(() => window.__RELOADS__);
    await p.close();
    assert.strictEqual(after.length, 1, JSON.stringify(after));
    assert.strictEqual(after[0].only, undefined, 'a full reload: the documents list too');
});

await browser.close();
servidor.close();
console.log(`\n${passed} passed, ${failed} failed`);
process.exitCode = failed ? 1 : 0;
