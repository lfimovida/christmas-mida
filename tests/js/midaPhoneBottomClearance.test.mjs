// LF-100756 — a Mida flutuante tapava o fim da página no telemóvel. A folga vive
// num só sítio (CSS + a classe no <main> do layout) e depende da marca
// `lf-mida-fab-open`, que o MidaWidget só põe quando o botão está à vista.
//   node --test tests/js/midaPhoneBottomClearance.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const read = (p) => readFileSync(join(root, p), 'utf8');
const css = read('resources/css/app.css');

const block = css.match(/@media \(max-width: 767px\) \{\s*html\.lf-mida-fab-open main\.lf-mida-clear \{([^}]*)\}\s*\}/);

test('a folga só existe em telemóvel (< md) e só com a marca da Mida à vista', () => {
    assert.ok(block, 'regra em @media (max-width: 767px) sob html.lf-mida-fab-open main.lf-mida-clear');
    // Nenhuma regra fora do @media toca na classe: sem marca ou em md+ não há folga.
    const sem = css.replace(block[0], '').replace(/\/\*[\s\S]*?\*\//g, '');
    assert.ok(!sem.includes('lf-mida-clear'), 'a classe não é usada em mais lado nenhum do CSS');
});

test('a folga soma botão + margem + safe-area (≈ 96 px)', () => {
    const decl = block[1];
    assert.match(decl, /padding-bottom:\s*calc\(var\(--lf-mida-fab-height, 56px\) \+ 2\.5rem \+ env\(safe-area-inset-bottom, 0px\)\)/);
});

test('o layout autenticado põe a classe no <main>, uma vez', () => {
    const layout = read('resources/js/Layouts/AuthenticatedLayout.jsx');
    assert.equal((layout.match(/lf-mida-clear/g) || []).length, 1);
    assert.match(layout, /<main className="[^"]*lf-mida-clear[^"]*">/);
});

test('o MidaWidget põe a marca só com o botão à vista (sem Mida não há marca)', () => {
    const w = read('resources/js/Components/Mida/MidaWidget.jsx');
    assert.match(w, /const fabVisible = enabled && !open;/);
    assert.match(w, /if \(!fabVisible\) return undefined;[\s\S]{0,400}classList\.add\("lf-mida-fab-open"\)/);
    assert.match(w, /classList\.remove\("lf-mida-fab-open"\)/);
});
