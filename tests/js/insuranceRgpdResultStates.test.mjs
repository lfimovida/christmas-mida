// LF-101107 — the insurance RGPD page once answered (Ricardo, 23/11/2026):
//   - WITHDRAWN: its own heading «Consentimento retirado» and a neutral grey box
//     «Retirou o consentimento a <date>.» (no red: a withdrawal is not a refusal).
//     The REFUSED state keeps «Resposta registada» and its red box.
//   - ACCEPTED on a CANCELLED proposal: heading «Proposta cancelada» (no «Obrigado»),
//     the cancellation notice first, then the consent record as a plain neutral line
//     (no green box). Accepted on a live proposal is unchanged («Obrigado», green box).
//   - Review fixes (23/11/2026): with refusalErases the notice is just «A proposta de seguro
//     foi cancelada.» and «Se não quiser que guardemos…, pode retirar o consentimento aqui:» sits
//     right above the form; with the erasure pending the result ends with «Se tiver dúvidas…»;
//     on a cancelled proposal the CC-contested notice no longer says the document will be asked
//     again; the withdrawal dialog promises erasure only when refusalErases.
//   - In every one of these states the result (#insurance-rgpd-result: role=status,
//     tabIndex -1, described by the contact result) is still there for the focus.
//
// The page renders in the react-reconciler harness, with Inertia, the button, the
// contact toggles and the dialog replaced by plain stand-ins.
//
//   node --test tests/js/insuranceRgpdResultStates.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { build } from 'esbuild';
import { realpathSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { bundleDir } from './bundleDir.mjs';
import { act, render } from './reactHarness.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const jsRoot = join(root, 'resources/js');

const INERTIA_STUB = `
import React from 'react';
export function useForm(initial) {
    const [data, setAll] = React.useState(initial);
    return {
        data,
        setData: (field, value) => setAll((d) => ({ ...d, [field]: value })),
        post: () => {},
        processing: false,
        errors: {},
        setError: () => {},
        clearErrors: () => {},
    };
}
export const router = { post: () => {} };
`;
const BUTTON_STUB = `
import React from 'react';
export const Button = (props) => React.createElement('button', props);
`;
const TOGGLE_STUB = `
import React from 'react';
export default function YesNoToggle(props) { return React.createElement('toggle', props); }
`;
const WARNING_STUB = `
import React from 'react';
export default function RefuseAllWarning(props) { return React.createElement('warning', props); }
`;
const SEO_STUB = `export default function SeoHead() { return null; }`;
// Records each question and answers «Voltar» (null): nothing is posted.
const ASK_STUB = `export function useAskDialog() { return [async (q) => { (globalThis.__asked ??= []).push(q); return null; }, null]; }`;

async function loadPage() {
    const dir = realpathSync(bundleDir('rgpd-result-'));
    const stub = (name, body) => {
        const file = join(dir, name);
        writeFileSync(file, body);
        return file;
    };
    const out = join(dir, 'bundle.mjs');
    await build({
        entryPoints: [join(jsRoot, 'Pages/Public/InsuranceRgpdConsent.jsx')],
        outfile: out,
        bundle: true,
        format: 'esm',
        platform: 'node',
        jsx: 'automatic',
        logLevel: 'silent',
        define: { 'import.meta.env': '{}' },
        external: ['react', 'react/jsx-runtime'],
        alias: {
            '@': jsRoot,
            '@inertiajs/react': stub('inertia-stub.js', INERTIA_STUB),
            '@/Components/ui/button': stub('button-stub.js', BUTTON_STUB),
            '@/Components/ContactConsent/YesNoToggle': stub('toggle-stub.js', TOGGLE_STUB),
            '@/Components/ContactConsent/RefuseAllWarning': stub('warning-stub.js', WARNING_STUB),
            '@/Components/SeoHead': stub('seo-stub.js', SEO_STUB),
            '@/Components/AskDialog': stub('ask-stub.js', ASK_STUB),
        },
        loader: { '.jsx': 'jsx', '.js': 'jsx' },
    });
    return import(pathToFileURL(out).href);
}

const { default: InsuranceRgpdConsent } = await loadPage();
globalThis.document = { querySelector: () => null, getElementById: () => null };
globalThis.route = (name) => name;

// Pre-order walk: the order of the result is the reading order of the page.
function findAll(node, pred, acc = []) {
    for (const child of node.children ?? []) {
        if (child.type && pred(child)) acc.push(child);
        findAll(child, pred, acc);
    }
    return acc;
}
const textOf = (node) => (node.text ?? '') + (node.children ?? []).map(textOf).join('');
const squash = (s) => s.replace(/\s+/g, ' ').trim();
const all = (tree) => findAll(tree, () => true);
const byId = (tree, id) => findAll(tree, (n) => n.props?.id === id)[0] ?? null;
const byTestId = (tree, id) => findAll(tree, (n) => n.props?.['data-testid'] === id)[0] ?? null;
const h1s = (tree) => findAll(tree, (n) => n.type === 'h1').map((n) => squash(textOf(n)));
const paragraph = (tree, text) => findAll(tree, (n) => n.type === 'p' && squash(textOf(n)) === text)[0] ?? null;
// The consent part of the page: the contact section below it keeps its own (green) saved box.
const contactSection = (tree) => byTestId(tree, 'rgpd-contact-section');
const classes = (tree) => {
    const outside = new Set(contactSection(tree) ? all(contactSection(tree)) : []);
    return all(tree).filter((n) => !outside.has(n)).map((n) => n.props?.className ?? '').join(' ');
};
const position = (tree, node) => all(tree).indexOf(node);
// The element right after `node` among its parent's children (text nodes skipped).
const nextElement = (tree, node) => {
    const parent = [tree, ...all(tree)].find((n) => (n.children ?? []).includes(node));
    const siblings = (parent?.children ?? []).filter((n) => n.type);
    return siblings[siblings.indexOf(node) + 1] ?? null;
};

const contact = {
    answers: { email: true, whatsapp: false },
    questions: { email: 'Email?', whatsapp: 'WhatsApp?' },
    email: 'a***@x.pt',
    phone: '9******12',
    savedAt: '23/11/2026 10:00',
    proposalCancelled: false,
    proposalState: { cancellable: true, cancelled: false, policy_active: false },
    clientAnsweredAt: null,
};
const props = (extra = {}) => ({ state: 'pending', token: 'tok', clientName: 'Ana Silva', data: null, ...extra });
const AT = '2026-11-23T10:00:00+00:00'; // 23/11/2026, 10:00 in Lisbon

// The focus target the LF-1923 / LF-101105 effect looks up by id, with its contract.
function assertResult(tree, why) {
    const result = byId(tree, 'insurance-rgpd-result');
    assert.ok(result, `${why}: #insurance-rgpd-result exists`);
    assert.equal(result.props.role, 'status', why);
    assert.equal(result.props.tabIndex, -1, why);
    assert.equal(result.props['aria-describedby'], 'rgpd-contact-saved', `${why}: the contact result is read with it`);
    assert.equal(findAll(tree, (n) => n.props?.id === 'insurance-rgpd-result').length, 1, `${why}: one result`);
    return result;
}

// ---- withdrawn vs refused ----

test('withdrawn: «Consentimento retirado» and a neutral box «Retirou o consentimento a <date>.», no red', () => {
    const tree = render(React.createElement(InsuranceRgpdConsent, props({ state: 'withdrawn', rejectedAt: AT, contact })));
    assert.deepEqual(h1s(tree), ['Consentimento retirado']);
    assert.ok(!textOf(tree).includes('Resposta registada'), 'not the refusal\'s heading');
    const box = paragraph(tree, 'Retirou o consentimento a 23/11/2026, 10:00.');
    assert.ok(box, `the box says when, without parentheses:\n${findAll(tree, (n) => n.type === 'p').map((p) => squash(textOf(p))).join('\n')}`);
    assert.match(box.props.className, /\bbg-neutral-100\b/);
    assert.doesNotMatch(classes(tree), /\b(bg|text|border)-red-\d+/, 'no red anywhere on a withdrawal');
    const result = assertResult(tree, 'withdrawn');
    assert.ok(findAll(result, (n) => n.type === 'h1').length === 1 && findAll(result, (n) => n === box).length === 1, 'the heading and the box are what the focused result reads');
    tree.unmount();
});

test('withdrawn without a date: «Retirou o consentimento.»', () => {
    const tree = render(React.createElement(InsuranceRgpdConsent, props({ state: 'withdrawn', rejectedAt: null, contact })));
    const box = paragraph(tree, 'Retirou o consentimento.');
    assert.ok(box, 'said without a date');
    assert.match(box.props.className, /\bbg-neutral-100\b/);
    tree.unmount();
});

test('refused: unchanged — «Resposta registada» and the red box with the date in parentheses', () => {
    const tree = render(React.createElement(InsuranceRgpdConsent, props({ state: 'rejected', rejectedAt: AT, contact })));
    assert.deepEqual(h1s(tree), ['Resposta registada']);
    const box = paragraph(tree, 'Não aceitou o tratamento dos seus dados (23/11/2026, 10:00).');
    assert.ok(box, 'the refusal box, as before');
    assert.match(box.props.className, /\bbg-red-100\b/);
    assert.match(box.props.className, /\btext-red-900\b/);
    assertResult(tree, 'rejected');
    tree.unmount();
});

// ---- accepted on a cancelled proposal vs a live one ----

const CANCELLED_ERASES = 'A proposta de seguro foi cancelada.';
const KEEP_NOT = 'Se não quiser que guardemos os seus dados, pode retirar o consentimento aqui:';
const CHANGE_MIND = 'Se mudar de ideias, pode retirar o consentimento aqui:';
const CONTESTED = 'Registámos que não autorizou a leitura do seu Cartão de Cidadão.';
const DOUBTS = 'Se tiver dúvidas, peça esclarecimentos à sua consultora ou ao seu consultor.';
const CANCELLED_PLAIN = 'A sua proposta de seguro foi cancelada.';
const RECORDED = 'Consentimento registado a 23/11/2026, 10:00.';

for (const [label, refusalErases, notice] of [['refusalErases', true, CANCELLED_ERASES], ['plain', false, CANCELLED_PLAIN]]) {
    test(`accepted, cancelled proposal (${label}): «Proposta cancelada», the notice, then the consent record as a neutral line`, () => {
        const tree = render(React.createElement(InsuranceRgpdConsent, props({
            state: 'accepted', signedAt: AT, proposalCancelled: true, refusalErases, ccReadContested: 'deleted', contact,
        })));
        assert.deepEqual(h1s(tree), ['Proposta cancelada']);
        assert.ok(!textOf(tree).includes('Obrigado'), 'no «Obrigado» on a cancelled proposal');
        const cancelled = byTestId(tree, 'insurance-rgpd-proposal-cancelled');
        assert.equal(squash(textOf(cancelled)), notice);
        const recorded = paragraph(tree, RECORDED);
        assert.ok(recorded, 'the consent record is still said');
        assert.ok(position(tree, cancelled) < position(tree, recorded), 'the cancellation notice comes before the consent record');
        assert.doesNotMatch(recorded.props.className, /\bbg-/, 'a plain line, not a box');
        assert.match(recorded.props.className, /\btext-neutral-\d+\b/);
        assert.doesNotMatch(classes(tree), /\bemerald-\d+/, 'no green on a cancelled proposal');
        // What stays after them, in the same order as before.
        const contested = byTestId(tree, 'insurance-rgpd-cc-read-contested');
        const form = byTestId(tree, 'insurance-rgpd-withdraw');
        assert.ok(form, 'withdrawing stays possible');
        assert.ok(position(tree, recorded) < position(tree, contested) && position(tree, contested) < position(tree, form), 'contested notice, then the withdrawal form');
        // The «… aqui:» line of the variant sits right above the form; the other one is not shown.
        const [here, other] = refusalErases ? [KEEP_NOT, CHANGE_MIND] : [CHANGE_MIND, KEEP_NOT];
        const hereLine = paragraph(tree, here);
        assert.ok(hereLine && position(tree, contested) < position(tree, hereLine), `«${here}» shown, after the contested notice`);
        assert.equal(nextElement(tree, hereLine), form, '«aqui:» is immediately followed by the form');
        assert.ok(!textOf(tree).includes(other), '«retirar» said once');
        // A cancelled proposal: no «vai pedir-lhe de novo o documento».
        assert.equal(squash(textOf(contested)), `${CONTESTED} A cópia foi apagada.`);
        // A screen reader focused on the result hears both: cancelled, and the consent on record.
        const result = assertResult(tree, `accepted + cancelled (${label})`);
        assert.ok(findAll(result, (n) => n === cancelled || n === recorded).length === 2, 'the result holds the notice and the consent record');
        assert.equal(squash(textOf(result)), `${notice}${RECORDED}`, 'and nothing else');
        tree.unmount();
    });
}

// Another person refused or withdrew: the erasure is pending (refusalErases is then false).
// Nothing left to withdraw: the page says the data will be erased and offers no withdrawal.
const ERASURE_PENDING = 'A proposta de seguro foi cancelada e os seus dados vão ser apagados.';

test('accepted, cancelled proposal with the erasure pending: says the data will be erased; no «Se mudar de ideias», no withdrawal form', () => {
    const tree = render(React.createElement(InsuranceRgpdConsent, props({
        state: 'accepted', signedAt: AT, proposalCancelled: true, refusalErases: false, erasurePending: true, ccReadContested: 'deleted', contact,
    })));
    assert.deepEqual(h1s(tree), ['Proposta cancelada']);
    assert.ok(!textOf(tree).includes('Obrigado'));
    const cancelled = byTestId(tree, 'insurance-rgpd-proposal-cancelled');
    assert.equal(squash(textOf(cancelled)), ERASURE_PENDING);
    const recorded = paragraph(tree, RECORDED);
    assert.ok(recorded && position(tree, cancelled) < position(tree, recorded), 'the notice, then the consent record');
    assert.doesNotMatch(recorded.props.className, /\bbg-/);
    assert.doesNotMatch(classes(tree), /\bemerald-\d+/);
    assert.ok(!textOf(tree).includes('Se mudar de ideias'), 'no «Se mudar de ideias…»');
    assert.equal(byTestId(tree, 'insurance-rgpd-withdraw'), null, 'no withdrawal form');
    assert.equal(byId(tree, 'withdraw_nif'), null, 'no NIF field');
    assert.equal(findAll(tree, (n) => n.type === 'button' && textOf(n) === 'Retirar o consentimento').length, 0, 'no «Retirar o consentimento»');
    const contested = byTestId(tree, 'insurance-rgpd-cc-read-contested');
    assert.ok(contested && position(tree, recorded) < position(tree, contested), 'the CC-contested notice stays, after the record');
    assert.equal(squash(textOf(contested)), `${CONTESTED} A cópia foi apagada.`);
    // A next step, inside the result, as the refused and withdrawn states say it.
    const result = assertResult(tree, 'accepted + cancelled (erasure pending)');
    const doubts = paragraph(tree, DOUBTS);
    assert.ok(doubts && findAll(result, (n) => n === doubts).length === 1 && position(tree, recorded) < position(tree, doubts), '«Se tiver dúvidas…» after the record, in the result');
    assert.equal(squash(textOf(result)), `${ERASURE_PENDING}${RECORDED}${DOUBTS}`);
    tree.unmount();
});

test('accepted, live proposal: unchanged — «Obrigado, Ana» and the green box as the result', () => {
    const tree = render(React.createElement(InsuranceRgpdConsent, props({ state: 'accepted', signedAt: AT, contact })));
    assert.deepEqual(h1s(tree), ['Obrigado, Ana']);
    const result = assertResult(tree, 'accepted');
    assert.equal(result.type, 'p');
    assert.equal(squash(textOf(result)), RECORDED);
    assert.match(result.props.className, /\bbg-emerald-100\b/);
    assert.equal(byTestId(tree, 'insurance-rgpd-proposal-cancelled'), null);
    tree.unmount();
});

// ---- the CC-contested notice: no «vai pedir-lhe de novo» on a cancelled proposal ----

const ASK_AGAIN = 'a sua consultora ou o seu consultor vai pedir-lhe de novo o documento de identificação.';

test('CC-contested on a cancelled proposal: only what was recorded and what happens to the copy', () => {
    for (const [copy, after] of [['deleted', ' A cópia foi apagada.'], ['pending', ' A cópia vai ser apagada.'], ['none', '']]) {
        for (const extra of [{ refusalErases: true }, { refusalErases: false }, { refusalErases: false, erasurePending: true }]) {
            const tree = render(React.createElement(InsuranceRgpdConsent, props({ state: 'accepted', signedAt: AT, proposalCancelled: true, ccReadContested: copy, ...extra })));
            assert.equal(squash(textOf(byTestId(tree, 'insurance-rgpd-cc-read-contested'))), `${CONTESTED}${after}`, JSON.stringify({ copy, ...extra }));
            tree.unmount();
        }
    }
});

test('CC-contested on a live proposal: unchanged', () => {
    for (const [copy, after] of [['deleted', `A cópia foi apagada e ${ASK_AGAIN}`], ['pending', `A cópia vai ser apagada e ${ASK_AGAIN}`], ['none', `A sua consultora ou o seu consultor vai pedir-lhe de novo o documento de identificação.`]]) {
        const tree = render(React.createElement(InsuranceRgpdConsent, props({ state: 'accepted', signedAt: AT, ccReadContested: copy })));
        assert.equal(squash(textOf(byTestId(tree, 'insurance-rgpd-cc-read-contested'))), `${CONTESTED} ${after}`, copy);
        tree.unmount();
    }
});

// ---- the withdrawal dialog: erasure promised only when the withdrawal erases ----

async function withdrawalAsked(extra) {
    globalThis.__asked = [];
    const tree = render(React.createElement(InsuranceRgpdConsent, props({ state: 'accepted', signedAt: AT, ...extra })));
    const form = byTestId(tree, 'insurance-rgpd-withdraw');
    await act(async () => { await form.props.onSubmit({ preventDefault: () => {} }); });
    tree.unmount();
    assert.equal(globalThis.__asked.length, 1, 'one question');
    return globalThis.__asked[0];
}
const KEPT_BEFORE = 'A sua apólice mantém-se em vigor e a equipa será avisada. Se quiser anular o seguro, fale com a sua consultora ou o seu consultor.';

test('withdrawal dialog, cancelled proposal with a policy (refusalErases false): no erasure promised', async () => {
    const active = await withdrawalAsked({ proposalCancelled: true, refusalErases: false, hasPolicy: true, policyActive: true });
    assert.equal(active.message, KEPT_BEFORE);
    assert.equal(active.title, 'Retirar o consentimento?');
    const annulled = await withdrawalAsked({ proposalCancelled: true, refusalErases: false, hasPolicy: true, policyActive: false });
    assert.equal(annulled.message, 'A equipa será avisada.');
});

test('withdrawal dialog when the withdrawal erases: unchanged', async () => {
    const cancelled = await withdrawalAsked({ proposalCancelled: true, refusalErases: true });
    assert.equal(cancelled.message, 'Ao retirar, os seus dados e documentos são apagados.');
    assert.equal(cancelled.title, 'Retirar o consentimento e apagar os seus dados?');
    const live = await withdrawalAsked({ refusalErases: true });
    assert.equal(live.message, 'Ao retirar, a proposta de seguro é cancelada e os seus dados e documentos são apagados.');
});
