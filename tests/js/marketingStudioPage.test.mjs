// LF-1558 — Marketing → Estúdio: a página, o cartão e os utilitários.
//
// Leitura da fonte: a página oferece os três formatos do servidor, a casa
// opcional, «Incluir a Mida», 1-4 variações, o «indisponível», as ações do
// histórico e a marca «Gerado por IA»; o cartão só se desenha com
// routeAccess.marketingStudio. E os utilitários puros (lib/marketingStudio.js)
// correm a sério.
//
// Correr: `node tests/js/marketingStudioPage.test.mjs`.
import assert from 'node:assert';
import { test } from 'node:test';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const read = (p) => readFileSync(resolve(root, p), 'utf8');

const page = read('resources/js/Pages/Marketing/Estudio.jsx');
const card = read('resources/js/Components/Homepage/ResponsibilityCards/MarketingStudio.jsx');
const lib = await import(pathToFileURL(resolve(root, 'resources/js/lib/marketingStudio.js')).href);

test('a página tem o formulário, o indisponível e as ações do histórico', () => {
    for (const label of ['Formato', 'Casa (opcional)', 'Variações', 'O que pretende', 'Incluir a Mida', 'Gerar imagens',
        'Estúdio indisponível', 'Voltar a gerar', 'Editar o pedido', 'Apagar', 'Descarregar', 'O meu histórico']) {
        assert.ok(page.includes(label), `falta «${label}»`);
    }
    for (const name of ['marketing-studio.store', 'marketing-studio.show', 'marketing-studio.regenerate', 'marketing-studio.destroy']) {
        assert.ok(page.includes(`route("${name}"`), `falta a rota ${name}`);
    }
    // A marca vem do servidor e é desenhada em cada pedido e em cada imagem.
    assert.ok((page.match(/item\.ai_mark/g) ?? []).length >= 3);
});

test('as ações do histórico têm área de toque de 44 px (min-h-11 min-w-11)', () => {
    for (const label of ['Recarregar', 'Descarregar', 'Voltar a gerar', 'Editar o pedido', 'Apagar']) {
        const tag = page.match(new RegExp(`<(button|a)\\b[^<]*?>\\s*${label}\\s*</`))?.[0];
        assert.ok(tag, `falta a ação «${label}»`);
        assert.match(tag, /className="[^"]*\bmin-h-11\b[^"]*\bmin-w-11\b/, `«${label}» sem 44 px`);
    }
});

test('o cartão só se desenha quando a rota deixa entrar', () => {
    assert.ok(card.includes('useRouteAccess("marketingStudio")'));
    assert.ok(card.includes('if (!allowed) return null;'));
    assert.ok(card.includes('route("marketing-studio.index")'));
});

test('pendingIds e upsert', () => {
    const history = [{ id: 3, status: 'pending' }, { id: 2, status: 'completed' }, { id: 1, status: 'pending' }];
    assert.deepStrictEqual(lib.pendingIds(history), [3, 1]);
    assert.deepStrictEqual(lib.pendingIds(undefined), []);

    const updated = lib.upsert(history, { id: 1, status: 'failed' });
    assert.strictEqual(updated[2].status, 'failed');
    assert.strictEqual(history[2].status, 'pending', 'não altera a lista original');
    assert.strictEqual(lib.upsert(history, { id: 4, status: 'pending' })[0].id, 4);
});

test('errorMessage mostra a mensagem de validação e nunca a do Laravel', () => {
    const quota = { response: { status: 422, data: { message: 'x', errors: { studio: ['Atingiu a sua quota mensal do Estúdio (40 imagens).'] } } } };
    assert.strictEqual(lib.errorMessage(quota), 'Atingiu a sua quota mensal do Estúdio (40 imagens).');
    assert.strictEqual(lib.errorMessage({ response: { status: 500, data: { message: 'Server Error' } } }), 'Não foi possível concluir o pedido. Tente novamente.');
    assert.match(lib.errorMessage({ response: { status: 429, data: {} } }), /demasiados pedidos/);
    assert.strictEqual(lib.errorMessage(undefined), 'Não foi possível concluir o pedido. Tente novamente.');
});

test('statusInfo', () => {
    assert.strictEqual(lib.statusInfo('failed').label, 'Falhou');
    assert.strictEqual(lib.statusInfo('completed').label, 'Concluído');
    assert.strictEqual(lib.statusInfo('anything').label, 'A gerar…');
});

// ── revisão do #795: a página deixava de perguntar ─────────────────────────
// F1: o efeito dependia só dos ids pendentes; um «pending» na 1.ª resposta
// não mudava os ids e não se agendava mais nada (ficava «A gerar…» para
// sempre), e uma falha de rede também parava. F5: uma resposta atrasada
// voltava a pôr no histórico um pedido acabado de apagar. O ciclo vive agora
// em createStudioPoller (lib, sem React) e corre aqui com mock.timers.

const flush = async () => {
    for (let i = 0; i < 5; i++) await new Promise((r) => setImmediate(r));
};

function harness(answers) {
    const calls = [];
    const items = [];
    const gone = [];
    const gaveUp = [];
    const signals = [];
    const poller = lib.createStudioPoller({
        fetchItem: async (id, options) => {
            calls.push(id);
            signals.push(options?.signal);
            const next = Array.isArray(answers) ? answers.shift() : answers(id);
            if (next instanceof Error) throw next;
            return typeof next === 'function' ? next() : next;
        },
        onItem: (item) => items.push(item),
        onGone: (id) => gone.push(id),
        onGiveUp: (id) => gaveUp.push(id),
    });
    return { poller, calls, items, gone, gaveUp, signals };
}

test('F1: pending → pending → completed acaba concluído, com recuo entre perguntas', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    const h = harness([{ id: 1, status: 'pending' }, { id: 1, status: 'pending' }, { id: 1, status: 'completed', images: [{}] }]);
    h.poller.track([1]);

    t.mock.timers.tick(lib.POLL_MS);
    await flush();
    assert.deepStrictEqual(h.calls, [1]);
    // A 2.ª pergunta existe (antes não havia nenhuma) e vem com recuo.
    t.mock.timers.tick(lib.POLL_MS);
    await flush();
    assert.strictEqual(h.calls.length, 1, 'recuo: não pergunta outra vez ao fim do mesmo intervalo');
    t.mock.timers.tick(lib.POLL_MAX_MS);
    await flush();
    assert.strictEqual(h.calls.length, 2);
    t.mock.timers.tick(lib.POLL_MAX_MS);
    await flush();
    assert.strictEqual(h.calls.length, 3);
    assert.strictEqual(h.items.at(-1).status, 'completed');

    // Concluído: não pergunta mais.
    t.mock.timers.tick(10 * lib.POLL_MAX_MS);
    await flush();
    assert.strictEqual(h.calls.length, 3);
    h.poller.stop();
});

