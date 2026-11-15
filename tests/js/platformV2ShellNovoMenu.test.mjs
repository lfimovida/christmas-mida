// LF-1683 (#992, revisão do Vitor) — duas falhas que só um browser mostra:
//   1. a 360 px o menu «+ Novo» abria cortado à esquerda (ancorado à direita
//      de um botão que está do lado esquerdo do grupo), escondendo parte das
//      duas opções;
//   2. com o «Novo ticket» aberto pelo teclado, o Tab continuava para a
//      navegação por trás do formulário (a janela é aria-modal e não prendia
//      o foco).
// Componentes reais (ShellBand, Dropdown, NewTicketModal) com o CSS real do
// Tailwind, num Chromium; o Inertia é um stub (Link = <a>, usePage com as
// categorias de ticket).
//
// Correr: `node tests/js/platformV2ShellNovoMenu.test.mjs`
import assert from 'node:assert';
import { build } from 'esbuild';
import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { createServer } from 'node:http';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

let passed = 0;
async function test(name, fn) {
    await fn();
    passed++;
    console.log('  ok -', name);
}

let chromium;
try {
    ({ chromium } = await import('playwright'));
} catch {
    console.error('ERRO: o pacote playwright não está instalado — `npm ci`. ESTE TESTE NÃO CORREU.');
    process.exit(1);
}

const dir = bundleDir('shell-novo-');
const cssOut = join(dir, 'app.css');
execFileSync(
    join(root, 'node_modules', '.bin', 'tailwindcss'),
    ['-c', join(root, 'tailwind.config.js'), '-i', join(root, 'resources/css/app.css'), '-o', cssOut, '--minify'],
    { cwd: root, stdio: 'pipe' },
);

const inertia = join(dir, 'inertia.jsx');
writeFileSync(
    inertia,
    `import React from 'react';
     export const router = { post() {}, get() {}, visit() {}, reload() {} };
     export const usePage = () => ({ props: { ticketCategories: [{ value: 'duvida', label: 'Dúvida' }], auth: { user: { name: 'Teste' } }, errors: {} }, url: '/tickets', component: 'Tickets/Index' });
     export const Link = ({ href, children, method, as, preserveScroll, preserveState, ...p }) => React.createElement('a', { href, ...p }, children);
     export const Head = () => null;`,
);

