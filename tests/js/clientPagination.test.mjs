// LF-100369 F6 — paginação no cliente da Equipa (e de qualquer lista que já
// chegue inteira nas props). A Equipa desenhava 2 039 textos em 22 659 px, um
// cartão por pessoa, sem páginas.
//
// Correr: `node tests/js/clientPagination.test.mjs`.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    DEFAULT_PAGE_SIZE, pageCountFor, clampPage, paginate, readPageParam, withPageParam, pageWindow,
} from '../../resources/js/lib/clientPagination.js';

const L = Array.from({ length: 50 }, (_, i) => i + 1);

test('âncora: 50 itens a 24 por página são 3 páginas e a 1.ª começa no 1', () => {
    assert.equal(DEFAULT_PAGE_SIZE, 24);
    const p = paginate(L, 1);
    assert.equal(p.pageCount, 3);
    assert.deepEqual(p.items, L.slice(0, 24));
    assert.equal(p.from, 1);
    assert.equal(p.to, 24);
});

test('fatias sem buracos nem repetições', () => {
    const seen = [1, 2, 3].flatMap((n) => paginate(L, n).items);
    assert.deepEqual(seen, L);
    assert.deepEqual(paginate(L, 3).items, [49, 50]);
    assert.equal(paginate(L, 3).to, 50);
});

test('página fora do intervalo é corrigida (a lista encolheu desde a URL)', () => {
    assert.equal(paginate(L, 9).page, 3, 'acima do fim → última');
    assert.deepEqual(paginate(L, 9).items, [49, 50]);
    assert.equal(paginate(L, 0).page, 1);
    assert.equal(paginate(L, -4).page, 1);
    assert.equal(paginate(L, 'abc').page, 1);
    assert.equal(clampPage(2.7, 3), 2);
});

test('lista vazia ou nula: página 1 de 1, sem itens', () => {
    for (const v of [[], null, undefined]) {
        const p = paginate(v, 5);
        assert.equal(p.page, 1);
        assert.equal(p.pageCount, 1);
        assert.equal(p.total, 0);
        assert.equal(p.from, 0);
        assert.deepEqual(p.items, []);
    }
    assert.equal(pageCountFor(24), 1);
    assert.equal(pageCountFor(25), 2);
});

test('a página vive na query ?pagina=N', () => {
    assert.equal(readPageParam('?pagina=3'), 3);
    assert.equal(readPageParam('?x=1&pagina=2'), 2);
    assert.equal(readPageParam(''), 1);
    assert.equal(readPageParam('?pagina=lixo'), 1);
    assert.equal(withPageParam('https://lf.test/equipa?x=1#t', 3), 'https://lf.test/equipa?x=1&pagina=3#t');
    assert.equal(withPageParam('https://lf.test/equipa?pagina=3&x=1', 1), 'https://lf.test/equipa?x=1', 'página 1 tira o parâmetro');
    assert.equal(withPageParam('/equipa', 2), '/equipa?pagina=2');
});

test('janela de números com saltos', () => {
    assert.deepEqual(pageWindow(6, 12), [1, null, 5, 6, 7, null, 12]);
    assert.deepEqual(pageWindow(1, 3), [1, 2, 3]);
    assert.deepEqual(pageWindow(1, 1), [1]);
});

// A função certa não serve de nada se o ecrã desenhar a lista inteira.
test('a Equipa desenha a fatia paginada, com a navegação e a página 1 ao filtrar', () => {
    const src = readFileSync(new URL('../../resources/js/Pages/Staff/Display.jsx', import.meta.url), 'utf8');
    assert.match(src, /paginate\(entries, page, STAFF_PAGE_SIZE\)/);
    assert.match(src, /pageData\.items\.reduce/, 'os grupos saem da fatia, não da lista inteira');
    assert.match(src, /<Pagination[\s\S]*?onPageChange=\{handlePageChange\}/);
    assert.match(src, /handleSearch = \(query\) => \{[^}]*setPage\(1\);/, 'pesquisar volta à página 1');
    assert.match(src, /handleCategorySelect = \(index\) => \{[^}]*setPage\(1\);/, 'filtrar volta à página 1');
    assert.match(src, /replaceUrlKeepingInertia\(next, router\)/, 'o URL passa pelo router do Inertia (lib/inertiaUrl)');
    const nav = readFileSync(new URL('../../resources/js/Components/Pagination.jsx', import.meta.url), 'utf8');
    assert.match(nav, /aria-label=\{label\}/);
    assert.match(nav, /label = "Paginação"/);
    assert.match(nav, /aria-current=\{n === current \? "page" : undefined\}/);
});
