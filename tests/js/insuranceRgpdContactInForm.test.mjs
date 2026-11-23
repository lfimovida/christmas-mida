// LF-101108 — on the policyholder's insurance RGPD link, «Como prefere ser
// contactado?» sat at the end of the page, ~500 px below «Aceito» on a phone,
// with its own «Guardar preferências», and a sentence above «Aceito» said
// «(pode mudar mais abaixo)»: the client did not know which button to press,
// nor whether «Guardar» was still needed after «Aceito».
//
// Decisions (Ricardo, 23/11/2026), pinned here:
//   - while the consent is pending, the section and its toggles sit INSIDE the
//     answer form, right above the «Aceito» / «Não aceito» row (after the
//     required box and the CC-read question), with no «Guardar preferências»:
//     «Aceito» records the choices; no nested <form>;
//   - the sentence «Ao aceitar, confirma também… (pode mudar mais abaixo).» is gone;
//   - once answered (accepted, rejected, withdrawn) and on a cancelled proposal,
//     the section shows below the result with «Guardar preferências», as before;
//   - the insured person's link (no contact) has no section, as before;
//   - (review, 23/11/2026) a missing answer in the answer form says «…para
//     continuar.» (there is nothing to save there); on its own, with «Guardar
//     preferências», it keeps «…para guardar.».
//
// The page renders in the react-reconciler harness, with Inertia, the button,
// the toggles, the warning and the dialog replaced by plain stand-ins.
//
//   node --test tests/js/insuranceRgpdContactInForm.test.mjs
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
const ASK_STUB = `export function useAskDialog() { return [async () => null, null]; }`;

