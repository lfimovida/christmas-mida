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
import { mkdirSync, mkdtempSync, readFileSync, realpathSync, writeFileSync } from 'node:fs';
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
export const probe = { mounts: 0, unmounts: 0, renders: 0, props: null, capabilityRuns: 0, identityRuns: 0 };
export default function MidaWidget(props) {
    probe.renders += 1;
    probe.props = props;
    React.useEffect(() => { probe.mounts += 1; return () => { probe.unmounts += 1; }; }, []);
    // As MESMAS listas de dependências dos dois efeitos do widget verdadeiro
    // (ver MidaWidget.jsx). Não replicam o que os efeitos FAZEM — isso está
    // preso ao código-fonte em midaSpeechQueue.test.mjs — replicam QUANDO o
    // React decide corrê-los, que é a propriedade em causa: uma navegação não
    // pode correr nenhum deles.
    React.useEffect(() => { probe.capabilityRuns += 1; }, [props.enabled, props.voice, props.speech]);
    React.useEffect(() => { probe.identityRuns += 1; }, [props.userId]);
    return React.createElement('mida', props);
}
`;

async function loadMidaMount() {
    const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
    mkdirSync(cache, { recursive: true });
    // `realpathSync` NÃO é cosmética. Neste repositório o `node_modules` de cada
    // worktree é uma ligação, e o esbuild resolve os dois caminhos até ao mesmo
    // ficheiro por rotas diferentes: o `import` da entrada passa pelo realpath,
    // o `onResolve` do stub devolve o caminho tal e qual. Com os dois a
    // divergirem, o esbuild empacota DUAS cópias do stub (`var probe` e
    // `var probe2`) e o teste lê a que a renderização nunca toca: quatro testes
    // ficam vermelhos por `mounts 0 !== 1` — e, pior, o que compara
    // `probe.renders` compara 0 com 0 e PASSA sem nada ter sido renderizado.
    // Um teste que diz que sim sobre um componente que nunca montou é pior do
    // que um teste vermelho.
    const dir = realpathSync(mkdtempSync(join(cache, 'mida-')));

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

const LOGIN = page({ authUserId: null, midaEnabled: false, midaAvatar: false, midaVoice: false, midaSpeech: false });
const CEO = page({ authUserId: 7, midaEnabled: true, midaAvatar: true, midaVoice: true, midaSpeech: true });
const CONSULTOR = page({ authUserId: 7, midaEnabled: true, midaAvatar: false, midaVoice: false, midaSpeech: false });

// LF-100276 (adenda — Francisco, em testes, 22/09). O caso dele: CEO →
// MarketingDirector. As CAPACIDADES são as mesmas (ambos os cargos têm avatar e
// voz de origem) — só a pessoa muda. É por isso que o efeito das capacidades
// não podia apanhar isto.
const MARKETING = page({ authUserId: 12, midaEnabled: true, midaAvatar: true, midaVoice: true, midaSpeech: true });
// A MESMA pessoa noutra página. Uma navegação não pode mexer em nada.
const CEO_OUTRA_PAGINA = { ...CEO, url: '/processos', component: 'Outra' };

function mount(initialPage) {
    mod.resetLivePageProps();
    mod.probe.mounts = 0;
    mod.probe.unmounts = 0;
    mod.probe.renders = 0;
    mod.probe.props = null;
    mod.probe.capabilityRuns = 0;
    mod.probe.identityRuns = 0;
    mod.initLivePageProps(initialPage);

    const tree = render(React.createElement(mod.MidaMount));

    // A guarda contra o modo de falha silencioso: se o `probe` que o teste lê
    // não for o que a renderização tocou (duas cópias no bundle), os
    // contadores ficam a zero e as comparações entre eles passam sem nada ter
    // acontecido. Isto transforma esse caso num vermelho, aqui, com uma frase.
    assert.equal(mod.probe.mounts, initialPage.props?.suppressMidaMount ? 0 : 1, 'montagem acompanha apenas a exclusão explícita do preview');

    return tree;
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

/** Quem a Mida pensa que está autenticado NESTE momento. */
const whoami = (tree) => find(tree, 'mida').props.userId;

test('a release visual segue a página atual sem remontar e limpa ao sair', () => {
    const assets = { bust: '/mida/visual-assets/1/bust/a.glb', full: '/mida/visual-assets/1/full/b.glb' };
    const tree = mount(page({ ...CEO.props, midaVisualAssetsEnabled: true, midaVisualAssets: assets }));
    assert.deepEqual(find(tree, 'mida').props.visualAssets, assets);
    assert.equal(find(tree, 'mida').props.visualAssetsEnabled, true);

    const newer = { bust: '/mida/visual-assets/2/bust/c.glb', full: '/mida/visual-assets/2/full/d.glb' };
    act(() => mod.emit('navigate', page({ ...CEO.props, midaVisualAssetsEnabled: true, midaVisualAssets: newer })));
    assert.deepEqual(find(tree, 'mida').props.visualAssets, newer);
    assert.equal(mod.probe.mounts, 1);

    act(() => mod.emit('navigate', LOGIN));
    assert.equal(find(tree, 'mida').props.visualAssets, null);
});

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

// ------------------------------------------------- a IDENTIDADE (adenda 22/09)
// Encontrado por Francisco em testes: trocar de utilizador sem recarregar
// deixava o histórico VISÍVEL da conversa da pessoa anterior à vista. A causa é
// a mesma propriedade que se quis preservar acima — a Mida não é remontada —
// por isso o estado React dela sobrevive também a uma troca de pessoa. O que a
// remontagem limpava por acidente tem de ser limpo de propósito, e o
// discriminador tem de ser a IDENTIDADE.
//
// Estes testes prendem o discriminador. O que o widget FAZ quando ele dispara
// (limpar a transcrição, a conversa, calar-se) está preso em
// `tests/js/midaSpeechQueue.test.mjs`, na forma dos outros caminhos de saída.

test('a identidade chega ao widget e segue a página actual', () => {
    const tree = mount(LOGIN);
    assert.equal(whoami(tree), null, 'na página de entrada não há ninguém');

    act(() => mod.emit('navigate', CEO));
    assert.equal(whoami(tree), 7);
});

test('o caso do Francisco: mesmas capacidades, PESSOA diferente — a identidade muda', () => {
    const tree = mount(CEO);
    assert.deepEqual(caps(tree), { enabled: true, avatar: true, voice: true, speech: true });

    act(() => mod.emit('navigate', MARKETING));

    // As capacidades são EXACTAMENTE as mesmas: o efeito das capacidades não
    // dispara, e era por isso que a conversa ficava para trás.
    assert.deepEqual(
        caps(tree),
        { enabled: true, avatar: true, voice: true, speech: true },
        'CEO e MarketingDirector têm as mesmas capacidades — não é por aí que se distingue a pessoa'
    );
    assert.equal(whoami(tree), 12, 'a identidade é o que distingue as duas pessoas');
    assert.equal(mod.probe.mounts, 1, 'e continua a não haver remontagem');
});

test('navegar com a MESMA pessoa não corre NENHUM dos dois efeitos', () => {
    const tree = mount(CEO);
    const capabilityRunsAtMount = mod.probe.capabilityRuns;
    const identityRunsAtMount = mod.probe.identityRuns;

    for (let i = 0; i < 5; i += 1) {
        act(() => mod.emit('navigate', i % 2 === 0 ? CEO_OUTRA_PAGINA : CEO));
    }

    // A sequência do card: entrar como A, falar, navegar — nada se reinicia.
    assert.equal(whoami(tree), 7, 'cinco navegações, a mesma pessoa');
    assert.equal(mod.probe.renders, 1, 'a Mida nem chega a ser re-renderizada, quanto mais limpa');
    assert.equal(mod.probe.mounts, 1);
    // A propriedade que o #346/#347 validou com áudio real, dita aqui pelo
    // mecanismo que a decide: as listas de dependências. Nenhum dos dois
    // efeitos volta a correr, logo nem a voz é cortada nem a conversa apagada.
    assert.equal(mod.probe.capabilityRuns, capabilityRunsAtMount, 'a navegação não pode calar a Mida');
    assert.equal(mod.probe.identityRuns, identityRunsAtMount, 'nem apagar a conversa');
});

test('cada mudança corre SÓ o efeito que lhe diz respeito', () => {
    // O contrário disto é o que faria a conversa desaparecer numa mudança de
    // capacidades, ou a voz ser cortada por uma troca de pessoa já tratada.
    const tree = mount(CEO);
    const capability = () => mod.probe.capabilityRuns;
    const identity = () => mod.probe.identityRuns;
    const [capability0, identity0] = [capability(), identity()];

    // Mesma pessoa, capacidades diferentes (perdeu a voz a meio da sessão).
    act(() => mod.emit('navigate', CONSULTOR));
    assert.equal(capability(), capability0 + 1, 'as capacidades mudaram: a voz tem de ser largada');
    assert.equal(identity(), identity0, 'mas a conversa é da mesma pessoa e fica');

    // Pessoa diferente, capacidades iguais — o caso do Francisco.
    act(() => mod.emit('navigate', CEO));
    act(() => mod.emit('navigate', MARKETING));
    assert.equal(identity(), identity0 + 1, 'mudou a pessoa: a conversa tem de ser limpa');
    assert.equal(whoami(tree), 12);
});

test('sair e entrar com outra conta troca a identidade, não só as capacidades', () => {
    const tree = mount(CEO);

    act(() => mod.emit('navigate', LOGIN));
    assert.equal(whoami(tree), null);

    act(() => mod.emit('navigate', MARKETING));
    assert.equal(whoami(tree), 12);
});

test('dois utilizadores com o mesmo cargo são pessoas diferentes', () => {
    // O contrário disto — inferir a identidade das capacidades — dava a mesma
    // «pessoa» para dois CEOs, e a conversa de um ficava à vista do outro.
    const tree = mount(CEO);
    const outroCeo = page({ ...CEO.props, authUserId: 99 });

    act(() => mod.emit('navigate', outroCeo));

    assert.deepEqual(caps(tree), { enabled: true, avatar: true, voice: true, speech: true });
    assert.equal(whoami(tree), 99);
});

// ------------------------------------ páginas SEM os props partilhados (B1)
// Nem todas as páginas Inertia passam pelo `HandleInertiaRequests`. O
// `Errors/Private404` é renderizado a partir do tratador de excepções, que está
// FORA do middleware, e chega com `auth` e mais nada. Como o URL muda, o
// `navigate` dispara na mesma — e sem guarda o store publicava um mundo onde
// ninguém está autenticado e ninguém tem Mida: uma navegação a apagar a
// conversa e a cortar a voz a meio, que é precisamente o que este PR existe
// para impedir.

/** O que o tratador de excepções manda: `auth` e nada mais. */
const PRIVATE_404 = { component: 'Errors/Private404', url: '/nao-existe', props: { auth: { user: { id: 7 } } } };

test('um 404 privado não mexe em nada — nem nas capacidades nem na identidade', () => {
    const tree = mount(CEO);
    const capability0 = mod.probe.capabilityRuns;
    const identity0 = mod.probe.identityRuns;

    act(() => mod.emit('navigate', PRIVATE_404));

    assert.deepEqual(
        caps(tree),
        { enabled: true, avatar: true, voice: true, speech: true },
        'uma página sem props partilhados não é uma página sem Mida'
    );
    assert.equal(whoami(tree), 7, 'nem é uma página sem ninguém autenticado');
    assert.equal(mod.probe.capabilityRuns, capability0, 'a voz não pode ser cortada por um 404');
    assert.equal(mod.probe.identityRuns, identity0, 'nem a conversa apagada');
});

test('e sair da sessão CONTINUA a contar — a diferença é a chave, não o valor', () => {
    // Sair traz `authUserId: null`: a chave ESTÁ lá. Um teste por valor falsy
    // tratava isto como «página sem props» e deixava a Mida da pessoa anterior
    // montada — o mesmo defeito ao contrário.
    const tree = mount(CEO);

    act(() => mod.emit('navigate', LOGIN));

    assert.equal(whoami(tree), null);
    assert.equal(caps(tree).enabled, false);
});

test('o store guarda os props da última página VÁLIDA', () => {
    const tree = mount(CEO);

    act(() => mod.emit('navigate', PRIVATE_404));
    act(() => mod.emit('navigate', PRIVATE_404));

    assert.equal(mod.getLivePageProps().authUserId, 7, 'dois 404 seguidos não apagam o que se sabia');
    assert.equal(whoami(tree), 7);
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

test('o ponto de montagem só suspende o widget no preview visual explícito', () => {
    const src = readFileSync(join(root, 'resources/js/Components/Mida/MidaMount.jsx'), 'utf8');

    // Uma `key` dependente da página, ou um ramo que devolva `null` antes do
    // widget, são as duas formas fáceis de voltar a remontá-la sem dar por isso.
    assert.doesNotMatch(src, /key=\{/, 'uma key por página remontava a Mida');
    assert.doesNotMatch(src, /return null/, 'devolver null antes do widget desmontava-a');
    assert.match(src, /return suppress \? null : <MidaWidget/);
    assert.match(src, /const suppress = useLivePageFlag\("suppressMidaMount"\)/);
});

test('preview unmounts global effects; ordinary navigation preserves the widget', () => {
    const tree = mount(CEO);
    act(() => mod.emit('navigate', CEO_OUTRA_PAGINA));
    assert.equal(mod.probe.mounts, 1);
    assert.equal(mod.probe.unmounts, 0);
    act(() => mod.emit('navigate', page({ ...CEO.props, suppressMidaMount: true })));
    assert.equal(find(tree, 'mida'), null);
    assert.equal(mod.probe.unmounts, 1);
    act(() => mod.emit('navigate', CEO));
    assert.ok(find(tree, 'mida'));
    assert.equal(mod.probe.mounts, 2);
});

test('direct preview entry never mounts the global widget', () => {
    const tree = mount(page({ ...CEO.props, suppressMidaMount: true }));
    assert.equal(find(tree, 'mida'), null);
    assert.equal(mod.probe.mounts, 0);
    assert.equal(mod.probe.capabilityRuns, 0);
});

test('widget unmount invalidates pending turns, aborts streaming and releases voice', () => {
    const src = readFileSync(join(root, 'resources/js/Components/Mida/MidaWidget.jsx'), 'utf8');
    const cleanup = src.match(/useEffect\(\(\) => \(\) => \{([\s\S]*?)\}, \[releaseVoice\]\);/);
    assert.ok(cleanup);
    const generation = { current: 7 };
    let aborted = false;
    let voiceReleased = false;
    new Function('turnGenRef', 'streamAbortRef', 'releaseVoice', cleanup[1])(
        generation, { current: { abort: () => { aborted = true; } } }, () => { voiceReleased = true; }
    );
    assert.equal(generation.current, 8);
    assert.equal(aborted, true);
    assert.equal(voiceReleased, true);
    assert.match(src, /signal: controller\.signal/);
    assert.match(src, /await sendStreaming\(id, text, gen\);\s*if \(gen !== turnGenRef\.current\) return;\s*if \(!streamed\)/,
        'an unmounted stream must not send a second message through the fallback');
});