const entry = join(dir, 'entry.jsx');
writeFileSync(
    entry,
    `import { createRoot } from 'react-dom/client';
     import { useState } from 'react';
     import ShellBand from '${join(root, 'resources/js/Components/Shell/ShellBand.jsx')}';
     import NewTicketModal from '${join(root, 'resources/js/Components/Tickets/NewTicketModal.jsx')}';
     window.route = (name) => '/__route__/' + name;
     function Page() {
         const [open, setOpen] = useState(false);
         return (<>
             <ShellBand user={{ name: 'Teste' }} canRegisterStaff unreadCount={5}
                 {...(new URLSearchParams(location.search).has('minimo')
                     ? { showNotifications: false, showProcessEmail: false }
                     : { showProcessEmail: true, emailUnread: 3 })}
                 accountEntries={<a href="/perfil">Perfil</a>} onNewTicket={() => setOpen(true)} />
             <main><a href="/atras">Link da página por trás</a></main>
             <NewTicketModal show={open} onClose={() => setOpen(false)} />
         </>);
     }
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
    alias: { '@': join(root, 'resources/js'), '@inertiajs/react': inertia },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.png': 'dataurl' },
});

const html = `<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<style>${readFileSync(cssOut, 'utf8')}</style></head><body><div id="app"></div><script>${readFileSync(bundle, 'utf8')}</script></body></html>`;

const servidor = createServer((req, res) => {
    if (req.url === '/' || req.url.startsWith('/?')) {
        res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
        res.end(html);
        return;
    }
    res.writeHead(404);
    res.end('');
});
await new Promise((ok) => servidor.listen(0, '127.0.0.1', ok));
const url = `http://127.0.0.1:${servidor.address().port}/`;

let browser = null;
for (const opcoes of [{}, { channel: 'chrome' }, { executablePath: '/usr/bin/google-chrome' }]) {
    try {
        browser = await chromium.launch(opcoes);
        break;
    } catch {
        // tenta o seguinte
    }
}
if (!browser) {
    console.error('ERRO: não há Chromium nem Chrome para correr o teste de layout. ESTE TESTE NÃO CORREU.');
    servidor.close();
    process.exit(1);
}

const GATILHO = '[data-tour="header-ticket"] button';

async function abrir(largura, { minimo = false } = {}) {
    const page = await browser.newPage({ viewport: { width: largura, height: 740 } });
    page.on('pageerror', (e) => console.error('     pageerror:', e.message));
    await page.goto(minimo ? `${url}?minimo` : url, { waitUntil: 'load' });
    await page.waitForSelector(GATILHO);
    return page;
}

// Dois conjuntos de ícones: todos (email + sino + conta) e o mínimo (sem sino nem
// email: o Designer 3D), onde o «+» fica muito mais à direita.
const CASOS = [320, 360, 390, 414, 639, 768, 1440].flatMap((l) => [[l, false], [l, true]]);
for (const [largura, minimo] of CASOS) {
    await test(`${largura} px${minimo ? ' (sem sino nem email)' : ''}: o menu «+ Novo» abre todo dentro do ecrã`, async () => {
        const page = await abrir(largura, { minimo });
        const larguraFechado = await page.evaluate(() => document.documentElement.scrollWidth);
        await page.click(GATILHO);
        await page.waitForTimeout(400); // transição de entrada
        const caixas = await page.evaluate(() =>
            [...document.querySelectorAll('[data-tour="header-ticket"] a, [data-tour="header-ticket"] button')]
                .filter((e) => /Novo ticket|Criar utilizador/.test(e.textContent))
                .map((e) => {
                    const r = e.getBoundingClientRect();
                    return { t: e.textContent.trim(), left: r.left, right: r.right };
                }),
        );
        assert.strictEqual(caixas.length, 2, `esperava as duas opções, vi ${JSON.stringify(caixas)}`);
        for (const c of caixas) {
            assert.ok(c.left >= 0 && c.right <= largura, `«${c.t}» de ${Math.round(c.left)} a ${Math.round(c.right)} sai do ecrã de ${largura}`);
        }
        // Abrir o menu não pode criar scroll horizontal que a página fechada não tinha.
        const larguraAberto = await page.evaluate(() => document.documentElement.scrollWidth);
        assert.ok(larguraAberto <= Math.max(largura, larguraFechado), `com o menu aberto a página tem ${larguraAberto} px de largura (fechado: ${larguraFechado})`);
        await page.close();
    });
}

for (const largura of [360, 1440]) {
    await test(`${largura} px: «Novo ticket» pelo teclado — o foco entra na janela e o Tab não sai dela`, async () => {
        const page = await abrir(largura);
        await page.focus(GATILHO);
        await page.keyboard.press('Enter');
        await page.waitForTimeout(300);
        await page.getByRole('button', { name: 'Novo ticket' }).focus();
        await page.keyboard.press('Enter');
        await page.waitForSelector('[role="dialog"][aria-label="Novo ticket"]');

        const dentro = () =>
            page.evaluate(() => {
                const d = document.querySelector('[role="dialog"][aria-label="Novo ticket"]');
                const a = document.activeElement;
                return { dentro: !!(d && d.contains(a)), em: (a?.getAttribute('aria-label') || a?.id || a?.textContent || a?.tagName || '').trim().slice(0, 30) };
            });

        const inicio = await dentro();
        assert.ok(inicio.dentro, `ao abrir, o foco ficou fora da janela (em «${inicio.em}»)`);

        for (const [tecla, voltas] of [['Tab', 20], ['Shift+Tab', 20]]) {
            for (let i = 0; i < voltas; i++) {
                await page.keyboard.press(tecla);
                const f = await dentro();
                assert.ok(f.dentro, `${tecla} n.º ${i + 1} levou o foco para fora da janela («${f.em}»)`);
            }
        }

        // Esc fecha a janela (devolver o foco ao «+ Novo» é do AuthenticatedLayout,
        // fora deste arnês, e o Vitor confirmou-o a funcionar).
        await page.keyboard.press('Escape');
        await page.waitForTimeout(100);
        assert.strictEqual(await page.locator('[role="dialog"][aria-label="Novo ticket"]').count(), 0, 'o Esc não fechou a janela');
        await page.close();
    });
}

// Um clique sem ponteiro nem tecla (leitor de ecrã em modo de navegação, ou
// `.click()`): o lado também tem de ser medido.
await test('360 px (sem sino nem email): abrir com um click() sintético também cabe', async () => {
    const page = await abrir(360, { minimo: true });
    await page.evaluate((g) => document.querySelector(g).click(), GATILHO);
    await page.waitForTimeout(400);
    const r = await page.evaluate(() => {
        const e = [...document.querySelectorAll('[data-tour="header-ticket"] button')].find((b) => /Novo ticket/.test(b.textContent));
        const b = e.getBoundingClientRect();
        return { left: b.left, right: b.right };
    });
    assert.ok(r.left >= 0 && r.right <= 360, `«Novo ticket» de ${Math.round(r.left)} a ${Math.round(r.right)}`);
    await page.close();
});

await browser.close();
servidor.close();

console.log(`\n${passed} testes passaram.`);
