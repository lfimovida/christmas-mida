// LF-1556 — o Cartão de Cidadão como primeiro passo da emissão: o que a
// leitura preenche no formulário (só campos vazios, marcados «lido do CC»), a
// confirmação antes de seguir, e o botão «Extrair dados do CC» do detalhe do
// processo só quando ainda serve.
//
//   node tests/js/ccFirst.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { writeFileSync } from 'node:fs';
import { join } from 'node:path';
import React from 'react';
import { loadModule } from './renderPage.mjs';
import { bundleDir } from './bundleDir.mjs';
import { render, act } from './reactHarness.mjs';
import {
    planCitizenCardFill,
    citizenCardMarked,
    sameCitizenCardValue,
    citizenCardFileProblem,
    citizenCardDisplay,
    ofPerson,
} from '../../resources/js/lib/ccFirst.js';
import { citizenCardOcrNeedsReview } from '../../resources/js/lib/citizenCardOcr.js';

const dir = bundleDir('cc-first-');
const axiosStub = join(dir, 'axios.js');
writeFileSync(axiosStub, 'export default {post: (...args) => globalThis.ccFirstPost(...args)};');
const { default: CitizenCardFirstStep, useCitizenCardFirst, CitizenCardReviewCheckbox } = await loadModule('Components/Proposals/CitizenCardFirstStep.jsx', { aliases: { axios: axiosStub } });
globalThis.route = (name) => name;

const textOf = (node) => (node?.text !== undefined ? node.text : (node?.children ?? []).map(textOf).join(''));
const all = (node, pred) => (node?.children ?? []).flatMap((child) => [...(pred(child) ? [child] : []), ...all(child, pred)]);

const FIELDS = ['name', 'taxpayer_number', 'citizen_card', 'birth_date', 'gender'];

test('a reading fills only the empty fields and leaves typed values for the consultant to choose', () => {
    const plan = planCitizenCardFill(
        { name: '', taxpayer_number: '123 456 789', citizen_card: '11111111', birth_date: '', gender: '' },
        { name: 'Maria Sintética', taxpayer_number: '123456789', citizen_card: '00000000 0 ZZ4', birth_date: '1985-03-02', gender: 2, nif_extra: 'x' },
        FIELDS,
    );
    assert.deepEqual(plan.fill, { name: 'Maria Sintética', birth_date: '1985-03-02', gender: 2 });
    assert.deepEqual(plan.same, ['taxpayer_number'], 'spacing in a NIF is the same reading');
    assert.deepEqual(plan.conflicts, { citizen_card: { current: '11111111', read: '00000000 0 ZZ4' } });
    assert.equal('nif_extra' in plan.fill, false, 'a field the form does not have is ignored');
});

test('the «lido do CC» mark goes away once the consultant edits the field', () => {
    const suggestions = { name: 'Maria Sintética' };
    assert.equal(citizenCardMarked('name', { name: true }, { name: 'MARIA  sintética' }, suggestions), true);
    assert.equal(citizenCardMarked('name', { name: true }, { name: 'Maria Outra' }, suggestions), false);
    assert.equal(citizenCardMarked('name', {}, { name: 'Maria Sintética' }, suggestions), false);
    assert.equal(sameCitizenCardValue('birth_date', '1985-03-02T00:00:00', '1985-03-02'), true);
});

test('files: only JPG, PNG or PDF up to 16 MB; values are shown the pt-PT way', () => {
    assert.equal(citizenCardFileProblem({ type: 'image/png', size: 1000 }), null);
    assert.match(citizenCardFileProblem({ type: 'image/heic', size: 1000 }), /Formato não suportado/);
    assert.match(citizenCardFileProblem({ type: 'application/pdf', size: 17 * 1024 * 1024 }), /16 MB/);
    assert.equal(citizenCardDisplay('birth_date', '1985-03-02'), '02/03/1985');
    assert.equal(citizenCardDisplay('gender', 2, [{ id: 2, name: 'Feminino' }]), 'Feminino');
});

test('«de» + the person label is contracted (do tomador, da 2.ª pessoa segura)', () => {
    assert.equal(ofPerson('o tomador'), 'do tomador');
    assert.equal(ofPerson('o 1.º titular'), 'do 1.º titular');
    assert.equal(ofPerson('a 2.ª pessoa segura'), 'da 2.ª pessoa segura');
    assert.equal(ofPerson('Maria'), 'de Maria');
});

