// LF-1100: the per-process CC field of a bank in «Bancos Mutuantes».
// Run: `node tests/js/bankCc.test.mjs`.
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { splitCcInput, normaliseCcInput } from '../../resources/js/lib/bankCc.js';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

test('splits on the same separators as the server (comma, semicolon, space, newline)', () => {
    assert.deepStrictEqual(splitCcInput('a@x.pt, b@x.pt;c@x.pt\nd@x.pt  e@x.pt'), ['a@x.pt', 'b@x.pt', 'c@x.pt', 'd@x.pt', 'e@x.pt']);
    assert.deepStrictEqual(splitCcInput(''), []);
    assert.deepStrictEqual(splitCcInput(null), []);
});

test('a blur that only reformats the list is not a change', () => {
    assert.strictEqual(normaliseCcInput('a@x.pt, b@x.pt'), normaliseCcInput('A@x.pt;b@x.pt, a@x.pt'));
    assert.notStrictEqual(normaliseCcInput('a@x.pt'), normaliseCcInput('a@x.pt, b@x.pt'));
});

test('the matrix has the CC row and saves it on its own route', () => {
    const jsx = readFileSync(join(root, 'resources/js/Pages/ProcessManagement/Detail.jsx'), 'utf8');
    assert.match(jsx, /CC \(um ou mais emails\)/);
    assert.match(jsx, /route\('process\.update-bank-manager-cc'/);
    assert.match(jsx, /usePage\(\)\.props\.processBankCc/);
    // The prop must ride the partial reload, or a CC saved elsewhere goes stale.
    assert.match(jsx, /'processBankCc',/);
});

test('the PHP split matches this one', () => {
    const php = readFileSync(join(root, 'app/Support/BankProcessCc.php'), 'utf8');
    assert.match(php, /preg_split\('\/\[\\s,;\]\+\/u'/);
});

console.log(`bankCc: ${passed} passed`);
