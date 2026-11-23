import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

/**
 * LF-100986 — auditoria Admin (t42 16/11), 390 px:
 *  1. Definições de comissões › «Comissão Gestor(a) de Crédito»: a linha «Gestora de
 *     crédito / Comissão (%) / + Adicionar exceção» (e as linhas das exceções já
 *     criadas) era `flex items-end gap-4` sem quebra; «+ Adicionar exceção» ficava em
 *     x=487, fora do ecrã. Guarda: as linhas com RateInput de exceção têm flex-wrap.
 *  2. Documentos exigidos › «Pedido de documentos»: o <select> mede a opção mais longa
 *     («Lista própria — pedida aos clientes (guarda pelo menos um documento)») e ficava
 *     com ~570 px numa caixa de ~300 (até x=619). Guarda: o select tem max-w-full.
 */
const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const read = (p) => readFileSync(join(root, p), 'utf8');

test('Comissões: as linhas de exceção da Gestora de Crédito quebram no telemóvel', () => {
    const src = read('resources/js/Pages/Admin/CommissionSettings.jsx');
    const rows = [...src.matchAll(/<div (?:key=\{exception\.id\} )?className="([^"]*items-end gap-4[^"]*)">\s*(?:<span[^>]*>\{exception\.user_name\}|<div className="flex flex-col gap-1">\s*<label[^>]*>Gestora de crédito)/g)].map((m) => m[1]);
    assert.equal(rows.length, 2, `esperava a linha nova e as linhas existentes, encontrei ${rows.length}`);
    for (const cls of rows) assert.match(cls, /\bflex-wrap\b/, `linha sem flex-wrap: «${cls}»`);
});

test('Documentos exigidos: o select do pedido de documentos não passa da caixa', () => {
    const src = read('resources/js/Pages/Admin/RequiredDocuments.jsx');
    const m = src.match(/id=\{`mode-\$\{group\.type\}`\}[\s\S]{0,300}?className="([^"]*)"/);
    assert.ok(m, 'o select do modo existe');
    assert.match(m[1], /\bmax-w-full\b/, `select sem max-w-full: «${m[1]}»`);
});
