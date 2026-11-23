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
// The client must see what «Aceito» records (Ricardo, 20/11/2026):
//   - LF-101108 (Ricardo, 23/11/2026): the toggles themselves sit right above
//     «Aceito», inside the answer form, with no «Guardar preferências»; the
//     sentence «Ao aceitar, confirma também… (pode mudar mais abaixo).» that
//     stood there (LF-1923) is gone;
//   - the section's sentence says «Aceito» records the choices (pending only);
//   - the green box says what was recorded;
//   - after «Aceito» the focus goes to the consent result, which reads the contact
//     result as its description (one announcement, not two live regions).
//
// The section and the page render in the react-reconciler harness, with
// Inertia's `useForm`, the toggles, the warning and the dialog replaced by plain
// elements.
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
// The page's «Aceito» / «Não aceito» posts, for the test to finish by hand.
export const router = { post: (url, body, options) => (globalThis.__rgpdPosts ??= []).push({ url, body, options }) };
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

async function loadBundle(entry) {
    const dir = realpathSync(bundleDir('rgpd-contact-'));
    const stub = (name, body) => {
        const file = join(dir, name);
        writeFileSync(file, body);
        return file;
    };
    const out = join(dir, 'bundle.mjs');
    await build({
        entryPoints: [join(jsRoot, entry)],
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

const { default: RgpdPageContactSection } = await loadBundle(SECTION);
const { default: InsuranceRgpdConsent } = await loadBundle(PAGE);
// What took the focus, by id (the page focuses its result with getElementById).
let focused = [];
globalThis.document = { querySelector: () => null, getElementById: (id) => ({ focus: () => focused.push(id) }) };
globalThis.route = (name) => name;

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

const contactProps = ({ email = true, whatsapp = null, clientAnsweredAt = null, savedAt = null } = {}) => ({
    answers: { email, whatsapp },
    questions: { email: 'Email?', whatsapp: 'WhatsApp?' },
    email: 'a***@x.pt',
    phone: '9******12',
    savedAt,
    proposalCancelled: false,
    proposalState: { cancellable: true, cancelled: false, policy_active: false },
    clientAnsweredAt,
});

function mount({ consentPending = false, ...answers } = {}) {
    const ref = React.createRef();
    const tree = render(React.createElement(RgpdPageContactSection, { ref, token: 'tok', contact: contactProps(answers), consentPending }));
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
    const reject = page.match(/const reject = async \(e?\) => \{[\s\S]*?\n    \};/)?.[0] ?? '';
    assert.ok(accept && reject, 'accept and reject handlers found');
    assert.match(accept, /recordUnchanged: true/);
    assert.doesNotMatch(reject, /recordUnchanged/);
});

// ---- What the client sees before and after «Aceito» (LF-1923, 20/11/2026) ----

const textOf = (node) => (node.text ?? '') + (node.children ?? []).map(textOf).join('');
const byTestId = (tree, id) => findAll(tree, (n) => n.props?.['data-testid'] === id)[0] ?? null;
const statusRegions = (tree) => findAll(tree, (n) => n.props?.role === 'status');
// LF-1923's sentence above «Aceito», removed by LF-101108: never shown again.
const OLD_PHRASE = 'Ao aceitar, confirma também como prefere ser contactado';
const PENDING_SENTENCE = 'Indique por onde lhe podemos falar sobre o seu seguro. Ao carregar em «Aceito», estas escolhas ficam registadas com o consentimento, e pode mudá-las a qualquer momento neste mesmo link.';
const OTHER_SENTENCE = 'Indique por onde lhe podemos falar sobre o seu seguro. Esta escolha é independente da resposta ao consentimento e pode mudá-la a qualquer momento neste mesmo link.';

// The page, with props the test can replace as Inertia does after a post (preserveState: same instance).
function mountPage(props) {
    let setProps;
    function Host() {
        const [current, set] = React.useState(props);
        setProps = set;
        return React.createElement(InsuranceRgpdConsent, current);
    }
    const tree = render(React.createElement(Host));
    return { tree, setProps: (next) => setProps(next) };
}
const pageProps = (contact, extra = {}) => ({ state: 'pending', token: 'tok', clientName: 'Ana Silva', data: { name: 'Ana Silva' }, contact, ...extra });
const acceptButton = (tree) => findAll(tree, (n) => n.type === 'button' && textOf(n) === 'Aceito')[0];

const answerForm = (tree) => findAll(tree, (n) => n.type === 'form' && byTestId(n, 'insurance-rgpd-accept-hint'))[0];
const index = (tree, node) => findAll(tree, () => true).indexOf(node);

test('LF-101108 — above «Aceito»: the toggles themselves, in the answer form, following the choice live', () => {
    const { tree } = mountPage(pageProps(contactProps({ email: true, whatsapp: false })));
    const form = answerForm(tree);
    const accept = acceptButton(tree);
    for (const field of ['email', 'whatsapp']) {
        assert.ok(findAll(form, (n) => n === toggle(tree, field)).length === 1, `${field} toggle inside the answer form`);
        assert.ok(index(tree, toggle(tree, field)) < index(tree, accept), `${field} toggle before «Aceito»`);
    }
    assert.deepEqual([toggle(tree, 'email').props.value, toggle(tree, 'whatsapp').props.value], [true, false]);
    choose(tree, 'whatsapp', true);
    choose(tree, 'email', false);
    assert.deepEqual([toggle(tree, 'email').props.value, toggle(tree, 'whatsapp').props.value], [false, true], 'what «Aceito» records is what the toggles show');
    assert.equal(accept.props['aria-describedby'], 'insurance_rgpd_accept_hint', '«Aceito» is described only by the hint (box unticked)');
    tree.unmount();
});

test('LF-101108 — no sentence above «Aceito» pointing further down, whatever the choices', () => {
    const { tree } = mountPage(pageProps(contactProps({ email: true, whatsapp: null })));
    const none = (why) => {
        assert.equal(byTestId(tree, 'insurance-rgpd-accept-contact'), null, why);
        assert.ok(!textOf(tree).includes(OLD_PHRASE), why);
        assert.ok(!textOf(tree).includes('pode mudar mais abaixo'), why);
    };
    none('WhatsApp unanswered');
    choose(tree, 'whatsapp', false);
    none('both answered');
    choose(tree, 'email', false);
    none('both «Não»');
    tree.unmount();
});

test('above «Aceito»: no phrase without the contact section, nor once the consent is no longer pending', () => {
    const noContact = mountPage(pageProps(null));
    assert.equal(byTestId(noContact.tree, 'insurance-rgpd-accept-contact'), null);
    noContact.tree.unmount();
    for (const extra of [{ state: 'accepted' }, { state: 'rejected' }, { proposalCancelled: true }]) {
        const { tree } = mountPage(pageProps(contactProps({ email: true, whatsapp: true }), extra));
        assert.equal(byTestId(tree, 'insurance-rgpd-accept-contact'), null, JSON.stringify(extra));
        tree.unmount();
    }
});

test('the section\'s sentence says «Aceito» records the choices only while the consent is pending', () => {
    const page = mountPage(pageProps(contactProps({ email: true, whatsapp: true })));
    assert.ok(textOf(page.tree).includes(PENDING_SENTENCE));
    assert.ok(!textOf(page.tree).includes(OTHER_SENTENCE));
    page.tree.unmount();
    for (const extra of [{ state: 'accepted' }, { state: 'rejected' }, { state: 'withdrawn' }, { proposalCancelled: true }]) {
        const { tree } = mountPage(pageProps(contactProps({ email: true, whatsapp: true }), extra));
        assert.ok(textOf(tree).includes(OTHER_SENTENCE), JSON.stringify(extra));
        assert.ok(!textOf(tree).includes(PENDING_SENTENCE), JSON.stringify(extra));
        tree.unmount();
    }
});

test('the green box says what was recorded, and after «Guardar preferências» stays its own live region', () => {
    const { tree } = mount({ email: true, whatsapp: false, savedAt: '20/11/2026 10:00' });
    const box = byTestId(tree, 'rgpd-contact-saved');
    assert.ok(textOf(box).startsWith('Preferências registadas: Email Sim · WhatsApp Não'));
    assert.equal(box.props.role, 'status');
    tree.unmount();
});

test('after «Aceito»: the consent result takes the focus and reads the contact result; one live region', () => {
    focused = [];
    globalThis.__rgpdPosts = [];
    const contact = contactProps({ email: true, whatsapp: false });
    const { tree, setProps } = mountPage(pageProps(contact));
    const form = findAll(tree, (n) => n.type === 'form' && n.props.onSubmit && byTestId(n, 'insurance-rgpd-accept-hint'))[0];
    act(() => form.props.onSubmit({ preventDefault: () => {} }));
    const [post] = globalThis.__rgpdPosts;
    assert.equal(post.url, 'public.insurance-rgpd.accept');
    assert.deepEqual(post.body.contact, { email: true, whatsapp: false, unchanged: true });
    act(() => post.options.onStart());
    // The server's answer: signed, contact recorded with it.
    act(() => {
        setProps(pageProps({ ...contact, savedAt: '20/11/2026 10:00' }, { state: 'accepted', signedAt: '2026-11-20T10:00:00Z' }));
        post.options.onFinish();
    });
    assert.deepEqual(focused, ['insurance-rgpd-result'], 'focus on the consent result, never <body>');
    const result = findAll(tree, (n) => n.props?.id === 'insurance-rgpd-result')[0];
    assert.ok(textOf(result).startsWith('Consentimento registado'));
    assert.equal(result.props.tabIndex, -1);
    assert.equal(result.props['aria-describedby'], 'rgpd-contact-saved', 'the contact result is read with it');
    const box = byTestId(tree, 'rgpd-contact-saved');
    assert.ok(textOf(box).startsWith('Preferências registadas: Email Sim · WhatsApp Não'));
    assert.deepEqual(statusRegions(tree).map((n) => n.props.id), ['insurance-rgpd-result'], 'no second live region in that render');
    tree.unmount();
});

test('«Aceito» refused by the server (form still shown): nothing takes the focus', () => {
    focused = [];
    globalThis.__rgpdPosts = [];
    const { tree } = mountPage(pageProps(contactProps({ email: true, whatsapp: true })));
    const form = findAll(tree, (n) => n.type === 'form' && byTestId(n, 'insurance-rgpd-accept-hint'))[0];
    act(() => form.props.onSubmit({ preventDefault: () => {} }));
    const [post] = globalThis.__rgpdPosts;
    act(() => post.options.onStart());
    act(() => {
        post.options.onError({ terms_accepted: 'Tem de aceitar o tratamento dos seus dados para avançar.' });
        post.options.onFinish();
    });
    assert.deepEqual(focused, []);
    tree.unmount();
});

// ---- LF-1925 (Ricardo, 20/11/2026): «Aceito» covers the automatic CC reading ----
// No optional box any more; the required purpose says the reading happens («voltar a
// ler» after the emission wizard read the CC). While «Não autorizei» is chosen the same
// place says no reading will happen; both texts share one grid cell so the radios below
// never move. «Aceito» posts no `cc_reading`.

const CC_NOTICE = 'Para preencher a proposta, podemos ler automaticamente o nome e a data de nascimento do seu Cartão de Cidadão, sempre revistos por uma pessoa.';
const CC_NOTICE_AGAIN = 'Para preencher a proposta, podemos voltar a ler automaticamente o nome e a data de nascimento do seu Cartão de Cidadão, sempre revistos por uma pessoa.';
const CC_CONTESTED = 'Como não autorizou a leitura, não faremos leituras automáticas do seu Cartão de Cidadão.';
const HINT_BOX = 'Marque a autorização obrigatória acima para continuar.';
const HINT_QUESTION = 'Responda à pergunta sobre a leitura do seu Cartão de Cidadão para continuar.';
const WIZARD_READ = { date: '19/11/2026', consultant: null, copyKept: false };
const ccReadingBox = (tree) => findAll(tree, (n) => n.props?.id === 'cc_reading' || n.props?.['data-testid'] === 'insurance-rgpd-cc-reading');
const submitAccept = (tree) => {
    globalThis.__rgpdPosts = [];
    const form = findAll(tree, (n) => n.type === 'form' && byTestId(n, 'insurance-rgpd-accept-hint'))[0];
    act(() => form.props.onSubmit({ preventDefault: () => {} }));
    return globalThis.__rgpdPosts[0];
};

test('LF-1925: the required purpose says the CC reading; no optional box; «Aceito» posts no cc_reading', () => {
    const { tree } = mountPage(pageProps(null));
    assert.equal(textOf(byTestId(tree, 'insurance-rgpd-cc-reading-notice')), CC_NOTICE);
    assert.deepEqual(ccReadingBox(tree), [], 'no optional checkbox');
    assert.ok(!textOf(tree).includes('Opcional'));
    assert.ok(!textOf(tree).includes('Não faremos a leitura automática'), 'the box hint is gone (the refusal dialog keeps its own text)');
    const post = submitAccept(tree);
    assert.equal(post.url, 'public.insurance-rgpd.accept');
    assert.ok(!('cc_reading' in post.body), JSON.stringify(post.body));
    tree.unmount();
});

// The notice's grid cell after a wizard reading: [visible text, hidden text] — both always rendered.
const noticeCell = (tree) => {
    const cell = findAll(tree, (n) => n.type === 'div' && n.props['aria-live'] === 'polite' && /\bgrid\b/.test(n.props.className ?? ''))[0];
    const [shown, hidden] = [false, true].map((h) => (cell?.children ?? []).filter((p) => (p.props['aria-hidden'] === 'true') === h));
    return { cell, shown, hidden };
};

test('LF-1925: after a wizard reading the notice says «voltar a ler», swaps in place on «Não autorizei» and back on «Confirmo»', () => {
    const { tree } = mountPage(pageProps(null, { ccRead: WIZARD_READ }));
    const answer = (value) => act(() => findAll(tree, (n) => n.type === 'input' && n.props.id === `cc_read_answer_${value}`)[0].props.onChange());
    const check = (visible, invisible, why) => {
        const { cell, shown, hidden } = noticeCell(tree);
        assert.ok(cell, why);
        assert.deepEqual(shown.map(textOf), [visible], why);
        assert.deepEqual(hidden.map(textOf), [invisible], `${why}: the other text keeps its height`);
        assert.ok(hidden.every((p) => /\binvisible\b/.test(p.props.className) && !p.props['data-testid']), why);
        assert.ok([...shown, ...hidden].every((p) => /col-start-1 row-start-1/.test(p.props.className)), `${why}: one grid cell`);
        assert.equal(textOf(byTestId(tree, 'insurance-rgpd-cc-reading-notice')), visible, why);
    };
    check(CC_NOTICE_AGAIN, CC_CONTESTED, 'nothing chosen yet');
    answer('contest');
    check(CC_CONTESTED, CC_NOTICE_AGAIN, '«Não autorizei» chosen');
    assert.ok(byTestId(tree, 'insurance-rgpd-cc-read'), 'the wizard-reading paragraph stays');
    answer('confirm');
    check(CC_NOTICE_AGAIN, CC_CONTESTED, 'back after switching to «Confirmo»');
    assert.deepEqual(ccReadingBox(tree), []);
    const post = submitAccept(tree);
    assert.equal(post.body.cc_read_answer, 'confirm');
    assert.ok(!('cc_reading' in post.body), JSON.stringify(post.body));
    tree.unmount();
});

test('LF-1925: without a wizard reading, one plain notice and no contest text', () => {
    const { tree } = mountPage(pageProps(null));
    assert.equal(textOf(byTestId(tree, 'insurance-rgpd-cc-reading-notice')), CC_NOTICE);
    assert.equal(noticeCell(tree).cell, undefined);
    assert.ok(!textOf(tree).includes(CC_CONTESTED));
    tree.unmount();
});

test('LF-1925: a person whose document is not a CC sees no notice at all', () => {
    const { tree } = mountPage(pageProps(null, { ccReadable: false }));
    assert.equal(byTestId(tree, 'insurance-rgpd-cc-reading-notice'), null);
    assert.equal(noticeCell(tree).cell, undefined, 'no swap cell either');
    assert.ok(!textOf(tree).includes('ler automaticamente'));
    assert.ok(textOf(tree).includes('Analisar e emitir a proposta de seguro'), 'the required purpose stays');
    tree.unmount();
});

test('LF-1925: the CC question is a question, and the hint names what is missing', () => {
    const { tree } = mountPage(pageProps(null, { ccRead: WIZARD_READ }));
    const legend = findAll(tree, (n) => n.type === 'legend')[0];
    assert.equal(textOf(legend), 'Autorizou a leitura do seu Cartão de Cidadão feita a 19/11/2026?');
    const hint = () => textOf(byTestId(tree, 'insurance-rgpd-accept-hint'));
    const click = (id) => act(() => findAll(tree, (n) => n.type === 'input' && n.props.id === id)[0].props.onChange({ target: { checked: true } }));
    assert.equal(hint(), HINT_BOX, 'both missing');
    click('terms_accepted');
    assert.equal(hint(), HINT_QUESTION, 'box ticked, question unanswered');
    assert.ok(acceptButton(tree).props.disabled);
    click('cc_read_answer_confirm');
    assert.equal(byTestId(tree, 'insurance-rgpd-accept-hint'), null, 'nothing missing');
    tree.unmount();
    const question = mountPage(pageProps(null, { ccRead: WIZARD_READ }));
    act(() => findAll(question.tree, (n) => n.type === 'input' && n.props.id === 'cc_read_answer_contest')[0].props.onChange());
    assert.equal(textOf(byTestId(question.tree, 'insurance-rgpd-accept-hint')), HINT_BOX, 'question answered, box not ticked');
    question.tree.unmount();
    const noRead = mountPage(pageProps(null));
    assert.equal(textOf(byTestId(noRead.tree, 'insurance-rgpd-accept-hint')), HINT_BOX, 'no wizard reading');
    noRead.tree.unmount();
});

test('LF-1925: once signed, no «não autorizou a leitura automática» line', () => {
    const { tree } = mountPage(pageProps(null, { state: 'accepted', signedAt: '2026-11-20T10:00:00Z', ccRead: WIZARD_READ, ccReadingDeclined: true }));
    assert.equal(byTestId(tree, 'insurance-rgpd-cc-reading-declined'), null);
    assert.ok(!textOf(tree).includes('Não faremos mais leituras automáticas'));
    tree.unmount();
});

// ---- LF-101108 review (Ricardo, 23/11/2026): the both-«Não» warning posts what is on screen ----
// «Aceito» with both «Não» opens the warning and keeps «Aceito» waiting; its confirmation used
// to replay the consent form as it was at the press. Changed meanwhile, what is posted is the
// form on screen at confirm time — and nothing when acceptance is now blocked.

const formWithAccept = (tree) => findAll(tree, (n) => n.type === 'form' && acceptButton(n))[0];
const input = (tree, id) => findAll(tree, (n) => n.type === 'input' && n.props.id === id)[0];
const warning = (tree) => findAll(tree, (n) => n.type === 'warning')[0];
function bothNoThenAccept(tree) {
    globalThis.__rgpdPosts = [];
    act(() => input(tree, 'terms_accepted').props.onChange({ target: { checked: true } }));
    choose(tree, 'email', false);
    choose(tree, 'whatsapp', false);
    act(() => formWithAccept(tree).props.onSubmit({ preventDefault: () => {} }));
    assert.ok(warning(tree), 'premise: the warning opened');
    assert.deepEqual(globalThis.__rgpdPosts, [], 'premise: nothing posted before the confirmation');
}

test('LF-101108 — box unticked while the both-«Não» warning is open: its confirmation signs nothing', () => {
    focused = [];
    const { tree } = mountPage(pageProps(contactProps({ email: true, whatsapp: true })));
    bothNoThenAccept(tree);
    act(() => input(tree, 'terms_accepted').props.onChange({ target: { checked: false } }));
    // LF-101116: a cancellable proposal asks the holder's NIF in the warning — given, still nothing signed.
    assert.equal(warning(tree).props.askNif, true, 'premise: the NIF field is shown');
    act(() => warning(tree).props.onNifChange('123456789'));
    act(() => warning(tree).props.onConfirm());
    assert.deepEqual(globalThis.__rgpdPosts.map((p) => p.body), [], 'no consent posted with the box unticked on screen');
    assert.ok(byTestId(tree, 'insurance-rgpd-accept-hint'), 'the «Aceito» hint says what is missing');
    assert.deepEqual(focused, ['terms_accepted'], 'the focus goes to the box, never <body>');
    tree.unmount();
});

test('LF-101108 — CC answer changed while the both-«Não» warning is open: the answer on screen is posted', () => {
    const { tree } = mountPage(pageProps(contactProps({ email: true, whatsapp: true }), { ccRead: WIZARD_READ }));
    act(() => input(tree, 'cc_read_answer_confirm').props.onChange());
    bothNoThenAccept(tree);
    act(() => input(tree, 'cc_read_answer_contest').props.onChange());
    act(() => warning(tree).props.onNifChange('123456789'));
    act(() => warning(tree).props.onConfirm());
    const [post] = globalThis.__rgpdPosts;
    assert.equal(post?.url, 'public.insurance-rgpd.accept');
    assert.equal(post.body.cc_read_answer, 'contest', 'the CC answer on screen, not the one at the press');
    assert.equal(post.body.terms_accepted, true);
    assert.deepEqual(post.body.contact, { email: false, whatsapp: false, confirm_none: true, nif: '123456789' }, 'LF-101116: with the NIF');
    tree.unmount();
});
