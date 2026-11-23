// LF-100369 F7 — a guarda da paleta e das formas (DESIGN-proposta §1, §4, §5)
// e dos overlays (B4).
//
// O PR 2 do LF-100369 levou o código a: neutros só da escala `neutral`, zero
// `[#hex]` em classes, 4 raios (none, lg, 2xl, full), 2 sombras (sm, lg) e
// nenhum overlay `fixed inset-0` feito à mão fora dos primitivos (Modal,
// ui/dialog, ui/sheet). Sem esta guarda, o próximo `text-gray-500` ou
// `bg-[#E2A90C]` voltava a entrar sem ninguém dar por isso — foi assim que se
// chegou a 79 hexadecimais e 30 cinzentos.
//
// Lê cada ficheiro de resources/js com o parser do babel e olha só para
// literais de string e de template (onde vivem as classes): comentários e
// código comentado não contam.
//
// Correr: `node tests/js/designTokensGuard.test.mjs`.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join, relative, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { createRequire } from 'node:module';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');
const require = createRequire(join(root, 'package.json'));
const { parse } = require('@babel/parser');
const traverse = require('@babel/traverse').default;

const B = `(?:^|[\\s"'\`{(])`; // início de uma classe
const V = `(?:[a-z0-9-]+:|\\[[^\\]\\s]+\\]:)*`; // variantes (hover:, sm:, [&…]:)
const E = `(?=$|[\\s"'\`})])`; // fim de uma classe

