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
import { readdirSync, readFileSync, realpathSync, writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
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
        if (/<ContactRequestButton contact=\{contact\}(?: className=\"[^\"]*\")? \/>/.test(s)) return;
        const printable = s.match(/<(Printable\w+Result)\b[\s\S]*?contact=\{contact\}[\s\S]*?\/>/);
        assert.ok(printable, 'nem botão no ficheiro nem contact={contact} passado ao bloco imprimível');
        const child = src(`Components/Simulator/${printable[1]}.jsx`);
        assert.match(child, /contact = null,?\s*\} = props;/, `${printable[1]}: o prop contact tem de ser opcional (simulador interno)`);
        assert.match(child, /<ContactRequestButton contact=\{contact\}(?: className=\"[^\"]*\")? \/>/, `${printable[1]} não desenha o botão`);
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
        assert.match(src(f), /<ContactRequestButton contact=\{contact\}(?: className=\"[^\"]*\")? \/>/, `${f} importa mas não usa`);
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
export default function Modal({ show, children, labelledBy, onEscape }) {
    return show ? React.createElement('dialog', { 'aria-labelledby': labelledBy, onEscape }, children) : null;
}
`;
const HEADLESS_STUB = `
import React from 'react';
export const Button = (props) => React.createElement('button', props);
`;

async function loadModal() {
    // realpath: ver midaLivePageProps.test.mjs — sem isto o esbuild pode
    // empacotar duas cópias do mesmo módulo em worktrees com node_modules ligado.
    const dir = realpathSync(bundleDir('contact-'));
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
const {
    default: ContactPreferenceModal,
    useContactPreference,
    ContactRequestButton,
    CONTACT_PROMPT_DELAY_MS,
    CONTACT_ERROR_GENERIC,
    CONTACT_ERROR_TOO_MANY,
    CONTACT_ERROR_EMAIL,
    CONTACT_ERROR_PHONE,
} = mod;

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
const OK = async () => ({ data: { success: true } });
// O que o servidor responde ao próximo POST (LF-100328); `mount()` repõe o OK.
let respond = OK;
globalThis.route = (name, token) => `/${name}/${token}`;
globalThis.window = { axios: { post: async (url, payload) => { posts.push({ url, payload }); return respond(url, payload); } } };
// O `refreshCsrfToken` (depois de um 419) faz GET ao sanctum.csrf-cookie e lê o
// cookie XSRF-TOKEN. Nada sai para a rede: o fetch fica gravado aqui e o
// cookie é o que cada teste puser em `document.cookie`.
const csrfFetches = [];
globalThis.fetch = async (url) => { csrfFetches.push(String(url)); return { ok: true, status: 204 }; };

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


// LF-100369 D12 — o «Sim» confirmado mostra um passo de agradecimento; é o
// «Fechar» dele que responde (fecha o modal e marca «Pedido registado»).
async function agradecimentoEFechar(tree) {
    assert.equal(heading(tree), 'Pedido registado', 'o agradecimento aparece depois de confirmar');
    const status = findAll(dialog(tree), (n) => n.props?.role === 'status')[0];
    assert.match(textOf(status), /Obrigado/);
    await click(button(tree, 'Fechar'));
}

let setToken;
function Outer({ initial }) {
    const [token, set] = React.useState(initial);
    setToken = set;
    return React.createElement(Page, { token });
}
function mount(token = 'tok-1') {
    posts.length = 0;
    csrfFetches.length = 0;
    delete globalThis.document;
    respond = OK;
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
    await agradecimentoEFechar(tree);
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
    await agradecimentoEFechar(tree);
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

// ── 4. o botão com a mesma capitalização dos vizinhos (LF-100328) ──────────
//
// No Acidentes Pessoais os vizinhos escrevem «IMPRIMIR SIMULAÇÃO» / «NOVA
// SIMULAÇÃO» no próprio texto e o botão aparecia «Quero ser contactado». Nos
// outros três estão em «Imprimir Simulação». A regra, para os quatro: se o
// rótulo do «Imprimir» vizinho está em maiúsculas, o botão leva `uppercase`;
// se não, não leva.

test('o botão «Quero ser contactado» tem a capitalização do «Imprimir Simulação» ao lado', () => {
    const donos = allJsx.filter((f) => f !== MODAL && /<ContactRequestButton contact=\{contact\}/.test(src(f)));
    // Âncora positiva: os quatro sítios que desenham o botão.
    assert.equal(donos.length, 4, `vi ${donos.join(', ')}`);
    const vistos = { maiusculas: 0, titulo: 0 };
    for (const f of donos) {
        const s = src(f);
        const imprimir = s.match(/>\s*(imprimir simulação)\s*</i);
        assert.ok(imprimir, `${f}: não encontrei o rótulo «Imprimir Simulação» vizinho`);
        const vizinhoEmMaiusculas = imprimir[1] === imprimir[1].toUpperCase();
        const [, classe = ''] = s.match(/<ContactRequestButton contact=\{contact\}(?: className="([^"]*)")? \/>/);
        const botaoEmMaiusculas = /(^|\s)uppercase(\s|$)/.test(classe);
        assert.equal(botaoEmMaiusculas, vizinhoEmMaiusculas,
            `${f}: vizinho «${imprimir[1]}», botão ${botaoEmMaiusculas ? 'com' : 'sem'} uppercase`);
        vistos[vizinhoEmMaiusculas ? 'maiusculas' : 'titulo']++;
    }
    // Os dois ramos da regra são exercidos (o AP e os outros três).
    assert.deepEqual(vistos, { maiusculas: 1, titulo: 3 });
});

test('ContactRequestButton aplica o className que recebe', async () => {
    const tree = render(React.createElement(ContactRequestButton, {
        contact: { enabled: true, answered: null, requestContact: () => {} },
        className: 'uppercase',
    }));
    const btn = findAll(tree, (n) => n.type === 'button')[0];
    assert.equal(textOf(btn), 'Quero ser contactado');
    assert.match(btn.props.className, /(^|\s)uppercase(\s|$)/);
});

// ── 5. o POST falha: mensagem no modal e sempre uma saída (LF-100328) ──────
//
// Antes: o passo 1 não desenhava erro nenhum. Um «Não, obrigado» que falhasse
// (rede, 419, ou o limite de 10/min) deixava o modal aberto, sem mensagem e
// sem maneira de o fechar — `closeable={false}` e nenhum botão que fechasse.

const falhaDeRede = async () => { throw Object.assign(new Error('Network Error'), { code: 'ERR_NETWORK' }); };
const falhaHttp = (status, data = {}) => async () => {
    throw Object.assign(new Error(`Request failed with status code ${status}`), { response: { status, data } });
};
const alerta = (tree) => {
    const d = dialog(tree);
    const p = d ? findAll(d, (n) => n.props?.role === 'alert')[0] : null;
    return p ? textOf(p) : null;
};

async function abrirPasso1(token = 'tok-f') {
    const tree = mount(token);
    await click(contactButton(tree));
    assert.equal(heading(tree), 'Deseja ser contactado?');
    return tree;
}

test('falha de rede no «Não, obrigado»: mensagem, botões utilizáveis, «Fechar» que não grava', async () => {
    const tree = await abrirPasso1();
    // Âncora: antes de falhar, não há «Fechar» nem mensagem — o modal continua
    // a não se fechar sem resposta.
    assert.ok(button(tree, 'Fechar') === null, 'sem falha não há «Fechar»');
    assert.ok(alerta(tree) === null, 'sem falha não há mensagem');

    respond = falhaDeRede;
    await click(button(tree, 'Não, obrigado'));
    assert.equal(heading(tree), 'Deseja ser contactado?', 'o modal continua aberto no passo 1');
    assert.equal(alerta(tree), CONTACT_ERROR_GENERIC);
    assert.equal(CONTACT_ERROR_GENERIC, 'Não foi possível registar a sua resposta. Tente novamente.');
    assert.equal(button(tree, 'Não, obrigado').props.disabled, false, '«Não, obrigado» utilizável');
    assert.equal(button(tree, 'Sim, contacte-me').props.disabled, false, '«Sim» utilizável');
    const fechar = button(tree, 'Fechar');
    assert.ok(fechar !== null, 'há um «Fechar» depois da falha');
    assert.equal(fechar.props.disabled, false);

    await click(fechar);
    assertClosed(tree, '«Fechar» fecha');
    assert.equal(posts.length, 1, '«Fechar» não grava nada (só a tentativa falhada)');
    assert.equal(textOf(contactButton(tree)), 'Quero ser contactado', 'fechar não conta como resposta');

    // Reabre pelo botão, no passo 1, sem a mensagem de há pouco — e desta vez grava.
    respond = OK;
    await click(contactButton(tree));
    assert.equal(heading(tree), 'Deseja ser contactado?');
    assert.ok(alerta(tree) === null, 'a mensagem da falha anterior não volta');
    assert.ok(button(tree, 'Fechar') === null, 'nem o «Fechar»');
    await click(button(tree, 'Não, obrigado'));
    assertClosed(tree, 'o «Não» que funciona fecha');
    assert.equal(posts.length, 2);
    assert.deepEqual(posts[1].payload, { wants_contact: false });
});

test('tentar outra vez depois da falha: o mesmo botão grava e fecha', async () => {
    const tree = await abrirPasso1();
    respond = falhaHttp(500, { message: 'Server Error' });
    await click(button(tree, 'Não, obrigado'));
    assert.equal(alerta(tree), CONTACT_ERROR_GENERIC, '500: mensagem genérica (o corpo inglês não se mostra)');
    respond = OK;
    await click(button(tree, 'Não, obrigado'));
    assertClosed(tree);
    assert.equal(posts.length, 2);
});

test('429 (limite de 10/min): mensagem de «demasiadas tentativas»', async () => {
    const tree = await abrirPasso1();
    respond = falhaHttp(429, { message: 'Too Many Attempts.' });
    await click(button(tree, 'Não, obrigado'));
    assert.equal(alerta(tree), CONTACT_ERROR_TOO_MANY);
    assert.match(CONTACT_ERROR_TOO_MANY, /Demasiadas tentativas/);
    assert.match(CONTACT_ERROR_TOO_MANY, /[Aa]guarde um momento/);
    assert.notEqual(CONTACT_ERROR_TOO_MANY, CONTACT_ERROR_GENERIC);
    assert.ok(button(tree, 'Fechar') !== null, '429 também dá saída');
});

test('passo 2: falha no «Confirmar» mostra a mensagem, deixa fechar e deixa tentar outra vez', async () => {
    const tree = await abrirPasso1('tok-p2');
    await click(button(tree, 'Sim, contacte-me'));
    assert.equal(heading(tree), 'Como o contactamos?');
    assert.ok(button(tree, 'Fechar') === null, 'sem falha não há «Fechar» no passo 2');
    const email = findAll(tree, (n) => n.type === 'input' && n.props.name === 'contact_email')[0];
    await act(() => email.props.onChange({ target: { value: 'ana@example.com' } }));

    respond = falhaHttp(500);
    await click(button(tree, 'Confirmar'));
    assert.equal(heading(tree), 'Como o contactamos?', 'continua no passo 2, com o email escrito');
    assert.equal(alerta(tree), CONTACT_ERROR_GENERIC);
    assert.equal(button(tree, 'Confirmar').props.disabled, false);
    assert.ok(button(tree, 'Fechar') !== null);

    respond = OK;
    await click(button(tree, 'Confirmar'));
    await agradecimentoEFechar(tree);
    assertClosed(tree);
    assert.equal(posts.at(-1).payload.email, 'ana@example.com');
    assert.equal(textOf(contactButton(tree)), 'Pedido registado');
});

test('a validação local do passo 2 não dá «Fechar»; um 422 nosso mostra a mensagem do servidor', async () => {
    const tree = await abrirPasso1();
    await click(button(tree, 'Sim, contacte-me'));
    await click(button(tree, 'Confirmar'));
    assert.equal(alerta(tree), 'Indique um email ou um telefone para podermos contactar.');
    assert.ok(button(tree, 'Fechar') === null, 'sem POST falhado não há saída sem resposta');
    assert.equal(posts.length, 0);

    const phone = findAll(tree, (n) => n.type === 'input' && n.props.name === 'contact_phone')[0];
    await act(() => phone.props.onChange({ target: { value: '912345678' } }));
    respond = falhaHttp(422, { success: false, error: 'Mensagem do servidor em pt-PT.' });
    await click(button(tree, 'Confirmar'));
    assert.equal(alerta(tree), 'Mensagem do servidor em pt-PT.');
    assert.ok(button(tree, 'Fechar') !== null);
});

// ── 6. revisão do PR #391 ──────────────────────────────────────────────────
//
// 419: o pedido não chega ao controlador e a resposta não traz cookie XSRF
// novo — «tente novamente» repetia o 419 para sempre, e recarregar a página
// perdia os resultados. Renova-se o token e tenta-se UMA vez.

const sequencia = (...respostas) => {
    let i = 0;
    return async (url, payload) => respostas[Math.min(i++, respostas.length - 1)](url, payload);
};

test('419 no «Não, obrigado»: renova o token XSRF e grava à segunda, sem mensagem', async () => {
    const tree = await abrirPasso1('tok-419');
    globalThis.document = { cookie: 'XSRF-TOKEN=novo' };
    respond = sequencia(falhaHttp(419, { message: 'CSRF token mismatch.' }), OK);
    await click(button(tree, 'Não, obrigado'));
    // Âncora positiva: a renovação aconteceu e o segundo POST foi o mesmo.
    assert.deepEqual(csrfFetches, ['/sanctum.csrf-cookie/undefined']);
    assert.equal(posts.length, 2);
    assert.deepEqual(posts[1], posts[0]);
    assertClosed(tree, 'gravou à segunda: fecha');
    assert.equal(textOf(contactButton(tree)), 'Quero ser contactado');
});

test('419 que se repete depois de renovar: uma só nova tentativa, mensagem e «Fechar»', async () => {
    const tree = await abrirPasso1('tok-419b');
    globalThis.document = { cookie: 'XSRF-TOKEN=novo' };
    respond = falhaHttp(419, { message: 'CSRF token mismatch.' });
    await click(button(tree, 'Não, obrigado'));
    assert.equal(csrfFetches.length, 1);
    assert.equal(posts.length, 2, 'uma tentativa e UMA repetição, não um ciclo');
    assert.equal(alerta(tree), CONTACT_ERROR_GENERIC);
    assert.ok(button(tree, 'Fechar') !== null);
});

test('419 sem cookie novo: não repete o POST, mensagem genérica', async () => {
    const tree = await abrirPasso1('tok-419c');
    respond = falhaHttp(419, { message: 'CSRF token mismatch.' });
    await click(button(tree, 'Não, obrigado'));
    assert.equal(csrfFetches.length, 1, 'tentou renovar');
    assert.equal(posts.length, 1, 'sem token novo não repete');
    assert.equal(alerta(tree), CONTACT_ERROR_GENERIC);
});

test('outras falhas não renovam o token nem repetem o POST', async () => {
    const tree = await abrirPasso1('tok-500');
    globalThis.document = { cookie: 'XSRF-TOKEN=novo' };
    respond = falhaHttp(500);
    await click(button(tree, 'Não, obrigado'));
    assert.equal(alerta(tree), CONTACT_ERROR_GENERIC);
    assert.equal(posts.length, 1);
    assert.equal(csrfFetches.length, 0);
});

test('422 da validação do Laravel: diz qual campo corrigir, não «tente novamente»', async () => {
    const tree = await abrirPasso1('tok-422');
    await click(button(tree, 'Sim, contacte-me'));
    const email = findAll(tree, (n) => n.type === 'input' && n.props.name === 'contact_email')[0];
    await act(() => email.props.onChange({ target: { value: 'joao@' } }));
    respond = falhaHttp(422, { message: 'O campo "email" deve ser um endereço de e-mail válido.', errors: { email: ['O campo "email" deve ser um endereço de e-mail válido.'] } });
    await click(button(tree, 'Confirmar'));
    assert.equal(alerta(tree), CONTACT_ERROR_EMAIL);
    assert.match(CONTACT_ERROR_EMAIL, /email/);
    assert.notEqual(CONTACT_ERROR_EMAIL, CONTACT_ERROR_GENERIC);

    respond = falhaHttp(422, { message: 'x', errors: { phone: ['x'] } });
    await click(button(tree, 'Confirmar'));
    assert.equal(alerta(tree), CONTACT_ERROR_PHONE);
    assert.match(CONTACT_ERROR_PHONE, /telefone/);

    // Um 422 sem campo conhecido fica na genérica.
    respond = falhaHttp(422, { message: 'x', errors: { wants_contact: ['x'] } });
    await click(button(tree, 'Confirmar'));
    assert.equal(alerta(tree), CONTACT_ERROR_GENERIC);
});

test('«Fechar» antes do atraso: o temporizador não reabre o modal, o botão sim', async () => {
    const tree = await abrirPasso1('tok-fechar');
    respond = falhaDeRede;
    await click(button(tree, 'Não, obrigado'));
    await click(button(tree, 'Fechar'));
    assertClosed(tree);
    await tick(CONTACT_PROMPT_DELAY_MS + 1);
    assertClosed(tree, 'o temporizador reabriu um modal que o cliente fechou');
    // Controlo positivo: o botão continua a abrir, e sem o «Fechar» fica tudo como antes.
    await click(contactButton(tree));
    assert.equal(heading(tree), 'Deseja ser contactado?');
});

test('uma nova simulação depois de «Fechar» volta a ter temporizador', async () => {
    const tree = await abrirPasso1('tok-a');
    respond = falhaDeRede;
    await click(button(tree, 'Não, obrigado'));
    await click(button(tree, 'Fechar'));
    await act(() => setToken('tok-b'));
    await tick(CONTACT_PROMPT_DELAY_MS);
    assert.equal(heading(tree), 'Deseja ser contactado?', 'o «Fechar» era da simulação anterior');
});

// ── LF-100369 D12 ───────────────────────────────────────────────────────────
test('D12: o diálogo tem nome (o título do passo), e Esc no passo 1 é «Não, obrigado»', async () => {
    const tree = await abrirPasso1('tok-d12');
    const d = dialog(tree);
    const titleId = d.props['aria-labelledby'];
    assert.ok(titleId, 'âncora: aria-labelledby definido');
    const titles = findAll(d, (n) => n.type === 'h2' && n.props.id === titleId);
    assert.equal(titles.length, 1);
    assert.equal(textOf(titles[0]), 'Deseja ser contactado?');

    await act(async () => { await d.props.onEscape(); });
    assert.deepEqual(posts.at(-1).payload, { wants_contact: false });
    assertClosed(tree, 'Esc respondeu «Não» e fechou');
});

test('D12: sem email nem telefone, a mensagem fica junto aos campos e os dois ficam aria-invalid', async () => {
    const tree = await abrirPasso1('tok-d12b');
    await click(button(tree, 'Sim, contacte-me'));
    const n = posts.length;
    await click(button(tree, 'Confirmar'));
    assert.equal(posts.length, n, 'validação local: nada foi enviado');
    const inputs = ['contact_email', 'contact_phone'].map((name) => findAll(tree, (x) => x.type === 'input' && x.props.name === name)[0]);
    for (const i of inputs) {
        assert.equal(i.props['aria-invalid'], true);
        assert.equal(i.props['aria-describedby'], 'contact-pref-error');
    }
    const err = findAll(tree, (x) => x.props?.id === 'contact-pref-error')[0];
    assert.match(textOf(err), /email ou um telefone/);
});