async function loadPage() {
    const dir = realpathSync(bundleDir('rgpd-contact-in-form-'));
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
const all = (tree) => findAll(tree, () => true);
const position = (tree, node) => all(tree).indexOf(node);
const contains = (outer, inner) => outer === inner || findAll(outer, (n) => n === inner).length > 0;
const byTestId = (tree, id) => findAll(tree, (n) => n.props?.['data-testid'] === id)[0] ?? null;
const button = (tree, label) => findAll(tree, (n) => n.type === 'button' && textOf(n) === label)[0] ?? null;
const toggles = (tree) => findAll(tree, (n) => n.type === 'toggle');
const forms = (tree) => findAll(tree, (n) => n.type === 'form');
// The answer form: the one whose submit is «Aceito».
const answerForm = (tree) => forms(tree).find((f) => button(f, 'Aceito')) ?? null;

const contact = (extra = {}) => ({
    answers: { email: true, whatsapp: false },
    questions: { email: 'Email?', whatsapp: 'WhatsApp?' },
    email: 'a***@x.pt',
    phone: '9******12',
    savedAt: null,
    proposalCancelled: false,
    proposalState: { cancellable: true, cancelled: false, policy_active: false },
    clientAnsweredAt: null,
    ...extra,
});
const props = (extra = {}) => ({ state: 'pending', token: 'tok', clientName: 'Ana Silva', data: { name: 'Ana Silva' }, contact: contact(), ...extra });
const AT = '2026-11-23T10:00:00+00:00';
const WIZARD_READ = { date: '19/11/2026', consultant: null, copyKept: false };

test('pending: the contact toggles are inside the answer form, above «Aceito» / «Não aceito», after the box and the CC question', () => {
    const tree = render(React.createElement(InsuranceRgpdConsent, props({ ccRead: WIZARD_READ })));
    const form = answerForm(tree);
    assert.ok(form, 'the answer form is there');
    const section = byTestId(tree, 'rgpd-contact-section');
    assert.ok(section, 'the contact section is there');
    assert.ok(contains(form, section), 'the section sits inside the answer form');
    const [email, whatsapp] = toggles(tree);
    assert.ok(email && whatsapp, 'both toggles shown');
    const accept = button(tree, 'Aceito');
    const refuse = button(tree, 'Não aceito');
    for (const [name, toggle] of [['email', email], ['whatsapp', whatsapp]]) {
        assert.ok(contains(form, toggle), `${name} toggle inside the answer form`);
        assert.ok(position(tree, toggle) < position(tree, accept), `${name} toggle before «Aceito»`);
        assert.ok(position(tree, toggle) < position(tree, refuse), `${name} toggle before «Não aceito»`);
    }
    const box = findAll(tree, (n) => n.type === 'input' && n.props.id === 'terms_accepted')[0];
    const ccQuestion = byTestId(tree, 'insurance-rgpd-cc-read-answer');
    assert.ok(position(tree, box) < position(tree, section), 'after the required box');
    assert.ok(position(tree, ccQuestion) < position(tree, section), 'after the CC-read question');
    tree.unmount();
});

test('pending: no «Guardar preferências», no nested form, no «pode mudar mais abaixo»', () => {
    const tree = render(React.createElement(InsuranceRgpdConsent, props()));
    assert.equal(button(tree, 'Guardar preferências'), null, '«Aceito» records the choices: no second button');
    assert.equal(forms(tree).length, 1, 'one form on the page');
    assert.equal(findAll(answerForm(tree), (n) => n.type === 'form').length, 0, 'no <form> inside the answer form');
    assert.ok(!textOf(tree).includes('pode mudar mais abaixo'), 'the «(pode mudar mais abaixo)» sentence is gone');
    assert.ok(!textOf(tree).includes('Ao aceitar, confirma também'), 'the whole sentence is gone');
    assert.equal(byTestId(tree, 'insurance-rgpd-accept-contact'), null);
    const described = button(tree, 'Aceito').props['aria-describedby'] ?? '';
    assert.doesNotMatch(described, /insurance_rgpd_accept_contact/, '«Aceito» describes nothing that is gone');
    tree.unmount();
});

test('answered (accepted, rejected, withdrawn) and cancelled: the section below the result, with «Guardar preferências», as before', () => {
    const cases = [
        { state: 'accepted', signedAt: AT },
        { state: 'rejected', rejectedAt: AT },
        { state: 'withdrawn', rejectedAt: AT },
        { state: 'pending', proposalCancelled: true },
    ];
    for (const extra of cases) {
        const why = JSON.stringify(extra);
        const tree = render(React.createElement(InsuranceRgpdConsent, props({ ...extra, contact: contact({ savedAt: '23/11/2026 10:00' }) })));
        const section = byTestId(tree, 'rgpd-contact-section');
        assert.ok(section, `${why}: section shown`);
        const result = findAll(tree, (n) => n.props?.id === 'insurance-rgpd-result')[0];
        assert.ok(result, `${why}: result shown`);
        assert.ok(position(tree, result) < position(tree, section), `${why}: section after the result`);
        assert.ok(!contains(result, section), `${why}: not inside the result`);
        const save = button(section, 'Guardar preferências');
        assert.ok(save, `${why}: «Guardar preferências» shown`);
        const ownForm = findAll(section, (n) => n.type === 'form')[0];
        assert.ok(ownForm && contains(ownForm, save), `${why}: «Guardar» submits the section's own form`);
        assert.match(section.props.className, /\bborder-t\b/, `${why}: the separator above it, after the result`);
        assert.equal(answerForm(tree), null, `${why}: no answer form`);
        tree.unmount();
    }
});

test('the insured person\'s link (no contact): no section, no toggles, «Aceito» still there', () => {
    const tree = render(React.createElement(InsuranceRgpdConsent, props({ contact: null })));
    assert.equal(byTestId(tree, 'rgpd-contact-section'), null);
    assert.deepEqual(toggles(tree), []);
    assert.ok(button(tree, 'Aceito'));
    tree.unmount();
});

const alertText = (tree) => findAll(tree, (n) => n.props?.id === 'rgpd-contact-error').map(textOf);

test('a missing answer: «…para continuar.» in the answer form, «…para guardar.» next to «Guardar preferências»', () => {
    // Pending: email changed, WhatsApp unanswered, «Aceito» pressed.
    const pending = render(React.createElement(InsuranceRgpdConsent, props({ contact: contact({ answers: { email: true, whatsapp: null } }) })));
    act(() => toggles(pending)[0].props.onChange(false));
    act(() => answerForm(pending).props.onSubmit({ preventDefault: () => {} }));
    assert.deepEqual(alertText(pending), ['Responda às duas perguntas para continuar.'], 'pending: no «guardar» without a «Guardar» button');
    pending.unmount();

    // Answered: the same missing answer on «Guardar preferências».
    const answered = render(React.createElement(InsuranceRgpdConsent, props({ state: 'accepted', signedAt: AT, contact: contact({ answers: { email: true, whatsapp: null } }) })));
    act(() => toggles(answered)[0].props.onChange(false));
    const ownForm = findAll(byTestId(answered, 'rgpd-contact-section'), (n) => n.type === 'form')[0];
    act(() => ownForm.props.onSubmit({ preventDefault: () => {} }));
    assert.deepEqual(alertText(answered), ['Responda às duas perguntas para guardar.'], 'answered: unchanged');
    answered.unmount();
});

// ---- UX review (23/11/2026) ----
const hiddenAncestor = (tree, node) => {
    const path = [];
    const walk = (n) => {
        if (n === node) return true;
        for (const c of n.children ?? []) if (walk(c)) { path.push(n); return true; }
        return false;
    };
    walk(tree);
    return path.some((n) => /(^|\s)hidden(\s|$)/.test(n.props?.className ?? '') || n.props?.hidden);
};

test('pending, both «Não» + «Aceito»: while the warning is open «Aceito» / «Não aceito» and their hints are not shown; back, they are', () => {
    const tree = render(React.createElement(InsuranceRgpdConsent, props({ contact: contact({ answers: { email: true, whatsapp: true } }) })));
    act(() => toggles(tree)[0].props.onChange(false));
    act(() => toggles(tree)[1].props.onChange(false));
    act(() => answerForm(tree).props.onSubmit({ preventDefault: () => {} }));
    const warning = findAll(tree, (n) => n.type === 'warning')[0];
    assert.ok(warning, 'premise: the warning is open');
    for (const label of ['Aceito', 'Não aceito']) assert.ok(hiddenAncestor(tree, button(tree, label)), `«${label}» not shown`);
    assert.ok(hiddenAncestor(tree, byTestId(tree, 'insurance-rgpd-accept-hint')), 'the «Aceito» hint goes with it');
    assert.ok(!hiddenAncestor(tree, findAll(tree, (n) => n.type === 'p' && textOf(n).startsWith('Pode retirar o consentimento'))[0]), '«Pode retirar…» stays');
    act(() => warning.props.onBack());
    for (const label of ['Aceito', 'Não aceito']) assert.ok(!hiddenAncestor(tree, button(tree, label)), `«${label}» back`);
    tree.unmount();
});

test('«Confira os seus dados»: values wrap whole words (no mid-word break at 320 px)', () => {
    const tree = render(React.createElement(InsuranceRgpdConsent, props({ data: { name: 'Ana Silva', birth_date: '10/03/1985', email: 'ana@exemplo.pt', documents: 'Cartão de Cidadão' } })));
    const value = findAll(tree, (n) => n.type === 'span' && textOf(n) === 'Cartão de Cidadão')[0];
    assert.ok(value, 'premise: the value is shown');
    assert.doesNotMatch(value.props.className, /\bbreak-all\b/, 'break-all splits «Ci|dadão», «19|85»');
    assert.match(value.props.className, /\bbreak-words\b/, 'whole words wrap; only an unbreakable long email may break');
    tree.unmount();
});
