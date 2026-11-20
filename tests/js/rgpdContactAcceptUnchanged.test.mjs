// LF-1923 — on the policyholder's RGPD page, «Como prefere ser contactado?»
// starts pre-selected with the answer in force. A client who clicked «Aceito»
// without touching it got nothing recorded, so the proposal card kept saying
// «Sem resposta do cliente».
//
// Decisions (Ricardo, 20/11/2026), pinned here on the section's `prepare`:
//   1. «Aceito» sends the choices shown even when unchanged.
//   2. One answer missing on screen and nothing changed → nothing sent, the
//      RGPD answer goes on (never blocked); changed + missing → still blocked.
//   3. «Não aceito» sends only changed choices.
//   5. Already answered by the client on this page, unchanged → nothing sent.
//   6. Both «Não» unchanged → nothing sent, no warning.
// Unchanged answers carry `unchanged: true` so the server can skip them when the
// page is stale; changed answers keep their plain payload.
//
// The section renders in the react-reconciler harness, with Inertia's
// `useForm`, the toggles and the warning replaced by plain elements.
//
//   node --test tests/js/rgpdContactAcceptUnchanged.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { build } from 'esbuild';
import { readFileSync, realpathSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { bundleDir } from './bundleDir.mjs';
import { act, render } from './reactHarness.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const jsRoot = join(root, 'resources/js');
const SECTION = 'Components/ContactConsent/RgpdPageContactSection.jsx';
const PAGE = 'Pages/Public/InsuranceRgpdConsent.jsx';

const INERTIA_STUB = `
import React from 'react';
export function useForm(initial) {
    const [data, setAll] = React.useState(initial);
    const [errors, setErrors] = React.useState({});
    return {
        data,
        setData: (field, value) => setAll((d) => ({ ...d, [field]: value })),
        post: () => {},
        processing: false,
        errors,
        setError: (e) => setErrors((x) => ({ ...x, ...e })),
        clearErrors: (field) => setErrors((x) => { const n = { ...x }; delete n[field]; return n; }),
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

async function loadSection() {
    const dir = realpathSync(bundleDir('rgpd-contact-'));
    const stub = (name, body) => {
        const file = join(dir, name);
        writeFileSync(file, body);
        return file;
    };
    const out = join(dir, 'bundle.mjs');
    await build({
        entryPoints: [join(jsRoot, SECTION)],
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
        },
        loader: { '.jsx': 'jsx', '.js': 'jsx' },
    });
    return import(pathToFileURL(out).href);
}

const { default: RgpdPageContactSection } = await loadSection();
globalThis.document = { querySelector: () => null };

function findAll(node, pred, acc = []) {
    for (const child of node.children ?? []) {
        if (child.type && pred(child)) acc.push(child);
        findAll(child, pred, acc);
    }
    return acc;
}
const toggle = (tree, field) => findAll(tree, (n) => n.type === 'toggle' && n.props.labelledBy === `rgpd-contact-q-${field}`)[0];
const hasWarning = (tree) => findAll(tree, (n) => n.type === 'warning').length > 0;
const hasError = (tree) => findAll(tree, (n) => n.props?.role === 'alert').length > 0;

function mount({ email = true, whatsapp = null, clientAnsweredAt = null } = {}) {
    const ref = React.createRef();
    const contact = {
        answers: { email, whatsapp },
        questions: { email: 'Email?', whatsapp: 'WhatsApp?' },
        email: 'a***@x.pt',
        phone: '9******12',
        savedAt: null,
        proposalCancelled: false,
        proposalState: { cancellable: true, cancelled: false, policy_active: false },
        clientAnsweredAt,
    };
    const tree = render(React.createElement(RgpdPageContactSection, { ref, token: 'tok', contact }));
    return { tree, ref };
}

// What the page's «Aceito» / «Não aceito» do: call prepare, collect what onReady gets.
function prepare(ref, options) {
    const calls = [];
    act(() => {
        ref.current.prepare((answers) => calls.push(answers), options);
    });
    return calls;
}
const ACEITO = { recordUnchanged: true };
const NAO_ACEITO = undefined;
const choose = (tree, field, value) => act(() => toggle(tree, field).props.onChange(value));

test('«Aceito» unchanged with both answers shown sends them as the client\'s answer', () => {
    const { tree, ref } = mount({ email: true, whatsapp: true });
    const calls = prepare(ref, ACEITO);
    assert.deepEqual(calls, [{ email: true, whatsapp: true, unchanged: true }]);
    tree.unmount();
});

test('«Aceito» unchanged with a mixed answer (email Não, WhatsApp Sim) sends it too', () => {
    const { tree, ref } = mount({ email: false, whatsapp: true });
    assert.deepEqual(prepare(ref, ACEITO), [{ email: false, whatsapp: true, unchanged: true }]);
    tree.unmount();
});

test('«Aceito» unchanged with WhatsApp unanswered sends nothing and the RGPD answer goes on', () => {
    const { tree, ref } = mount({ email: true, whatsapp: null });
    assert.deepEqual(prepare(ref, ACEITO), [null], 'onReady runs once, without contact answers');
    assert.equal(hasError(tree), false, 'no «Responda às duas perguntas» on an untouched section');
    tree.unmount();
});

test('«Aceito» unchanged after the client already answered on this page sends nothing (no duplicate row)', () => {
    const { tree, ref } = mount({ email: true, whatsapp: true, clientAnsweredAt: '19/11/2026 10:00' });
    assert.deepEqual(prepare(ref, ACEITO), [null]);
    tree.unmount();
});

test('«Aceito» unchanged with both «Não» sends nothing and opens no warning', () => {
    const { tree, ref } = mount({ email: false, whatsapp: false });
    assert.deepEqual(prepare(ref, ACEITO), [null]);
    assert.equal(hasWarning(tree), false, 'the refuse-all warning stays closed');
    tree.unmount();
});

test('«Aceito» after a change sends the new answers, as before', () => {
    const { tree, ref } = mount({ email: true, whatsapp: null });
    choose(tree, 'whatsapp', false);
    assert.deepEqual(prepare(ref, ACEITO), [{ email: true, whatsapp: false }]);
    tree.unmount();
});

test('«Aceito» after a change that leaves an answer missing is still stopped', () => {
    const { tree, ref } = mount({ email: true, whatsapp: null });
    choose(tree, 'email', false);
    assert.deepEqual(prepare(ref, ACEITO), [], 'nothing posted');
    assert.equal(hasError(tree), true, '«Responda às duas perguntas» shown');
    tree.unmount();
});

test('«Aceito» after changing to both «Não» goes through the warning first, as before', () => {
    const { tree, ref } = mount({ email: true, whatsapp: true });
    choose(tree, 'email', false);
    choose(tree, 'whatsapp', false);
    assert.deepEqual(prepare(ref, ACEITO), [], 'nothing posted before the confirmation');
    assert.equal(hasWarning(tree), true);
    tree.unmount();
});

test('«Não aceito» unchanged sends nothing', () => {
    const { tree, ref } = mount({ email: true, whatsapp: true });
    assert.deepEqual(prepare(ref, NAO_ACEITO), [null]);
    tree.unmount();
});

test('«Não aceito» after a change sends the new answers, as before', () => {
    const { tree, ref } = mount({ email: true, whatsapp: true });
    choose(tree, 'email', false);
    assert.deepEqual(prepare(ref, NAO_ACEITO), [{ email: false, whatsapp: true }]);
    tree.unmount();
});

test('the page: only «Aceito» asks the section to record unchanged answers', () => {
    const page = readFileSync(join(jsRoot, PAGE), 'utf8');
    const accept = page.match(/const accept = \(e\) => \{[\s\S]*?\n    \};/)?.[0] ?? '';
    const reject = page.match(/const reject = async \(\) => \{[\s\S]*?\n    \};/)?.[0] ?? '';
    assert.ok(accept && reject, 'accept and reject handlers found');
    assert.match(accept, /recordUnchanged: true/);
    assert.doesNotMatch(reject, /recordUnchanged/);
});
