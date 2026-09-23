// LF-100310 — o «Deseja ser contactado?» disparava aos 3 s de resultados
// («penso que aparece muito cedo, temos de dar mais tempo» — Francisco, 23/09)
// e não havia maneira de o pedir depois de responder «Não».
//
// Três coisas ficam presas aqui:
//   1. O ATRASO É UM SÓ BOTÃO: `CONTACT_PROMPT_DELAY_MS`, no ContactPreferenceModal.jsx,
//      consumido pelo único `setTimeout` do `useContactPreference`. Cada
//      ficheiro que monta o modal (descobertos por leitura da pasta, não por
//      lista: um sexto simulador entra na rede sozinho) chama o hook e espalha
//      `modalProps` — sem props próprios, sem temporizador próprio. Um
//      simulador que escreva `setTimeout(..., 3000)` e passe `show` à mão fica
//      vermelho aqui.
//   2. O BOTÃO «Quero ser contactado» abre o MESMO modal com o MESMO token
//      (o token entra uma vez, no hook, e sai em `modalProps`), e depois de um
//      «Não» reabre no passo 1. Depois de um «Sim» confirmado passa a «Pedido
//      registado» e deixa de abrir: a lead já foi criada e a equipa avisada.
//   3. O TEMPORIZADOR: nada antes do atraso (controlo: aos 3 s de antigamente
//      continua fechado), abre ao atraso (controlo positivo), e NÃO reabre um
//      modal já respondido.
//
// Sem browser: o modal renderiza no harness de react-reconciler
// (reactHarness.mjs), com o <Modal> do headlessui e o `Button` substituídos
// por elementos simples — o que está em causa é QUANDO abre e COM QUE TOKEN
// grava, não a transição CSS. Os temporizadores são os do `mock.timers` do
// node:test; ligam-se ANTES de montar, porque o hook agenda o seu no mount.
//
//   node --test tests/js/contactPromptDelay.test.mjs
import test, { mock } from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { build } from 'esbuild';
import { mkdirSync, mkdtempSync, readdirSync, readFileSync, realpathSync, writeFileSync } from 'node:fs';
import { dirname, join, relative, resolve, sep } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { act, render } from './reactHarness.mjs';
import { resultsSlotState, contactPromptToken } from '../../resources/js/lib/simulatorResultsSlot.js';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const jsRoot = join(root, 'resources/js');
const MODAL = 'Components/Simulator/ContactPreferenceModal.jsx';
const OLD_DELAY_MS = 3000;
// Três cartões de plano (Saúde) ou uma tabela por ano (Vida): 15 s é o piso
// abaixo do qual o atraso volta a ser «cedo demais».
const READING_FLOOR_MS = 15_000;

// ── 1. contrato de fonte ────────────────────────────────────────────────────

const allJsx = readdirSync(jsRoot, { withFileTypes: true, recursive: true })
    .filter((e) => e.isFile() && /\.jsx?$/.test(e.name))
    .map((e) => relative(jsRoot, join(e.parentPath ?? e.path, e.name)).split(sep).join('/'))
    .sort();
const src = (rel) => readFileSync(join(jsRoot, rel), 'utf8');

// Os argumentos de cada chamada `name(…)`, com parênteses equilibrados.
function callArgs(source, name) {
    const out = [];
    const re = new RegExp(`\\b${name}\\(`, 'g');
    for (let m; (m = re.exec(source));) {
        let depth = 1;
        let i = re.lastIndex;
        for (; i < source.length && depth > 0; i++) {
            if (source[i] === '(') depth++;
            else if (source[i] === ')') depth--;
        }
        out.push(source.slice(re.lastIndex, i - 1));
    }
    return out;
}

const mounters = allJsx.filter((f) => f !== MODAL && /<ContactPreferenceModal\b/.test(src(f)));
const importers = allJsx.filter((f) => f !== MODAL && /from\s+["'][^"']*ContactPreferenceModal["']/.test(src(f)));

test('o modal é montado por quatro simuladores (VH, VP, Acidentes Pessoais, Saúde)', () => {
    assert.deepEqual(mounters, [
        'Components/Simulator/SimulatorHealthResult.jsx',
        'Components/Simulator/SimulatorPersonalAccidents.jsx',
        'Components/Simulator/SimulatorVH.jsx',
        'Components/Simulator/SimulatorVP.jsx',
    ]);
});

