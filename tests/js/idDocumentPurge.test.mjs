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
    signedContractFootnote,
    CONTRACT_PURGE_REASONS,
    contractPurgeReasonLabel,
    contractPurgeNotice,
    purgeReasonLabel,
    wasCheckedBeforePurge,
    needsNewDelivery,
    traineePurgeNotice,
    ID_DOCUMENT_PURGE_REASONS,
    academyPurgedDeliveryBadge,
    traineePurgedDeliveryBadge,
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
        // Um motivo do backend tem de ter texto num dos dois mapas: os do BI/CC
        // (LF-100185) e os do contrato (LF-1159). Um motivo novo sem texto sai em
        // branco na página, que foi o que este teste nasceu para impedir.
        assert.ok(
            Object.prototype.hasOwnProperty.call(ID_DOCUMENT_PURGE_REASONS, reason)
                || Object.prototype.hasOwnProperty.call(CONTRACT_PURGE_REASONS, reason),
            `o motivo "${reason}" existe no PHP e não tem texto no frontend`,
        );
    }

    // E o motivo do LF-1159 pertence ao mapa do contrato, não ao do BI/CC.
    assert.ok(reasons.includes('unconverted'));
    assert.ok(Object.prototype.hasOwnProperty.call(CONTRACT_PURGE_REASONS, 'unconverted'));
});

// LF-1159 — o que os dois lados leem quando o contrato já não existe. O texto
// não pode sugerir uma entrega nova: o backend (acceptsSubmission) recusa-a, e
// sem minuta não há o que assinar.
test('o contrato eliminado explica-se e não pede ficheiros novos', () => {
    assert.ok(contractPurgeReasonLabel('unconverted').length > 0);
    assert.equal(contractPurgeReasonLabel('inventado'), '');
    assert.equal(contractPurgeReasonLabel(null), '');
    // O backend só escreve `unconverted` neste campo: nenhum motivo sem caminho
    // que o produza, para o teste não parecer cobrir o que não existe.
    assert.deepEqual(Object.keys(CONTRACT_PURGE_REASONS), ['unconverted']);

    assert.match(contractPurgeNotice('unconverted'), /minuta nova/);
    assert.doesNotMatch(contractPurgeNotice('unconverted'), /[Vv]olte a enviar/);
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
    // Validation of PR #289 (F3): with the account gone there is nobody to deliver
    // again, and a converted trainee is no longer a trainee.
    assert.equal(needsNewDelivery('submitted', 'user_deleted'), false);
    assert.equal(needsNewDelivery('submitted', 'converted'), false);
    assert.equal(needsNewDelivery('submitted', 'validated'), false);
    assert.equal(needsNewDelivery('validated', 'validated'), false);
    assert.equal(needsNewDelivery('rejected', 'rejected'), false);
    // Sem purga nenhuma não há aviso nenhum: uma entrega normal à espera de
    // decisão não pode passar a pedir "entregue outra vez" (era o que acontecia
    // se a função olhasse só para o estado).
    assert.equal(needsNewDelivery('submitted', null), false);
    assert.equal(needsNewDelivery('submitted', undefined), false);
});

// Validation of PR #289 (F2): the badge kept saying "aguarda validação" next to
// "já não pode ser validada".
test('o selo deixa de dizer "aguarda validação" quando a entrega já não pode ser decidida', () => {
    assert.match(traineePurgedDeliveryBadge('submitted', 'expired').label, /volte a entregar/);
    assert.equal(traineePurgedDeliveryBadge('submitted', null), null);
    assert.equal(traineePurgedDeliveryBadge('rejected', 'rejected'), null);

    assert.match(academyPurgedDeliveryBadge('submitted', 'expired').label, /aguarda nova entrega/);
    assert.match(academyPurgedDeliveryBadge('submitted', 'user_deleted').label, /conta eliminada/);
    assert.match(academyPurgedDeliveryBadge('submitted', 'converted').label, /já convertido/);
    assert.equal(academyPurgedDeliveryBadge('submitted', null), null);
    assert.equal(academyPurgedDeliveryBadge('validated', 'validated'), null);
    assert.equal(academyPurgedDeliveryBadge('rejected', 'rejected'), null);

    for (const badge of [traineePurgedDeliveryBadge('submitted', 'expired'), academyPurgedDeliveryBadge('submitted', 'expired')]) {
        assert.doesNotMatch(badge.label, /aguarda validação/);
    }
});

// LF-1159 — o estado que nada cobria: as DUAS marcas ao mesmo tempo (a cópia do
// BI/CC expurgada por prazo e, depois, o contrato). As duas páginas continuavam
// a pedir uma entrega nova e a dizer que o contrato assinado se mantinha — com
// o formulário já fora do ecrã e o backend a recusar a entrega.
test('com o contrato expurgado, nenhuma das páginas pede uma entrega nova', () => {
    // Sem a marca do contrato, continua a pedir (é o caso do LF-100185).
    assert.equal(needsNewDelivery('submitted', 'expired'), true);
    assert.match(traineePurgedDeliveryBadge('submitted', 'expired').label, /volte a entregar/);
    assert.match(academyPurgedDeliveryBadge('submitted', 'expired').label, /aguarda nova entrega/);

    // Com a marca do contrato, nada disso se diz — e o selo NÃO pode ser `null`:
    // devolver `null` aqui deixava a página cair no selo normal, que para
    // 'submitted' diz «aguarda validação» sobre ficheiros que já não existem.
    assert.equal(needsNewDelivery('submitted', 'expired', true), false);
    assert.match(traineePurgedDeliveryBadge('submitted', 'expired', true).label, /Contrato eliminado/);
    assert.match(academyPurgedDeliveryBadge('submitted', 'expired', true).label, /Contrato eliminado/);

    const notice = traineePurgeNotice('expired', true);
    assert.doesNotMatch(notice, /[Vv]olte a enviar/);
    assert.match(notice, /eliminada com ele/);
});

test('e a frase sobre o contrato assinado deixa de mentir quando ele também foi eliminado', () => {
    assert.match(signedContractFootnote(false), /mantém-se/);
    assert.match(signedContractFootnote(true), /eliminado pelo prazo de retenção/);
    assert.doesNotMatch(signedContractFootnote(true), /mantém-se/);
});
