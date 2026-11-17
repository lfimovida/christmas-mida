// LF-100558 — depois de terminar sessão, o Voltar voltava a desenhar as
// páginas da pessoa anterior a partir do `history.state` (Inertia v1, sem
// `encryptHistory`): os passos da emissão, com NIF, CC e respostas de saúde.
//
// Estes testes correm a guarda verdadeira contra um `window` falso cujo
// ouvinte de bolha faz o papel do Inertia (desenha `event.state`):
//   • carregamento back_forward: o `history.state` de outra pessoa é apagado
//     antes de o Inertia o ver, e desenha-se a página do servidor;
//   • popstate: pergunta-se ao servidor quem está na sessão; outra pessoa, sem
//     sessão ou sem resposta → recarrega e não desenha nada do histórico;
//   • a mesma pessoa → o Inertia restaura a página como sempre;
//   • páginas de visitante passam sem pergunta, marcadas como restauradas.
//
//   node --test tests/js/historyGuard.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import {
    guardBackForwardLoad, installHistoryGuard, isRestoringFromHistory, fetchSessionUserId, sameUser,
    readInitialPage, SESSION_USER_URL, pushUrlKeepingPage,
} from '../../resources/js/lib/historyGuard.js';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');

class FakePopStateEvent extends Event {
    constructor(type, init = {}) {
        super(type);
        this.state = init.state ?? null;
    }
}

/** Um window com history/location e o ouvinte de bolha do Inertia. */
function fakeWindow({ state = null, href = 'https://lf.test/clientes/1' } = {}) {
    const win = new EventTarget();
    win.PopStateEvent = FakePopStateEvent;
    win.location = { href };
    win.history = {
        state,
        replaceState(s, _t, url) { this.state = s; if (url) win.location.href = url; },
    };
    win.rendered = [];
    return win;
}

/**
 * O Inertia: ouvinte de bolha, registado no router.init — DEPOIS da guarda.
 * (Num EventTarget simples a ordem é a do registo; no browser a captura no
 * window corre antes da bolha de qualquer forma.)
 */
function inertiaListens(win) {
    win.addEventListener('popstate', (event) => win.rendered.push(event.state));
}

function fakeRouter() {
    const handlers = {};
    return {
        on(type, cb) { (handlers[type] ||= []).push(cb); return () => { handlers[type] = handlers[type].filter((h) => h !== cb); }; },
        emit(type) { (handlers[type] || []).forEach((cb) => cb({})); },
    };
}

const page = (authUserId, component = 'Proposal/Policyholder') => ({ component, url: '/proposta/tomador', props: { authUserId, nif: '123456789' } });
const flush = () => new Promise((r) => setTimeout(r, 0));
const popstate = (win, state) => win.dispatchEvent(new FakePopStateEvent('popstate', { state }));

function guarded(win, getSessionUserId) {
    const router = fakeRouter();
    const ctx = { reloads: 0, router };
    ctx.off = installHistoryGuard({ win, router, getSessionUserId, reload: () => { ctx.reloads += 1; } });
    inertiaListens(win);
    return ctx;
}

// ── carregamento back_forward ────────────────────────────────────────────────

test('back_forward: página de A no histórico, servidor diz «sem sessão» → apaga o state', () => {
    const win = fakeWindow({ state: page(7) });
    assert.equal(guardBackForwardLoad({ win, initialPage: page(null, 'Auth/Login'), navigationType: 'back_forward' }), 'fresh');
    assert.equal(win.history.state, null, 'o Inertia já não encontra a página de A');
});

test('back_forward: página de A, sessão de B → apaga o state', () => {
    const win = fakeWindow({ state: page(7) });
    assert.equal(guardBackForwardLoad({ win, initialPage: page(9, 'Dashboard'), navigationType: 'back_forward' }), 'fresh');
    assert.equal(win.history.state, null);
});

test('back_forward: a mesma pessoa → o Inertia restaura (state intacto)', () => {
    const state = page('7');
    const win = fakeWindow({ state });
    assert.equal(guardBackForwardLoad({ win, initialPage: page(7), navigationType: 'back_forward' }), 'restore');
    assert.equal(win.history.state, state);
});

test('back_forward: página guardada sem authUserId (Private404) não se restaura', () => {
    const win = fakeWindow({ state: { component: 'Errors/Private404', props: { auth: { user: { id: 7 } } } } });
    assert.equal(guardBackForwardLoad({ win, initialPage: page(7), navigationType: 'back_forward' }), 'fresh');
});

test('back_forward: página de visitante guardada passa', () => {
    const win = fakeWindow({ state: page(null, 'Welcome') });
    assert.equal(guardBackForwardLoad({ win, initialPage: page(9), navigationType: 'back_forward' }), 'restore');
});