test('process detail: «Extrair dados do CC» only while the review map says it is useful', () => {
    assert.equal(citizenCardOcrNeedsReview({ enabled: true, holders: { 5: null }, review: { 5: false } }, 5), false);
    assert.equal(citizenCardOcrNeedsReview({ enabled: true, holders: { 5: null }, review: { 5: true } }, 5), true);
    assert.equal(citizenCardOcrNeedsReview({ enabled: true, holders: { 5: null } }, 5), true, 'no map: as before');
});

function Harness({ ccFirst, initial = {}, onState }) {
    const [data, setDataState] = React.useState({ name: '', birth_date: '', cc_read_reviewed: false, ...initial });
    const setData = (key, value) => (typeof key === 'function'
        ? setDataState(key)
        : typeof key === 'object' ? setDataState(key) : setDataState((prev) => ({ ...prev, [key]: value })));
    const cc = useCitizenCardFirst({ ccFirst, data, setData, fields: ['name', 'birth_date'], startWithForm: !!ccFirst?.stored });
    onState({ cc, data });
    return React.createElement('div', null,
        React.createElement(CitizenCardFirstStep, { cc, ccFirst, personLabel: 'o 1.º titular' }),
        cc.showForm ? React.createElement('span', { 'data-form': '' }, 'formulário') : null,
        React.createElement(CitizenCardReviewCheckbox, { cc, checked: data.cc_read_reviewed, onChange: () => {} }));
}

const ccFirst = (over = {}) => ({ enabled: true, step: 'proposal.first-holder', files: { front: null, back: null }, suggested: false, stored: false, ...over });

test('reading off: no CC step, the form shows at once', () => {
    let state;
    const root = render(React.createElement(Harness, { ccFirst: ccFirst({ enabled: false }), onState: (s) => { state = s; } }));
    assert.equal(state.cc.showForm, true);
    assert.doesNotMatch(textOf(root), /Ler o Cartão de Cidadão/);
    assert.equal(state.cc.reviewRequired, false);
});

test('reading on: the CC step comes first, the read values fill the form and ask for the review', async () => {
    let state;
    const root = render(React.createElement(Harness, { ccFirst: ccFirst(), onState: (s) => { state = s; } }));
    assert.equal(state.cc.showForm, false);
    assert.match(textOf(root), /Ler o Cartão de Cidadão/);
    assert.match(textOf(root), /Continuar sem ler o CC/);
    assert.match(textOf(root), /Cartão de Cidadão do 1\.º titular \(ou um PDF/);
    assert.doesNotMatch(textOf(root), /\bde o\b|\bde a\b/);
    assert.equal(all(root, (n) => n.props?.capture === 'environment').length, 2, 'phone camera for front and back');

    let posted = null;
    globalThis.ccFirstPost = async (name, body) => {
        posted = name;
        return { data: { suggestions: { name: 'Maria Sintética', birth_date: '1985-03-02' }, files: { front: { name: 'f.png' }, back: null } } };
    };
    // Without a file and without the statement nothing is sent.
    const readButton = () => all(root, (n) => n.type === 'button' && /Ler o Cartão/.test(textOf(n)))[0];
    await act(async () => { await readButton().props.onClick(); });
    assert.equal(posted, null);
    assert.match(textOf(root), /Carregue a frente/);

    // The hook applies a reading the way the step does after a successful post.
    act(() => state.cc.onRead({ name: 'Maria Sintética', birth_date: '1985-03-02' }));
    assert.equal(state.cc.showForm, true);
    assert.equal(state.data.name, 'Maria Sintética');
    assert.equal(state.cc.marked('name'), true);
    assert.equal(state.cc.reviewRequired, true);
    assert.match(textOf(root), /Confirmo que verifiquei os dados lidos/);
});

test('a stored step (back to an answered person) opens on the form; a reload after a reading still asks for the review', () => {
    let state;
    render(React.createElement(Harness, { ccFirst: ccFirst({ stored: true }), onState: (s) => { state = s; } }));
    assert.equal(state.cc.showForm, true);
    render(React.createElement(Harness, { ccFirst: ccFirst({ suggested: true, files: { front: { name: 'f.png' }, back: null } }), onState: (s) => { state = s; } }));
    assert.equal(state.cc.showForm, true, 'files already uploaded: the form shows');
    assert.equal(state.cc.reviewRequired, true);
});
