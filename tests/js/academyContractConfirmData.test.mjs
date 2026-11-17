// LF-1509 (parte 2) — a confirmação dos dados antes da minuta, no HTML da
// página do formando.
//
// Correr: `node tests/js/academyContractConfirmData.test.mjs`
import assert from 'node:assert';
import { loadPage, renderPage, plain } from './renderPage.mjs';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

const TraineeContract = await loadPage('Academy/Trainee/Contract.jsx');

const auth = { user: { name: 'Formando Sintético' } };
const trainee = { id: 7, status: 'in_training' };
const contract = { status: 'generated', generated_at: '2026-10-20T10:00:00Z', has_contract: true };

const field = (key, label, extra = {}) => ({ key, label, value: '', from_cc: false, missing: false, editable: true, ...extra });
const confirmation = {
    fields: [
        field('numero_cc', 'N.º do Cartão de Cidadão', { value: '00000000 0 ZZ4', from_cc: true }),
        field('morada', 'Morada', { missing: true }),
        field('iban', 'IBAN', { value: 'PT50000201231234567890154', editable: false }),
    ],
};

const html = (props) => renderPage(TraineeContract, { auth, trainee, contract, limits: {}, ...props });

test('sem confirmação pendente, a minuta descarrega-se como antes e não há formulário', () => {
    const out = plain(html({ confirmation: null }));

    assert.ok(out.includes('Descarregar a minuta (PDF)'));
    assert.ok(!out.includes('Confirme os seus dados'));
});

test('com confirmação pendente, o formulário aparece e a minuta e a entrega ficam para depois', () => {
    const out = plain(html({ confirmation }));

    assert.ok(out.includes('Confirme os seus dados antes de descarregar a minuta'));
    assert.ok(!out.includes('Descarregar a minuta (PDF)'), 'a minuta só depois de confirmar');
    assert.ok(!out.includes('Devolver o contrato assinado'), 'sem minuta não há nada para entregar');
    assert.ok(out.includes('Confirmar dados e atualizar a minuta'));
});

test('o campo lido do CC vem marcado e preenchido; o que falta vem vazio', () => {
    const raw = html({ confirmation });

    assert.ok(plain(raw).includes('Lido do Cartão de Cidadão — confirme.'));
    assert.match(raw, /id="confirm-numero_cc"[^>]*value="00000000 0 ZZ4"|value="00000000 0 ZZ4"[^>]*id="confirm-numero_cc"/);
    assert.equal((raw.match(/Lido do Cartão de Cidadão/g) || []).length, 1, 'só o campo lido do CC');
    assert.ok(plain(raw).includes('confirme-os com atenção'));
});

test('sem campos lidos do CC, não se fala do Cartão de Cidadão', () => {
    const out = plain(html({ confirmation: { fields: [field('morada', 'Morada', { missing: true })] } }));

    assert.ok(!out.includes('Lido do Cartão de Cidadão'));
    assert.ok(!out.includes('confirme-os com atenção'));
});

test('o IBAN que já existe não se muda aqui', () => {
    const raw = html({ confirmation });

    assert.match(raw, /<input[^>]*id="confirm-iban"[^>]*disabled=""|<input[^>]*disabled=""[^>]*id="confirm-iban"/);
    assert.ok(plain(raw).includes('Para alterar o IBAN, contacte a Academia.'));
});

test('o email só se mostra: liga a inscrição à conta e não se muda aqui', () => {
    const raw = html({ confirmation: { fields: [field('email', 'Email', { value: 'formando@example.test', editable: false })] } });

    assert.match(raw, /<input[^>]*id="confirm-email"[^>]*disabled=""|<input[^>]*disabled=""[^>]*id="confirm-email"/);
    assert.ok(plain(raw).includes('É o email da sua inscrição. Para o alterar, contacte a Academia.'));
    assert.ok(!plain(raw).includes('Para alterar o IBAN'), 'cada campo com o seu aviso');
});

test('em leitura (já convertido) o formulário nunca aparece', () => {
    const out = plain(html({ confirmation, readOnly: true, contract: { ...contract, status: 'validated' } }));

    assert.ok(!out.includes('Confirme os seus dados'));
});

console.log(`\n${passed} passed`);
