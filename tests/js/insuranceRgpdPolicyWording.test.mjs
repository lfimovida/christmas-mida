// LF-101106 — the insurance RGPD page once the policy is issued (Ricardo, 23/11/2026):
//   - the intro and the required purpose speak of the policy, not of the proposal;
//   - the CC-reading notice and the accepted-state line «… já pode avançar com a
//     proposta de seguro.» are gone;
//   - an ANNULLED policy (hasPolicy, not policyActive): the refusal / withdrawal
//     dialogs and the result no longer say «A sua apólice mantém-se em vigor» nor
//     «Se quiser anular o seguro…»; they keep «Deixámos de fazer leituras
//     automáticas dos seus documentos e a equipa foi avisada.» (and its future
//     twin before the click). Behaviour is unchanged.
// Without a policy the page reads as before.
//
// The page renders in the react-reconciler harness, with Inertia, the button and
// the dialog replaced by plain stand-ins; the dialog stub records what it was asked.
//
//   node --test tests/js/insuranceRgpdPolicyWording.test.mjs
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
const SEO_STUB = `export default function SeoHead() { return null; }`;
// Records each question and answers «Voltar» (null): nothing is posted.
const ASK_STUB = `export function useAskDialog() { return [async (q) => { (globalThis.__asked ??= []).push(q); return null; }, null]; }`;

