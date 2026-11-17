// LF-100557 — os rascunhos da emissão vivem no localStorage do browser e levam
// dados de clientes (NIF, CC, respostas de saúde). Num computador partilhado,
// quem entrava a seguir via e restaurava os rascunhos de quem tinha usado o
// browser antes: a página de rascunhos listava TUDO o que estava guardado e
// o `clearAllDrafts` nunca era chamado, nem ao sair.
//
// Estes testes correm o draftStorage verdadeiro com o livePageProps verdadeiro
// (só o router do Inertia é um stub) e um localStorage em memória:
//   • cada rascunho tem dono e só o dono o vê / apaga;
//   • sair (página com `authUserId: null`) apaga tudo;
//   • entrar com outra conta apaga os da pessoa anterior;
//   • os rascunhos antigos sem dono não aparecem a ninguém e são apagados;
//   • uma página sem os props partilhados (Errors/Private404) não apaga nada;
//   • todos os botões de «Terminar Sessão» limpam os rascunhos;
//   • LF-100558: uma página restaurada pelo Voltar não diz quem está na
//     sessão e não apaga nada (B a voltar ao login, ou a uma página de A).
//
//   node --test tests/js/draftStoragePerUser.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { readFileSync, readdirSync, realpathSync, statSync, writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');

const INERTIA_STUB = `
const handlers = { navigate: [], success: [] };
export const router = {
    on(type, callback) {
        (handlers[type] ||= []).push(callback);
        return () => { handlers[type] = handlers[type].filter((h) => h !== callback); };
    },
};
export function emit(type, page) {
    [...(handlers[type] || [])].forEach((callback) => callback({ detail: { page } }));
}
`;

class MemoryStorage {
    constructor() { this.map = new Map(); }
    getItem(k) { return this.map.has(k) ? this.map.get(k) : null; }
    setItem(k, v) { this.map.set(k, String(v)); }
    removeItem(k) { this.map.delete(k); }
    clear() { this.map.clear(); }
}
globalThis.localStorage = new MemoryStorage();

async function load() {
    const dir = realpathSync(bundleDir('drafts-'));
    const inertiaStub = join(dir, 'inertia-stub.js');
    const entry = join(dir, 'entry.js');
    const out = join(dir, 'bundle.mjs');
    writeFileSync(inertiaStub, INERTIA_STUB);
    writeFileSync(
        entry,
        `export * from ${JSON.stringify(join(root, 'resources/js/Utils/draftStorage.js'))};\n`
            + `export { initLivePageProps, resetLivePageProps, getLivePageProps, subscribeLivePageProps } from ${JSON.stringify(join(root, 'resources/js/lib/livePageProps.js'))};\n`
            + `export { installHistoryGuard, isRestoringFromHistory } from ${JSON.stringify(join(root, 'resources/js/lib/historyGuard.js'))};\n`
            + `export { makeLogoutHandler } from ${JSON.stringify(join(root, 'resources/js/lib/logout.js'))};\n`
            + `export { emit } from ${JSON.stringify(inertiaStub)};\n`,
    );
    await build({
        entryPoints: [entry],
        outfile: out,
        bundle: true,
        format: 'esm',
        platform: 'node',
        logLevel: 'silent',
        external: ['react'],
        alias: { '@': join(root, 'resources/js'), '@inertiajs/react': inertiaStub },
        loader: { '.js': 'jsx' },
    });
    return import(pathToFileURL(out).href);
}

const m = await load();
const KEY = 'proposal_drafts';
const page = (props) => ({ component: 'Qualquer', url: '/', props });
const stored = () => JSON.parse(localStorage.getItem(KEY) || '[]');
const data = (nif) => ({ steps: { 'proposal.business-sector': { business_sector: 1 }, 'proposal.policyholder': { nif } } });

function startAs(authUserId) {
    localStorage.clear();
    m.resetLivePageProps();
    m.initLivePageProps(page({ authUserId }));
}

// LF-324 — os rascunhos novos vão para a conta (servidor); o browser só guarda
// os antigos até serem enviados. Os testes abaixo semeiam esses rascunhos.
let seq = 0;
function seed(userId, nif = '1') {
    const drafts = stored();
    drafts.unshift({ id: `draft_${++seq}`, userId, timestamp: new Date().toISOString(), data: data(nif) });
    localStorage.setItem(KEY, JSON.stringify(drafts));
}

test('LF-324: o browser já não grava rascunhos novos (vão para a conta)', () => {
    assert.equal(m.saveDraft, undefined);
});

