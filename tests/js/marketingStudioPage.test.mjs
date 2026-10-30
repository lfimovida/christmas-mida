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