export const RULES = [
    {
        id: 'cinzento-fora-da-escala',
        why: 'neutros só da escala `neutral` (gray/slate/zinc/stone não)',
        re: new RegExp(`${B}${V}-?(?:bg|text|border(?:-[trblxy])?|ring|ring-offset|divide|outline|from|via|to|placeholder|fill|stroke|decoration|caret|accent)-(?:gray|slate|zinc|stone)-\\d{2,3}`),
    },
    {
        id: 'hexadecimal-em-classe',
        why: 'cor por token (`accent`, `neutral-*`, `brand.*`…), nunca `[#…]`',
        re: new RegExp(`${B}${V}[a-z-]+-\\[#[0-9A-Fa-f]{3,8}\\]`),
    },
    {
        id: 'raio-fora-dos-4',
        why: 'raios: rounded-none, -lg, -2xl, -full (com ou sem lado)',
        re: new RegExp(`${B}${V}rounded(?:-(?:t|b|l|r|tl|tr|bl|br|s|e|ss|se|es|ee))?(?:-(?:sm|md|xl|3xl|\\[(?!inherit)[^\\]]+\\]))?${E}`),
    },
    {
        id: 'sombra-fora-das-2',
        why: 'sombras: shadow-sm (cartões), shadow-lg (flutuantes), shadow-none',
        re: new RegExp(`${B}${V}shadow(?:-(?:md|xl|2xl|inner|below|right))?${E}`),
    },
    {
        id: 'modo-escuro',
        why: 'não há modo escuro: classes `dark:` não fazem nada',
        re: new RegExp(`${B}(?:[a-z0-9-]+:)*dark:[a-z]`),
    },
    {
        // LF-101048 — vermelho/âmbar/verde/azul… do Tailwind ao lado dos
        // tokens de estado: o mesmo «erro» ou «pago» em vários tons, e um tom
        // que desce abaixo de 4,5:1 sem ninguém ver. Cor de estado por
        // significado (DESIGN.md §1.3); a baseline só encolhe.
        id: 'cor-do-tailwind-fora-dos-tokens',
        why: 'cor de estado por significado (DESIGN.md §1.3): `fg-negative`/`danger`, `fg-caution`/`warning`, `fg-positive`/`success`, `fg-info`/`info`, `accent`; nunca red/amber/green/blue/… do Tailwind',
        re: new RegExp(`${B}${V}-?(?:bg|text|border(?:-[trblxyse])?|ring|ring-offset|divide|outline|from|via|to|placeholder|fill|stroke|decoration|caret|accent|shadow)-(?:red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose)-\\d{2,3}`),
        // Os primitivos e o mapa de estados são onde a tradução vive.
        allow: ['resources/js/Components/ui/', 'resources/js/lib/statusStyles.js'],
    },
    {
        id: 'overlay-feito-a-mao',
        why: 'overlays pelo `Components/Modal` ou `ui/dialog`/`ui/sheet` (diálogo, Tab preso, Esc, foco devolvido)',
        re: /(?:^|[\s"'`])fixed(?=\s)(?=.*(?:^|\s)inset-0(?:\s|$|["'`]))|(?:^|[\s"'`])inset-0\s+(?:[^"'`]*\s)?fixed(?:\s|$|["'`])/,
        // Os primitivos (onde o overlay É o diálogo acessível), o lightbox
        // (é o Content do Radix Dialog) e o palco de ecrã inteiro da Mida
        // (não é um modal: é a própria aplicação da Mida, com foco próprio).
        allow: [
            'resources/js/Components/Modal.jsx',
            'resources/js/Components/ui/dialog.jsx',
            'resources/js/Components/ui/sheet.jsx',
            'resources/js/Components/ImageLightbox.jsx',
            'resources/js/Components/Mida/MidaWidget.jsx',
            // Main, depois de 27/09: o AskDialog (LF-100384) já é um Dialog do
            // Radix (o overlay é o Overlay dele, com foco preso e Esc).
            'resources/js/Components/AskDialog.jsx',
            // LF-100391: a janela «Novo ticket» vive no AuthenticatedLayout e
            // não importa o Dialog do Headless UI de propósito (o layout é
            // montado sem DOM em vários testes de páginas). Tem role=dialog e
            // aria-modal; Tab preso e Esc ficam para um card próprio.
            'resources/js/Components/Tickets/NewTicketModal.jsx',
            // LF-1553: a visita guiada é o seu próprio diálogo (role=dialog,
            // aria-modal, Tab preso, Esc salta, foco devolvido); a camada
            // inset-0 só apanha os cliques à volta do destaque.
            'resources/js/Components/GuidedTour/GuidedTour.jsx',
        ],
    },
];

/** Devolve [{rule, line, text}] para o código-fonte dado. */
export function violations(src, file = '') {
    const ast = parse(src, { sourceType: 'module', plugins: ['jsx'], errorRecovery: true });
    const out = [];
    const check = (node) => {
        const text = src.slice(node.start, node.end);
        for (const r of RULES) {
            if (r.allow?.some((a) => (a.endsWith('/') ? file.startsWith(a) : a === file))) continue;
            if (r.re.test(text)) out.push({ rule: r.id, line: node.loc.start.line, text: text.slice(0, 120) });
        }
    };
    traverse(ast, { StringLiteral: (p) => check(p.node), TemplateElement: (p) => check(p.node) });
    return out;
}

function walk(d, acc = []) {
    for (const f of readdirSync(d)) {
        const p = join(d, f);
        if (statSync(p).isDirectory()) walk(p, acc);
        else if (/\.(jsx?|mjs)$/.test(f)) acc.push(p);
    }
    return acc;
}

// ── Âncora positiva: o detector apanha cada defeito ─────────────────────────
// Sem isto, uma regex partida dava «0 violações» e a guarda passava calada.
const BAD = {
    'cinzento-fora-da-escala': ['<p className="mt-2 text-gray-500" />', '<div className={`p-2 hover:bg-slate-100`} />'],
    'hexadecimal-em-classe': ['<b className="text-[#E2A90C] font-bold" />', 'const c = "hover:bg-[#C9970B]";'],
    'raio-fora-dos-4': ['<div className="rounded p-2" />', '<div className="rounded-3xl" />', '<i className="sm:rounded-t-xl" />', '<i className="rounded-md" />'],
    'sombra-fora-das-2': ['<div className="shadow-xl" />', '<div className="hover:shadow-md p-2" />', '<div className="shadow" />'],
    'modo-escuro': ['<div className="bg-white dark:bg-neutral-900" />'],
    'cor-do-tailwind-fora-dos-tokens': ['<p className="text-red-700 font-bold" />', '<div className={`p-2 hover:bg-emerald-50`} />', '<i className="sm:border-l-amber-300" />', '<b className="bg-blue-600/20" />', '<s className="from-purple-500 to-white" />'],
    'overlay-feito-a-mao': ['<div className="fixed inset-0 z-50 bg-black/50" />', '<div className="z-40 inset-0 fixed" />'],
};
const GOOD = [
    '<div className="rounded-2xl shadow-sm bg-white text-neutral-600" />',
    '<div className="rounded-t-2xl rounded-full rounded-lg rounded-none hover:shadow-lg shadow-none" />',
    '<div className="h-full w-full rounded-[inherit]" />',
    '<div className="transition-shadow drop-shadow-md" />',
    '<div className="fixed bottom-0 inset-x-0" />',
    '// text-gray-500 rounded-3xl num comentário não conta',
    'const cor = "#E6E6E6"; // estilo inline, não é classe',
    '<p className="text-fg-negative bg-surface-positive-subtle border-status-caution text-danger bg-success-light ring-info" />',
    '<p className="text-red bg-green-text" />',
    '// text-red-700 num comentário não conta',
];

test('âncora: o detector apanha cada defeito, um a um', () => {
    for (const [rule, samples] of Object.entries(BAD)) {
        for (const s of samples) {
            const found = violations(s).map((v) => v.rule);
            assert.ok(found.includes(rule), `«${s}» devia dar ${rule} (deu ${found.join(', ') || 'nada'})`);
        }
    }
});

test('âncora: o que a proposta permite não é apanhado', () => {
    for (const s of GOOD) assert.deepEqual(violations(s), [], `«${s}» não devia dar violação`);
});

test('resources/js segue a paleta e as formas da proposta, e não tem overlays feitos à mão', () => {
    const files = walk(join(root, 'resources', 'js'));
    assert.ok(files.length > 400, `premissa: a varredura viu os ficheiros (${files.length})`);
    const all = [];
    for (const f of files) {
        const rel = relative(root, f).split('\\').join('/');
        for (const v of violations(readFileSync(f, 'utf8'), rel)) all.push(`${rel}:${v.line} [${v.rule}] ${v.text}`);
    }
    const why = RULES.map((r) => `  ${r.id}: ${r.why}`).join('\n');
    // Código do main posterior a 07/10 que este PR não re-estiliza (ver o
    // _comment do ficheiro): sai da conta por ficheiro+regra+texto, sem a
    // linha (que muda a cada edição). Multiconjunto: duas ocorrências iguais
    // precisam de duas entradas.
    const baseline = JSON.parse(readFileSync(join(here, 'fixtures', 'designTokensGuard.main-baseline.json'), 'utf8')).entries;
    const left = new Map();
    for (const b of baseline) left.set(b, (left.get(b) || 0) + 1);
    const fresh = [];
    for (const a of all) {
        const key = a.replace(/^([^:]+):\d+ /, '$1 ');
        if (left.get(key) > 0) left.set(key, left.get(key) - 1);
        else fresh.push(a);
    }
    const stale = [...left].filter(([, n]) => n > 0).map(([k]) => k);
    assert.deepEqual(fresh, [], `\n${fresh.join('\n')}\n\nRegras (LF-100369, DESIGN-proposta):\n${why}`);
    assert.deepEqual(stale, [], `Já não existem: apaga-as de tests/js/fixtures/designTokensGuard.main-baseline.json\n${stale.join('\n')}`);
});

// ── Variantes do Button que existem (revisão rev-a do PR 2) ─────────────────
// A renomeação default/outline/destructive → dark/secondary/danger deixou um
// `variant={activo ? 'default' : 'outline'}` para trás: o cva não conhece o
// nome, o botão fica sem cor nenhuma e o filtro de datas das comissões deixou
// de mostrar qual estava activo. Um nome de variante que não existe falha aqui.
const BUTTON_VARIANTS = ['primary', 'secondary', 'dark', 'danger', 'ghost', 'link'];
const BUTTON_SIZES = ['sm', 'md', 'lg', 'icon'];

export function unknownButtonProps(src) {
    const ast = parse(src, { sourceType: 'module', plugins: ['jsx'], errorRecovery: true });
    let local = null;
    for (const n of ast.program.body) {
        if (n.type === 'ImportDeclaration' && /(^|\/)ui\/button$/.test(n.source.value)) {
            for (const sp of n.specifiers) if (sp.imported?.name === 'Button') local = sp.local.name;
        }
    }
    if (!local) return [];
    const out = [];
    traverse(ast, {
        JSXAttribute(p) {
            const el = p.parentPath.node.name;
            if (el.type !== 'JSXIdentifier' || el.name !== local) return;
            const prop = p.node.name.name;
            const allowed = prop === 'variant' ? BUTTON_VARIANTS : prop === 'size' ? BUTTON_SIZES : null;
            if (!allowed || !p.node.value) return;
            const check = (node) => { if (!allowed.includes(node.value)) out.push(`${prop}="${node.value}" (linha ${node.loc.start.line})`); };
            // só os literais que podem SER o valor (não os de uma comparação)
            const results = (e) => {
                if (!e) return [];
                if (e.type === 'StringLiteral') return [e];
                if (e.type === 'JSXExpressionContainer') return results(e.expression);
                if (e.type === 'ConditionalExpression') return [...results(e.consequent), ...results(e.alternate)];
                if (e.type === 'LogicalExpression') return e.operator === '&&' ? results(e.right) : [...results(e.left), ...results(e.right)];
                return [];
            };
            results(p.node.value).forEach(check);
        },
    });
    return out;
}

test('âncora: uma variante ou tamanho que o Button não tem é apanhado', () => {
    const src = `import { Button } from "@/Components/ui/button";
        export default () => <><Button variant={on ? 'default' : 'outline'} size="default" /><Button variant="primary" size="sm" /></>;`;
    assert.deepEqual(unknownButtonProps(src).map((x) => x.split(' ')[0]), ['variant="default"', 'variant="outline"', 'size="default"']);
});

test('resources/js: todos os <Button> usam variantes e tamanhos que existem', () => {
    const bad = [];
    for (const f of walk(join(root, 'resources', 'js'))) {
        for (const v of unknownButtonProps(readFileSync(f, 'utf8'))) bad.push(`${relative(root, f)}: ${v}`);
    }
    assert.deepEqual(bad, []);
});

// ── Tokens 2.0 (LF-100710, Plataforma 2.0 A1) ───────────────────────────────
// As cores vivem em design-tokens.js; o DESIGN.md lista os tokens 2.0 que
// existem. Estes testes impedem as duas coisas de se afastarem, e impedem que
// um alias antigo desapareça enquanto há código que o usa.
const tokens = await import(pathToFileURL(join(root, 'design-tokens.js')).href);

const flatten = (group) => Object.entries(group).flatMap(([name, v]) =>
    Object.keys(v).map((k) => (k === 'DEFAULT' ? name : `${name}-${k}`)));

test('DESIGN.md lista exatamente os tokens 2.0 de design-tokens.js', () => {
    const md = readFileSync(join(root, 'DESIGN.md'), 'utf8');
    const block = md.split('<!-- tokens-2.0:start -->')[1]?.split('<!-- tokens-2.0:end -->')[0];
    assert.ok(block, 'DESIGN.md perdeu os marcadores <!-- tokens-2.0:start/end -->');
    // Nome e valor: `| \`fg-primary\` | text/primary | #201E1D | … |`.
    const documented = [...block.matchAll(/^\|\s*`([a-z0-9-]+)`\s*\|[^|]*\|\s*(#[0-9A-Fa-f]{6,8})\s*\|/gm)]
        .map((m) => `${m[1]} ${m[2].toUpperCase()}`).sort();
    const code = Object.entries(tokens.semantic).flatMap(([g, v]) =>
        Object.entries(v).map(([k, val]) => `${k === 'DEFAULT' ? g : `${g}-${k}`} ${val.toUpperCase()}`)).sort();
    assert.ok(code.length > 50, `premissa: os tokens 2.0 foram lidos (${code.length})`);
    assert.deepEqual(documented, code);
});

test('os nomes antigos continuam lá como aliases (nenhum ecrã perde a cor)', () => {
    assert.deepEqual(Object.keys(tokens.legacy).sort(),
        ['accent', 'danger', 'error', 'info', 'neutral', 'primary', 'secondary', 'success', 'warning', 'white']);
    assert.deepEqual(Object.keys(tokens.legacy.neutral).sort(), ['100', '200', '300', '400', '50', '500', '600', '700', '800', '900', '950']);
    assert.deepEqual(Object.keys(tokens.legacy.accent).sort(), ['DEFAULT', 'foreground', 'hover', 'ink', 'light']);
    // Os grupos 2.0 não pisam nenhum nome antigo.
    for (const g of Object.keys(tokens.semantic)) assert.ok(!(g in tokens.legacy), `${g} colide com um alias antigo`);
});

test('os neutros são todos da escala quente do 2.0 (nada de cinzento frio de volta)', () => {
    const warm = new Set(Object.values(tokens.warmNeutral));
    const cinzas = [
        ...Object.values(tokens.legacy.neutral),
        ...Object.values(tokens.legacy.primary),
        ...Object.values(tokens.legacy.secondary),
    ];
    for (const c of cinzas) assert.ok(warm.has(c), `${c} não é da escala quente`);
});

test('o dourado e as cores de estado não mudaram no A1 (só os neutros)', () => {
    // Mudam nos cards seguintes do épico LF-1680, atrás de uma flag: quem as
    // mudar atualiza este teste e o DESIGN.md no mesmo PR.
    const { accent, success, warning, error, danger, info } = tokens.legacy;
    assert.deepEqual({ ...accent, foreground: undefined }, { DEFAULT: '#EAB849', hover: '#D4A43F', light: '#F8E9B8', ink: '#7A5B00', foreground: undefined });
    assert.deepEqual({ success, warning, error, danger, info }, {
        success: { DEFAULT: '#15803D', light: '#DCFCE7' },
        warning: { DEFAULT: '#C2410C', light: '#FFEDD5' },
        error: { DEFAULT: '#B91C1C', light: '#FEE2E2' },
        danger: { DEFAULT: '#B91C1C', hover: '#991B1B', light: '#FEE2E2' },
        info: { DEFAULT: '#1D4ED8', light: '#DBEAFE' },
    });
});

test('a imagem Docker copia todos os ficheiros que o tailwind.config.js importa', () => {
    // Sem o COPY, o `npm run build` do Dockerfile falha (MODULE_NOT_FOUND) e
    // nenhum deploy constrói; nem esta guarda nem o job de PR constroem a imagem.
    const cfg = readFileSync(join(root, 'tailwind.config.js'), 'utf8');
    const locais = [...cfg.matchAll(/from\s+["']\.\/([^"']+)["']/g)].map((m) => m[1]);
    assert.ok(locais.includes('design-tokens.js'), 'premissa: o config importa design-tokens.js');
    const copies = readFileSync(join(root, 'Dockerfile'), 'utf8').split('\n').filter((l) => /^COPY\s/.test(l)).join(' ');
    for (const f of locais) assert.match(copies, new RegExp(`\\s${f.replace('.', '\\.')}(\\s|$)`), `Dockerfile não copia ${f}`);
});

// ── Componentes 2.0 só com tokens 2.0 (LF-1682, A3) ─────────────────────────
// Components/ui/v2 é a base da 2.0: cor só pelos grupos 2.0 (surface, fg,
// line, action, status, chart, icon). Um `text-neutral-600`, `bg-accent` ou
// `text-green-700` aqui volta a amarrar a 2.0 aos nomes antigos.
// (Nas âncoras, cada amostra é uma atribuição: uma string solta no topo de um
// programa é uma «directive» para o babel, não um StringLiteral.)
const PALETAS_PROIBIDAS = 'slate|gray|zinc|neutral|stone|red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose|black|white|primary|secondary|accent|success|warning|error|danger|info|brand';
const COR_ANTIGA = new RegExp(`^-?(?:bg|text|border(?:-[trblxyse])?|ring|ring-offset|divide|outline|from|via|to|fill|stroke|decoration|placeholder|caret|accent|shadow)-(?:${PALETAS_PROIBIDAS})(?:-|/|$)`);

export function legacyColourClasses(src) {
    const ast = parse(src, { sourceType: 'module', plugins: ['jsx'], errorRecovery: true });
    const out = [];
    const check = (node) => {
        for (const raw of src.slice(node.start, node.end).replace(/^[`'"]|[`'"]$/g, '').split(/\s+/)) {
            // Variantes: hover:, sm:, [&_svg]:, data-[state=open]:, min-[400px]:,
            // group-hover/row:; e o `!` de important.
            const cls = raw.replace(/^(?:\*:|[a-z0-9-]*(?:\[[^\]\s]+\])?(?:\/[a-z0-9-]+)?:)*!?/, '');
            if (COR_ANTIGA.test(cls)) out.push(`${raw} (linha ${node.loc.start.line})`);
        }
    };
    traverse(ast, { StringLiteral: (p) => check(p.node), TemplateElement: (p) => check(p.node) });
    return out;
}

test('âncora: cores antigas ou da paleta do Tailwind são apanhadas; tokens 2.0 não', () => {
    for (const s of ['"text-neutral-600"', '"hover:bg-accent"', '"focus-visible:ring-primary"', '"text-green-700"', '"bg-white"', '"border-t-neutral-200"', '"bg-black/50"', '"data-[state=open]:bg-white"', '"aria-[current=page]:bg-accent"', '"group-hover/row:text-neutral-600"', '"!bg-white"', '"hover:!text-red-500"', '"supports-[backdrop-filter]:bg-white/80"', '"min-[400px]:text-neutral-500"', '"*:bg-white"']) {
        assert.equal(legacyColourClasses(`c = ${s}`).length, 1, `«${s}» devia ser apanhada`);
    }
    for (const s of ['"bg-surface-raised text-fg-primary border-line-subtle"', '"hover:bg-action-secondary-hover ring-fg-primary ring-offset-surface-raised"', '"text-xs text-center border ring-2 shadow-sm outline-none"', '"stroke-status-positive bg-status-accent"', '"data-[state=active]:bg-surface-raised group-hover/row:text-fg-primary !text-fg-secondary"']) {
        assert.deepEqual(legacyColourClasses(`c = ${s}`), [], `«${s}» não devia ser apanhada`);
    }
});

test('Components/ui/v2 usa só tokens 2.0', () => {
    const dir = join(root, 'resources', 'js', 'Components', 'ui', 'v2');
    const files = walk(dir);
    assert.ok(files.length >= 5, `premissa: os componentes 2.0 foram vistos (${files.length})`);
    const bad = files.flatMap((f) => legacyColourClasses(readFileSync(f, 'utf8')).map((v) => `${relative(root, f)}: ${v}`));
    assert.deepEqual(bad, []);
});
