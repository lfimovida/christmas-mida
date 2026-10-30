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
    const poller = lib.createStudioPoller({
        fetchItem: async (id) => {
            calls.push(id);
            const next = answers.shift();
            if (next instanceof Error) throw next;
            return typeof next === 'function' ? next() : next;
        },
        onItem: (item) => items.push(item),
        onGone: (id) => gone.push(id),
    });
    return { poller, calls, items, gone };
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
