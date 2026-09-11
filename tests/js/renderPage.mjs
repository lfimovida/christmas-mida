// Renderiza uma PÁGINA Inertia real (um .jsx de resources/js/Pages) para HTML,
// sem browser e sem runner de testes — a mesma convenção dos outros testes JS
// deste repositório (`node tests/js/*.test.mjs`, node:assert, zero configuração).
//
// Existe porque um teste que exercita a biblioteca partilhada NÃO prova o que o
// cliente vê: a página é que decide se uma célula vazia sai "—" ou "0,00€".
// Aqui empacota-se o componente com o esbuild (que já vem com o Vite), com
// «stubs» para o que só existe no browser (@inertiajs/react, o helper global
// route() do Ziggy), e renderiza-se com react-dom/server.
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { mkdtempSync, mkdirSync, writeFileSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

// Ziggy publica route() como global; nas páginas públicas só serve para gerar
// hrefs, por isso um href inerte chega para renderizar.
globalThis.route = (name, params) => `/__route__/${name}`;

const INERTIA_STUB = `
export const router = { post() {}, get() {}, visit() {} };
export const usePage = () => ({ props: { errors: {} } });
export const Link = () => null;
export const Head = () => null;
// Um formulário inerte: só precisa de renderizar (nada aqui submete).
export const useForm = (initial = {}) => ({
    data: initial,
    setData() {},
    post() {},
    patch() {},
    put() {},
    delete() {},
    reset() {},
    errors: {},
    processing: false,
    progress: null,
    recentlySuccessful: false,
});
`;

/**
 * @param {string} pagePath  caminho relativo a resources/js/Pages (ex.: 'Public/BankChoice.jsx')
 * @returns {Promise<Function>} o componente da página
 */
export async function loadPage(pagePath) {
    return loadFrom(join('resources/js/Pages', pagePath));
}

/**
 * O mesmo, para um componente que não é uma página (ex.: um cartão da Academia
 * usado dentro de outro ecrã).
 *
 * @param {string} componentPath  caminho relativo a resources/js
 */
export async function loadComponent(componentPath) {
    return loadFrom(join('resources/js', componentPath));
}

async function loadFrom(entryRelativePath) {
    // O bundle fica DENTRO do projeto (node_modules/.cache): em /tmp o `import`
    // do node não conseguia resolver o `react` que deixámos externo.
    const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
    mkdirSync(cache, { recursive: true });
    const dir = mkdtempSync(join(cache, 'page-'));
    const stub = join(dir, 'inertia-stub.js');
    writeFileSync(stub, INERTIA_STUB);
    const out = join(dir, 'page.mjs');

    await build({
        entryPoints: [join(root, entryRelativePath)],
        outfile: out,
        bundle: true,
        format: 'esm',
        platform: 'node',
        jsx: 'automatic',
        logLevel: 'silent',
        // import.meta.env é do Vite; fora dele não existe.
        define: { 'import.meta.env': '{}' },
        // React fica externo para a página e o renderizador partilharem a mesma
        // instância; o resto (incluindo @/lib/simulationMap) é empacotado, que é
        // exatamente o que se quer verificar.
        external: ['react', 'react-dom', 'react/jsx-runtime'],
        alias: {
            '@': join(root, 'resources/js'),
            '@inertiajs/react': stub,
        },
        // Preferir a build ESM de cada pacote: a CJS do lucide-react faz
        // `require('react')`, e o react fica externo — um require dinâmico que
        // o bundle ESM não sabe resolver (e que, resolvido, daria uma SEGUNDA
        // instância do React, com os hooks a falhar).
        mainFields: ['module', 'main'],
        loader: { '.jsx': 'jsx', '.js': 'jsx', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl' },
    });

    const mod = await import(pathToFileURL(out).href);
    return mod.default;
}

/** HTML estático da página com estes props. */
export function renderPage(Component, props) {
    return renderToStaticMarkup(React.createElement(Component, props));
}

/** HTML sem entidades e sem espaços repetidos — para asserções legíveis. */
export function plain(html) {
    return html
        .replace(/<[^>]+>/g, ' ')
        .replace(/&#x27;/g, "'")
        .replace(/&quot;/g, '"')
        .replace(/&amp;/g, '&')
        .replace(/&mdash;/g, '—')
        .replace(/\s+/g, ' ')
        .trim();
}
