// LF-252 — retirada parcial (crédito escriturado) e retirada do proprietário no
// imobiliário: o estado «retirado» mostra a data e nunca volta a oferecer o
// botão; o estado escriturado oferece a retirada parcial com o texto certo.
// Varre o código das páginas. Correr: `node tests/js/rgpdPartialWithdrawalState.test.mjs`.
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const read = (p) => readFileSync(resolve(here, '..', '..', p), 'utf8');

const block = (src, start, end) => {
    const a = src.indexOf(start);
    assert.ok(a !== -1, `falta o bloco ${start}`);
    const b = src.indexOf(end, a + start.length);
    assert.ok(b > a, `o bloco ${start} tem de vir antes de ${end}`);
    return src.slice(a, b);
};

const credit = read('resources/js/Pages/Public/RgpdConsent.jsx');
const partial = block(credit, 'state === "withdrawal_partial"', '</Modal>');
assert.ok(partial.includes('partialWithdrawnAt'), 'o estado parcial mostra a data');
assert.ok(!partial.slice(0, partial.indexOf('<Modal')).includes('setWithdrawModalOpen'), 'o estado parcial não volta a oferecer a retirada');
assert.ok(/function RgpdConsent\([^)]*partialWithdrawnAt/.test(credit), 'partialWithdrawnAt é uma prop da página');

const blocked = block(credit, 'state === "withdrawal_blocked" && (', 'state === "withdrawal_partial"');
assert.ok(blocked.includes('setWithdrawModalOpen(true)'), 'o escriturado oferece a retirada parcial');
assert.ok(blocked.includes('marketing') && blocked.includes('WhatsApp') && blocked.includes('Mida'), 'diz o que para');
assert.ok(/state === "withdrawal_blocked" \?/.test(credit), 'o diálogo explica a retirada parcial, não o apagamento');

const realEstate = read('resources/js/Pages/Public/RealEstateRgpdConsent.jsx');
const withdrawn = block(realEstate, 'state === "withdrawn"', 'state === "expired"');
assert.ok(withdrawn.includes('withdrawnAt'), 'o imobiliário retirado mostra a data');
assert.ok(!withdrawn.includes('Retirar consentimento'), 'e não volta a oferecer o botão');
assert.ok(realEstate.includes('public.real-estate-rgpd.withdraw'), 'o imobiliário assinado oferece a retirada');

console.log('  ok - retirada parcial e retirada do proprietário: estados e botões');
