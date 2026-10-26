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
//   • todos os botões de «Terminar Sessão» limpam os rascunhos.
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

test('cada rascunho fica com o id de quem o guardou', () => {
    startAs(7);
    m.saveDraft(data('111111111'));
    assert.equal(stored().length, 1);
    assert.equal(stored()[0].userId, 7);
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

test('sem ninguém na sessão não se guarda rascunho sem dono', () => {
    startAs(null);
    assert.throws(() => m.saveDraft(data('1')));
    assert.equal(localStorage.getItem(KEY), null);
});

test('sair da sessão (página com authUserId null) apaga os rascunhos', () => {
    startAs(7);
    m.saveDraft(data('1'));
    m.installDraftSessionSync({ getProps: m.getLivePageProps, subscribe: m.subscribeLivePageProps });
    assert.equal(stored().length, 1, 'na sessão do próprio ficam');
    m.emit('navigate', page({ authUserId: null }));
    assert.equal(localStorage.getItem(KEY), null);
});

test('entrar com outra conta apaga os rascunhos da pessoa anterior', () => {
    startAs(7);
    m.saveDraft(data('1'));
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
    m.saveDraft(data('1'));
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
            assert.match(tag, /onClick=\{clearAllDrafts\}/, `${f.slice(root.length + 1)}: logout sem clearAllDrafts`);
        }
    }
    assert.ok(links >= 4, `esperava >= 4 links de logout, encontrei ${links}`);
});
