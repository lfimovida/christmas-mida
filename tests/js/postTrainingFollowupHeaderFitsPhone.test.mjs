import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

/**
 * LF-100971 — auditoria de interações Academia/Formação (t42 16/11): em
 * /acompanhamento-pos-formacao a 390 px o cabeçalho punha o título e os três botões
 * («Fechar Conjunto», «Editar Perguntas», «Registar Acompanhamento») na mesma linha,
 * sem quebra; a página esconde o overflow, por isso «Registar Acompanhamento» ficava
 * a x=629 num ecrã de 390, sem forma de lá chegar no telemóvel.
 * Guarda: o cabeçalho empilha no telemóvel (flex-col, sm:flex-row) e a linha de
 * botões tem flex-wrap.
 */
const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const src = readFileSync(join(root, 'resources/js/Pages/PostTrainingFollowup/Index.jsx'), 'utf8');

const nearestFlexBefore = (needle) => {
    const at = src.indexOf(needle);
    assert.ok(at > 0, `«${needle}» existe`);
    const before = src.slice(0, at);
    const open = before.lastIndexOf('<div className="flex');
    assert.ok(open > 0, `há um contentor flex antes de «${needle}»`);
    return before.slice(open).match(/className="([^"]*)"/)[1];
};

test('Pós-formação: a linha de botões do cabeçalho quebra no telemóvel', () => {
    const cls = nearestFlexBefore('Registar Acompanhamento');
    assert.match(cls, /\bflex-wrap\b/, `a linha de botões tem de quebrar: «${cls}»`);
});

test('Pós-formação: o cabeçalho empilha título e botões no telemóvel', () => {
    const cls = nearestFlexBefore('Acompanhamento Pós-Formação\n');
    assert.match(cls, /(^|\s)flex-col\b/, `o cabeçalho tem de empilhar no telemóvel: «${cls}»`);
    assert.match(cls, /\bsm:flex-row\b/, `o cabeçalho volta a uma linha a partir de sm: «${cls}»`);
});