test('F1: uma falha de rede não pára as perguntas', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    const h = harness([new Error('Network Error'), new Error('Network Error'), { id: 7, status: 'completed', images: [] }]);
    h.poller.track([7]);
    for (let i = 0; i < 3; i++) {
        t.mock.timers.tick(lib.POLL_MAX_MS);
        await flush();
    }
    assert.strictEqual(h.calls.length, 3);
    assert.strictEqual(h.items.at(-1).status, 'completed');
    h.poller.stop();
});

test('F1: desiste ao fim da duração máxima e pára ao desmontar', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    const forever = Array.from({ length: 500 }, () => ({ id: 2, status: 'pending' }));
    const h = harness(forever);
    h.poller.track([2]);
    for (let elapsed = 0; elapsed < lib.POLL_GIVE_UP_MS + 5 * lib.POLL_MAX_MS; elapsed += lib.POLL_MAX_MS) {
        t.mock.timers.tick(lib.POLL_MAX_MS);
        await flush();
    }
    const asked = h.calls.length;
    assert.ok(asked > 3 && asked < 500, `perguntou ${asked} vezes`);
    t.mock.timers.tick(10 * lib.POLL_MAX_MS);
    await flush();
    assert.strictEqual(h.calls.length, asked, 'depois da duração máxima não pergunta mais');

    const u = harness([{ id: 3, status: 'pending' }]);
    u.poller.track([3]);
    u.poller.stop();
    t.mock.timers.tick(10 * lib.POLL_MAX_MS);
    await flush();
    assert.deepStrictEqual(u.calls, [], 'desmontado: nenhum pedido');
});

