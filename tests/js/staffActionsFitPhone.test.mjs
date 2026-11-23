import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

/**
 * LF-100974 — auditoria de interações Equipa (t42 16/11): em /equipa a 390 px a linha
 * de filtros e ações («Filtrar por cargo», «Curso PDEADS», «Comissões da equipa»,
 * «Alteração em massa», «Criar user») era `flex justify-between` sem quebra; a página
 * esconde o overflow, por isso para um coordenador «Criar user» acabava em x=662 e
 * «Alteração em massa» em x=562, sem forma de lá chegar no telemóvel (CEO: x=519).
 * Guarda: a linha tem flex-wrap. (LF-1934: o botão passou a «Criar utilizador».)
 */
const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const src = readFileSync(join(root, 'resources/js/Pages/Staff/Display.jsx'), 'utf8');

test('Equipa: a linha de filtros e ações quebra no telemóvel', () => {
    const at = src.indexOf('text="Filtrar por cargo"');
    assert.ok(at > 0, 'o filtro «Filtrar por cargo» existe');
    const before = src.slice(0, at);
    const open = before.lastIndexOf('<div className="flex');
    assert.ok(open > 0, 'há um contentor flex antes do filtro');
    const cls = before.slice(open).match(/className="([^"]*)"/)[1];
    assert.match(cls, /\bflex-wrap\b/, `a linha de ações tem de quebrar: «${cls}»`);
    for (const label of ['Comissões da equipa', 'Alteração em massa', 'Criar utilizador']) {
        const i = src.indexOf(label);
        assert.ok(i > at, `«${label}» está na mesma linha, depois do filtro`);
        assert.ok(src.slice(at, i).split('<SearchInput').length === 1, `«${label}» antes da pesquisa`);
    }
});
