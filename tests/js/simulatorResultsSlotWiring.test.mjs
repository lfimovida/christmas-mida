// Review of #263/#268 (04/09) — source contract for the simulators' results slot.
//
// `simulatorResultsSlot.test.mjs` proves the pure rule, but reverting
// SimulatorHealth.jsx to the main branch left every JS test green: nothing
// checked that the components actually USE the rule. There is no DOM test
// harness in this repo (no jsdom / react-test-renderer), so this test reads the
// component sources and asserts the wiring that the pure test cannot see:
//
//   1. the old `window.scrollTo({ top: document.body.scrollHeight })` is gone
//      (it scrolled 2.3 s past the results and made the footer jump);
//   2. the slot is resolved by `resultsSlotState(...)` and renders the
//      skeleton, the error panel and the result from that single value;
//   3. `setLoading(true)` runs in exactly one place, after the validations;
//   4. every failure branch (`!response.ok` / catch) marks the slot as failed,
//      and a new submit clears the flag right before `setLoading(true)`.
//
//   node --test tests/js/simulatorResultsSlotWiring.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const dir = join(root, 'resources/js/Components/Simulator');

// Every simulator with a results slot (#263: saúde; #268: VH / VP / Acidentes Pessoais).
const CONVERTED = [
    'SimulatorHealth.jsx',
    'SimulatorVH.jsx',
    'SimulatorVP.jsx',
    'SimulatorPersonalAccidents.jsx',
];