test('F5: uma resposta atrasada de um pedido apagado é ignorada; 404 tira-o do histórico', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    let release;
    const late = new Promise((r) => { release = r; });
    const h = harness([() => late]);
    h.poller.track([5]);
    t.mock.timers.tick(lib.POLL_MS);
    await flush();
    assert.deepStrictEqual(h.calls, [5]);

    h.poller.forget(5); // apagado enquanto a pergunta estava no ar
    release({ id: 5, status: 'completed', images: [{}] });
    await flush();
    assert.deepStrictEqual(h.items, [], 'a resposta atrasada não volta a pôr o pedido');
    h.poller.track([5]); // um re-render com a lista antiga não o ressuscita
    t.mock.timers.tick(10 * lib.POLL_MAX_MS);
    await flush();
    assert.deepStrictEqual(h.calls, [5]);

    const g = harness([Object.assign(new Error('gone'), { response: { status: 404 } })]);
    g.poller.track([6]);
    t.mock.timers.tick(lib.POLL_MS);
    await flush();
    assert.deepStrictEqual(g.gone, [6]);
    t.mock.timers.tick(10 * lib.POLL_MAX_MS);
    await flush();
    assert.strictEqual(g.calls.length, 1, '404: deixa de perguntar');

    // E o upsert recusa um id apagado.
    assert.deepStrictEqual(lib.upsert([], { id: 9, status: 'completed' }, new Set([9])), []);
    h.poller.stop();
    g.poller.stop();
});

test('quotaRefund: falhado devolve tudo, concluído devolve o que não veio', () => {
    assert.strictEqual(lib.quotaRefund({ status: 'failed', variations: 3, images: [] }), 3);
    assert.strictEqual(lib.quotaRefund({ status: 'completed', variations: 4, images: [{}] }), 3);
    assert.strictEqual(lib.quotaRefund({ status: 'completed', variations: 2, images: [{}, {}] }), 0);
    assert.strictEqual(lib.quotaRefund({ status: 'pending', variations: 2, images: [] }), 0);
});

test('a página usa o createStudioPoller e não um efeito preso aos ids pendentes', () => {
    assert.ok(page.includes('createStudioPoller('), 'a página tem de usar o poller');
    // O temporizador próprio da página parava ao 1.º «pending»: só o poller agenda.
    assert.ok(!page.includes('setTimeout('), 'a página não agenda perguntas por conta própria');
    assert.ok(page.includes('.stop()'), 'pára ao desmontar');
    assert.ok(page.includes('.forget('), 'apagar avisa o poller');
});

// ── 2.ª revisão do #795 (MED-4) ────────────────────────────────────────────
// Desistir aos 20 min deixava o «A gerar…» para sempre; e as perguntas iam em
// fila, por isso um GET pendurado travava as dos outros pedidos.

test('MED-4: um GET pendurado não trava os outros pedidos e é abortado ao fim do prazo', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    const hung = () => new Promise(() => {}); // nunca responde (nem ao abort)
    const h = harness((id) => (id === 1 ? hung : { id, status: 'completed', images: [{}] }));
    h.poller.track([1, 2]);

    t.mock.timers.tick(lib.POLL_MS);
    await flush();
    assert.ok(h.items.some((i) => i.id === 2 && i.status === 'completed'), 'o 2 ficou à espera do 1');

    // O prazo de cada pergunta acaba, o pedido é abortado e o 1 volta a ser perguntado.
    t.mock.timers.tick(lib.POLL_REQUEST_TIMEOUT_MS);
    await flush();
    assert.strictEqual(h.signals[0]?.aborted, true, 'o GET pendurado não foi abortado');
    t.mock.timers.tick(lib.POLL_MAX_MS);
    await flush();
    assert.ok(h.calls.filter((id) => id === 1).length >= 2, 'o 1 não voltou a ser perguntado');
    h.poller.stop();
});

test('MED-4: ao desistir avisa a página (onGiveUp)', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    const h = harness(() => new Error('Network Error'));
    h.poller.track([4]);
    for (let elapsed = 0; elapsed < lib.POLL_GIVE_UP_MS + 3 * lib.POLL_MAX_MS; elapsed += lib.POLL_MAX_MS) {
        t.mock.timers.tick(lib.POLL_MAX_MS);
        await flush();
    }
    assert.deepStrictEqual(h.gaveUp, [4]);
    h.poller.stop();
});

// O componente montado (react-reconciler, sem browser): axios, Inertia, o
// layout e o toast são substituídos; o poller e a lib são os verdadeiros.
const React = (await import('react')).default;
const { render, act } = await import('./reactHarness.mjs');
const { build } = await import('esbuild');
const { bundleDir } = await import('./bundleDir.mjs');
const { writeFileSync } = await import('node:fs');
const { join } = await import('node:path');

