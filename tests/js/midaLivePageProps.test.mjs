// LF-100276 — a Mida não aparecia depois de entrar na sessão até um
// recarregamento completo, porque os seus quatro props eram lidos do
// `initialPage`: a fotografia tirada no primeiro carregamento da página. Entrar
// na sessão é uma navegação Inertia, logo a fotografia era a da PÁGINA DE
// ENTRADA, onde ninguém tem Mida.
//
// O card avisa qual é o modo de falha provável: passar numa metade e falhar na
// outra. A correcção óbvia (pôr a Mida dentro do `<App>`) acertava nos props e
// partia a razão de ela viver fora dele — a voz continuar a falar ATRAVÉS de
// uma navegação. Por isso cada teste aqui verifica as DUAS metades ao mesmo
// tempo: os props seguem a página actual **e** o `<MidaWidget>` nunca é
// remontado (`probe.mounts` fica em 1). Um teste que só olhasse para os props
// passaria com a correcção errada.
//
//   node --test tests/js/midaLivePageProps.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { build } from 'esbuild';
import { mkdirSync, mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { act, find, render } from './reactHarness.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');

// O router do Inertia, reduzido ao que o `livePageProps` usa: `router.on(tipo,
// cb)` com cancelamento. `emit()` é a navegação que o teste provoca.
const INERTIA_STUB = `
const handlers = { navigate: [], success: [] };
export const router = {
    on(type, callback) {
        (handlers[type] ||= []).push(callback);
        return () => { handlers[type] = handlers[type].filter((h) => h !== callback); };
    },
};
export function emit(type, page) {
    [...(handlers[type] || [])].forEach((callback) => callback({ detail: { page } }));
}
export function listenerCount(type) { return (handlers[type] || []).length; }
`;

// O MidaWidget verdadeiro traz three.js, portais e \`document\` — nada disso cabe
// num teste sem browser, e nada disso é o que está em causa. O que interessa é
// COM QUE PROPS ele é chamado e QUANTAS VEZES é montado.
const WIDGET_STUB = `
import React from 'react';
export const probe = { mounts: 0, renders: 0, props: null };
export default function MidaWidget(props) {
    probe.renders += 1;
    probe.props = props;
    React.useEffect(() => { probe.mounts += 1; }, []);
    return React.createElement('mida', props);
}
`;

async function loadMidaMount() {
    const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
    mkdirSync(cache, { recursive: true });
    const dir = mkdtempSync(join(cache, 'mida-'));

    const inertiaStub = join(dir, 'inertia-stub.js');
    const widgetStub = join(dir, 'widget-stub.js');
    const entry = join(dir, 'entry.js');
    const out = join(dir, 'bundle.mjs');

    writeFileSync(inertiaStub, INERTIA_STUB);
    writeFileSync(widgetStub, WIDGET_STUB);
    writeFileSync(
        entry,
        `export { default as MidaMount } from ${JSON.stringify(join(root, 'resources/js/Components/Mida/MidaMount.jsx'))};\n`
            + `export { initLivePageProps, resetLivePageProps, getLivePageProps } from ${JSON.stringify(join(root, 'resources/js/lib/livePageProps.js'))};\n`
            + `export { emit, listenerCount } from ${JSON.stringify(inertiaStub)};\n`
            + `export { probe } from ${JSON.stringify(widgetStub)};\n`
    );

    await build({
        entryPoints: [entry],
        outfile: out,
        bundle: true,
        format: 'esm',
        platform: 'node',
        jsx: 'automatic',
        logLevel: 'silent',
        define: { 'import.meta.env': '{}' },
        // O React fica externo para o componente e o renderizador partilharem a
        // mesma instância (senão os hooks de um não são os do outro).
        external: ['react', 'react/jsx-runtime'],
        alias: { '@': join(root, 'resources/js'), '@inertiajs/react': inertiaStub },
        loader: { '.jsx': 'jsx', '.js': 'jsx' },
        plugins: [
            {
                name: 'stub-mida-widget',
                setup(b) {
                    b.onResolve({ filter: /(^|\/)MidaWidget$/ }, () => ({ path: widgetStub }));
                },
            },
        ],
    });

    return import(pathToFileURL(out).href);
}

const mod = await loadMidaMount();

/** A página que o Inertia entrega: só os props partilhados interessam aqui. */
const page = (props) => ({ component: 'Qualquer', url: '/', props });

const LOGIN = page({ midaEnabled: false, midaAvatar: false, midaVoice: false, midaSpeech: false });
const CEO = page({ midaEnabled: true, midaAvatar: true, midaVoice: true, midaSpeech: true });
const CONSULTOR = page({ midaEnabled: true, midaAvatar: false, midaVoice: false, midaSpeech: false });

function mount(initialPage) {
    mod.resetLivePageProps();
    mod.probe.mounts = 0;
    mod.probe.renders = 0;
    mod.probe.props = null;
    mod.initLivePageProps(initialPage);

    return render(React.createElement(mod.MidaMount));
}

/** Os props com que o MidaWidget está a ser renderizado NESTE momento. */
const caps = (tree) => {
    const node = find(tree, 'mida');
    assert.ok(node, 'o MidaWidget tem de estar montado');

    return {
        enabled: node.props.enabled,
        avatar: node.props.avatar,
        voice: node.props.voice,
        speech: node.props.speech,
    };
};

test('sem navegação nenhuma, valem os props da página carregada', () => {
    const tree = mount(LOGIN);
    assert.deepEqual(caps(tree), { enabled: false, avatar: false, voice: false, speech: false });
});

