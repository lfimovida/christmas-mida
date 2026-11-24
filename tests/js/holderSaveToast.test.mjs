// LF-100646 (ui-review t42 @83ec03852) — guardar um titular: o que a pessoa vê
// depois de decideResponseToasts (LF-1622) juntar o toast do servidor e o da página.
//
//   node tests/js/holderSaveToast.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { decideResponseToasts } from '../../resources/js/lib/serverFlash.js';
import { globalFlashToasts } from '../../resources/js/lib/flashToast.js';
import { holderSavedToast } from '../../resources/js/lib/holderSaveToast.js';

const EMAIL_CHANGED = 'Titular atualizado. Como o email mudou, os links enviados para o endereço anterior deixaram de funcionar. Se houver pedidos em curso, reenvie-os a partir do processo.';
const WARNING = 'Titular atualizado e links anteriores desativados, mas o email com o novo link de retirada do RGPD não saiu.';

const shown = (flash) => {
    const page = { component: 'ProcessManagement/Detail', props: { flash } };
    const client = holderSavedToast('Titular', flash);
    return decideResponseToasts(globalFlashToasts(page), client ? [client] : []);
};
const allText = (toasts) => toasts.map((t) => [t.message, t.description].filter(Boolean).join(' ')).join(' | ');

test('email mudou: o texto do servidor (links antigos deixaram de funcionar) chega à pessoa', () => {
    const out = shown({ success: EMAIL_CHANGED });
    assert.equal(out.length, 1);
    assert.match(allText(out), /deixaram de funcionar/);
    assert.match(allText(out), /reenvie-os/);
    assert.ok(out[0].duration >= 10000, 'texto longo precisa de tempo para ser lido');
});

test('guardar simples: um só toast «Titular guardado», sem descrição repetida', () => {
    const out = shown({ success: 'Titular guardado.' });
    assert.equal(out.length, 1);
    assert.equal(out[0].message, 'Titular guardado');
    assert.equal(out[0].description, undefined);
});

test('aviso do servidor: sai o aviso, sem verde ao lado', () => {
    const out = shown({ warning: WARNING });
    assert.equal(out.length, 1);
    assert.equal(out[0].type, 'warning');
    assert.match(allText(out), /não saiu/);
});
