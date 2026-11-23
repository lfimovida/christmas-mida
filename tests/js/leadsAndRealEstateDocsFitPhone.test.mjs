import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

/**
 * LF-100963 — auditoria de interações Leads/Processos (t42 16/11), dois cortes a 390 px:
 *  1. /leads: a linha de ações do cabeçalho (Relatório, Consentimentos, Exportar CSV,
 *     Exportar leads do simulador, «+ Nova lead») não quebrava; a página tem
 *     overflow escondido, por isso «+ Nova lead» ficava a 568 px, fora do ecrã e
 *     sem forma de lá chegar no telemóvel. Guarda: a linha tem flex-wrap.
 *  2. Imobiliário → Documentos (ClientDocumentsCard): o <select> «Tipo» mede a opção
 *     mais longa («Ficha BCFT / Identificação de Interveniente (IMPIC)») e, como item
 *     flex com min-width:auto, ficava com 414 px numa caixa de 342: a opção cortada na
 *     borda direita do cartão. Guarda: labels e selects da linha têm max-w-full.
 */
const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const read = (p) => readFileSync(join(root, p), 'utf8');

test('Leads: a linha de ações com «+ Nova lead» quebra no telemóvel', () => {
    const src = read('resources/js/Pages/Leads/Index.jsx');
    const at = src.indexOf('+ Nova lead');
    assert.ok(at > 0, '«+ Nova lead» existe');
    // o contentor flex mais próximo antes do botão (o da linha de ações)
    const before = src.slice(0, at);
    const open = before.lastIndexOf('<div className="flex');
    assert.ok(open > 0, 'há um contentor flex antes do botão');
    const cls = before.slice(open).match(/className="([^"]*)"/)[1];
    assert.match(cls, /\bflex-wrap\b/, `a linha de ações tem de quebrar: «${cls}»`);
});

test('Documentos do imobiliário: os selects da linha de carregar não passam da caixa', () => {
    const src = read('resources/js/Components/RealEstateProcesses/ClientDocumentsCard.jsx');
    const selects = [...src.matchAll(/<select [^\n]*?className="([^"]*)"/g)].map((m) => m[1]);
    assert.ok(selects.length >= 2, `esperava 2 selects, encontrei ${selects.length}`);
    for (const cls of selects) assert.match(cls, /\bmax-w-full\b/, `select sem max-w-full: «${cls}»`);
    const labels = [...src.matchAll(/<label className="([^"]*)">\s*(Tipo|Interveniente)/g)].map((m) => m[1]);
    assert.equal(labels.length, 2, 'as labels «Tipo» e «Interveniente» existem');
    for (const cls of labels) assert.match(cls, /\bmax-w-full\b/, `label sem max-w-full: «${cls}»`);
});
