// LF-1104 — a página do cliente pede o documento de identificação de cada
// titular: frente e verso para o Cartão de Cidadão, um alvo único (com o
// rótulo do tipo) para passaporte / título de residência / outro.
//
// Correr: `node tests/js/documentsRequestIdentityDoc.test.mjs`.
import assert from 'node:assert';
import { loadPage, renderPage, plain } from './renderPage.mjs';
import { identityAllCc, identitySlotTargets, uploadsForTarget } from '../../resources/js/lib/identitySlot.js';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

test('CC (ou payload antigo sem tipo): frente e verso, um ficheiro cada', () => {
    for (const slot of [{}, { identity_type: 'cc', identity_label: 'Cartão de Cidadão' }]) {
        const targets = identitySlotTargets(slot);
        assert.deepStrictEqual(targets.map((t) => t.side), ['front', 'back']);
        assert.deepStrictEqual(targets.map((t) => t.label), ['Frente do CC', 'Verso do CC']);
        assert.ok(targets.every((t) => t.singleFile));
    }
});

test('passaporte: um alvo só, com o rótulo do tipo, sem lado e com vários ficheiros', () => {
    const targets = identitySlotTargets({ identity_type: 'passport', identity_label: 'Passaporte' });
    assert.deepStrictEqual(targets, [{ side: null, label: 'Passaporte', singleFile: false }]);
});

test('os ficheiros de cada alvo', () => {
    const files = [{ id: 1, cc_side: 'front' }, { id: 2, cc_side: 'back' }, { id: 3, cc_side: null }];
    assert.deepStrictEqual(uploadsForTarget(files, 'front').map((f) => f.id), [1, 3]);
    assert.deepStrictEqual(uploadsForTarget(files, 'back').map((f) => f.id), [2]);
    assert.deepStrictEqual(uploadsForTarget(files, null).map((f) => f.id), [1, 2, 3]);
});

test('identityAllCc: falso assim que um titular não tem CC', () => {
    const docs = (types) => [{ is_cc: true, slots: types.map((t) => ({ identity_type: t })) }];
    assert.strictEqual(identityAllCc(docs(['cc', 'cc'])), true);
    assert.strictEqual(identityAllCc(docs(['cc', 'passport'])), false);
    assert.strictEqual(identityAllCc([]), true);
});

const DocumentsRequest = await loadPage('Public/DocumentsRequest.jsx');
const baseProps = {
    token: 'tok',
    financingType: 'Crédito Pessoal',
    isSubmitted: false,
    isApproved: false,
    canSubmit: false,
    hasPending: false,
    firstHolder: { name: 'Ana Sousa' },
};

test('processo misto: o 1.º titular tem frente e verso, o 2.º um campo «Passaporte»', () => {
    const html = plain(renderPage(DocumentsRequest, {
        ...baseProps,
        hasSecondHolder: true,
        holderCount: 2,
        ccMissing: true,
        requiredDocuments: [{
            id: 19, order: 1, title: 'Documento de identificação', subtitle: '', is_required: true, is_per_holder: true, is_cc: true,
            slots: [
                { holder_id: 1, holder_label: '1.º Titular', holder_name: 'Ana Sousa', uploaded: [], identity_type: 'cc', identity_label: 'Cartão de Cidadão' },
                { holder_id: 2, holder_label: '2.º Titular', holder_name: 'John Smith', uploaded: [], identity_type: 'passport', identity_label: 'Passaporte' },
            ],
        }],
    }));

    assert.ok(html.includes('Frente do CC') && html.includes('Verso do CC'), 'o CC continua por lados');
    assert.ok(html.includes('Passaporte'), 'o passaporte tem o seu rótulo');
    assert.strictEqual((html.match(/Carregar frente/g) || []).length, 1, 'só um CC por lados');
    assert.ok(html.includes('documento de identificação'), 'o bloqueio fala do documento de identificação');
    assert.ok(!html.includes('Verso do Cartão de Cidadão de cada'), 'e não exige o CC a todos');
});

test('só CC: a página é a de sempre', () => {
    const html = plain(renderPage(DocumentsRequest, {
        ...baseProps,
        hasSecondHolder: false,
        ccMissing: true,
        requiredDocuments: [{
            id: 19, order: 1, title: 'Cartão de Cidadão', subtitle: '', is_required: true, is_per_holder: true, is_cc: true,
            slots: [{ holder_id: 1, holder_label: '1.º Titular', holder_name: 'Ana Sousa', uploaded: [], identity_type: 'cc', identity_label: 'Cartão de Cidadão' }],
        }],
    }));

    assert.ok(html.includes('Frente do CC') && html.includes('Verso do CC'));
    assert.ok(html.includes('Verso do Cartão de Cidadão'), 'a frase de sempre');
});

console.log(`\n${passed} testes OK`);
