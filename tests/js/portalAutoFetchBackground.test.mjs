// LF-1629 — «in the background»: once logged in the client may close the
// modal (or the page) and the robot carries on; the page re-reads the session
// with a plain JSON read (never an Inertia reload, which would cut an upload)
// and reloads once when it ends. Before the login the modal does not close
// (the login is live, LF-1560).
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
const RUNNING = { holder_id: 1, portal: 'at', portal_label: 'Portal das Finanças', status: 'collecting', active: true, reason_label: null, documents: [{ doc: 'at_irs', label: 'Comprovativo de entrega do IRS', state: 'pending', note: null }] };
const DONE = { ...RUNNING, status: 'done', active: false, documents: [{ ...RUNNING.documents[0], state: 'filed' }] };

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

await test('depois de entrar: diz que pode fechar; fechar recarrega a página e não cancela nada', async () => {
    const p = await page();
    await openSession(p);
    await p.evaluate(() => window.__toCollecting());
    await p.getByText('Já podes fechar esta página.').waitFor();
    const text = await p.getByRole('dialog').innerText();
    assert.ok(text.includes('o resultado aparece aqui e enviamos um email ao titular'), text);
    assert.ok(!text.includes('Não feches esta página'), text);
    await p.getByRole('button', { name: BACKGROUND }).click();
    await p.getByRole('dialog').waitFor({ state: 'detached' });
    const reloads = await p.evaluate(() => window.__RELOADS__);
    const posts = await p.evaluate(() => window.__POSTS__);
    await p.close();
    assert.strictEqual(reloads.length, 1, 'closing re-reads the page once');
    assert.ok(!posts.some((u) => u.includes('portal.cancel')), 'closing never cancels: ' + JSON.stringify(posts));
});

await test('a ligação perde-se no login e não volta: não diz «entraste», diz que terminou e deixa fechar', async () => {
    const p = await page();
    await openSession(p);
    await p.evaluate(() => window.__dropSocket());
    await p.getByText('A sessão terminou. A confirmar o que foi obtido…').waitFor();
    const text = await p.getByRole('dialog').innerText();
    assert.ok(!text.includes('Entraste no portal'), text);
    assert.strictEqual(await p.getByRole('button', { name: BACKGROUND }).count(), 0);
    await p.getByRole('button', { name: 'Fechar', exact: true }).click();
    await p.getByRole('dialog').waitFor({ state: 'detached' });
    await p.close();
});

await test('com o modal fechado, a sessão a decorrer é relida por JSON (nunca por reload) e o fim recarrega a página uma vez', async () => {
    const p = await page();
    await p.evaluate((s) => { window.__INDEX__ = [s]; window.__setSessions([s]); }, RUNNING);
    await p.getByText('Podes fechar esta página: o resultado aparece aqui').waitFor();
    await p.waitForFunction(() => window.__GETS__.some((u) => u.includes('portal.index')), null, { timeout: 7000 });
    assert.deepStrictEqual(await p.evaluate(() => window.__RELOADS__), [], 'no Inertia reload while it runs');
    await p.evaluate((s) => { window.__INDEX__ = [s]; }, DONE);
    await p.waitForFunction(() => window.__RELOADS__.length >= 1, null, { timeout: 7000 });
    const gets = await p.evaluate(() => window.__GETS__.length);
    await p.waitForTimeout(5500);
    const after = await p.evaluate(() => ({ reloads: window.__RELOADS__, gets: window.__GETS__.length }));
    await p.close();
    assert.strictEqual(after.reloads.length, 1, JSON.stringify(after.reloads));
    assert.strictEqual(after.reloads[0].only, undefined, 'a full reload: the documents list too');
    assert.strictEqual(after.gets, gets, 'no more re-reads once it ended');
});

await test('uma visita Inertia a decorrer (um upload) não é cortada: o fim da sessão não recarrega por cima', async () => {
    const p = await page();
    await p.evaluate((s) => { window.__INDEX__ = [s]; window.__setSessions([s]); }, RUNNING);
    await p.evaluate(() => document.dispatchEvent(new CustomEvent('inertia:start', { detail: { visit: {} } })));
    await p.evaluate((s) => { window.__INDEX__ = [s]; }, DONE);
    await p.waitForFunction(() => window.__GETS__.some((u) => u.includes('portal.index')), null, { timeout: 7000 });
    await p.waitForTimeout(500);
    const reloads = await p.evaluate(() => window.__RELOADS__);
    await p.close();
    assert.deepStrictEqual(reloads, [], 'the upload brings the fresh page itself');
});

await test('fechar a janela com uma visita Inertia a decorrer (um upload) não a corta: não recarrega e o cartão mostra a sessão', async () => {
    const p = await page();
    await openSession(p);
    await p.evaluate(() => window.__toCollecting());
    await p.getByText('Já podes fechar esta página.').waitFor();
    await p.evaluate((s) => { window.__INDEX__ = [s]; }, RUNNING);
    await p.evaluate(() => document.dispatchEvent(new CustomEvent('inertia:start', { detail: { visit: {} } })));
    await p.getByRole('button', { name: BACKGROUND }).click();
    await p.getByRole('dialog').waitFor({ state: 'detached' });
    await p.getByText('Podes fechar esta página: o resultado aparece aqui').waitFor({ timeout: 3000 });
    const reloads = await p.evaluate(() => window.__RELOADS__);
    await p.close();
    assert.deepStrictEqual(reloads, [], 'the upload brings the fresh page itself');
});

// LF-100686: right after the login the screen goes dark while the service confirms the entry,
// so the client never sees the portal's own pages (an AT error page); back on the login, it comes back.
await test('a confirmar a entrada: o ecrã do portal fica tapado e a janela não fecha; se voltar ao login, o ecrã volta', async () => {
    const p = await page();
    await openSession(p);
    await p.evaluate(() => window.__toPhase('confirming'));
    await p.getByText('A confirmar a entrada no portal…').waitFor();
    assert.ok(!(await p.locator('canvas').isVisible()), 'the portal screen is not shown while confirming');
    assert.strictEqual(await p.getByRole('button', { name: 'Já entrei no portal' }).count(), 0);
    assert.strictEqual(await p.getByRole('button', { name: BACKGROUND }).count(), 0);
    await p.keyboard.press('Escape');
    await p.waitForTimeout(300);
    assert.strictEqual(await p.getByRole('dialog').count(), 1, 'still open while confirming');
    await p.evaluate(() => window.__toPhase('login'));
    await p.locator('canvas').waitFor({ state: 'visible' });
    assert.strictEqual(await p.getByText('A confirmar a entrada no portal…').count(), 0);
    await p.evaluate(() => window.__toPhase('confirming'));
    await p.evaluate(() => window.__toCollecting());
    await p.getByText('Já podes fechar esta página.').waitFor();
    const sockets = await p.evaluate(() => window.__SOCKETS__);
    await p.close();
    assert.strictEqual(sockets, 1, 'the same connection the whole time');
});

await test('com o separador escondido não relê', async () => {
    const p = await page();
    await p.evaluate(() => Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'hidden' }));
    await p.evaluate((s) => { window.__INDEX__ = [s]; window.__setSessions([s]); }, RUNNING);
    await p.waitForTimeout(5800);
    const gets = await p.evaluate(() => window.__GETS__.filter((u) => u.includes('portal.index')).length);
    await p.close();
    assert.strictEqual(gets, 0);
});

await browser.close();
servidor.close();
console.log(`\n${passed} passed, ${failed} failed`);
process.exitCode = failed ? 1 : 0;
