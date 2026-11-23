// LF-100735 — o aviso de erro do recibo de comissão (carregar e apagar) mostra
// a razão que o servidor deu, nunca o texto cru do axios («Request failed with
// status code 500»). Encontrado pelo t42 na validação do PR #991.
//
// Correr: `node --test tests/js/receiptErrorToast.test.mjs`.
import assert from 'node:assert';
import { test } from 'node:test';
import { readFileSync } from 'node:fs';
import { serverErrorMessage } from '../../resources/js/lib/serverErrorMessage.js';

const axiosError = (status, data) => Object.assign(new Error(`Request failed with status code ${status}`), {
    isAxiosError: true,
    response: { status, data },
});

test('a refusal with a server message shows that message', () => {
    const err = axiosError(500, { success: false, message: 'Erro ao eliminar recibo: Não foi possível apagar o ficheiro. Tente novamente.' });
    assert.strictEqual(serverErrorMessage(err, 'Erro ao eliminar recibo.'), 'Erro ao eliminar recibo: Não foi possível apagar o ficheiro. Tente novamente.');
});

test('a validation error shows the first field message', () => {
    const err = axiosError(422, { message: '', errors: { receipt: ['O ficheiro tem de ser PDF ou imagem.'] } });
    assert.strictEqual(serverErrorMessage(err, 'Erro ao carregar o recibo.'), 'O ficheiro tem de ser PDF ou imagem.');
});

test('an HTTP error without a server message falls back to the pt-PT text, never axios English', () => {
    const msg = serverErrorMessage(axiosError(500, '<html>…</html>'), 'Erro ao eliminar recibo.');
    assert.strictEqual(msg, 'Erro ao eliminar recibo.');
});

test('a network error (no response) falls back too', () => {
    const err = Object.assign(new Error('Network Error'), { isAxiosError: true });
    assert.strictEqual(serverErrorMessage(err, 'Erro ao carregar o recibo.'), 'Erro ao carregar o recibo.');
});

test('an Error thrown by our own code keeps its message', () => {
    assert.strictEqual(serverErrorMessage(new Error('Recibo recusado pelo servidor.'), 'x'), 'Recibo recusado pelo servidor.');
});

test('both receipt components route every error toast through the helper', () => {
    for (const file of ['resources/js/Components/Comissoes/viewMoreCommission.jsx', 'resources/js/Components/Comissoes/ReceiptUploader.jsx']) {
        const src = readFileSync(new URL(`../../${file}`, import.meta.url), 'utf8');
        assert.match(src, /serverErrorMessage\(error, 'Erro ao eliminar recibo\.'\)/, `${file}: apagar`);
        assert.match(src, /serverErrorMessage\(error, 'Erro ao carregar o recibo\.'\)/, `${file}: carregar`);
        assert.doesNotMatch(src, /message:\s*error\.message\s*\|\|/, `${file}: ainda há um aviso com error.message cru`);
    }
});

test('the financial commission list routes its paid/unpaid error toasts through the helper too', () => {
    const src = readFileSync(new URL('../../resources/js/Components/Comissoes/FinancialCommissionList.jsx', import.meta.url), 'utf8');
    assert.match(src, /serverErrorMessage\(error, 'Erro ao marcar comissões como pagas\.'\)/);
    assert.match(src, /serverErrorMessage\(error, 'Erro ao marcar a comissão como paga\.'\)/);
    assert.match(src, /serverErrorMessage\(error, 'Erro ao reverter a comissão\.'\)/);
    assert.doesNotMatch(src, /error\.message/, 'ainda há um error.message cru');
});
