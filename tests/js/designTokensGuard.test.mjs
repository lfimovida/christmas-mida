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
import { fileURLToPath } from 'node:url';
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
            if (r.allow?.includes(file)) continue;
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
    assert.deepEqual(all, [], `\n${all.join('\n')}\n\nRegras (LF-100369, DESIGN-proposta):\n${why}`);
});
