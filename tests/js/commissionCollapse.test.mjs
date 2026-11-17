// LF-100369 F6 — comissões da Directora Financeira recolhidas por defeito
// (eram 8 419 px com todos os cartões abertos). Abrem sozinhas só quando há um
// único resultado ou uma pesquisa com poucos; a escolha manual ganha sempre.
//
// Correr: `node tests/js/commissionCollapse.test.mjs`.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    AUTO_OPEN_SEARCH_MAX, autoOpenIds, isCommissionOpen, setAllOverrides, toggleOverride,
} from '../../resources/js/lib/commissionCollapse.js';

const C = (n) => Array.from({ length: n }, (_, i) => ({ id: 100 + i }));

test('âncora: um único resultado abre sozinho', () => {
    assert.deepEqual([...autoOpenIds(C(1))], [100]);
    assert.equal(isCommissionOpen(100, {}, autoOpenIds(C(1))), true);
});

test('recolhidas por defeito numa página normal', () => {
    const auto = autoOpenIds(C(20));
    assert.equal(auto.size, 0);
    assert.equal(C(20).some((c) => isCommissionOpen(c.id, {}, auto)), false);
});

test('pesquisa com poucos resultados abre; com muitos não', () => {
    assert.equal(AUTO_OPEN_SEARCH_MAX, 3);
    assert.equal(autoOpenIds(C(3), { search: 'ana' }).size, 3);
    assert.equal(autoOpenIds(C(4), { search: 'ana' }).size, 0);
    assert.equal(autoOpenIds(C(3), { search: '   ' }).size, 0, 'espaços não são pesquisa');
    assert.equal(autoOpenIds(C(3)).size, 0, 'sem pesquisa, 3 resultados ficam recolhidos');
    assert.equal(autoOpenIds([], { search: 'x' }).size, 0);
    assert.equal(autoOpenIds(null).size, 0);
});

test('a escolha manual ganha à regra, nos dois sentidos', () => {
    const auto = autoOpenIds(C(1));
    assert.equal(isCommissionOpen(100, { 100: false }, auto), false, 'fechar à mão o que abriu sozinho');
    assert.equal(isCommissionOpen(101, { 101: true }, new Set()), true, 'abrir à mão');
});

test('expandir / recolher tudo mexe só nos ids da página e guarda o resto', () => {
    const before = { 1: true };
    const all = setAllOverrides(before, [100, 101], true);
    assert.deepEqual(all, { 1: true, 100: true, 101: true });
    assert.deepEqual(setAllOverrides(all, [100, 101], false), { 1: true, 100: false, 101: false });
    assert.deepEqual(before, { 1: true }, 'não muda o objeto de entrada');
});

// O ecrã tem de usar a regra, e recolher tem de ESCONDER (o ReceiptUploader
// guarda um envio em curso): um `{open && …}` desmontava-o.
test('FinancialCommissionList: botão acessível e detalhe escondido, não desmontado', () => {
    const src = readFileSync(new URL('../../resources/js/Components/Comissoes/FinancialCommissionList.jsx', import.meta.url), 'utf8');
    assert.match(src, /autoOpenIds\(commissionsData, \{ search: filters\.search \}\)/);
    assert.match(src, /aria-expanded=\{open\}\s*aria-controls=\{detailId\}/);
    assert.match(src, /<div id=\{detailId\} hidden=\{!open\}/);
    const detail = src.slice(src.indexOf('<div id={detailId}'));
    assert.match(detail, /<ReceiptUploader/, 'o uploader está dentro do bloco escondido');
    assert.doesNotMatch(src, /\{\s*open\s*&&/, 'recolher não pode desmontar');
    assert.match(src, /Expandir tudo/);
    assert.match(src, /Recolher tudo/);
});

test('o botão de uma comissão abre-a e volta a fechá-la (também uma que abriu sozinha)', () => {
    const auto = new Set();
    let o = toggleOverride({}, 101, auto);
    assert.equal(isCommissionOpen(101, o, auto), true, 'fechada → aberta');
    assert.equal(isCommissionOpen(102, o, auto), false, 'as outras não mexem');
    o = toggleOverride(o, 101, auto);
    assert.equal(isCommissionOpen(101, o, auto), false, 'aberta → fechada');
    const single = autoOpenIds(C(1));
    assert.equal(isCommissionOpen(100, toggleOverride({}, 100, single), single), false, 'a que abriu sozinha fecha ao primeiro clique');
});

test('FinancialCommissionList: cada cartão usa as escolhas manuais e o botão passa pelo toggleOverride', () => {
    const src = readFileSync(new URL('../../resources/js/Components/Comissoes/FinancialCommissionList.jsx', import.meta.url), 'utf8');
    assert.match(src, /const isOpen = \(id\) => isCommissionOpen\(id, openOverrides, autoOpen\)/);
    assert.match(src, /setOpenOverrides\(\(prev\) => toggleOverride\(prev, id, autoOpen\)\)/);
    assert.match(src, /onClick=\{\(\) => toggleOpen\(commission\.id\)\}/);
});