test('entrar na sessão faz aparecer a Mida sem recarregar — e sem a remontar', () => {
    const tree = mount(LOGIN);
    assert.equal(caps(tree).enabled, false, 'na página de entrada ninguém tem Mida');

    // Entrar na sessão É uma navegação Inertia: o POST /login redireciona para
    // outro URL, e o Inertia dispara `navigate` com os props da página nova.
    act(() => mod.emit('navigate', CEO));

    assert.deepEqual(
        caps(tree),
        { enabled: true, avatar: true, voice: true, speech: true },
        'a Mida tem de aparecer na navegação, não só num recarregamento completo'
    );
    // A outra metade: se a correcção tivesse sido pôr a Mida dentro do <App>,
    // ou pô-la com uma `key` por página, isto seria 2 — e a voz teria sido
    // cortada a meio da frase.
    assert.equal(mod.probe.mounts, 1, 'a Mida não pode ser remontada a cada navegação');
});

test('capacidades a mudar a cada navegação: a Mida re-renderiza, nunca remonta', () => {
    const tree = mount(CEO);
    assert.equal(mod.probe.mounts, 1);

    // Alternar CEO/consultor obriga mesmo a um render novo a cada volta — sem
    // isto o React nem chegava a tocar no componente e o teste não provava nada.
    for (let i = 0; i < 6; i += 1) {
        act(() => mod.emit('navigate', i % 2 === 0 ? CONSULTOR : CEO));
    }

    assert.deepEqual(caps(tree), { enabled: true, avatar: true, voice: true, speech: true });
    assert.equal(mod.probe.mounts, 1, 'seis navegações, uma só montagem — o avatar 3D não recomeça a entrada de ~2,6 s');
});

test('uma navegação que não muda as capacidades nem sequer re-renderiza a Mida', () => {
    const tree = mount(CEO);
    const rendersAtMount = mod.probe.renders;

    for (let i = 0; i < 5; i += 1) {
        act(() => mod.emit('navigate', CEO));
    }

    assert.deepEqual(caps(tree), { enabled: true, avatar: true, voice: true, speech: true });
    assert.equal(mod.probe.renders, rendersAtMount, 'páginas iguais, zero trabalho — o React descarta o valor repetido');
    assert.equal(mod.probe.mounts, 1);
});

test('sair e entrar com outra conta no mesmo separador dá as capacidades da conta NOVA', () => {
    const tree = mount(CEO);

    act(() => mod.emit('navigate', LOGIN)); // sair
    assert.equal(caps(tree).enabled, false, 'depois de sair a Mida desaparece');

    act(() => mod.emit('navigate', CONSULTOR)); // entrar com outra conta
    assert.deepEqual(
        caps(tree),
        { enabled: true, avatar: false, voice: false, speech: false },
        'as capacidades têm de ser as da conta nova, não as da anterior'
    );
});

test('uma visita que acaba no mesmo URL também conta (o Inertia não dispara `navigate` aí)', () => {
    // `setPage` só dispara `navigate` quando o URL final é diferente. Um
    // `redirect()->back()` acaba no mesmo URL: sem ouvir também o `success`,
    // metade das visitas passava ao lado.
    const tree = mount(LOGIN);

    act(() => mod.emit('success', CEO));

    assert.equal(caps(tree).enabled, true);
    assert.equal(mod.probe.mounts, 1);
});

test('os ouvintes do Inertia são registados uma vez só', () => {
    mount(LOGIN);
    mod.initLivePageProps(LOGIN);
    mod.initLivePageProps(CEO);

    assert.equal(mod.listenerCount('navigate'), 1);
    assert.equal(mod.listenerCount('success'), 1);
});

// ---------------------------------------------------------------- o app.jsx
// A ligação em si não se vê no teste acima: o `MidaMount` podia estar certo e o
// `app.jsx` continuar a montar o widget velho com a fotografia velha.

test('o app.jsx já não lê os props da Mida da fotografia inicial', () => {
    const src = readFileSync(join(root, 'resources/js/app.jsx'), 'utf8');

    // Alargado de propósito: NADA no app.jsx pode ler props da fotografia
    // inicial. É a forma partilhada de impedir a classe, não só esta instância
    // — o `initLivePageProps` é o único consumidor legítimo do `initialPage`.
    assert.doesNotMatch(src, /initialPage\?\.props/, 'o initialPage é a fotografia do primeiro carregamento');
    assert.match(src, /initLivePageProps\(props\?\.initialPage\)/);
    assert.match(src, /<MidaMount \/>/);
});

test('a Mida continua a ser IRMÃ do <App>, não filha dele', () => {
    const src = readFileSync(join(root, 'resources/js/app.jsx'), 'utf8');

    // É isto que deixa a voz continuar a falar através de uma navegação: dentro
    // do <App> ela seria desmontada e remontada a cada visita.
    assert.match(src, /<App \{\.\.\.props\} \/>/, 'o <App> é auto-fechado — a Mida não pode estar lá dentro');
    const app = src.indexOf('<App {...props} />');
    const mida = src.indexOf('<MidaMount />');
    assert.ok(app !== -1 && mida !== -1 && mida > app, 'a Mida é irmã do <App>, a seguir a ele');
});

test('o ponto de montagem não pode remontar a Mida por construção', () => {
    const src = readFileSync(join(root, 'resources/js/Components/Mida/MidaMount.jsx'), 'utf8');

    // Uma `key` dependente da página, ou um ramo que devolva `null` antes do
    // widget, são as duas formas fáceis de voltar a remontá-la sem dar por isso.
    assert.doesNotMatch(src, /key=\{/, 'uma key por página remontava a Mida');
    assert.doesNotMatch(src, /return null/, 'devolver null antes do widget desmontava-a');
    assert.equal((src.match(/return </g) || []).length, 1, 'um único return: sem ramos condicionais');
});
