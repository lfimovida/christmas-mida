// Plataforma 2.0 (LF-1687..1692) — as páginas iniciais 2.0 não mostram o
// carrossel de notícias. O AuthenticatedLayout tem `news = true` por omissão e
// desenha-o na página inicial; a Home 2.0 herdava-o e o carrossel aparecia entre
// a saudação e os indicadores (Vitor, revisão do #1442, 20/11, 1440 e 390).
// Cada página em Pages/Home2 tem de passar news={false} ao layout.
//
//   node --test tests/js/home2SemNoticias.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const dir = join(resolve(dirname(fileURLToPath(import.meta.url)), '..', '..'), 'resources', 'js', 'Pages', 'Home2');
const pages = readdirSync(dir).filter((f) => f.endsWith('.jsx'));

test('há páginas Home2 para ler (âncora: a CEO existe)', () => {
    assert.ok(pages.includes('Ceo.jsx'), pages.join(', '));
});

test('cada página Home2 abre o AuthenticatedLayout com news={false}', () => {
    const sem = [];
    for (const f of pages) {
        const src = readFileSync(join(dir, f), 'utf8');
        const tags = src.match(/<AuthenticatedLayout\b[^>]*>/g) ?? [];
        if (tags.length === 0) continue; // página sem o layout (não herda o carrossel)
        for (const t of tags) if (!/\bnews=\{false\}/.test(t)) sem.push(`${f}: ${t}`);
    }
    assert.deepEqual(sem, [], 'o carrossel de notícias não pertence à Home 2.0');
});
