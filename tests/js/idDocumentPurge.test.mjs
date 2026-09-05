// LF-100185 — o que os dois lados leem quando a cópia do BI/CC já não existe.
//
//   node --test "tests/js/*.test.mjs"
//
// Porquê um teste: o texto do formando dizia sempre "Fica registado que foi
// conferida" — verdade quando a Academia validou ou rejeitou, MENTIRA quando o
// que apagou o ficheiro foi a janela de retenção a fechar sem decisão nenhuma.
// Nesse caso ninguém conferiu nada e, pior, a entrega deixou de poder ser
// validada (awaitsDecision exige o documento): sem um aviso, o formando fica à
// espera de uma validação que nunca chega e a Academia sem botões e sem
// explicação. Estas funções são a fonte única desse texto.

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join, resolve } from 'node:path';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');

const {
    purgeReasonLabel,
    wasCheckedBeforePurge,
    needsNewDelivery,
    traineePurgeNotice,
    ID_DOCUMENT_PURGE_REASONS,
} = await import(join(root, 'resources/js/Utils/idDocumentPurge.js'));

test('cada motivo do backend tem texto — nenhum sai em branco', () => {
    // Os motivos são as constantes PURGE_* de AcademyConsultantContract.
    for (const reason of ['validated', 'rejected', 'converted', 'expired', 'user_deleted']) {
        assert.ok(purgeReasonLabel(reason).length > 0, `sem texto para ${reason}`);
    }
    assert.equal(purgeReasonLabel('inventado'), '');
    assert.equal(purgeReasonLabel(null), '');
});

test('as constantes PHP e as chaves do frontend não podem divergir', () => {
    const php = readFileSync(join(root, 'app/Models/AcademyConsultantContract.php'), 'utf8');
    const reasons = [...php.matchAll(/const PURGE_[A-Z_]+ = '([a-z_]+)';/g)].map((m) => m[1]);

    assert.ok(reasons.length >= 5, 'não foram encontradas as constantes PURGE_* no modelo');
    for (const reason of reasons) {
        assert.ok(
            Object.prototype.hasOwnProperty.call(ID_DOCUMENT_PURGE_REASONS, reason),
            `o motivo "${reason}" existe no PHP e não tem texto no frontend`,
        );
    }
});

test('só uma decisão humana é que "foi conferida"', () => {
    assert.equal(wasCheckedBeforePurge('validated'), true);
    assert.equal(wasCheckedBeforePurge('rejected'), true);
    assert.equal(wasCheckedBeforePurge('converted'), true);
    assert.equal(wasCheckedBeforePurge('expired'), false);
    assert.equal(wasCheckedBeforePurge('user_deleted'), false);

    assert.match(traineePurgeNotice('validated'), /Fica registado que foi conferida/);
    assert.doesNotMatch(traineePurgeNotice('expired'), /Fica registado que foi conferida/);
    assert.match(traineePurgeNotice('expired'), /Volte a enviar o contrato assinado/);
});

test('a entrega expirada sem decisão pede entrega nova; a decidida não pede nada', () => {
    assert.equal(needsNewDelivery('submitted', 'expired'), true);
    assert.equal(needsNewDelivery('submitted', 'user_deleted'), true);
    assert.equal(needsNewDelivery('submitted', 'validated'), false);
    assert.equal(needsNewDelivery('validated', 'validated'), false);
    assert.equal(needsNewDelivery('rejected', 'rejected'), false);
    // Sem purga nenhuma não há aviso nenhum: uma entrega normal à espera de
    // decisão não pode passar a pedir "entregue outra vez" (era o que acontecia
    // se a função olhasse só para o estado).
    assert.equal(needsNewDelivery('submitted', null), false);
    assert.equal(needsNewDelivery('submitted', undefined), false);
});