test('carregamento normal ou recarga: não mexe no state', () => {
    for (const navigationType of ['navigate', 'reload']) {
        const win = fakeWindow({ state: page(7) });
        assert.equal(guardBackForwardLoad({ win, initialPage: page(null), navigationType }), 'none');
        assert.notEqual(win.history.state, null);
    }
});

test('readInitialPage lê o data-page do #app (não o histórico)', () => {
    const doc = { getElementById: (id) => (id === 'app' ? { dataset: { page: JSON.stringify(page(5)) } } : null) };
    assert.equal(readInitialPage(doc).props.authUserId, 5);
    assert.equal(readInitialPage({ getElementById: () => ({ dataset: { page: '{x' } }) }), null);
});

// ── popstate ─────────────────────────────────────────────────────────────────

test('popstate: página de A, sem sessão → não desenha e recarrega', async () => {
    const win = fakeWindow();
    const g = guarded(win, async () => null);
    popstate(win, page(7));
    assert.deepEqual(win.rendered, [], 'nada desenhado enquanto se pergunta');
    await flush();
    assert.deepEqual(win.rendered, []);
    assert.equal(g.reloads, 1);
    g.off();
});

test('popstate: página de A, sessão de B → recarrega', async () => {
    const win = fakeWindow();
    const g = guarded(win, async () => 9);
    popstate(win, page(7));
    await flush();
    assert.deepEqual(win.rendered, []);
    assert.equal(g.reloads, 1);
    g.off();
});

test('popstate: sem resposta do servidor → recarrega (não se mostra o que não se sabe)', async () => {
    const win = fakeWindow();
    const g = guarded(win, async () => { throw new Error('offline'); });
    popstate(win, page(7));
    await flush();
    assert.deepEqual(win.rendered, []);
    assert.equal(g.reloads, 1);
    g.off();
});

test('popstate: a mesma pessoa → o Inertia restaura, marcado como do histórico', async () => {
    const win = fakeWindow();
    const g = guarded(win, async () => 7);
    const state = page(7);
    popstate(win, state);
    await flush();
    assert.deepEqual(win.rendered, [state]);
    assert.equal(g.reloads, 0);
    assert.equal(isRestoringFromHistory(), true);
    g.router.emit('start');
    assert.equal(isRestoringFromHistory(), false, 'uma visita nova já não é do histórico');
    g.off();
});

test('popstate: página de visitante passa logo, sem pergunta', async () => {
    const win = fakeWindow();
    let asked = 0;
    const g = guarded(win, async () => { asked += 1; return 9; });
    const state = page(null, 'Auth/Login');
    popstate(win, state);
    assert.deepEqual(win.rendered, [state]);
    assert.equal(asked, 0);
    assert.equal(isRestoringFromHistory(), true);
    g.off();
});

test('popstate: âncora (state null) passa sem guarda; estado que não é do Inertia não chega a ele (LF-1800)', async () => {
    const win = fakeWindow();
    const g = guarded(win, async () => { throw new Error('não devia perguntar'); });
    popstate(win, null);
    popstate(win, {});
    await flush();
    assert.deepEqual(win.rendered, [null]);
    assert.equal(g.reloads, 0);
    g.off();
});

test('popstate: dois Voltar seguidos — só o último conta', async () => {
    const win = fakeWindow();
    const answers = [];
    const g = guarded(win, () => new Promise((r) => answers.push(r)));
    popstate(win, page(7));
    popstate(win, page(7, 'Clients/Show'));
    await flush();
    answers[1](7);
    await flush();
    answers[0](null);
    await flush();
    assert.equal(win.rendered.length, 1);
    assert.equal(win.rendered[0].component, 'Clients/Show');
    assert.equal(g.reloads, 0);
    g.off();
});

test('popstate: o URL mudou enquanto se perguntava → não desenha a página velha', async () => {
    const win = fakeWindow();
    let answer;
    const g = guarded(win, () => new Promise((r) => { answer = r; }));
    popstate(win, page(7));
    win.location.href = 'https://lf.test/outra';
    await flush();
    answer(7);
    await flush();
    assert.deepEqual(win.rendered, []);
    assert.equal(g.reloads, 0);
    g.off();
});

// ── bfcache (pageshow persisted) ─────────────────────────────────────────────
// Validação no Chrome do #754: documento começado no login, A entra, sai por
// carregamento completo, A sai, B entra, Voltar → a bfcache devolveu o
// documento com a página inicial de A, sem popstate nem pergunta ao servidor.

class FakePageTransitionEvent extends Event {
    constructor(type, persisted) { super(type); this.persisted = persisted; }
}
const pageshow = (win, persisted) => win.dispatchEvent(new FakePageTransitionEvent('pageshow', persisted));

