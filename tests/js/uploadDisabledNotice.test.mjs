// LF-100200 — o que a equipa lê na caixa de upload de um processo apagado.
//
//   node --test "tests/js/*.test.mjs"
//
// Num processo erradicado por retirada de consentimento o ecrã dizia «Os
// documentos deste processo já foram aprovados»: nada foi aprovado, o processo
// foi apagado a pedido do titular. Era a única explicação no ecrã, e estava
// errada.

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { dirname, join, resolve } from 'node:path';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const { uploadDisabledNotice } = await import(join(root, 'resources/js/Utils/uploadDisabledNotice.js'));

test('num processo retirado diz que os dados foram apagados a pedido do titular', () => {
    const { title, detail } = uploadDisabledNotice({ rgpdWithdrawn: true, rgpdRejectionKind: 'withdrawn_post_acceptance' });

    assert.match(title, /Não é possível carregar documentos/);
    assert.match(detail, /retirou o consentimento RGPD/);
    assert.match(detail, /apagados a pedido/);
    assert.doesNotMatch(detail, /aprovad/i, 'nada foi aprovado neste processo');
});

test('e no caso normal continua a explicar a aprovação', () => {
    assert.match(uploadDisabledNotice({ docsApproved: true }).detail, /já foram aprovados/);
    assert.match(uploadDisabledNotice().detail, /já foram aprovados/);
});

test('uma recusa antes de assinar ou o prazo expirado não dizem que houve apagamento', () => {
    for (const kind of ['rejected_pre_acceptance', 'expired_timeout', null]) {
        const { detail } = uploadDisabledNotice({ rgpdWithdrawn: true, rgpdRejectionKind: kind });
        assert.match(detail, /Recusado RGPD/, `kind=${kind}`);
        assert.doesNotMatch(detail, /apagad/, `kind=${kind}: nada foi apagado`);
        assert.doesNotMatch(detail, /aprovad/i, `kind=${kind}`);
    }
});
