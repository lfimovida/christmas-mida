// LF-279 — os filtros mantêm-se ao mudar de página e voltar, até o browser
// fechar (sessionStorage), e nunca passam de uma pessoa para outra.
//
// Corre o lib/filterMemory.js verdadeiro contra um router do Inertia falso
// (os mesmos eventos `before` / `navigate`, com o URL da visita como objecto
// URL — o Inertia 1.2 já juntou os `data` do GET à query antes do `before`)
// e um sessionStorage em memória. Mais: o hook useSessionFilter renderizado,
// e o logOut verdadeiro a apagar os filtros.
//
// Correr: `node --test tests/js/filterMemory.test.mjs`.
import test from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { realpathSync, writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');

class MemoryStorage {
    constructor() { this.map = new Map(); }
    getItem(k) { return this.map.has(k) ? this.map.get(k) : null; }
    setItem(k, v) { this.map.set(k, String(v)); }
    removeItem(k) { this.map.delete(k); }
    clear() { this.map.clear(); }
}

const ORIGIN = 'https://lf.test';
const win = {
    location: { origin: ORIGIN, pathname: '/', search: '', replace() {} },
    sessionStorage: new MemoryStorage(),
};
globalThis.window = win;
globalThis.route = (name) => `/__route__/${name}`;

const INERTIA_STUB = `
const handlers = {};
export const router = {
    visits: [],
    on(type, cb) { (handlers[type] ||= []).push(cb); return () => { handlers[type] = handlers[type].filter((h) => h !== cb); }; },
    visit(url, options) { this.visits.push({ url, options }); },
    post() {},
};
export function emit(type, detail) { [...(handlers[type] || [])].forEach((cb) => cb({ detail })); }
export const usePage = () => globalThis.__page;
`;

const dir = realpathSync(bundleDir('filter-memory-'));
const inertiaStub = join(dir, 'inertia.js');
writeFileSync(inertiaStub, INERTIA_STUB);
const entry = join(dir, 'entry.js');
writeFileSync(entry,
    `export * from ${JSON.stringify(join(root, 'resources/js/lib/filterMemory.js'))};\n`
    + `export { useSessionFilter } from ${JSON.stringify(join(root, 'resources/js/Utils/useSessionFilter.js'))};\n`
    + `export { logOut } from ${JSON.stringify(join(root, 'resources/js/lib/logout.js'))};\n`
    + `export { router, emit } from ${JSON.stringify(inertiaStub)};\n`);
const out = join(dir, 'bundle.mjs');
await build({
    entryPoints: [entry],
    outfile: out,
    bundle: true,
    format: 'esm',
    platform: 'node',
    logLevel: 'silent',
    jsx: 'automatic',
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    alias: { '@': join(root, 'resources/js'), '@inertiajs/react': inertiaStub },
    loader: { '.js': 'jsx' },
});
const m = await import(pathToFileURL(out).href);

let props = { authUserId: 7 };
m.installFilterMemory({ router: m.router, getProps: () => props, win });

function at(pathname, search = '') {
    win.location.pathname = pathname;
    win.location.search = search;
}
/** Uma visita GET; devolve o URL com que o pedido sairia (o `before` pode reescrevê-lo). */
function get(path, extra = {}) {
    const url = new URL(path, ORIGIN);
    m.emit('before', { visit: { url, method: 'get', only: [], except: [], ...extra } });
    return url.pathname + url.search;
}
function navigate(url, authUserId = props.authUserId) {
    const u = new URL(url, ORIGIN);
    at(u.pathname, u.search);
    m.emit('navigate', { page: { url, component: 'X', props: { authUserId } } });
}
function reset(userId = 7) {
    win.sessionStorage.clear();
    m.router.visits.length = 0;
    props = { authUserId: userId };
}

test('mudar o filtro na lista e voltar à lista por um link: o filtro mantém-se', () => {
    reset();
    navigate('/leads');
    assert.equal(get('/leads?status=2&q=ana'), '/leads?status=2&q=ana');
    navigate('/leads?status=2&q=ana');
    navigate('/leads/14');
    // O link do menu para a lista vem sem query: leva a guardada, num só pedido.
    assert.equal(get('/leads'), '/leads?status=2&q=ana');
    assert.equal(m.router.visits.length, 0);
});

test('limpar os filtros (GET na mesma página sem query) fica limpo', () => {
    reset();
    navigate('/leads');
    get('/leads?status=2');
    navigate('/leads?status=2');
    get('/leads');
    navigate('/leads');
    navigate('/outra');
    assert.equal(get('/leads'), '/leads');
    assert.equal(m.router.visits.length, 0);
});

test('a paginação não é filtro', () => {
    reset();
    navigate('/leads');
    get('/leads?status=1&page=7');
    navigate('/outra');
    assert.equal(get('/leads'), '/leads?status=1');
    navigate('/staff');
    get('/staff?page=3');
    navigate('/outra');
    assert.equal(get('/staff'), '/staff');
});

test('um link que já traz filtros ganha ao guardado', () => {
    reset();
    navigate('/leads');
    get('/leads?status=2');
    navigate('/dashboard');
    assert.equal(get('/leads?status=5'), '/leads?status=5');
});

test('uma página que abre sem query (F5, Voltar, redirect de um POST) é substituída pela filtrada', () => {
    reset();
    navigate('/leads');
    get('/leads?status=2');
    navigate('/leads');
    // preserveState: false (revisão do #827): com true a página ficava montada e
    // as caixas dos filtros (Tickets, Consentimentos, Contratos, Atrasos: estado
    // inicial lido dos props) mostravam «Todos» sobre a lista filtrada.
    assert.deepEqual(m.router.visits, [{ url: '/leads?status=2', options: { replace: true, preserveScroll: true, preserveState: false } }]);
});

/** O fim de uma visita: o browser já está em `landed` (o URL que o servidor devolveu). */
function finish(target, landed, completed = true) {
    at(...splitUrl(landed));
    m.emit('finish', { visit: { url: new URL(target, ORIGIN), method: 'get', completed } });
}
const splitUrl = (u) => { const x = new URL(u, ORIGIN); return [x.pathname, x.search]; };

test('o servidor recusa o filtro guardado (redirect sem ele): esquece-se, não custa 2 pedidos para sempre', () => {
    reset();
    navigate('/tickets');
    get('/tickets?estado=velho');
    navigate('/outra');
    assert.equal(get('/tickets'), '/tickets?estado=velho');
    finish('/tickets?estado=velho', '/tickets'); // 422/redirect para a lista limpa
    assert.equal(m.recalledQuery('/tickets', 7, win), '');
    navigate('/tickets');
    assert.equal(m.router.visits.length, 0, 'sem segundo pedido');
});

test('o restauro por replace que volta para trás (422) também esquece', () => {
    reset();
    navigate('/tickets');
    get('/tickets?estado=velho');
    navigate('/tickets');
    assert.equal(m.router.visits.length, 1);
    finish('/tickets?estado=velho', '/outra');
    assert.equal(m.recalledQuery('/tickets', 7, win), '');
});

test('o servidor aceita o filtro (mesma query, outra ordem): fica guardado', () => {
    reset();
    navigate('/tickets');
    get('/tickets?a=1&b=2');
    navigate('/outra');
    assert.equal(get('/tickets'), '/tickets?a=1&b=2');
    finish('/tickets?a=1&b=2', '/tickets?b=2&a=1&page=1');
    assert.equal(m.recalledQuery('/tickets', 7, win), 'a=1&b=2');
});

test('uma visita interrompida ou de outro URL não decide nada', () => {
    reset();
    navigate('/tickets');
    get('/tickets?a=1');
    navigate('/outra');
    get('/tickets');
    finish('/outra-coisa', '/outra-coisa');
    finish('/tickets?a=1', '/outra', false);
    assert.equal(m.recalledQuery('/tickets', 7, win), 'a=1');
});

test('outra pessoa no mesmo browser não herda os filtros', () => {
    reset(7);
    navigate('/leads');
    get('/leads?status=2');
    props = { authUserId: 8 };
    navigate('/homepage', 8);
    assert.equal(get('/leads'), '/leads', 'o filtro de 7 não chega a 8');
    navigate('/leads', 8);
    assert.equal(m.router.visits.length, 0);
    assert.equal(m.recalledQuery('/leads', 8, win), '');
});

test('uma página sem sessão (login) apaga tudo', () => {
    reset(7);
    navigate('/leads');
    get('/leads?status=2');
    assert.notEqual(win.sessionStorage.getItem(m.STORAGE_KEY), null);
    navigate('/iniciar-sessao', null);
    assert.equal(win.sessionStorage.getItem(m.STORAGE_KEY), null);
});

test('«Terminar Sessão» (logOut) apaga os filtros guardados', async () => {
    reset(7);
    m.rememberQuery('/leads', '?status=2', 7, win);
    m.rememberValue('/equipa', 'search', 'ana', 7, win);
    win.axios = { post: async () => ({}) };
    await m.logOut({ preventDefault() {} });
    assert.equal(win.sessionStorage.getItem(m.STORAGE_KEY), null);
});

test('POST e recargas parciais não mexem nos filtros', () => {
    reset();
    navigate('/leads');
    get('/leads?status=2');
    get('/leads', { method: 'post' });
    get('/leads', { only: ['stats'] });
    navigate('/outra');
    assert.equal(get('/leads'), '/leads?status=2');
});

test('a emissão de propostas fica de fora', () => {
    reset();
    navigate('/proposta/passo');
    get('/proposta/passo?x=1');
    navigate('/outra');
    assert.equal(get('/proposta/passo'), '/proposta/passo');
});

test('sem sessionStorage (ou com ele a lançar) nada rebenta e nada se lembra', () => {
    const throwing = {
        location: win.location,
        get sessionStorage() { throw new Error('SecurityError'); },
    };
    assert.doesNotThrow(() => m.rememberQuery('/leads', '?a=1', 7, throwing));
    assert.equal(m.recalledQuery('/leads', 7, throwing), '');
    assert.doesNotThrow(() => m.clearFilterMemory(throwing));
    const broken = { location: win.location, sessionStorage: { getItem() { throw new Error('x'); }, setItem() { throw new Error('quota'); }, removeItem() { throw new Error('x'); } } };
    assert.doesNotThrow(() => m.rememberValue('/x', 'n', 1, 7, broken));
    assert.equal(m.recalledValue('/x', 'n', 7, broken), undefined);
    // Lixo no storage lê-se vazio.
    win.sessionStorage.setItem(m.STORAGE_KEY, '{not json');
    assert.equal(m.recalledQuery('/leads', 7, win), '');
});

function Probe({ name, initial }) {
    const [value] = m.useSessionFilter(name, initial);
    return React.createElement('span', null, String(value));
}

test('useSessionFilter: volta com o valor guardado, por página, só para o mesmo utilizador', () => {
    reset();
    m.rememberValue('/equipa', 'search', 'ana', 7, win);
    globalThis.__page = { url: '/equipa?pagina=2', props: { authUserId: 7 } };
    assert.equal(renderToStaticMarkup(React.createElement(Probe, { name: 'search', initial: '' })), '<span>ana</span>');
    globalThis.__page = { url: '/outra', props: { authUserId: 7 } };
    assert.equal(renderToStaticMarkup(React.createElement(Probe, { name: 'search', initial: 'base' })), '<span>base</span>');
    globalThis.__page = { url: '/equipa', props: { authUserId: 8 } };
    assert.equal(renderToStaticMarkup(React.createElement(Probe, { name: 'search', initial: 'base' })), '<span>base</span>');
    globalThis.__page = { url: '/equipa', props: { authUserId: null } };
    assert.equal(renderToStaticMarkup(React.createElement(Probe, { name: 'search', initial: 'base' })), '<span>base</span>');
});
