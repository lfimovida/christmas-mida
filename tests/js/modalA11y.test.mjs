// LF-100369 B4 — o que um modal migrado para o Modal partilhado tem de fazer,
// medido num Chromium do Playwright (nunca o Chrome partilhado).
//
// Antes (uso-real.md, linha 1): nos 23 modais feitos à mão não havia
// [role=dialog], o foco ficava no <body> ao abrir, o 3.º Tab já saía para a
// página por trás e o Esc não fechava. O modal aqui é o CancelReasonModal
// real, migrado para o `Components/Modal`; a guarda designTokensGuard
// garante que não sobra nenhum overlay feito à mão.
//
// Correr: `node tests/js/modalA11y.test.mjs`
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

const dir = bundleDir('modal-a11y-');
const cssOut = join(dir, 'app.css');
execFileSync(
    join(root, 'node_modules', '.bin', 'tailwindcss'),
    ['-c', join(root, 'tailwind.config.js'), '-i', join(root, 'resources/css/app.css'), '-o', cssOut, '--minify'],
    { cwd: root, stdio: 'pipe' },
);
const entry = join(dir, 'entry.jsx');
writeFileSync(
    entry,
    `import { createRoot } from 'react-dom/client';
     import Page from '${join(root, 'tests/js/fixtures/modalA11yPage.jsx')}';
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
    alias: { '@': join(root, 'resources/js') },
    loader: { '.jsx': 'jsx', '.js': 'jsx' },
});
const html = `<!doctype html><html><head><meta charset="utf-8"><style>${readFileSync(cssOut, 'utf8')}</style></head>
<body><div id="app"></div><script>${readFileSync(bundle, 'utf8')}</script></body></html>`;

let browser = null;
for (const opcoes of [{}, { channel: 'chrome' }, { executablePath: '/usr/bin/google-chrome' }]) {
    try { browser = await chromium.launch(opcoes); break; } catch { /* seguinte */ }
}
if (!browser) {
    console.error('ERRO: não há Chromium nem Chrome para correr o teste. ESTE TESTE NÃO CORREU.');
    process.exit(1);
}
test.after(() => browser.close());

async function pagina(reducedMotion = 'no-preference') {
    const page = await browser.newPage({ viewport: { width: 1024, height: 768 }, reducedMotion });
    await page.setContent(html, { waitUntil: 'load' });
    await page.waitForSelector('#abrir');
    return page;
}

// Abre pelo teclado, como um utilizador sem rato: foco no botão, Enter.
async function abrirPeloTeclado(page) {
    await page.focus('#abrir');
    await page.keyboard.press('Enter');
    await page.waitForSelector('[role="dialog"]');
    await page.waitForTimeout(400); // fim da transição de entrada
}

const focoDentro = (page) => page.evaluate(() => !!document.activeElement?.closest('[role="dialog"]'));

test('abre como diálogo com nome, e o foco entra', async () => {
    const page = await pagina();
    assert.equal(await page.locator('[role="dialog"]').count(), 0, 'premissa: fechado ao início');
    await abrirPeloTeclado(page);
    const d = page.locator('[role="dialog"]');
    assert.equal(await d.count(), 1);
    assert.equal(await d.getAttribute('aria-modal'), 'true');
    const nome = await page.evaluate(() => {
        const el = document.querySelector('[role="dialog"]');
        return document.getElementById(el.getAttribute('aria-labelledby'))?.textContent;
    });
    assert.equal(nome, 'Motivo para cancelar o processo');
    assert.equal(await page.evaluate(() => document.activeElement?.tagName), 'TEXTAREA', 'o foco vai para o motivo (initialFocus)');
    await page.close();
});

test('o Tab (e o Shift+Tab) não sai do diálogo', async () => {
    const page = await pagina();
    await abrirPeloTeclado(page);
    await page.keyboard.type('Pedido do cliente'); // activa «Confirmar»: mais um focável
    const vistos = new Set();
    for (let i = 0; i < 8; i++) {
        await page.keyboard.press('Tab');
        assert.ok(await focoDentro(page), `Tab ${i + 1}: o foco saiu do diálogo`);
        vistos.add(await page.evaluate(() => document.activeElement.textContent || document.activeElement.tagName));
    }
    // Âncora: o Tab andou mesmo (passou por vários elementos), não ficou parado.
    assert.ok(vistos.size >= 3, `o Tab percorreu ${[...vistos].join(' | ')}`);
    for (let i = 0; i < 5; i++) {
        await page.keyboard.press('Shift+Tab');
        assert.ok(await focoDentro(page), `Shift+Tab ${i + 1}: o foco saiu do diálogo`);
    }
    await page.close();
});

test('o Esc fecha e o foco volta a quem abriu', async () => {
    const page = await pagina();
    await abrirPeloTeclado(page);
    assert.ok(await focoDentro(page), 'premissa: foco dentro');
    await page.keyboard.press('Escape');
    await page.waitForSelector('[role="dialog"]', { state: 'detached' });
    assert.equal(await page.evaluate(() => document.activeElement?.id), 'abrir');
    await page.close();
});

test('enquanto grava, o Esc não fecha (como antes da migração)', async () => {
    const page = await pagina();
    await abrirPeloTeclado(page);
    await page.evaluate(() => window.__setSaving(true));
    await page.keyboard.press('Escape');
    await page.waitForTimeout(400);
    assert.equal(await page.locator('[role="dialog"]').count(), 1);
    await page.evaluate(() => window.__setSaving(false));
    // O closeable novo só chega ao Dialog no render seguinte: sem esperar, um
    // Esc imediato (máquina carregada) ainda via o modal a gravar.
    await page.waitForTimeout(150);
    await page.keyboard.press('Escape');
    await page.waitForSelector('[role="dialog"]', { state: 'detached' });
    await page.close();
});

// A transição de entrada: com movimento, dura; com prefers-reduced-motion, 0.
async function duracaoDoPainel(reducedMotion) {
    const page = await pagina(reducedMotion);
    await page.click('#abrir');
    await page.waitForSelector('[role="dialog"]');
    const d = await page.evaluate(() => {
        const painel = document.querySelector('[role="dialog"] textarea').closest('[class*="rounded-2xl"]');
        return getComputedStyle(painel.parentElement.closest('[class*="duration"]') ?? painel).transitionDuration;
    });
    await page.close();
    return d;
}

test('anima ao abrir, e não anima com prefers-reduced-motion', async () => {
    const com = await duracaoDoPainel('no-preference');
    assert.notEqual(com, '0s', `âncora: com movimento há transição (${com})`);
    const sem = await duracaoDoPainel('reduce');
    assert.ok(parseFloat(sem) < 0.001, `sem movimento a transição é nula (${sem})`);
});

// Um painel mais alto do que o ecrã começa no topo (e rola); com o contentor
// em items-center perdia o topo, fora do alcance do scroll.
test('painel mais alto do que o ecrã: o título fica visível no topo', async () => {
    const page = await browser.newPage({ viewport: { width: 390, height: 260 } });
    await page.setContent(html, { waitUntil: 'load' });
    await page.click('#abrir');
    await page.waitForSelector('[role="dialog"]');
    await page.waitForTimeout(400);
    const m = await page.evaluate(() => {
        const d = document.querySelector('[role="dialog"]');
        const h = document.getElementById(d.getAttribute('aria-labelledby'));
        const panel = d.querySelector('textarea').closest('[class*="shadow-lg"]');
        d.scrollTop = 0;
        return { titleTop: h.getBoundingClientRect().top, panelH: panel.getBoundingClientRect().height, vh: window.innerHeight };
    });
    assert.ok(m.panelH > m.vh, `premissa: o painel (${m.panelH}px) é mais alto do que o ecrã (${m.vh}px)`);
    assert.ok(m.titleTop >= 0, `o título começa dentro do ecrã (top=${m.titleTop})`);
    await page.close();
});

// Revisões rev-c/rev-e (ronda 4): com `my-auto` na base e o `mb-0` que 22
// páginas passavam em panelClassName, o painel colava ao fundo do ecrã (e os
// botões ficavam por baixo do aviso de cookies). Um painel curto fica ao meio.
test('painel curto com panelClassName="mb-0" fica ao meio do ecrã', async () => {
    const page = await browser.newPage({ viewport: { width: 1024, height: 768 } });
    await page.setContent(html, { waitUntil: 'load' });
    await page.click('#abrir-curto');
    await page.waitForSelector('[role="dialog"]');
    await page.waitForTimeout(400);
    const r = await page.evaluate(() => {
        const b = document.getElementById('curto-titulo').closest('[class*="shadow-lg"]').getBoundingClientRect();
        return { top: b.top, bottom: window.innerHeight - b.bottom, h: b.height };
    });
    assert.ok(r.h < 300, `premissa: painel curto (${r.h}px)`);
    assert.ok(Math.abs(r.top - r.bottom) < 40, `espaço acima ${r.top}px e abaixo ${r.bottom}px`);
    await page.close();
});