function guardedBfcache(win, getSessionUserId) {
    const ctx = { reloads: 0, hidden: [] };
    ctx.off = installHistoryGuard({
        win, router: fakeRouter(), getSessionUserId,
        reload: () => { ctx.reloads += 1; },
        setHidden: (h) => ctx.hidden.push(h),
    });
    inertiaListens(win);
    return ctx;
}

test('bfcache: documento com a página de A devolvido com a sessão de B → esconde e recarrega', async () => {
    const win = fakeWindow({ state: page(7, 'Homepage') });
    const g = guardedBfcache(win, async () => 8);
    pageshow(win, true);
    await flush();
    assert.equal(g.reloads, 1);
    assert.deepEqual(g.hidden, [true], 'escondido até recarregar');
    g.off();
});

test('bfcache: página de A, sem sessão → recarrega; sem resposta → recarrega', async () => {
    for (const answer of [async () => null, async () => { throw new Error('offline'); }]) {
        const win = fakeWindow({ state: page(7, 'Homepage') });
        const g = guardedBfcache(win, answer);
        pageshow(win, true);
        await flush();
        assert.equal(g.reloads, 1);
        g.off();
    }
});

test('bfcache: página de visitante (login) com a sessão de B → recarrega também', async () => {
    const win = fakeWindow({ state: page(null, 'Auth/Login') });
    const g = guardedBfcache(win, async () => 8);
    pageshow(win, true);
    await flush();
    assert.equal(g.reloads, 1);
    g.off();
});

test('bfcache: a mesma pessoa → volta a mostrar, sem recarregar', async () => {
    const win = fakeWindow({ state: page(8, 'Homepage') });
    const g = guardedBfcache(win, async () => 8);
    pageshow(win, true);
    await flush();
    assert.equal(g.reloads, 0);
    assert.deepEqual(g.hidden, [true, false]);
    g.off();
});

// Revisão do #754 (MED): o pageshow partilhava o contador do popstate; um
// Voltar a meio da pergunta deixava o <html> escondido — página em branco.
test('bfcache: Voltar (popstate) a meio da pergunta não deixa a página escondida', async () => {
    const win = fakeWindow({ state: page(8, 'Homepage'), href: 'https://lf.test/a' });
    const pending = [];
    const g = guardedBfcache(win, () => new Promise((r) => pending.push(r)));
    pageshow(win, true);
    await flush();
    win.location.href = 'https://lf.test/b';
    popstate(win, page(null, 'Welcome')); // página de visitante: sem pergunta
    pending.forEach((r) => r(8));
    await flush();
    assert.equal(g.hidden.at(-1), false, 'o documento ficou visibility:hidden');
    assert.equal(g.reloads, 0);
    g.off();
});

test('bfcache: Voltar para outra página de B a meio da pergunta — as duas respondem', async () => {
    const win = fakeWindow({ state: page(8, 'Homepage'), href: 'https://lf.test/a' });
    const pending = [];
    const g = guardedBfcache(win, () => new Promise((r) => pending.push(r)));
    pageshow(win, true);
    await flush();
    win.location.href = 'https://lf.test/b';
    popstate(win, page(8, 'Clients/Index'));
    await flush();
    pending.forEach((r) => r(8));
    await flush();
    assert.equal(g.hidden.at(-1), false);
    assert.equal(win.rendered.at(-1).component, 'Clients/Index');
    assert.equal(g.reloads, 0);
    g.off();
});

test('bfcache: servidor sem resposta a tempo → recarrega (não fica escondida)', async () => {
    const win = fakeWindow({ state: page(8, 'Homepage') });
    const ctx = { reloads: 0, hidden: [] };
    const off = installHistoryGuard({
        win, router: fakeRouter(), getSessionUserId: () => new Promise(() => {}),
        reload: () => { ctx.reloads += 1; }, setHidden: (h) => ctx.hidden.push(h), pageshowTimeoutMs: 5,
    });
    pageshow(win, true);
    await new Promise((r) => setTimeout(r, 30));
    assert.equal(ctx.reloads, 1);
    off();
});

test('pageshow de um carregamento normal (persisted false) não pergunta nada', async () => {
    const win = fakeWindow({ state: page(7, 'Homepage') });
    let asked = 0;
    const g = guardedBfcache(win, async () => { asked += 1; return 8; });
    pageshow(win, false);
    await flush();
    assert.equal(asked, 0);
    assert.equal(g.reloads, 0);
    g.off();
});

// ── pergunta ao servidor ─────────────────────────────────────────────────────