test('o atraso está definido uma vez, exportado, e é o único setTimeout do modal', () => {
    const modal = src(MODAL);
    assert.match(modal, /^export const CONTACT_PROMPT_DELAY_MS = /m);
    const timers = modal.match(/setTimeout\(/g) || [];
    assert.equal(timers.length, 1, 'um só setTimeout no ContactPreferenceModal.jsx');
    assert.match(modal, /\}, CONTACT_PROMPT_DELAY_MS\);/, 'o setTimeout consome a constante, não um literal');
    for (const f of allJsx) {
        if (f === MODAL) continue;
        assert.doesNotMatch(src(f), /CONTACT_PROMPT_DELAY_MS\s*=/, `${f} redefine o atraso`);
    }
});

for (const f of mounters) {
    test(`${f}: chama useContactPreference e monta o modal só com {...contact.modalProps}`, () => {
        const s = src(f);
        assert.match(s, /import ContactPreferenceModal, \{[^}]*\buseContactPreference\b[^}]*\} from "\.\/ContactPreferenceModal";/);
        const calls = s.match(/useContactPreference\(/g) || [];
        assert.equal(calls.length, 1, 'o hook é chamado exatamente uma vez');
        const mounts = [...s.matchAll(/<ContactPreferenceModal\b([^/>]*)\/>/g)];
        assert.equal(mounts.length, 1, 'o modal é montado exatamente uma vez');
        assert.equal(mounts[0][1].trim(), '{...contact.modalProps}', 'nenhum prop à mão: nem token, nem show, nem atraso');
        assert.match(s, /\{contact\.enabled && <ContactPreferenceModal/, 'montado quando o hook diz que há pedido de contacto');
        // Nenhum temporizador do simulador toca no modal. Os argumentos são
        // lidos com parênteses equilibrados: um `setTimeout(() => …, 3000)`
        // tem um `()` logo à cabeça, e um regex preguiçoso parava aí.
        for (const args of callArgs(s, 'setTimeout')) {
            assert.doesNotMatch(args, /contact|Contact|setShow/, `${f}: setTimeout a mexer no modal: setTimeout(${args})`);
        }
    });

    test(`${f}: o botão «Quero ser contactado» recebe o mesmo objeto do hook`, () => {
        const s = src(f);
        // Ou o botão está no próprio ficheiro, ou o objeto vai para o bloco
        // imprimível (VH / VP), que o desenha por ele.
        if (/<ContactRequestButton contact=\{contact\} \/>/.test(s)) return;
        const printable = s.match(/<(Printable\w+Result)\b[\s\S]*?contact=\{contact\}[\s\S]*?\/>/);
        assert.ok(printable, 'nem botão no ficheiro nem contact={contact} passado ao bloco imprimível');
        const child = src(`Components/Simulator/${printable[1]}.jsx`);
        assert.match(child, /contact = null,?\s*\} = props;/, `${printable[1]}: o prop contact tem de ser opcional (simulador interno)`);
        assert.match(child, /<ContactRequestButton contact=\{contact\} \/>/, `${printable[1]} não desenha o botão`);
    });
}

test('só o botão dos resultados chama requestContact: nenhum simulador abre o modal por conta própria', () => {
    // Âncora positiva: o modal define-o e o botão usa-o.
    assert.match(src(MODAL), /onClick=\{contact\.requestContact\}/);
    const callers = allJsx.filter((f) => /\brequestContact\b/.test(src(f)));
    assert.deepEqual(callers, [MODAL]);
});

test('quem importa o modal é quem o monta ou um bloco imprimível com o botão', () => {
    for (const f of importers) {
        if (mounters.includes(f)) continue;
        assert.match(src(f), /<ContactRequestButton contact=\{contact\} \/>/, `${f} importa mas não usa`);
    }
});