async function loadPage() {
    const dir = realpathSync(bundleDir('rgpd-policy-'));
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

function findAll(node, pred, acc = []) {
    for (const child of node.children ?? []) {
        if (child.type && pred(child)) acc.push(child);
        findAll(child, pred, acc);
    }
    return acc;
}
const textOf = (node) => (node.text ?? '') + (node.children ?? []).map(textOf).join('');
const squash = (s) => s.replace(/\s+/g, ' ').trim();
const byTestId = (tree, id) => findAll(tree, (n) => n.props?.['data-testid'] === id)[0] ?? null;
const button = (tree, label) => findAll(tree, (n) => n.type === 'button' && textOf(n) === label)[0];
const paragraphs = (tree) => findAll(tree, (n) => n.type === 'p').map((p) => squash(textOf(p)));

const ENTITY = 'L&F Agente de Seguros';
const NO_POLICY = { hasPolicy: false, policyActive: false };
const ACTIVE = { hasPolicy: true, policyActive: true };
const ANNULLED = { hasPolicy: true, policyActive: false };
const props = (extra = {}) => ({
    state: 'pending', token: 'tok', clientName: 'Ana Silva', data: { name: 'Ana Silva' },
    insuranceType: 'Seguro de Vida Pleno', entity: ENTITY, ...extra,
});

const INTRO_PROPOSAL = `Para analisarmos e emitirmos a sua proposta de Seguro de Vida Pleno, o ${ENTITY} precisa da sua autorização para tratar os seus dados pessoais.`;
const INTRO_POLICY = `Para gerirmos a sua apólice de Seguro de Vida Pleno junto da seguradora, o ${ENTITY} precisa da sua autorização para tratar os seus dados pessoais.`;
const PURPOSE_PROPOSAL = 'Analisar e emitir a proposta de seguro junto da seguradora.';
const PURPOSE_POLICY = 'Gerir a sua apólice de seguro junto da seguradora.';
const HEALTH = ', incluindo os seus dados de saúde (peso, altura e respostas às questões de saúde)';
const ACCEPTED_LINE = 'A sua consultora ou o seu consultor já pode avançar com a proposta de seguro.';
const READ_NOTICE = 'Para preencher a proposta, podemos';
const WIZARD_READ = { date: '19/11/2026', consultant: null, copyKept: false };

const KEPT_BEFORE = 'A sua apólice mantém-se em vigor. Deixaremos de fazer leituras automáticas dos seus documentos e a equipa será avisada. Se quiser anular o seguro, fale com a sua consultora ou o seu consultor.';
const KEPT_AFTER = 'A sua apólice mantém-se em vigor. Deixámos de fazer leituras automáticas dos seus documentos e a equipa foi avisada. Se quiser anular o seguro, fale com a sua consultora ou o seu consultor.';
const ANNULLED_BEFORE = 'Deixaremos de fazer leituras automáticas dos seus documentos e a equipa será avisada.';
const ANNULLED_AFTER = 'Deixámos de fazer leituras automáticas dos seus documentos e a equipa foi avisada.';
const ASK_MORE = ' Pode pedir esclarecimentos à sua consultora ou ao seu consultor antes de decidir.';
const DOUBTS = ' Se tiver dúvidas, peça esclarecimentos à sua consultora ou ao seu consultor.';

// ---- the pending form: intro, purpose, CC-reading notice ----

test('no policy: the intro and the purpose speak of the proposal, and the CC-reading notice shows (unchanged)', () => {
    const tree = render(React.createElement(InsuranceRgpdConsent, props(NO_POLICY)));
    const text = paragraphs(tree);
    assert.ok(text.includes(INTRO_PROPOSAL), text.join('\n'));
    assert.ok(text.includes(PURPOSE_PROPOSAL), text.join('\n'));
    assert.ok(byTestId(tree, 'insurance-rgpd-cc-reading-notice'), 'the notice shows');
    tree.unmount();
});

for (const [label, policy] of [['active', ACTIVE], ['annulled', ANNULLED]]) {
    test(`${label} policy: the intro and the purpose speak of the policy; no CC-reading notice`, () => {
        const tree = render(React.createElement(InsuranceRgpdConsent, props(policy)));
        const text = paragraphs(tree);
        assert.ok(text.includes(INTRO_POLICY), text.join('\n'));
        assert.ok(text.includes(PURPOSE_POLICY), text.join('\n'));
        assert.ok(!text.some((p) => p.includes('proposta')), `no «proposta» left on the form:\n${text.join('\n')}`);
        assert.equal(byTestId(tree, 'insurance-rgpd-cc-reading-notice'), null);
        assert.ok(!textOf(tree).includes(READ_NOTICE));
        tree.unmount();
    });
}

test('policy + health data: the purpose keeps the health clause', () => {
    const tree = render(React.createElement(InsuranceRgpdConsent, props({ ...ACTIVE, healthData: true })));
    assert.ok(paragraphs(tree).includes(`Gerir a sua apólice de seguro junto da seguradora${HEALTH}.`));
    tree.unmount();
    const none = render(React.createElement(InsuranceRgpdConsent, props({ ...NO_POLICY, healthData: true })));
    assert.ok(paragraphs(none).includes(`Analisar e emitir a proposta de seguro junto da seguradora${HEALTH}.`));
    none.unmount();
});

test('policy without a product or an entity: «apólice de seguro», as the proposal reads «proposta de seguro»', () => {
    const tree = render(React.createElement(InsuranceRgpdConsent, props({ ...ACTIVE, insuranceType: null, entity: null })));
    assert.ok(paragraphs(tree).includes('Para gerirmos a sua apólice de seguro junto da seguradora precisa da sua autorização para tratar os seus dados pessoais.'), paragraphs(tree).join('\n'));
    tree.unmount();
    const vida = render(React.createElement(InsuranceRgpdConsent, props({ ...ACTIVE, insuranceType: 'Vida' })));
    assert.ok(paragraphs(vida).some((p) => p.startsWith('Para gerirmos a sua apólice de seguro Vida junto da seguradora,')), paragraphs(vida).join('\n'));
    vida.unmount();
});

test('policy after a wizard CC reading: the reading paragraph and question stay, the notice and its swap text go', () => {
    const tree = render(React.createElement(InsuranceRgpdConsent, props({ ...ACTIVE, ccRead: WIZARD_READ })));
    assert.ok(byTestId(tree, 'insurance-rgpd-cc-read'), 'what already happened is still said');
    assert.ok(byTestId(tree, 'insurance-rgpd-cc-read-answer'), 'the question stays');
    assert.equal(byTestId(tree, 'insurance-rgpd-cc-reading-notice'), null);
    assert.ok(!textOf(tree).includes(READ_NOTICE));
    assert.ok(!textOf(tree).includes('Como não autorizou a leitura'));
    tree.unmount();
    const none = render(React.createElement(InsuranceRgpdConsent, props({ ...NO_POLICY, ccRead: WIZARD_READ })));
    assert.ok(textOf(byTestId(none, 'insurance-rgpd-cc-reading-notice')).startsWith('Para preencher a proposta, podemos voltar a ler'), 'unchanged without a policy');
    none.unmount();
});

// ---- the accepted state ----

test('accepted: «já pode avançar com a proposta» only without a policy', () => {
    const accepted = { state: 'accepted', signedAt: '2026-11-20T10:00:00Z' };
    const none = render(React.createElement(InsuranceRgpdConsent, props({ ...NO_POLICY, ...accepted })));
    assert.ok(paragraphs(none).includes(ACCEPTED_LINE));
    none.unmount();
    for (const policy of [ACTIVE, ANNULLED]) {
        const tree = render(React.createElement(InsuranceRgpdConsent, props({ ...policy, ...accepted })));
        assert.ok(!paragraphs(tree).includes(ACCEPTED_LINE), JSON.stringify(policy));
        assert.ok(textOf(tree).includes('Consentimento registado'), 'the receipt stays');
        tree.unmount();
    }
});

// ---- the refusal and withdrawal dialogs, and the result ----

async function askedOn(extra, label) {
    globalThis.__asked = [];
    const tree = render(React.createElement(InsuranceRgpdConsent, props(extra)));
    const target = button(tree, label) ?? findAll(tree, (n) => n.type === 'form' && n.props['data-testid'] === 'insurance-rgpd-withdraw')[0];
    await act(async () => {
        if (target.type === 'form') await target.props.onSubmit({ preventDefault: () => {} });
        else await target.props.onClick({ currentTarget: target });
    });
    tree.unmount();
    assert.equal(globalThis.__asked.length, 1, 'one question');
    return globalThis.__asked[0].message;
}

test('«Não aceito» with an active policy: the policy is kept (unchanged)', async () => {
    assert.equal(await askedOn(ACTIVE, 'Não aceito'), KEPT_BEFORE + ASK_MORE);
});

test('«Não aceito» with an annulled policy: no «mantém-se em vigor», no «anular o seguro»', async () => {
    assert.equal(await askedOn(ANNULLED, 'Não aceito'), ANNULLED_BEFORE + ASK_MORE);
});

test('withdrawing with an active policy says it is kept; with an annulled one only the reads stop', async () => {
    const accepted = { state: 'accepted', signedAt: '2026-11-20T10:00:00Z' };
    assert.equal(await askedOn({ ...ACTIVE, ...accepted }, null), KEPT_BEFORE);
    assert.equal(await askedOn({ ...ANNULLED, ...accepted }, null), ANNULLED_BEFORE);
});

test('the result after refusing or withdrawing: kept for an active policy, only the reads for an annulled one', () => {
    for (const state of ['rejected', 'withdrawn']) {
        const active = render(React.createElement(InsuranceRgpdConsent, props({ ...ACTIVE, state })));
        assert.ok(paragraphs(active).includes(KEPT_AFTER + DOUBTS), paragraphs(active).join('\n'));
        active.unmount();
        const annulled = render(React.createElement(InsuranceRgpdConsent, props({ ...ANNULLED, state })));
        assert.ok(paragraphs(annulled).includes(ANNULLED_AFTER + DOUBTS), paragraphs(annulled).join('\n'));
        assert.ok(!textOf(annulled).includes('mantém-se em vigor'));
        assert.ok(!textOf(annulled).includes('anular o seguro'));
        annulled.unmount();
    }
});
