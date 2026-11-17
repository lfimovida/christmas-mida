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
import { writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

// Ziggy publica route() como global; nas páginas públicas só serve para gerar
// hrefs, por isso um href inerte chega para renderizar.
globalThis.route = (name, params) => `/__route__/${name}`;

// As páginas de convidado (GuestLayout → GuestFooter) leem auth e
// creditIntermediary das props partilhadas (LF-100167); sem eles o rodapé
// rebenta antes de a página chegar a renderizar.
const INERTIA_STUB = `
export const router = {
    post() {}, get() {}, visit() {},
    // Inertia's router.on(event, cb) returns the unsubscribe function. Modules
    // that listen at import time (lib/emissionVisitQueue.js, LF-100561) call it
    // as soon as they load; there is no navigation here, so nothing fires.
    on() { return () => {}; },
};
export const usePage = () => ({ props: {
    errors: {},
    auth: { user: null },
    creditIntermediary: {
        entity: 'LIBERDADE FINANCEIRA, LDA',
        nif: '517750201',
        group: 'GRUPO LIBERDADE FINANCEIRA',
        bdpRegistrationNumber: '0007611',
        address: 'Rua João Pinto Delgado, Lote 17, 6.º 9.D, 8500-326 Portimão',
        addressFull: 'Rua João Pinto Delgado, Lote 17, 6.º 9.D, 8500-326 Portimão',
        lenders: [],
        lendersSentence: '',
    },
} });
export const Link = ({ children }) => children ?? null;
export const Head = () => null;
// Um formulário inerte: só precisa de renderizar (nada aqui submete).
export const useForm = (data = {}) => ({
    data, setData() {}, post() {}, get() {}, patch() {}, put() {}, delete() {}, reset() {},
    errors: {}, processing: false, progress: null, recentlySuccessful: false,
});
`;

/**
 * O MÓDULO da página, não só o componente — para os testes que precisam de um
 * export nomeado (ex.: `serverStateFromResponse`, LF-100281).
 *
 * @param {string} pagePath  caminho relativo a resources/js/Pages
 * @param {{inertiaStub?: string}} [options]
 * @returns {Promise<Record<string, unknown>>}
 */
export async function loadPageModule(pagePath, options = {}) {
    return loadEntry(join(root, 'resources/js/Pages', pagePath), options);
}

/**
 * @param {string} pagePath  caminho relativo a resources/js/Pages (ex.: 'Public/BankChoice.jsx')
 * @param {{inertiaStub?: string}} [options]  inertiaStub: módulo que substitui @inertiajs/react
 * @returns {Promise<Function>} o componente da página
 */
export async function loadPage(pagePath, options = {}) {
    return (await loadPageModule(pagePath, options)).default;
}

/**
 * O mesmo, para um componente que NÃO é uma página: há ecrãs cujo estado só
 * existe depois de uma chamada à API — os resultados do simulador de saúde, por
 * exemplo — por isso a página nunca os renderiza estaticamente, mas o componente
 * recebe a resposta da API tal e qual e pode ser renderizado sozinho
 * (LF-100172).
 *
 * @param {string} componentPath  caminho relativo a resources/js (ex.: 'Components/Simulator/X.jsx')
 * @param {{inertiaStub?: string}} [options]
 * @returns {Promise<Function>} o componente
 */
export async function loadComponent(componentPath, options = {}) {
    return (await loadModule(componentPath, options)).default;
}

/**
 * O mesmo empacotamento para um módulo qualquer de resources/js — serve para
 * um componente partilhado cujos exports nomeados também se testam (ex.:
 * 'Components/ProcessManagement/MessageTextarea.jsx', LF-100174).
 *
 * @param {string} modulePath  caminho relativo a resources/js
 * @param {{inertiaStub?: string, stubModal?: boolean}} [options]
 * @returns {Promise<object>} o módulo inteiro (default + named exports)
 */
export async function loadModule(modulePath, options = {}) {
    return loadEntry(join(root, 'resources/js', modulePath), options);
}

// LF-100369 B4 — o `@/Components/Modal` (Headless UI) monta num portal e, sem
// DOM, não desenha nada: um modal migrado sairia vazio num render estático.
// Com `{ stubModal: true }` entra este duplo, que cumpre o CONTRATO do Modal —
// `show` falso = nada; role="dialog" + aria-modal com o nome do `labelledBy`;
// a largura do painel (`maxWidth`) na classe. O Modal verdadeiro (Tab preso,
// Esc, foco devolvido) é testado no browser pelo modalA11y.
export const MODAL_STUB = `
import React from 'react';
export default function Modal({ show = false, children, labelledBy, maxWidth = '2xl', panelClassName = '' }) {
    if (!show) return null;
    return React.createElement('div', { role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': labelledBy, className: ('sm:max-w-' + maxWidth + ' ' + panelClassName).trim() }, children);
}
`;

async function loadEntry(entryPoint, { inertiaStub = INERTIA_STUB, stubModal = false, aliases = {}, replaceModules = {} } = {}) {
    // O bundle fica DENTRO do projeto (node_modules/.cache): em /tmp o `import`
    // do node não conseguia resolver o `react` que deixámos externo. A pasta
    // apaga-se sozinha no fim do processo (bundleDir, LF-100431).
    const dir = bundleDir('page-');
    const stub = join(dir, 'inertia-stub.js');
    writeFileSync(stub, inertiaStub);
    const modalStub = join(dir, 'modal-stub.js');
    if (stubModal) writeFileSync(modalStub, MODAL_STUB);
    const out = join(dir, 'page.mjs');

    await build({
        entryPoints: [entryPoint],
        outfile: out,
        bundle: true,
        format: 'esm',
        platform: 'node',
        jsx: 'automatic',
        logLevel: 'silent',
        // Dependências CommonJS (react-to-print, …) fazem require('react') em
        // runtime; num bundle ESM isso só existe se o criarmos.
        banner: { js: "import { createRequire as __createRequire } from 'node:module'; const require = __createRequire(import.meta.url);" },
        // import.meta.env é do Vite; fora dele não existe.
        define: { 'import.meta.env': '{}' },
        // React fica externo para a página e o renderizador partilharem a mesma
        // instância; o resto (incluindo @/lib/simulationMap) é empacotado, que é
        // exatamente o que se quer verificar.
        external: ['react', 'react-dom', 'react/jsx-runtime'],
        // Bundled CJS deps (e.g. lucide-react) call require('react'); ESM output
        // has no require, so give it one that resolves from the project.
        banner: { js: "import { createRequire as __cr } from 'node:module'; const require = __cr(import.meta.url);" },
        alias: {
            '@': join(root, 'resources/js'),
            '@inertiajs/react': stub,
            ...(stubModal ? { '@/Components/Modal': modalStub } : {}),
            // Duplos extra (alias → ficheiro absoluto), p.ex. um layout que só passa os filhos.
            ...aliases,
        },
        // Preferir a build ESM de cada pacote: a CJS do lucide-react faz
        // `require('react')`, e o react fica externo — um require dinâmico que
        // o bundle ESM não sabe resolver (segunda instância do React, hooks a falhar).
        mainFields: ['module', 'main'],
        // Substitui um módulo qualquer do projeto, também quando é importado por
        // caminho relativo (os aliases só apanham `@/...`): chave = caminho
        // relativo a resources/js sem extensão, valor = ficheiro absoluto do duplo.
        plugins: Object.keys(replaceModules).length === 0 ? [] : [{
            name: 'replace-modules',
            setup(b) {
                b.onResolve({ filter: /^[.@]/ }, (args) => {
                    const abs = args.path.startsWith('@/')
                        ? join(root, 'resources/js', args.path.slice(2))
                        : resolve(args.resolveDir, args.path);
                    const rel = abs.slice((join(root, 'resources/js') + '/').length).replace(/\.(jsx?|mjs)$/, '');
                    return replaceModules[rel] ? { path: replaceModules[rel] } : undefined;
                });
            },
        }],
        loader: { '.jsx': 'jsx', '.js': 'jsx', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl', '.webp': 'dataurl' },
    });

    return import(pathToFileURL(out).href);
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
