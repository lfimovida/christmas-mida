// LF-100111 / LF-100110 — cartões vazios no detalhe do processo de crédito.
//
// (1) O cartão «Superior Hierárquico» só se desenha quando o processo tem um
//     superior: o servidor devolve `supervisor = null` quando não o encontra, e
//     o cartão aparecia cheio de «N/A». Há quatro sítios onde se desenha
//     (telemóvel/desktop × submissão pública ou não); os quatro ficam atrás do
//     `hasSuperior`.
// (2) Sem Parceiro de Negócio, quem o pode associar vê uma linha discreta em
//     vez da casca de avatar + «Sem parceiro associado».
//
// Guarda de fonte (sem browser): o Detail.jsx não se renderiza isolado.
//
//   node --test tests/js/superiorPartnerEmptyCards.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const src = readFileSync(join(root, 'resources/js/Pages/ProcessManagement/Detail.jsx'), 'utf8');

test('todos os cartões «Superior Hierárquico» ficam atrás do hasSuperior', () => {
    const sites = [...src.matchAll(/title="Superior Hierárquico"/g)].map((m) => m.index);
    // Âncora positiva: os dois sítios existem (se um sair, o teste tem de ser revisto).
    // LF-100369 F6: os cartões das pessoas passaram do cabeçalho (uma cópia para o
    // móvel e outra para o ecrã largo) para uma só grelha no separador «Resumo»:
    // ficam dois — submissão pelo site e submissão por um consultor.
    assert.equal(sites.length, 2, `esperava 2 cartões do superior, há ${sites.length}`);
    for (const at of sites) {
        // O `{hasSuperior && (` imediatamente antes do <ContactCard …> deste título.
        const before = src.slice(Math.max(0, at - 250), at);
        const lastOpen = before.lastIndexOf('<ContactCard');
        assert.ok(lastOpen >= 0, 'o título devia pertencer a um <ContactCard>');
        assert.match(before.slice(0, lastOpen), /\{hasSuperior && \(\s*$/, `cartão do superior sem guarda perto do carácter ${at}`);
    }
});

test('sem parceiro, uma linha discreta e não a casca «Sem parceiro associado»', () => {
    assert.match(src, /Ainda sem Parceiro de Negócio associado\./);
    assert.doesNotMatch(src, /Sem parceiro associado/);
});

// LF-100110 — a grelha do Manual usa a largura do ecrã: três colunas em
// desktop (eram duas numa coluna estreita de max-w-5xl).
test('Manual: grelha de artigos com 3 colunas em desktop e contentor largo', () => {
    const manual = readFileSync(join(root, 'resources/js/Pages/Manual/Index.jsx'), 'utf8');
    assert.match(manual, /grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3/);
    assert.match(manual, /max-w-7xl mx-auto/);
    assert.doesNotMatch(manual, /md:grid-cols-2/);
});

test('LF-289: os dois cartões do superior recebem as linhas DE e DDJ', () => {
    assert.equal([...src.matchAll(/extraPeople=\{superiorExtraPeople\}/g)].length, 2);
    assert.match(src, /label: 'DE'/);
    assert.match(src, /label: 'DDJ'/);
});
