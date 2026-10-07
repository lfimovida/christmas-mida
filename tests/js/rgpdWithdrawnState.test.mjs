// LF-100193 — o co-titular apagado pela retirada do outro vê o estado
// «retirado» (com a data), nunca o cartão em branco nem o botão «Retirar».
// Varre o código da página. Correr: `node tests/js/rgpdWithdrawnState.test.mjs`.
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const src = readFileSync(resolve(here, '..', '..', 'resources/js/Pages/Public/RgpdConsent.jsx'), 'utf8');

const start = src.indexOf('state === "withdrawn"');
assert.ok(start !== -1, 'falta o bloco do estado "withdrawn"');
const end = src.indexOf('state === "expired"', start);
assert.ok(end > start, 'o bloco "withdrawn" tem de vir antes do "expired"');
const block = src.slice(start, end);

assert.ok(block.includes('withdrawnAt'), 'o bloco tem de mostrar withdrawnAt');
assert.ok(!block.includes('Retirar'), 'o bloco não pode oferecer «Retirar»');
assert.ok(!block.includes('setWithdrawModalOpen'), 'o bloco não pode abrir o diálogo de retirada');
assert.ok(/function RgpdConsent\([^)]*withdrawnAt/.test(src), 'withdrawnAt tem de ser uma prop da página');

console.log('  ok - estado «retirado» presente, com data e sem botão');
