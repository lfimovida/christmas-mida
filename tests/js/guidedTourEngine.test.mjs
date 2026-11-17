// LF-1553 — o motor das visitas guiadas, medido num Chromium do Playwright
// (nunca o Chrome partilhado): o GuidedTourRunner real sobre uma página de
// fixture com âncoras `data-tour` de mentira.
//
// O que se prende aqui é o que só um browser mostra:
//  • um passo cuja âncora falta (ou está escondida) é saltado, e o «N de M»
//    conta só os passos que existem;
//  • a visita de primeiro acesso não abre por cima do aviso de cookies nem de
//    um modal — espera que saiam;
//  • abre sozinha uma vez por versão: vista na versão atual não abre, vista
//    numa versão anterior abre outra vez;
//  • é um diálogo de teclado: o Tab fica preso, o Esc salta (e grava
//    «skipped»), «Terminar» grava «seen»;
//  • num telemóvel o balão fica dentro do ecrã.
//
// Correr: `node tests/js/guidedTourEngine.test.mjs`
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

const dir = bundleDir('guided-tour-');
const cssOut = join(dir, 'app.css');
execFileSync(
    join(root, 'node_modules', '.bin', 'tailwindcss'),
    ['-c', join(root, 'tailwind.config.js'), '-i', join(root, 'resources/css/app.css'), '-o', cssOut, '--minify'],
    { cwd: root, stdio: 'pipe' },
);
const bundle = join(dir, 'bundle.js');
await build({
    entryPoints: [join(root, 'tests/js/fixtures/guidedTourPage.jsx')],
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
writeFileSync(join(dir, 'page.html'), html);

let browser = null;
for (const opcoes of [{}, { channel: 'chrome' }, { executablePath: '/usr/bin/google-chrome' }]) {
    try { browser = await chromium.launch(opcoes); break; } catch { /* seguinte */ }
}
if (!browser) {
    console.error('ERRO: não há Chromium nem Chrome para correr o teste. ESTE TESTE NÃO CORREU.');
    process.exit(1);
}
test.after(() => browser.close());

const TOUR = {
    key: 'pagina-inicial',
    version: 2,
    title: 'Página inicial',
    url: '/pagina-inicial?visita=pagina-inicial',
    page: 'Homepage/',
    auto: true,
    steps: [
        { anchor: 'primeira', title: 'Primeira área', body: 'O primeiro passo.' },
        { anchor: 'nao-existe', title: 'Passo sem âncora', body: 'Nunca aparece.' },
        { anchor: 'escondida', title: 'Passo escondido', body: 'Nunca aparece.' },
        { anchor: 'segunda', title: 'Segunda área', body: 'O segundo passo.' },
        { anchor: 'terceira', title: 'Terceira área', body: 'O último passo.' },
    ],
};

const BASE = {
    guidedTours: { tours: { [TOUR.key]: TOUR }, progress: {} },
    component: 'Homepage/Consultant',
    search: '',
    anchors: ['primeira', 'segunda', 'terceira'],
};

// Servida numa origem http (não about:blank), para haver localStorage.
const ORIGIN = 'http://lf-tour.test/';

async function pagina(props = {}, { viewport = { width: 1280, height: 800 }, before, context } = {}) {
    const page = context ? await context.newPage() : await browser.newPage({ viewport, reducedMotion: 'reduce' });
    await page.route(ORIGIN + '**', (route) => route.fulfill({ status: 200, contentType: 'text/html', body: html }));
    await page.goto(ORIGIN);
    if (before) await page.evaluate(before);
    await page.evaluate((p) => window.__mount(p), { ...BASE, ...props });
    return page;
}

const balao = '[data-guided-tour-balloon]';
const texto = (page) => page.locator(balao).innerText();

async function abre(page) {
    await page.waitForSelector(balao, { timeout: 5000 });
}

test('abre sozinha no primeiro acesso, e o passo sem âncora (ou escondido) é saltado', async () => {
    const page = await pagina();
    await abre(page);
    assert.match(await texto(page), /Visita guiada · 1 de 3/i, 'conta só os 3 passos com âncora visível');
    assert.match(await texto(page), /Primeira área/);
    await page.getByRole('button', { name: 'Seguinte' }).click();
    assert.match(await texto(page), /2 de 3/i);
    assert.match(await texto(page), /Segunda área/, 'saltou «nao-existe» e «escondida»');
    // O destaque está à volta da âncora do passo.
    const [hole, alvo] = await page.evaluate(() => [
        document.querySelector('[data-guided-tour-spotlight]').getBoundingClientRect().toJSON(),
        document.querySelector('[data-tour="segunda"]').getBoundingClientRect().toJSON(),
    ]);
    assert.ok(hole.left <= alvo.left && hole.right >= alvo.right && hole.top <= alvo.top && hole.bottom >= alvo.bottom,
        `o destaque cobre a âncora (${JSON.stringify(hole)} vs ${JSON.stringify(alvo)})`);
    await page.getByRole('button', { name: 'Anterior' }).click();
    assert.match(await texto(page), /Primeira área/);
    await page.close();
});

test('uma âncora que desaparece a meio é saltada, sem destaque sobre o vazio', async () => {
    const page = await pagina();
    await abre(page);
    await page.evaluate(() => document.querySelector('[data-tour="segunda"]').remove());
    await page.getByRole('button', { name: 'Seguinte' }).click();
    await page.waitForFunction(() => /Terceira área/.test(document.querySelector('[data-guided-tour-balloon]')?.innerText ?? ''));
    await page.close();
});

test('sem nenhuma âncora na página, a visita não abre e não grava nada', async () => {
    const page = await pagina({ anchors: [] });
    await page.waitForTimeout(1500);
    assert.equal(await page.locator(balao).count(), 0);
    assert.deepEqual(await page.evaluate(() => window.__records), []);
    await page.close();
});

test('não abre por cima do aviso de cookies; abre quando ele sai', async () => {
    const page = await pagina({}, { before: () => document.documentElement.classList.add('lf-cookie-notice-open') });
    await page.waitForTimeout(1500);
    assert.equal(await page.locator(balao).count(), 0, 'com o aviso à vista, nada');
    await page.evaluate(() => document.documentElement.classList.remove('lf-cookie-notice-open'));
    await abre(page);
    await page.close();
});

test('não abre por cima de um modal; abre quando ele fecha', async () => {
    const page = await pagina({}, {
        before: () => {
            const d = document.createElement('div');
            d.id = 'popup';
            d.setAttribute('role', 'dialog');
            d.setAttribute('aria-modal', 'true');
            d.textContent = 'Pop-up de aniversário';
            document.body.appendChild(d);
        },
    });
    await page.waitForTimeout(1500);
    assert.equal(await page.locator(balao).count(), 0, 'com o modal aberto, nada');
    await page.evaluate(() => document.getElementById('popup').remove());
    await abre(page);
    await page.close();
});

test('um modal que abre a meio esconde a visita, que volta quando ele fecha', async () => {
    const page = await pagina();
    await abre(page);
    await page.evaluate(() => {
        const d = document.createElement('div');
        d.id = 'popup';
        d.setAttribute('role', 'dialog');
        d.textContent = 'Novo ticket';
        document.body.appendChild(d);
    });
    await page.waitForSelector(balao, { state: 'hidden' });
    await page.evaluate(() => document.getElementById('popup').remove());
    await page.waitForSelector(balao, { state: 'visible' });
    assert.match(await texto(page), /1 de 3/i, 'volta no mesmo passo');
    await page.close();
});

test('versão: vista na versão atual não abre; vista numa anterior abre outra vez', async () => {
    const vista = await pagina({ guidedTours: { tours: { [TOUR.key]: TOUR }, progress: { [TOUR.key]: { version: 2, status: 'seen' } } } });
    await vista.waitForTimeout(1500);
    assert.equal(await vista.locator(balao).count(), 0, 'versão 2 já vista');
    await vista.close();

    const antiga = await pagina({ guidedTours: { tours: { [TOUR.key]: TOUR }, progress: { [TOUR.key]: { version: 1, status: 'skipped' } } } });
    await abre(antiga);
    await antiga.close();
});

test('pedida pelo URL (?visita=) abre mesmo já vista; numa página que não é a dela, não', async () => {
    const progress = { [TOUR.key]: { version: 2, status: 'seen' } };
    const pedida = await pagina({ guidedTours: { tours: { [TOUR.key]: TOUR }, progress }, search: '?visita=pagina-inicial' });
    await abre(pedida);
    await pedida.close();

    const outra = await pagina({ guidedTours: { tours: { [TOUR.key]: TOUR }, progress }, search: '?visita=pagina-inicial', component: 'ProcessManagement/Index' });
    await outra.waitForTimeout(1500);
    assert.equal(await outra.locator(balao).count(), 0);
    await outra.close();
});

test('Esc salta a visita e grava «skipped»; o foco volta a quem o tinha', async () => {
    const page = await pagina({}, { before: () => { /* foco num link da página antes de a visita abrir */ } });
    await page.focus('#antes');
    await abre(page);
    assert.equal(await page.evaluate(() => document.activeElement?.textContent), 'Seguinte', 'o foco vai para «Seguinte»');
    await page.keyboard.press('Escape');
    await page.waitForSelector(balao, { state: 'detached' });
    assert.deepEqual(await page.evaluate(() => window.__records), [{ key: 'pagina-inicial', status: 'skipped' }]);
    assert.equal(await page.evaluate(() => document.activeElement?.id), 'antes');
    // Fechada neste separador: não reabre sozinha.
    await page.waitForTimeout(1200);
    assert.equal(await page.locator(balao).count(), 0);
    await page.close();
});

test('«Saltar visita» grava «skipped»; «Terminar» no último passo grava «seen»', async () => {
    const saltar = await pagina();
    await abre(saltar);
    await saltar.getByRole('button', { name: 'Saltar visita' }).click();
    assert.deepEqual(await saltar.evaluate(() => window.__records), [{ key: 'pagina-inicial', status: 'skipped' }]);
    await saltar.close();

    const fim = await pagina();
    await abre(fim);
    await fim.getByRole('button', { name: 'Seguinte' }).click();
    await fim.getByRole('button', { name: 'Seguinte' }).click();
    assert.equal(await fim.getByRole('button', { name: 'Seguinte' }).count(), 0, 'no último passo não há «Seguinte»');
    await fim.getByRole('button', { name: 'Terminar' }).click();
    await fim.waitForSelector(balao, { state: 'detached' });
    assert.deepEqual(await fim.evaluate(() => window.__records), [{ key: 'pagina-inicial', status: 'seen' }]);
    await fim.close();
});

test('é um diálogo com nome, e o Tab (e o Shift+Tab) não sai do balão', async () => {
    const page = await pagina();
    await abre(page);
    await page.getByRole('button', { name: 'Seguinte' }).click(); // passo 2: há «Anterior»
    const dialogo = await page.evaluate(() => {
        const d = document.querySelector('[data-guided-tour]');
        return { role: d.getAttribute('role'), modal: d.getAttribute('aria-modal'), nome: document.getElementById(d.getAttribute('aria-labelledby'))?.textContent };
    });
    assert.deepEqual(dialogo, { role: 'dialog', modal: 'true', nome: 'Segunda área' });
    const dentro = () => page.evaluate(() => !!document.activeElement?.closest('[data-guided-tour-balloon]'));
    const vistos = new Set();
    for (let i = 0; i < 7; i++) {
        await page.keyboard.press('Tab');
        assert.ok(await dentro(), `Tab ${i + 1}: o foco saiu do balão`);
        vistos.add(await page.evaluate(() => document.activeElement.textContent));
    }
    assert.deepEqual([...vistos].sort(), ['Anterior', 'Saltar visita', 'Seguinte'], 'o Tab percorre os três botões');
    for (let i = 0; i < 4; i++) {
        await page.keyboard.press('Shift+Tab');
        assert.ok(await dentro(), `Shift+Tab ${i + 1}: o foco saiu do balão`);
    }
    // Enter no botão com foco anda para a frente.
    await page.focus('[data-guided-tour-balloon] button:last-child');
    await page.keyboard.press('Enter');
    assert.match(await texto(page), /3 de 3/i);
    await page.close();
});

test('no telemóvel (375×667) o balão fica todo dentro do ecrã, em todos os passos', async () => {
    const page = await pagina({}, { viewport: { width: 375, height: 667 } });
    await abre(page);
    for (let i = 0; i < 3; i++) {
        await page.waitForTimeout(150);
        const r = await page.evaluate(() => document.querySelector('[data-guided-tour-balloon]').getBoundingClientRect().toJSON());
        assert.ok(r.left >= 0 && r.right <= 375 && r.top >= 0 && r.bottom <= 667, `passo ${i + 1}: ${JSON.stringify(r)}`);
        const next = page.getByRole('button', { name: i < 2 ? 'Seguinte' : 'Terminar' });
        await next.click();
    }
    await page.close();
});

test('se a gravação falhar (403 do 3D Designer), a visita não volta a abrir sozinha neste browser', async () => {
    const context = await browser.newContext({ viewport: { width: 1280, height: 800 }, reducedMotion: 'reduce' });
    const primeira = await pagina({ failRecord: true }, { context });
    await abre(primeira);
    await primeira.getByRole('button', { name: 'Saltar visita' }).click();
    assert.deepEqual(await primeira.evaluate(() => window.__records), [{ key: 'pagina-inicial', status: 'skipped' }]);
    await primeira.close();

    // Página nova (o próximo acesso), o servidor continua sem progresso.
    const segunda = await pagina({ failRecord: true }, { context });
    await segunda.waitForTimeout(1500);
    assert.equal(await segunda.locator(balao).count(), 0, 'o localStorage segura a visita fechada');
    await segunda.close();

    // Outra pessoa no mesmo browser continua a recebê-la.
    const outra = await pagina({ failRecord: true, userId: 8 }, { context });
    await abre(outra);
    await outra.close();

    // E uma versão nova volta a abrir.
    const nova = await pagina({ failRecord: true, guidedTours: { tours: { [TOUR.key]: { ...TOUR, version: 3 } }, progress: {} } }, { context });
    await abre(nova);
    await nova.close();
    await context.close();
});

test('sem localStorage (bloqueado) a visita abre e fecha sem erro', async () => {
    const page = await pagina({}, {
        before: () => {
            Object.defineProperty(window, 'localStorage', { get() { throw new Error('SecurityError'); } });
        },
    });
    const erros = [];
    page.on('pageerror', (e) => erros.push(e.message));
    await abre(page);
    await page.keyboard.press('Escape');
    await page.waitForSelector(balao, { state: 'detached' });
    assert.deepEqual(erros, []);
    await page.close();
});