test('a lista mostra só os rascunhos do utilizador na sessão', () => {
    startAs(7);
    localStorage.setItem(KEY, JSON.stringify([
        { id: 'a', userId: 7, timestamp: '2026-10-01T10:00:00Z', data: data('1') },
        { id: 'b', userId: 8, timestamp: '2026-10-02T10:00:00Z', data: data('2') },
        { id: 'c', timestamp: '2026-10-03T10:00:00Z', data: data('3') }, // antigo, sem dono
    ]));
    assert.deepEqual(m.getAllDrafts().map((d) => d.id), ['a']);
    assert.deepEqual(m.getAllDrafts(8).map((d) => d.id), ['b']);
    assert.deepEqual(m.getAllDrafts(null), [], 'sem sessão não há rascunhos de ninguém');
    assert.equal(m.getDraft('b'), null, 'o rascunho de outra pessoa não se restaura');
    assert.equal(m.deleteDraft('b'), false, 'nem se apaga');
});


test('sair da sessão (página com authUserId null) apaga os rascunhos', () => {
    startAs(7);
    seed(7);
    m.installDraftSessionSync({ getProps: m.getLivePageProps, subscribe: m.subscribeLivePageProps });
    assert.equal(stored().length, 1, 'na sessão do próprio ficam');
    m.emit('navigate', page({ authUserId: null }));
    assert.equal(localStorage.getItem(KEY), null);
});

test('entrar com outra conta apaga os rascunhos da pessoa anterior', () => {
    startAs(7);
    seed(7);
    m.installDraftSessionSync({ getProps: m.getLivePageProps, subscribe: m.subscribeLivePageProps });
    m.emit('success', page({ authUserId: 9 }));
    assert.deepEqual(stored(), []);
    assert.deepEqual(m.getAllDrafts(), []);
});

test('rascunhos antigos sem dono são apagados no primeiro carregamento', () => {
    startAs(7);
    localStorage.setItem(KEY, JSON.stringify([
        { id: 'velho', timestamp: '2026-09-01T10:00:00Z', data: data('1') },
        { id: 'meu', userId: 7, timestamp: '2026-10-01T10:00:00Z', data: data('2') },
    ]));
    m.installDraftSessionSync({ getProps: m.getLivePageProps, subscribe: m.subscribeLivePageProps });
    assert.deepEqual(stored().map((d) => d.id), ['meu']);
});

test('uma página sem os props partilhados (Private404) não apaga nada', () => {
    startAs(7);
    seed(7);
    m.resetLivePageProps();
    m.initLivePageProps(page({ auth: {} }));
    m.installDraftSessionSync({ getProps: m.getLivePageProps, subscribe: m.subscribeLivePageProps });
    assert.equal(stored().length, 1);
});

test('JSON corrompido é apagado (dono desconhecido)', () => {
    startAs(7);
    localStorage.setItem(KEY, '{nao-e-json');
    m.syncDraftsWithSession(7);
    assert.equal(localStorage.getItem(KEY), null);
});

test('app.jsx liga a sincronização ao store da página', () => {
    const app = readFileSync(join(root, 'resources/js/app.jsx'), 'utf8');
    assert.match(app, /installDraftSessionSync\(\{\s*getProps:\s*getLivePageProps,\s*subscribe:\s*subscribeLivePageProps\s*\}\)/);
});

test('a página de rascunhos filtra pelo authUserId da própria página', () => {
    const src = readFileSync(join(root, 'resources/js/Pages/Proposal/Drafts.jsx'), 'utf8');
    assert.match(src, /authUserId/);
    assert.doesNotMatch(src, /getAllDrafts\(\)/);
    assert.doesNotMatch(src, /deleteDraft\(draftId\)/);
});

// LF-100558 — o draftStorage ignora as páginas restauradas do histórico.

class FakePopStateEvent extends Event {
    constructor(type, init = {}) { super(type); this.state = init.state ?? null; }
}

/** Um window falso; o ouvinte do Inertia (desenha o state e dispara `navigate`) entra depois da guarda. */
function historyWindow() {
    const win = new EventTarget();
    win.PopStateEvent = FakePopStateEvent;
    win.location = { href: 'https://lf.test/pagina-inicial' };
    return win;
}
const flush = () => new Promise((r) => setTimeout(r, 0));

test('B a voltar (Voltar) à página de entrada guardada no histórico não perde os rascunhos', async () => {
    startAs(9);
    seed(9);
    const win = historyWindow();
    const off = m.installHistoryGuard({ win, router: { on: () => () => {} }, getSessionUserId: async () => 9, reload: () => {} });
    win.addEventListener('popstate', (event) => m.emit('navigate', event.state)); // o Inertia, depois da guarda
    m.installDraftSessionSync({ getProps: m.getLivePageProps, subscribe: m.subscribeLivePageProps });
    win.dispatchEvent(new FakePopStateEvent('popstate', { state: page({ authUserId: null }) }));
    await flush();
    assert.equal(stored().length, 1, 'a página de entrada veio do histórico, não da sessão');
    off();
});

test('uma página de A restaurada do histórico não apaga os rascunhos de B', () => {
    startAs(9);
    seed(9);
    m.installDraftSessionSync({ getProps: m.getLivePageProps, subscribe: m.subscribeLivePageProps, isRestored: () => true });
    m.emit('navigate', page({ authUserId: 7 }));
    assert.equal(stored().length, 1);
});