for (const file of CONVERTED) {
    const src = readFileSync(join(dir, file), 'utf8');

    test(`${file}: no scroll to the bottom of the page`, () => {
        assert.doesNotMatch(src, /document\.body\.scrollHeight/);
    });

    test(`${file}: the slot is driven by resultsSlotState and renders all three states from it`, () => {
        assert.match(src, /resultsSlotState\(\{\s*loading,\s*failed:\s*simulationFailed,\s*isResult,\s*resultData\s*\}\)/);
        assert.match(src, /resultsSlot === "loading" && <SimulatorResultSkeleton/);
        assert.match(src, /resultsSlot === "error" && <SimulatorResultError/);
        assert.match(src, /resultsSlot === "results" &&/);
        assert.equal((src.match(/scrollIntoView\(/g) || []).length, 1, 'exactly one scrollIntoView');
    });

    test(`${file}: a new submit clears the failure flag and only then turns loading on`, () => {
        assert.match(src, /setSimulationFailed\(false\);\s*\n\s*setLoading\(true\);/);
        assert.equal((src.match(/setLoading\(true\)/g) || []).length, 1, 'loading is switched on in exactly one place');
    });

    // Post-Chrome fix of 05/09: the error panel is the skeleton with a message
    // laid over it, so it only keeps the skeleton's footprint if the slot hands
    // BOTH elements the same props (cards / variant / wrapperClassName / …).
    test(`${file}: skeleton and error panel receive identical props`, () => {
        const skeleton = src.match(/resultsSlot === "loading" && <SimulatorResultSkeleton([^>]*)\/>/);
        const error = src.match(/resultsSlot === "error" && <SimulatorResultError([^>]*)\/>/);
        assert.ok(skeleton && error, 'both slot elements are self-closing JSX tags');
        // LF-100369 D4/D14 — o painel de erro recebe ALÉM disso a saída para o
        // contacto e a mensagem do servidor; o resto tem de ser igual.
        const errorProps = error[1]
            .replace(/contact=\{simulatorFailureContact\(\{ isPublic, consultor, aboutUrl: route\("about"\) \}\)\}/, '')
            .replace(/message=\{(?:simulationError\?\.message|simulationErrorMessage) \|\| undefined\}/, '');
        assert.match(error[1], /contact=\{simulatorFailureContact\(/, 'o painel de erro leva a saída para o contacto');
        assert.equal(errorProps.replace(/\s+/g, ' ').trim(), skeleton[1].replace(/\s+/g, ' ').trim());
    });

    test(`${file}: every failure branch marks the slot as failed`, () => {
        // As duas saidas de falha do handleSubmit - a resposta nao-OK e o
        // `catch` - tem de marcar o slot como falhado.
        //
        // A assercao segue a CHAVETA de cada ramo, nao um numero de caracteres.
        // A versao anterior olhava 500 caracteres a seguir a cada
        // `setLoading(false)`: com 87 de folga, um comentario um pouco mais
        // longo dentro do ramo punha a suite vermelha com uma mensagem que nao
        // apontava a causa (revisao do #337).
        const branches = failureBranches(src);
        assert.ok(
            branches.length >= 2,
            `esperados os ramos !ok e catch, encontrados ${branches.length}`
        );
        for (const { name, body } of branches) {
            // Linhas que sao SO comentario nao contam: senao um
            // `// setSimulationFailed(true);` comentado passava por chamada.
            // (Nao apaga comentarios de fim de linha nem `//` dentro de
            // strings, que e o que se quer.)
            const code = body.replace(/^\s*\/\/.*$/gm, '');
            assert.match(code, /type:\s*'error'/, `o ramo ${name} nao avisa o utilizador`);
            assert.match(code, /setSimulationFailed\(true\)/, `o ramo ${name} nao marca setSimulationFailed(true)`);
        }
    });
}

test('SimulatorHealth.jsx: an HTTP error shows the server message next to the contact option', () => {
    const src = readFileSync(join(dir, 'SimulatorHealth.jsx'), 'utf8');
    const responseError = failureBranches(src).find(({ name }) => name === '!response.ok');
    assert.match(responseError?.body ?? '', /const errorMessage = result\.error[^\n]*\n\s*setSimulationErrorMessage\(errorMessage\)/);
    assert.match(src, /<SimulatorResultError message=\{simulationErrorMessage \|\| undefined\} contact=\{simulatorFailureContact\(/);
});

// Post-Chrome fix of 05/09 (#268): the skeleton must sit in the result's own
// box. Measured on lf-staging-pr268: VH / VP wrap the result in `mt-4 md:mt-8`
// + `lg:px-40` the skeleton lacked (heading 123 → 160 / 128 px on the swap);
// Acidentes Pessoais swapped a blue 3+1 skeleton for a white 4-column card
// under a full-page Loader overlay (read as a flash).
// LF-285: the VH result block moved into PrintableVHResult (printed on its own
// by useReactToPrint, like VP), so the wrapper to match is that component's
// root. `print:` utilities only apply under @media print and are ignored here.
test('SimulatorVH.jsx: the skeleton wrapper is the result block wrapper, heading spacing included', () => {
    const src = readFileSync(join(dir, 'SimulatorVH.jsx'), 'utf8');
    assert.match(src, /resultsSlot === "results" && \(\s*<PrintableVHResult\s+ref=\{printRef\}/, 'result block is PrintableVHResult');
    const printable = readFileSync(join(dir, 'PrintableVHResult.jsx'), 'utf8');
    const result = printable.match(/ref=\{ref\}\s*className="([^"]+)"/);
    assert.ok(result, 'PrintableVHResult root wrapper found');
    const screenClasses = result[1].split(/\s+/).filter((c) => !c.startsWith('print:')).join(' ');
    const props = src.match(/const resultsSlotProps = \{([\s\S]*?)\};/)[1];
    assert.match(props, new RegExp(`wrapperClassName: "${screenClasses.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}"`));
    assert.match(props, /headingClassName: "mt-4 md:mt-8 pl-2 md:pl-4"/);
    assert.match(props, /align: "left"/);
});

test('SimulatorVP.jsx: the skeleton wrapper carries the mt-8 / pb-12 spacing and PrintableVPResult padding', () => {
    const src = readFileSync(join(dir, 'SimulatorVP.jsx'), 'utf8');
    assert.match(src, /resultsSlot === "results" && \(\s*<div className="mt-8 pb-12">/);
    const printable = readFileSync(join(dir, 'PrintableVPResult.jsx'), 'utf8');
    // LF-100369 G2: saíram `from-lf-blue to-lf-light-blue` (classes que não existem).
    const outer = printable.match(/className="(pt-8 md:pt-16 lg:pt-32 px-4 md:px-8 lg:px-40 bg-gradient-to-br)"/);
    assert.ok(outer, 'PrintableVPResult outer classes found');
    const props = src.match(/const resultsSlotProps = \{([\s\S]*?)\};/)[1];
    assert.match(props, new RegExp(`wrapperClassName: "mt-8 mb-12 ${outer[1]}"`));
    assert.match(props, /align: "left"/);
});

test('SimulatorPersonalAccidents.jsx: card variant with 4 shapes and the result h2, no Loader overlay', () => {
    const src = readFileSync(join(dir, 'SimulatorPersonalAccidents.jsx'), 'utf8');
    assert.match(src, /const resultsSlotProps = \{ variant: "card", cards: 4, title: "Resultado da Simulação - Acidentes Pessoais" \};/);
    assert.match(src, /<h2 className="text-xl md:text-2xl font-bold text-primary mb-6">\s*Resultado da Simulação - Acidentes Pessoais/);
    assert.doesNotMatch(src, /<Loader/);
    assert.doesNotMatch(src, /import Loader/);
    // The card skeleton uses the same h2 classes as the result.
    const skeleton = readFileSync(join(dir, 'SimulatorResultSkeleton.jsx'), 'utf8');
    assert.match(skeleton, /<h2 className="text-xl md:text-2xl font-bold text-primary mb-6">\{title\}<\/h2>/);
});

// Post-Chrome fix of 05/09 (#263): the error panel used to be its own section
// with `min-h-[70vh]` (537 px at 768 tall) replacing a 768–1176 px skeleton —
// the slot shrank and the footer entered the viewport (CLS 0.051 / 0.025 /
// 0.142). It must now BE the skeleton (same wrapper, cards, grid) with the
// message laid over the shapes, and forward every layout prop it receives.
test('SimulatorResultError renders SimulatorResultSkeleton and owns no box of its own', () => {
    const src = readFileSync(join(dir, 'SimulatorResultError.jsx'), 'utf8');
    assert.match(src, /import SimulatorResultSkeleton from "\.\/SimulatorResultSkeleton"/);
    assert.match(src, /<SimulatorResultSkeleton \{\.\.\.skeletonProps\} error=\{message\} contact=\{contact\} \/>/);
    assert.doesNotMatch(src, /min-h-/);
    assert.doesNotMatch(src, /className=/);
});

test('SimulatorResultSkeleton takes its classes from resultSkeletonClasses and overlays the error panel', () => {
    const src = readFileSync(join(dir, 'SimulatorResultSkeleton.jsx'), 'utf8');
    assert.match(src, /resultSkeletonClasses\(\{ variant, align, wrapperClassName, headingClassName, error: Boolean\(error\) \}\)/);
    assert.match(src, /role="alert" className="absolute inset-0/);
    // The two variants render the same outer element from the same class hook.
    assert.equal((src.match(/<section \{\.\.\.live\} className=\{c\.wrapper\}>/g) || []).length, 2);
});

/**
 * Os ramos de falha do handleSubmit, cada um delimitado pelas suas chavetas:
 *  - `if (!response.ok || !result.success) { ... }`
 *  - `catch (error) { ... }`
 *
 * Delimitar pelo bloco (e nao por N caracteres) e o que torna a assercao
 * estavel quando o corpo do ramo cresce - um comentario a mais deixou de ser
 * um teste vermelho enganador.
 */
function failureBranches(src) {
    const found = [];
    const openers = [
        // A condicao pode ter parenteses aninhados - `if (!response.ok ||
        // (result.success === false))` - por isso procura-se a PALAVRA e
        // salta-se para a chaveta do bloco, em vez de tentar apanhar a
        // condicao inteira com uma expressao regular.
        ['!response.ok', /if \(!response\.ok/g],
        ['catch', /\}\s*catch\s*\(/g],
    ];

    for (const [name, pattern] of openers) {
        for (const match of src.matchAll(pattern)) {
            const brace = src.indexOf('{', match.index + match[0].length);
            if (brace === -1) continue;
            found.push({ name, body: blockAt(src, brace) });
        }
    }

    return found.filter(({ body }) => /setLoading\(false\)/.test(body));
}

/** O texto do bloco que comeca na chaveta em `start`, contando chavetas. */
function blockAt(src, start) {
    let depth = 0;
    for (let i = start; i < src.length; i += 1) {
        if (src[i] === '{') depth += 1;
        else if (src[i] === '}') {
            depth -= 1;
            if (depth === 0) return src.slice(start, i + 1);
        }
    }

    return src.slice(start);
}