test('fetchSessionUserId: GET sem cache ao endpoint, com a sessão', async () => {
    const calls = [];
    const fetchImpl = async (url, init) => { calls.push({ url, init }); return { ok: true, json: async () => ({ sessionUserId: 7 }) }; };
    assert.equal(await fetchSessionUserId(fetchImpl), 7);
    assert.equal(calls[0].url, SESSION_USER_URL);
    assert.equal(calls[0].init.cache, 'no-store');
    assert.equal(calls[0].init.credentials, 'same-origin');
    assert.equal(await fetchSessionUserId(async () => ({ ok: true, json: async () => ({ sessionUserId: null }) })), null);
    await assert.rejects(fetchSessionUserId(async () => ({ ok: false, status: 500 })));
    await assert.rejects(fetchSessionUserId(async () => ({ ok: true, json: async () => ({}) })), 'resposta sem a chave não é «ninguém»');
});

test('sameUser: id numérico e em texto são o mesmo; undefined nunca é', () => {
    assert.equal(sameUser(7, '7'), true);
    assert.equal(sameUser(null, null), true);
    assert.equal(sameUser(7, null), false);
    assert.equal(sameUser(undefined, undefined), false);
});

test('o endpoint do JS é o da rota session.user', () => {
    const routes = readFileSync(join(root, 'routes/auth.php'), 'utf8');
    assert.match(routes, new RegExp(`Route::get\\('${SESSION_USER_URL.slice(1)}'[^;]*->name\\('session.user'\\)`));
});

test('app.jsx: guarda do back_forward antes do createInertiaApp, a do popstate depois da de /proposta/', () => {
    const app = readFileSync(join(root, 'resources/js/app.jsx'), 'utf8');
    const bf = app.indexOf('guardBackForwardLoad({ initialPage: readInitialPage() })');
    const pop = app.indexOf('installHistoryGuard({ router })');
    const proposta = app.indexOf("startsWith('/proposta/')");
    const create = app.indexOf('createInertiaApp({');
    assert.ok(bf > 0 && pop > 0 && proposta > 0 && create > 0);
    assert.ok(bf < create, 'o createInertiaApp lê o history.state no arranque');
    assert.ok(proposta < pop, '/proposta/ continua a recarregar sempre');
});

// ── LF-1800: o `{}` que os simuladores públicos empurravam ───────────────────
// «Page not found: ./Pages/undefined.jsx»: o Voltar/Avançar entregava ao
// Inertia um `history.state` sem `component`.

test('LF-1800 back_forward: state `{}` (não é do Inertia) → apaga, desenha a página do servidor', () => {
    const win = fakeWindow({ state: {} });
    assert.equal(guardBackForwardLoad({ win, initialPage: page(null, 'Errors/NotFound'), navigationType: 'back_forward' }), 'fresh');
    assert.equal(win.history.state, null, 'o Inertia já não pede o componente undefined');
});

test('LF-1800 back_forward: sem state → não mexe', () => {
    const win = fakeWindow({ state: null });
    assert.equal(guardBackForwardLoad({ win, initialPage: page(null), navigationType: 'back_forward' }), 'none');
});

test('LF-1800 popstate: state `{}` não chega ao Inertia; âncora (null) chega', async () => {
    const win = fakeWindow();
    const g = guarded(win, async () => { throw new Error('não devia perguntar'); });
    popstate(win, {});
    popstate(win, null);
    await flush();
    assert.deepEqual(win.rendered, [null], 'só a âncora segue para o Inertia');
    assert.equal(g.reloads, 0);
    g.off();
});

test('LF-1800 pushUrlKeepingPage: a entrada nova leva a página Inertia (url original), nunca `{}`', () => {
    const win = fakeWindow({ state: page(null, 'Public/Simulate'), href: 'https://lf.test/publico/simular/vida-habitacao' });
    const pushed = [];
    win.history.pushState = (s, _t, url) => { pushed.push({ s, url }); win.history.state = s; };
    pushUrlKeepingPage('/simulacao-concluida-vida-habitacao', win);
    assert.equal(pushed[0].url, '/simulacao-concluida-vida-habitacao');
    assert.equal(pushed[0].s.component, 'Public/Simulate');
    assert.equal(pushed[0].s.url, '/proposta/tomador', 'o URL do Inertia fica o da página verdadeira (a rota concluída não existe)');

    const bare = fakeWindow({ state: {} });
    bare.history.pushState = (s) => { pushed.push({ s }); };
    pushUrlKeepingPage('/x', bare);
    assert.equal(pushed[1].s, null, 'sem página Inertia empurra null, que o Inertia sabe tratar');
});

test('LF-1800: nenhum simulador volta a empurrar `{}` para o histórico', () => {
    for (const f of ['SimulatorVH', 'SimulatorVP', 'SimulatorHealth', 'SimulatorPersonalAccidents']) {
        const src = readFileSync(join(root, 'resources/js/Components/Simulator', `${f}.jsx`), 'utf8');
        assert.doesNotMatch(src, /history\.pushState\(\s*\{\s*\}/, f);
        assert.match(src, /pushUrlKeepingPage\(/, f);
    }
});
