// LF-1728 — o separador do navegador põe o nome da página primeiro e a marca
// no fim, como o <title> do servidor (app/Support/PageMeta.php). Com a marca à
// frente, um separador estreito cortava o nome do consultor no microsite.
//
// Correr: `node tests/js/pageTitle.test.mjs`.
import assert from 'node:assert';
import { test } from 'node:test';
import { readFileSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { dirname, resolve } from 'node:path';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');
const { formatDocumentTitle, pageTitleFrom } = await import(
    pathToFileURL(resolve(root, 'resources/js/lib/pageTitle.js')).href
);

test('nome da página primeiro, marca no fim', () => {
    assert.strictEqual(formatDocumentTitle('Consultor(a) Luís Bicho'), 'Consultor(a) Luís Bicho - Grupo L&F');
    assert.strictEqual(formatDocumentTitle('Documentos', 'Outra App'), 'Documentos - Outra App');
});

test('sem título fica só a marca', () => {
    assert.strictEqual(formatDocumentTitle(''), 'Grupo L&F');
    assert.strictEqual(formatDocumentTitle(null), 'Grupo L&F');
    assert.strictEqual(formatDocumentTitle('   '), 'Grupo L&F');
});

test('pageTitleFrom desfaz formatDocumentTitle', () => {
    for (const t of ['Documentos', 'Consultor(a) Luís Bicho', 'A - B']) {
        assert.strictEqual(pageTitleFrom(formatDocumentTitle(t)), t);
    }
});

test('o mesmo formato que o servidor (PageMeta.php)', () => {
    const php = readFileSync(resolve(root, 'app/Support/PageMeta.php'), 'utf8');
    assert.match(php, /\$title \? \$title \. ' - ' \. self::BRAND : self::BRAND/);
});

test('app.jsx e SeoHead usam o formatador (sem a marca à frente)', () => {
    for (const f of ['resources/js/app.jsx', 'resources/js/Components/SeoHead.jsx']) {
        const src = readFileSync(resolve(root, f), 'utf8');
        assert.match(src, /formatDocumentTitle\(title, appName\)/, f);
        assert.doesNotMatch(src, /`\$\{appName\} - \$\{title\}`/, f);
    }
});
