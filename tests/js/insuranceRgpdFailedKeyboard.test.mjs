// LF-101093 (UX review, 23/11/2026) — keyboard and bell text around a failed
// insurance RGPD request, in Playwright's Chromium (never the shared Chrome):
//   - the bell entry says WHY the request did not go out (the pt-PT reason);
//   - every notification entry is reachable with Tab and opens with Enter or
//     Space, exactly as a click does (it was a bare clickable <div>);
//   - after «Reenviar pedido» by keyboard fails and the card reloads, the focus
//     is back on the button (it was left on <body>: the button is disabled
//     while the request runs).
//
// Run: `node tests/js/insuranceRgpdFailedKeyboard.test.mjs`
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

const dir = bundleDir('rgpd-failed-kbd-');

async function bundle(name, fixture, alias = {}) {
    const entry = join(dir, `${name}.jsx`);
    writeFileSync(
        entry,
        `import { createRoot } from 'react-dom/client';
         import Page from ${JSON.stringify(join(root, 'tests/js/fixtures', fixture))};
         window.route = (name, params) => '/__route__/' + name + (params ? '/' + JSON.stringify(params) : '');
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
        alias: {
            '@': join(root, 'resources/js'),
            '@inertiajs/react': join(root, 'tests/js/fixtures/inertiaBrowserStub.jsx'),
            ...alias,
        },
        loader: { '.jsx': 'jsx', '.js': 'jsx', '.png': 'dataurl', '.svg': 'dataurl' },
    });
    return `<!doctype html><html><head><meta charset="utf-8"></head>
<body><div id="app"></div><script>${readFileSync(out, 'utf8')}</script></body></html>`;
}

const pages = {
    '/notifications': await bundle('notifications', 'insuranceRgpdFailedNotificationPage.jsx'),
    '/card': await bundle('card', 'insuranceRgpdCardResendPage.jsx', {
        '@inertiajs/react': join(root, 'tests/js/fixtures/inertiaReloadStub.jsx'),
        axios: join(root, 'tests/js/fixtures/axiosReject422Stub.js'),
    }),
};

const servidor = createServer((req, res) => {
    if (pages[req.url]) {
        res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
        res.end(pages[req.url]);
        return;
    }
    res.writeHead(404);
    res.end();
});
await new Promise((ok) => servidor.listen(0, '127.0.0.1', ok));
const urlBase = `http://127.0.0.1:${servidor.address().port}`;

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

/** Tab until the element with this id has the focus (or give up). */
async function tabTo(page, id, max = 80) {
    for (let i = 0; i < max; i++) {
        await page.keyboard.press('Tab');
        if (await page.evaluate((want) => document.activeElement?.id === want, id)) return true;
    }
    return false;
}

// LF-100389 (R1): «Pedido RGPD não enviado» opens the proposal on «Pessoas e RGPD».
const proposal = '/__route__/proposal.review-insurance-specific/{"id":5,"tab":"pessoas"}';

await test('the bell entry says why the request did not go out', async () => {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    await page.goto(`${urlBase}/notifications`, { waitUntil: 'load' });
    const text = (await page.locator('#notification-rgpd-failed').innerText()).replace(/\s+/g, ' ');
    await page.close();
    assert.ok(text.includes('Pedido RGPD não enviado'), text);
    assert.ok(text.includes('Proposta Nº 5: o pedido de consentimento RGPD (1.ª pessoa segura) não saiu. O servidor de email não respondeu. Tente reenviar mais tarde; se continuar, avise a equipa técnica.'), text);
});

for (const key of ['Enter', ' ']) {
    await test(`a notification is reached with Tab and opened with ${key === ' ' ? 'Space' : key}, like a click`, async () => {
        const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
        await page.goto(`${urlBase}/notifications`, { waitUntil: 'load' });
        assert.ok(await tabTo(page, 'notification-rgpd-failed'), 'Tab never reached the notification');
        await page.keyboard.press(key);
        const visits = await page.evaluate(() => window.__VISITS__ || []);
        await page.close();
        assert.deepStrictEqual(visits.map((v) => v.url), [proposal]);
    });
}

await test('the read entry is reachable and opens too', async () => {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    await page.goto(`${urlBase}/notifications`, { waitUntil: 'load' });
    assert.ok(await tabTo(page, 'notification-ticket'), 'Tab never reached the read notification');
    await page.keyboard.press('Enter');
    const visits = await page.evaluate(() => window.__VISITS__ || []);
    await page.close();
    assert.deepStrictEqual(visits.map((v) => v.url), ['/__route__/tickets.show/42']);
});

await test('after a failed «Reenviar pedido» by keyboard the focus is back on the button', async () => {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    await page.goto(`${urlBase}/card`, { waitUntil: 'load' });
    const button = page.getByRole('button', { name: 'Reenviar pedido' });
    await button.focus();
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => (window.__RELOADS__ || 0) > 0);
    await page.waitForTimeout(150);
    const focused = await page.evaluate(() => ({ tag: document.activeElement?.tagName, text: document.activeElement?.textContent?.trim() }));
    await page.close();
    assert.deepStrictEqual(focused, { tag: 'BUTTON', text: 'Reenviar pedido' });
});

await browser.close();
servidor.close();
console.log(`\n${passed} passed, ${failed} failed`);
process.exitCode = failed ? 1 : 0;