test('a primeira sincronização (página do servidor) corre mesmo depois de um Voltar', () => {
    startAs(null);
    localStorage.setItem(KEY, JSON.stringify([{ id: 'a', userId: 7, timestamp: '2026-10-01T10:00:00Z', data: data('1') }]));
    m.installDraftSessionSync({ getProps: m.getLivePageProps, subscribe: m.subscribeLivePageProps, isRestored: () => true });
    assert.equal(localStorage.getItem(KEY), null);
});

test('sair: apaga os rascunhos, termina a sessão e SUBSTITUI a entrada pelo login', async () => {
    startAs(7);
    seed(7);
    const calls = [];
    let prevented = 0;
    const logOut = m.makeLogoutHandler({
        post: async (url) => { calls.push(['post', url, localStorage.getItem(KEY)]); },
        replace: (url) => calls.push(['replace', url]),
        logoutUrl: '/sair',
        loginUrl: '/iniciar-sessao',
        clearDrafts: m.clearAllDrafts,
        fallback: () => calls.push(['fallback']),
    });
    const click = { preventDefault: () => { prevented += 1; } };
    await Promise.all([logOut(click), logOut(click)]);
    assert.equal(prevented, 2, 'o <Link> do Inertia não faz a sua visita');
    assert.deepEqual(calls, [['post', '/sair', null], ['replace', '/iniciar-sessao']], 'um só POST, rascunhos já apagados');
});

test('sair: se o POST falhar não se vai para o login como se tivesse saído', async () => {
    const calls = [];
    const logOut = m.makeLogoutHandler({
        post: async () => { throw new Error('419'); },
        replace: (url) => calls.push(['replace', url]),
        logoutUrl: '/sair',
        loginUrl: '/iniciar-sessao',
        fallback: () => calls.push(['fallback']),
    });
    await logOut();
    assert.deepEqual(calls, [['fallback']]);
});

test('todos os botões de terminar sessão limpam os rascunhos', () => {
    const files = [];
    const walk = (d) => readdirSync(d).forEach((n) => {
        const p = join(d, n);
        if (statSync(p).isDirectory()) walk(p);
        else if (p.endsWith('.jsx')) files.push(p);
    });
    walk(join(root, 'resources/js'));
    let links = 0;
    for (const f of files) {
        const src = readFileSync(f, 'utf8');
        const re = /href=\{route\(["']logout["']\)\}/g;
        let hit;
        while ((hit = re.exec(src))) {
            links += 1;
            const tag = src.slice(hit.index, src.indexOf('>', hit.index));
            // LF-100558 — o logOut apaga os rascunhos e sai com location.replace.
            assert.match(tag, /onClick=\{logOut\}/, `${f.slice(root.length + 1)}: logout sem logOut`);
        }
    }
    assert.ok(links >= 4, `esperava >= 4 links de logout, encontrei ${links}`);
});

// LF-324 — gravar na conta e enviar os rascunhos antigos deste browser.
globalThis.route = (name, params) => (params === undefined ? `/${name}` : `/${name}/${params}`);

test('LF-324: gravar manda só o passo atual; o resto é a sessão do servidor', async () => {
    const calls = [];
    globalThis.window = { axios: { post: async (url, body) => { calls.push({ url, body }); return { data: { id: 42 } }; } } };
    assert.equal(await m.saveDraftFromSession({ name: 'Ana' }, 'proposal.first-holder'), 42);
    assert.deepEqual(calls, [{ url: '/proposal.drafts.store', body: { step_key: 'proposal.first-holder', form_data: { name: 'Ana' } } }]);

    calls.length = 0;
    await m.saveDraftFromSession();
    assert.deepEqual(calls[0].body, {}, 'sem passo, sem formulário');
});

test('LF-324: a recusa do servidor chega ao utilizador com a mensagem dele', async () => {
    globalThis.window = { axios: { post: async () => { const e = new Error('Request failed'); e.response = { status: 422, data: { message: 'O rascunho é demasiado grande para ser guardado.' } }; throw e; } } };
    await assert.rejects(m.saveDraftFromSession(), /demasiado grande/);
});

test('LF-324: enviar para a conta apaga daqui só os aceites, e só os do próprio', async () => {
    startAs(7);
    seed(7, 'aceite');
    seed(7, 'recusado');
    seed(8, 'de-outra-pessoa');
    const sent = [];
    const result = await m.importLocalDrafts(7, async (draft) => {
        sent.push(draft.data.steps['proposal.policyholder'].nif);
        if (draft.data.steps['proposal.policyholder'].nif === 'recusado') throw new Error('403');
    });
    assert.deepEqual(result, { imported: 1, failed: 1 });
    assert.deepEqual(sent.sort(), ['aceite', 'recusado'], 'o rascunho de outra pessoa nunca é enviado');
    assert.deepEqual(m.getAllDrafts(7).map((d) => d.data.steps['proposal.policyholder'].nif), ['recusado']);
});