test('o rótulo do botão e a pergunta do modal existem num sítio só', () => {
    const owners = (re) => allJsx.filter((f) => re.test(src(f)));
    // Texto RENDERIZADO (entre aspas ou entre tags), não comentários.
    assert.deepEqual(owners(/["'>]Quero ser contactado["'<]/), [MODAL]);
    assert.deepEqual(owners(/^\s*Deseja ser contactado\?\s*$/m), [MODAL]);
});

// ── 2. comportamento no harness ─────────────────────────────────────────────

const MODAL_STUB = `
import React from 'react';
export default function Modal({ show, children }) {
    return show ? React.createElement('dialog', null, children) : null;
}
`;
const HEADLESS_STUB = `
import React from 'react';
export const Button = (props) => React.createElement('button', props);
`;

async function loadModal() {
    const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
    mkdirSync(cache, { recursive: true });
    // realpath: ver midaLivePageProps.test.mjs — sem isto o esbuild pode
    // empacotar duas cópias do mesmo módulo em worktrees com node_modules ligado.
    const dir = realpathSync(mkdtempSync(join(cache, 'contact-')));
    const modalStub = join(dir, 'modal-stub.js');
    const headlessStub = join(dir, 'headless-stub.js');
    const out = join(dir, 'bundle.mjs');
    writeFileSync(modalStub, MODAL_STUB);
    writeFileSync(headlessStub, HEADLESS_STUB);
    await build({
        entryPoints: [join(jsRoot, MODAL)],
        outfile: out,
        bundle: true,
        format: 'esm',
        platform: 'node',
        jsx: 'automatic',
        logLevel: 'silent',
        define: { 'import.meta.env': '{}' },
        external: ['react', 'react/jsx-runtime'],
        alias: { '@': jsRoot, '@/Components/Modal': modalStub, '@headlessui/react': headlessStub },
        loader: { '.jsx': 'jsx', '.js': 'jsx' },
    });
    return import(pathToFileURL(out).href);
}

const mod = await loadModal();
const { default: ContactPreferenceModal, useContactPreference, ContactRequestButton, CONTACT_PROMPT_DELAY_MS } = mod;

// O que o simulador faz: um hook, um botão, um modal com `{...modalProps}`.
function Page({ token }) {
    const contact = useContactPreference(token);
    return React.createElement(
        React.Fragment,
        null,
        React.createElement(ContactRequestButton, { contact }),
        contact.enabled ? React.createElement(ContactPreferenceModal, contact.modalProps) : null,
    );
}

const posts = [];
globalThis.route = (name, token) => `/${name}/${token}`;
globalThis.window = { axios: { post: async (url, payload) => { posts.push({ url, payload }); return { data: { success: true } }; } } };

const textOf = (node) => (node.text ?? '') + (node.children ?? []).map(textOf).join('');
function findAll(node, pred, acc = []) {
    for (const child of node.children ?? []) {
        if (child.type && pred(child)) acc.push(child);
        findAll(child, pred, acc);
    }
    return acc;
}
const dialog = (tree) => findAll(tree, (n) => n.type === 'dialog')[0] ?? null;
// Booleano de propósito: se falhar, o assert não tenta imprimir um nó da
// árvore (os props levam elementos React com fibras — o inspect não acaba).
const assertClosed = (tree, msg = 'o modal devia estar fechado') => assert.ok(dialog(tree) === null, msg);
const heading = (tree) => (dialog(tree) ? textOf(findAll(dialog(tree), (n) => n.type === 'h2')[0]) : null);
const button = (tree, label) => findAll(tree, (n) => n.type === 'button' && textOf(n) === label)[0] ?? null;
const contactButton = (tree) => findAll(tree, (n) => n.type === 'button' && /Quero ser contactado|Pedido registado/.test(textOf(n)))[0] ?? null;
const click = (node) => act(async () => { await node.props.onClick(); });
const tick = (ms) => act(() => { mock.timers.tick(ms); });

let setToken;
function Outer({ initial }) {
    const [token, set] = React.useState(initial);
    setToken = set;
    return React.createElement(Page, { token });
}
function mount(token = 'tok-1') {
    posts.length = 0;
    mock.timers.enable({ apis: ['setTimeout'] });
    return render(React.createElement(Outer, { initial: token }));
}
test.afterEach(() => mock.timers.reset());

test('o atraso dá tempo de ler os resultados e não é o dos 3 s', () => {
    assert.ok(CONTACT_PROMPT_DELAY_MS > OLD_DELAY_MS, `${CONTACT_PROMPT_DELAY_MS} ms não é mais do que os ${OLD_DELAY_MS} ms de antes`);
    assert.ok(CONTACT_PROMPT_DELAY_MS >= READING_FLOOR_MS, `${CONTACT_PROMPT_DELAY_MS} ms fica abaixo do piso de leitura (${READING_FLOOR_MS} ms)`);
});

test('temporizador: fechado aos 3 s, fechado a 1 ms do atraso, aberto ao atraso', async () => {
    // Sem isto, um atraso <= 3 s dava um tick negativo em vez de vermelho.
    assert.ok(CONTACT_PROMPT_DELAY_MS > OLD_DELAY_MS + 1, `atraso de ${CONTACT_PROMPT_DELAY_MS} ms`);
    const tree = mount();
    assertClosed(tree, 'ao montar, nada');
    await tick(OLD_DELAY_MS);
    assertClosed(tree, 'aos 3 s de antigamente continua fechado');
    await tick(CONTACT_PROMPT_DELAY_MS - OLD_DELAY_MS - 1);
    assertClosed(tree, 'a 1 ms do atraso continua fechado');
    await tick(1);
    assert.equal(heading(tree), 'Deseja ser contactado?', 'controlo positivo: abre ao atraso');
});

test('o botão abre o modal antes do atraso e grava com o token da simulação', async () => {
    const tree = mount('tok-abc');
    const btn = contactButton(tree);
    assert.equal(textOf(btn), 'Quero ser contactado');
    assert.equal(btn.props.disabled, false);
    await click(btn);
    assert.equal(heading(tree), 'Deseja ser contactado?');
    await click(button(tree, 'Não, obrigado'));
    assert.deepEqual(posts, [{ url: '/simulations.update-contact/tok-abc', payload: { wants_contact: false } }]);
    assertClosed(tree, 'fecha depois de responder');
});

test('um «Não» dado antes do atraso não é reaberto pelo temporizador', async () => {
    const tree = mount();
    await click(contactButton(tree));
    await click(button(tree, 'Não, obrigado'));
    assertClosed(tree);
    await tick(CONTACT_PROMPT_DELAY_MS + 1);
    assertClosed(tree, 'o temporizador reabriu um modal já respondido');
    assert.equal(posts.length, 1);
});

test('depois de «Não» o botão reabre no passo 1; depois de «Sim» confirmado diz «Pedido registado» e não abre', async () => {
    const tree = mount('tok-xyz');
    await tick(CONTACT_PROMPT_DELAY_MS);
    await click(button(tree, 'Não, obrigado'));
    assertClosed(tree);

    await click(contactButton(tree));
    assert.equal(heading(tree), 'Deseja ser contactado?', 'reabre no passo 1, não no 2');
    await click(button(tree, 'Sim, contacte-me'));
    assert.equal(heading(tree), 'Como o contactamos?');
    const email = findAll(tree, (n) => n.type === 'input' && n.props.name === 'contact_email')[0];
    await act(() => email.props.onChange({ target: { value: 'ana@example.com' } }));
    await click(button(tree, 'Confirmar'));
    assertClosed(tree);
    assert.equal(posts.length, 2);
    assert.equal(posts[1].url, '/simulations.update-contact/tok-xyz', 'o «Sim» grava contra a mesma simulação');
    assert.equal(posts[1].payload.wants_contact, true);
    assert.equal(posts[1].payload.email, 'ana@example.com');

    const done = contactButton(tree);
    assert.equal(textOf(done), 'Pedido registado');
    assert.equal(done.props.disabled, true);
    await click(done);
    assertClosed(tree, 'um pedido confirmado não se repete');
    assert.equal(posts.length, 2);
});

test('sem token (simulador interno / sem resultados): nem botão nem modal, mesmo passado o atraso', async () => {
    const tree = mount(null);
    assert.ok(contactButton(tree) === null, 'sem token não há botão');
    await tick(CONTACT_PROMPT_DELAY_MS + 1);
    assertClosed(tree);
});

test('uma nova simulação (token novo) recomeça o temporizador e a resposta', async () => {
    const tree = mount('tok-1');
    await tick(CONTACT_PROMPT_DELAY_MS);
    await click(button(tree, 'Sim, contacte-me'));
    const phone = findAll(tree, (n) => n.type === 'input' && n.props.name === 'contact_phone')[0];
    await act(() => phone.props.onChange({ target: { value: '912345678' } }));
    await click(button(tree, 'Confirmar'));
    assert.equal(textOf(contactButton(tree)), 'Pedido registado');

    await act(() => setToken('tok-2'));
    assert.equal(textOf(contactButton(tree)), 'Quero ser contactado', 'a resposta não passa para a simulação seguinte');
    assertClosed(tree);
    await tick(CONTACT_PROMPT_DELAY_MS - 1);
    assertClosed(tree);
    await tick(1);
    assert.equal(heading(tree), 'Deseja ser contactado?', 'o temporizador recomeçou com o token novo');
    await click(button(tree, 'Não, obrigado'));
    assert.equal(posts.at(-1).url, '/simulations.update-contact/tok-2');
});

// ── 3. só com resultados no ecrã (revisão do PR #376) ──────────────────────
//
// O formulário fica visível por cima dos resultados e re-submeter não desliga
// `isResult`: no loading e depois de uma falha de rede o token da simulação
// ANTERIOR continuava ligado ao hook, e o modal abria por cima do skeleton ou
// do painel de erro. O token do hook sai agora do slot (contactPromptToken).

test('contactPromptToken: token só com o slot em «results» e no público', () => {
    const rd = { simulation_token: 'tok-9' };
    // Âncora positiva: resultados no ecrã, simulador público.
    const shown = resultsSlotState({ loading: false, failed: false, isResult: true, resultData: rd });
    assert.equal(shown, 'results');
    assert.equal(contactPromptToken({ isPublic: true, slot: shown, resultData: rd }), 'tok-9');
    // Re-submissão: loading com isResult ainda a true e o resultado anterior.
    const loading = resultsSlotState({ loading: true, failed: false, isResult: true, resultData: rd });
    assert.equal(contactPromptToken({ isPublic: true, slot: loading, resultData: rd }), null, 'loading');
    // Falha de rede: o catch não desliga isResult.
    const failed = resultsSlotState({ loading: false, failed: true, isResult: true, resultData: rd });
    assert.equal(contactPromptToken({ isPublic: true, slot: failed, resultData: rd }), null, 'erro');
    assert.equal(contactPromptToken({ isPublic: false, slot: shown, resultData: rd }), null, 'simulador interno');
    assert.equal(contactPromptToken({ isPublic: true, slot: shown, resultData: {} }), null, 'sem token gravado');
});

test('re-submeter antes do atraso: o loading limpa o temporizador e o resultado novo recomeça-o', async () => {
    const tree = mount('tok-1');
    await tick(10_000);
    // Loading: o simulador passa null ao hook (contactPromptToken).
    await act(() => setToken(null));
    // 5 s de loading: o temporizador de tok-1, se sobrevivesse, disparava 5 s
    // depois do resultado novo — dentro da janela vigiada abaixo.
    await tick(5_000);
    assertClosed(tree, 'o modal abriu por cima do loading/erro');
    assert.ok(contactButton(tree) === null, 'sem resultados não há botão');
    // Resultado novo.
    await act(() => setToken('tok-2'));
    await tick(CONTACT_PROMPT_DELAY_MS - 1);
    assertClosed(tree, 'o temporizador antigo sobreviveu');
    await tick(1);
    assert.equal(heading(tree), 'Deseja ser contactado?', 'controlo positivo: abre ao atraso do resultado novo');
    await click(button(tree, 'Não, obrigado'));
    assert.deepEqual(posts, [{ url: '/simulations.update-contact/tok-2', payload: { wants_contact: false } }]);
});

test('os quatro simuladores ligam o hook ao slot de resultados, não a isResult', () => {
    for (const f of ['SimulatorVP', 'SimulatorVH', 'SimulatorPersonalAccidents']) {
        const s = src(`Components/Simulator/${f}.jsx`);
        const [arg] = callArgs(s, 'useContactPreference');
        assert.equal(arg, 'contactPromptToken({ isPublic, slot: resultsSlot, resultData })', `${f}: useContactPreference(${arg})`);
        assert.match(s, /const resultsSlot = resultsSlotState\(/, `${f}: o slot é o mesmo que desenha os resultados`);
    }
    // Saúde: o hook vive no componente de resultados, que só é montado com o
    // slot em «results» — sair do slot desmonta-o e limpa o temporizador.
    assert.match(src('Components/Simulator/SimulatorHealth.jsx'), /\{resultsSlot === "results" && <SimulatorHealthResult\b/);
    assert.match(src('Components/Simulator/SimulatorHealthResult.jsx'), /useContactPreference\(isPublic \? simulationToken : null\)/);
});