const stubs = bundleDir('marketing-studio-');
const stub = (name, code) => {
    const file = join(stubs, name);
    writeFileSync(file, code);
    return file;
};
const stubFiles = {
    axios: stub('axios.js', 'export default { get: (...a) => globalThis.__studioAxios.get(...a), post: (...a) => globalThis.__studioAxios.post(...a), delete: (...a) => globalThis.__studioAxios.delete(...a) };'),
    '@inertiajs/react': stub('inertia.js', 'export function Head() { return null; }'),
    '@/Layouts/AuthenticatedLayout': stub('layout.js', 'export default function Layout({ children }) { return children; }'),
    '@/Components/PrimaryButton': stub('button.js', 'import React from "react"; export default function B(p) { return React.createElement("button", p); }'),
    '@/Components/toast': stub('toast.js', 'export function handleToast() {}'),
};
const studioBundle = join(stubs, 'estudio.mjs');
await build({
    entryPoints: [resolve(root, 'resources/js/Pages/Marketing/Estudio.jsx')], outfile: studioBundle,
    bundle: true, format: 'esm', platform: 'node', jsx: 'automatic', logLevel: 'silent',
    external: ['react', 'react/jsx-runtime'],
    alias: { '@': resolve(root, 'resources/js') },
    plugins: [{
        name: 'studio-stubs',
        setup(b) {
            b.onResolve({ filter: /^(axios|@inertiajs\/react|@\/Layouts\/AuthenticatedLayout|@\/Components\/PrimaryButton|@\/Components\/toast)$/ }, (args) => ({ path: stubFiles[args.path] }));
        },
    }],
});
const Estudio = (await import(pathToFileURL(studioBundle).href)).default;
const walkText = (node) => (node.text !== undefined ? String(node.text) : (node.children ?? []).map(walkText).join(''));
const findAll = (node, pred, out = []) => {
    for (const child of node.children ?? []) {
        if (pred(child)) out.push(child);
        findAll(child, pred, out);
    }
    return out;
};

test('MED-4 montado: depois de desistir, o pedido sai do «A gerar…» para um estado com «Recarregar»', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    globalThis.route = (name, id) => `/marketing/estudio/${id ?? ''}`;
    let gets = 0;
    globalThis.__studioAxios = { get: async () => { gets++; throw new Error('Network Error'); } };
    let reloaded = 0;
    globalThis.window = { location: { reload: () => { reloaded++; } }, confirm: () => true };
    const item = { id: 11, status: 'pending', format: 'post', format_label: 'Post 1:1', prompt: 'Outono', variations: 1, images: [], ai_mark: 'Gerado por IA', created_at: null };
    try {
        const tree = render(React.createElement(Estudio, { auth: { user: {} }, available: true, formats: [{ value: 'post', label: 'Post 1:1' }], quota: { monthly: 10, used: 1 }, history: [item] }));
        await act(async () => {});
        assert.match(walkText(tree), /A gerar…/);

        for (let elapsed = 0; elapsed < lib.POLL_GIVE_UP_MS + 3 * lib.POLL_MAX_MS; elapsed += lib.POLL_MAX_MS) {
            await act(async () => {
                t.mock.timers.tick(lib.POLL_MAX_MS);
                await flush();
            });
        }

        const text = walkText(tree);
        assert.ok(gets > 3, `perguntou ${gets} vezes`);
        assert.doesNotMatch(text, /A gerar…/, 'ficou «A gerar…» depois de desistir');
        assert.match(text, /Não foi possível confirmar/);
        const reload = findAll(tree, (n) => n.type === 'button' && /Recarregar/.test(walkText(n)))[0];
        assert.ok(reload, 'falta o botão «Recarregar»');
        reload.props.onClick();
        assert.strictEqual(reloaded, 1);
    } finally {
        delete globalThis.__studioAxios;
        delete globalThis.window;
    }
});

// LF-1912 — o modelo de imagem erra o texto que escreve na imagem (Francisco,
// staging 19/11: «Casa nova, vida mela»). Mínimo seguro: aviso de revisão em
// cada pedido com imagens, ajuda no pedido, e o exemplo já não pede um título
// escrito na imagem.
test('cada pedido com imagens avisa para rever o texto antes de publicar', () => {
    const note = page.match(/\{item\.images\.length > 0 && \([\s\S]*?<p[^>]*role="note"[^>]*>([\s\S]*?)<\/p>/);
    assert.ok(note, 'falta o aviso role=note antes das imagens');
    assert.match(note[1], /Reveja o texto que aparece nas imagens antes de as publicar/);
    assert.ok(page.indexOf('role="note"') < page.indexOf('item.images.map('), 'o aviso vem antes das imagens');
});

test('o pedido explica o que escrever e o exemplo não pede texto na imagem', () => {
    assert.match(page, /aria-describedby="studio_prompt_help"/);
    assert.match(page, /id="studio_prompt_help"[^>]*>\s*Descreva a imagem que quer[^<]*não uma pergunta[^<]*pode sair com erros/);
    assert.ok(!page.includes('«Casa nova, vida nova»'), 'o exemplo convidava a escrever um título na imagem');
});

