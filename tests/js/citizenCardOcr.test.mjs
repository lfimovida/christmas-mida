import test from 'node:test';
import assert from 'node:assert/strict';
import { writeFileSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import React from 'react';
import { loadModule } from './renderPage.mjs';
import { bundleDir } from './bundleDir.mjs';
import { render, find, act } from './reactHarness.mjs';
import { citizenCardFirst, selectedCitizenCardFields, citizenCardResponseMatches } from '../../resources/js/lib/citizenCardOcr.js';

const dir = bundleDir('cc-ocr-');
const axiosStub = join(dir, 'axios.js');
writeFileSync(axiosStub, 'export default {post: (...args) => globalThis.ccOcrPost(...args)};');
const options = { aliases: { axios: axiosStub }, stubModal: true, inertiaStub: 'export const router={reload:()=>{}}; export const usePage=()=>({props:{auth:{user:{id:globalThis.ccOcrActorId??1}}}});' };
const { default: Suggestions, useCitizenCardOcr } = await loadModule('Components/ProcessManagement/CitizenCardSuggestions.jsx', options);
const { IdentitySlots } = await loadModule('Components/ProcessManagement/ClientSubmittedDocsCard.jsx', { ...options, stubModal: true });
globalThis.route = (name) => name;
const result = (documentId = 9) => ({ proposal_id: 1, holder_id: 2, document_id: documentId, revision: 'r1', document_revision: 'd1', current: { name: 'Nome sintético atual', birth_date: null }, suggestions: { name: { value: 'Nome sintético sugerido', status: 'readable', confidence: 0.9 }, birth_date: { value: null, status: 'missing', confidence: null } } });
const all = (node, type) => (node.children ?? []).flatMap((child) => [...(child.type === type ? [child] : []), ...all(child, type)]);

test('renamed CC rows sort first and preserve remaining documents and holder associations', () => {
    const rows = [
        { id: 1, title: 'Cartão de Cidadão', holder: 2 },
        { id: 2, title: 'Outro documento', holder: 3 },
        { id: 3, title: 'Identificação renomeada', is_cc_slot: true, holder: 2 },
        { id: 4, title: 'Identificação renomeada', is_cc_slot: true, holder: 3 },
        { id: 5, title: 'Último', holder: 2 },
    ];
    assert.deepEqual([...rows].sort(citizenCardFirst).map((row) => [row.id, row.holder]), [[3, 2], [4, 3], [1, 2], [2, 3], [5, 2]]);
});

test('only explicitly selected authorized fields can be sent', () => {
    assert.deepEqual(selectedCitizenCardFields({ name: 'Sintético', birth_date: '2000-01-01', nif: 'ignore' }, {}), {});
    assert.deepEqual(selectedCitizenCardFields({ name: 'Sintético', birth_date: '2000-01-01', nif: 'ignore' }, { name: true, nif: true }), { name: 'Sintético' });
    assert.equal(citizenCardResponseMatches(result(), 1, 2, 9), true);
    assert.equal(citizenCardResponseMatches(result(), 1, 3, 9), false);
});

test('switching the account or holder discards an in-flight response', async () => {
    for (const switchAccount of [true, false]) {
        globalThis.ccOcrActorId = 1;
        let holderId = 2;
        let hook, rerender, complete, pending;
        globalThis.ccOcrPost = () => new Promise((resolve) => { complete = resolve; });
        function Runner() {
            const [, setVersion] = React.useState(0);
            hook = useCitizenCardOcr(1, holderId);
            rerender = () => setVersion((value) => value + 1);
            return null;
        }
        render(React.createElement(Runner));
        act(() => { pending = hook.extract(9, hook.begin()); });
        act(() => {
            if (switchAccount) globalThis.ccOcrActorId = 3;
            else holderId = 3;
            rerender();
        });
        await act(async () => { complete({ data: result() }); await pending; });
        assert.equal(hook.state, null);
    }
    globalThis.ccOcrActorId = 1;
});

test('CC upload extraction checkbox defaults to checked and can be switched off', () => {
    const root = render(React.createElement(IdentitySlots, { proposalId: 1, holderId: 2, identityType: 'cc', canUpload: true, canExtractCitizenCard: true }));
    assert.equal(find(root, 'input').props.checked, true);
    act(() => find(root, 'input').props.onChange({ target: { checked: false } }));
    assert.equal(find(root, 'input').props.checked, false);
});

test('non-CC identification has no extraction checkbox', () => {
    const root = render(React.createElement(IdentitySlots, { proposalId: 1, holderId: 2, identityType: 'passport', canUpload: true }));
    assert.equal(all(root, 'input').some((input) => input.props.type === 'checkbox'), false);
});

test('ordinary upload succeeds with extraction off; extraction failure keeps the upload', async () => {
    for (const checked of [false, true]) {
        const calls = [];
        globalThis.ccOcrPost = async (name) => {
            calls.push(name);
            if (name === 'process.cc-ocr.extract') throw new Error('synthetic provider failure');
            return { data: { document: { id: 9 } } };
        };
        const root = render(React.createElement(IdentitySlots, { proposalId: 1, holderId: 2, identityType: 'cc', canUpload: true, canExtractCitizenCard: true }));
        act(() => find(root, 'input').props.onChange({ target: { checked } }));
        const file = new Blob(['synthetic fixture'], { type: 'application/pdf' });
        await act(async () => {
            all(root, 'input').find((input) => input.props.type === 'file').props.onChange({ target: { files: [file], value: '' } });
            await new Promise((resolve) => setImmediate(resolve));
        });
        assert.deepEqual(calls, checked ? ['proposals.cc-documents.upload', 'process.cc-ocr.extract'] : ['proposals.cc-documents.upload']);
        assert.ok(all(root, 'button').every((button) => !button.props.disabled));
        if (checked) assert.ok(find(root, 'section'));
    }
});

test('suggestions never preselect replacement and save only corrected chosen fields', () => {
    let confirmed;
    const root = render(React.createElement(Suggestions, { state: { result: result() }, onConfirm: (fields) => { confirmed = fields; } }));
    assert.ok(all(root, 'input').filter((input) => input.props.type === 'checkbox').every((input) => !input.props.checked));
    assert.equal(find(root, 'button').props.disabled, true);
    assert.equal(confirmed, undefined);
    act(() => all(root, 'input').find((input) => input.props.type === 'checkbox').props.onChange({ target: { checked: true } }));
    act(() => all(root, 'input').find((input) => input.props.type === 'text').props.onChange({ target: { value: 'Nome sintético corrigido' } }));
    act(() => find(root, 'button').props.onClick());
    assert.deepEqual(confirmed, { name: 'Nome sintético corrigido' });
});

function mountHook() {
    let hook;
    function Runner() { hook = useCitizenCardOcr(1, 2); return null; }
    render(React.createElement(Runner));
    return () => hook;
}

test('successful extraction is a suggestion and does not make a confirm request', async () => {
    const calls = [];
    globalThis.ccOcrPost = async (...args) => { calls.push(args); return { data: result() }; };
    const hook = mountHook();
    let token;
    act(() => { token = hook().begin(); });
    await act(async () => { await hook().extract(9, token); });
    assert.equal(hook().state.result.document_id, 9);
    assert.deepEqual(calls.map((call) => call[0]), ['process.cc-ocr.extract']);
    await act(async () => { await hook().confirm({ name: 'Nome sintético escolhido' }); });
    assert.equal(calls[1][0], 'process.cc-ocr.confirm');
    assert.equal(calls[1][1].confirmed, true);
    assert.equal(calls[1][1].document_revision, 'd1');
});

test('a concurrent upload invalidates the previous extraction response', async () => {
    let finish;
    globalThis.ccOcrPost = () => new Promise((resolve) => { finish = resolve; });
    const hook = mountHook();
    let first, pending;
    act(() => { first = hook().begin(); pending = hook().extract(9, first); });
    act(() => { hook().begin(); });
    await act(async () => { finish({ data: result() }); await pending; });
    assert.equal(hook().state, null);
});

test('failure or a wrong document returns a generic manual fallback without extracted content', async () => {
    const hook = mountHook();
    for (const response of [() => Promise.reject(new Error('SENSITIVE_SYNTHETIC')), async () => ({ data: result(99) })]) {
        globalThis.ccOcrPost = response;
        let token;
        act(() => { token = hook().begin(); });
        await act(async () => { await hook().extract(9, token); });
        assert.match(hook().state.error, /manualmente/);
        assert.equal(hook().state.result, undefined);
        assert.doesNotMatch(JSON.stringify(hook().state), /SENSITIVE_SYNTHETIC/);
    }
});

test('both upload paths condition extraction on checkbox and retain ordinary upload', () => {
    const source = readFileSync(new URL('../../resources/js/Components/ProcessManagement/ClientSubmittedDocsCard.jsx', import.meta.url), 'utf8');
    assert.match(source, /const shouldExtract = isTwoSided && extractData/);
    assert.match(source, /const shouldExtract = !!side && identityTwoSided && extractData/);
    assert.equal((source.match(/if \(shouldExtract\) void ocr.extract/g) || []).length, 2);
});

// #691 F3 — the controls follow the EFFECTIVE capability from the backend.
test('access helper: flag off or no permission hides, refused consent shows the reason, unknown holder fails closed', async () => {
    const { citizenCardOcrAccess, citizenCardRefusalMessage } = await import('../../resources/js/lib/citizenCardOcr.js');
    const ocr = { enabled: true, holders: { 2: null, 3: 'Este titular ainda não assinou o consentimento RGPD.' } };
    assert.deepEqual(citizenCardOcrAccess(ocr, 2, true), { visible: true, allowed: true, reason: null });
    assert.deepEqual(citizenCardOcrAccess(ocr, '3', true), { visible: true, allowed: false, reason: 'Este titular ainda não assinou o consentimento RGPD.' });
    assert.equal(citizenCardOcrAccess(ocr, 2, false).visible, false);
    assert.equal(citizenCardOcrAccess({ ...ocr, enabled: false }, 2, true).visible, false);
    assert.equal(citizenCardOcrAccess(null, 2, true).allowed, false);
    const unknown = citizenCardOcrAccess(ocr, 99, true);
    assert.equal(unknown.allowed, false);
    assert.match(unknown.reason, /não está disponível/);
    assert.equal(citizenCardRefusalMessage({ response: { data: { reason: 'rgpd_consent', message: 'Motivo sintético' } } }), 'Motivo sintético');
    assert.equal(citizenCardRefusalMessage({ response: { data: { message: 'Outro' } } }), null);
});

test('a titular whose consent refuses the OCR sees the reason instead of the extraction checkbox', () => {
    const reason = 'Este titular ainda não assinou o consentimento RGPD: a leitura automática do CC só fica disponível depois da assinatura.';
    const root = render(React.createElement(IdentitySlots, { proposalId: 1, holderId: 2, identityType: 'cc', canUpload: true, canExtractCitizenCard: false, citizenCardOcrReason: reason }));
    assert.equal(all(root, 'input').some((input) => input.props.type === 'checkbox'), false);
    const textOf = (node) => (node.text !== undefined ? node.text : (node.children ?? []).map(textOf).join(''));
    assert.ok(textOf(root).includes(reason));
});

test('a consent refusal from the server is shown as is, not as the generic failure', async () => {
    const hook = mountHook();
    globalThis.ccOcrPost = () => Promise.reject({ response: { status: 409, data: { reason: 'rgpd_consent', message: 'Este titular retirou o consentimento RGPD.' } } });
    let token;
    act(() => { token = hook().begin(); });
    await act(async () => { await hook().extract(9, token); });
    assert.equal(hook().state.error, 'Este titular retirou o consentimento RGPD.');
});

test('the confirmation summary states each chosen field, its current and its new value', () => {
    const root = render(React.createElement(Suggestions, { state: { result: result() }, onConfirm: () => {} }));
    const textOf = (node) => (node.text !== undefined ? node.text : (node.children ?? []).map(textOf).join(''));
    assert.match(textOf(root), /Nenhum campo escolhido: nada será alterado\./);
    act(() => all(root, 'input').find((input) => input.props.type === 'checkbox').props.onChange({ target: { checked: true } }));
    const text = textOf(root);
    assert.match(text, /Ao confirmar, a ficha do titular fica assim:/);
    assert.match(text, /Nome completo: «Nome sintético atual» passa a «Nome sintético sugerido»/);
    assert.doesNotMatch(text, /Data de nascimento: «/);
});
