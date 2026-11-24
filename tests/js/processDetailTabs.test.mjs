// LF-100369 F6 — separadores do detalhe do processo: quais existem, qual abre,
// e para onde salta quem aponta para uma secção.
//
// Âncora positiva: com `?tab=documentos` e o separador disponível, abre em
// Documentos; o aviso «titular X» leva a Titulares.
// Mutação experimentada: em `tabFromSearch`, trocar
//   `wanted && available.includes(wanted) ? wanted : first`
// por `wanted || first` → vermelho em «um separador que não existe aqui cai no
// primeiro» (`?tab=bancos` num processo sem bancos devolvia 'bancos', e a
// página abria num separador sem conteúdo nem gatilho).
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

import { createRequire } from 'node:module';
import {
    DETAIL_TABS,
    availableDetailTabs,
    tabFromSearch,
    tabFromHash,
    effectiveTab,
    tabForSection,
    urlWithTab,
    initialDetailTab,
    detailTabHref,
} from '../../resources/js/lib/processDetailTabs.js';

const all = availableDetailTabs({ holders: true, documents: true, banks: true });

test('com tudo disponível, a ordem é Resumo → Titulares → Documentos → Bancos → Notas', () => {
    assert.deepEqual(all, ['resumo', 'titulares', 'documentos', 'bancos', 'notas']);
});

test('Resumo e Notas existem sempre; os outros só com conteúdo', () => {
    assert.deepEqual(availableDetailTabs({ holders: false, documents: false, banks: false }), ['resumo', 'notas']);
});

test('?tab= abre o separador pedido (âncora positiva)', () => {
    assert.equal(tabFromSearch('?tab=documentos&from=gc', all), 'documentos');
});

test('sem ?tab= abre o primeiro', () => {
    assert.equal(tabFromSearch('', all), 'resumo');
    assert.equal(tabFromSearch('?from=gc&filter=3', all), 'resumo');
});

test('um separador que não existe aqui cai no primeiro', () => {
    const semBancos = availableDetailTabs({ holders: true, documents: true, banks: false });
    assert.equal(tabFromSearch('?tab=bancos', semBancos), 'resumo');
    assert.equal(tabFromSearch('?tab=qualquer', all), 'resumo');
});

test('o separador ativo que desaparece (live-sync) cai no primeiro', () => {
    assert.equal(effectiveTab('bancos', ['resumo', 'notas']), 'resumo');
    assert.equal(effectiveTab('notas', ['resumo', 'notas']), 'notas');
});

test('os saltos dos avisos do topo vão para o separador da secção', () => {
    assert.equal(tabForSection('holder-123', all), 'titulares');
    assert.equal(tabForSection('docs-request-section', all), 'documentos');
    assert.equal(tabForSection('assignment-section', all), 'resumo');
});

test('o sino abre #conversa-whatsapp no separador das notas (LF-1462)', () => {
    assert.equal(tabFromHash('#conversa-whatsapp', all), 'notas');
    assert.equal(tabFromHash('#property-docs-section', all), 'documentos');
    assert.equal(tabFromHash('', all), null, 'sem âncora, decide o ?tab=');
    assert.equal(tabFromHash('#outra-coisa', all), null);
});

test('secção desconhecida ou separador ausente → não muda de separador', () => {
    assert.equal(tabForSection('outra-coisa', all), null);
    assert.equal(tabForSection('holder-5', ['resumo', 'notas']), null);
    assert.equal(tabForSection('holder-', all), null);
});

test('o URL guarda o separador sem tocar nos outros parâmetros', () => {
    const href = 'https://lf.test/processos/detalhe/9?from=gc&filter=3';
    const withTab = new URL(urlWithTab(href, 'bancos', all));
    assert.equal(withTab.searchParams.get('tab'), 'bancos');
    assert.equal(withTab.searchParams.get('from'), 'gc');
    assert.equal(withTab.searchParams.get('filter'), '3');
    // O primeiro é o de omissão: sai do URL.
    const back = new URL(urlWithTab(withTab.toString(), 'resumo', all));
    assert.equal(back.searchParams.has('tab'), false);
    assert.equal(back.searchParams.get('from'), 'gc');
});

// Ligação: o módulo só protege alguma coisa se a página o usar — o separador
// inicial vem do URL, os painéis ficam montados (estado, uploads e polling
// sobrevivem à troca) e os saltos passam por tabForSection.
// LF-100389 (D3): the tab state lives in one hook shared by every detail page.
const hookSrc = readFileSync(fileURLToPath(new URL('../../resources/js/lib/useDetailTab.js', import.meta.url)), 'utf8');
const detailSrc = readFileSync(
    fileURLToPath(new URL('../../resources/js/Pages/ProcessManagement/Detail.jsx', import.meta.url)),
    'utf8',
);

test('Detail.jsx: separador inicial lido do URL (âncora do sino, depois ?tab=)', () => {
    assert.match(detailSrc, /useDetailTab\(detailTabs, \{ fromHash: tabFromHash \}\)/);
    assert.match(hookSrc, /initialDetailTab\(window\.location\.search, window\.location\.hash, available, fromHash\)/);
});

test('o separador inicial do crédito não muda com a peça partilhada: âncora, depois ?tab=, depois o primeiro', () => {
    assert.equal(initialDetailTab('?tab=bancos', '#conversa-whatsapp', all, tabFromHash), 'notas');
    assert.equal(initialDetailTab('?tab=bancos', '', all, tabFromHash), 'bancos');
    assert.equal(initialDetailTab('?tab=bancos', '#nada', all, tabFromHash), 'bancos');
    assert.equal(initialDetailTab('', '', all, tabFromHash), 'resumo');
    assert.equal(initialDetailTab('?tab=bancos', '#conversa-whatsapp', all), 'bancos', 'a page without an anchor rule reads only ?tab=');
});

test('o URL do separador: igual ao de antes; ao escolher um separador, a âncora sai (U17)', () => {
    const href = 'https://x.test/processos/9?a=1#conversa-whatsapp';
    assert.equal(detailTabHref(href, 'bancos', all), urlWithTab(href, 'bancos', all));
    assert.equal(detailTabHref(href, 'bancos', all, { dropHash: true }), 'https://x.test/processos/9?a=1&tab=bancos');
    assert.equal(detailTabHref('https://x.test/processos/9?tab=bancos', 'resumo', all, { dropHash: true }), 'https://x.test/processos/9');
});

// Revisões rev-c/rev-d: o ?tab= tem de ir pelo router do Inertia; com o
// history só, a visita seguinte repunha o URL sem ele (lib/inertiaUrl, testado
// com o router verdadeiro em inertiaUrl.test.mjs).
test('Detail.jsx: o ?tab= é escrito pelo router do Inertia', () => {
    assert.match(hookSrc, /replaceUrlKeepingInertia\(next, router\)/);
    assert.doesNotMatch(hookSrc, /window\.history\.replaceState\(/);
    assert.doesNotMatch(detailSrc, /window\.history\.replaceState\(/);
});

test('Detail.jsx: todos os painéis ficam montados e escondidos quando inativos', () => {
    const panels = detailSrc.match(/<TabsContent\b[^>]*>/g) || [];
    assert.ok(panels.length >= 5, `esperava 5 painéis, encontrei ${panels.length}`);
    for (const p of panels) {
        assert.match(p, /forceMount/, `painel sem forceMount: ${p}`);
        assert.match(p, /data-\[state=inactive\]:hidden/, `painel sem hidden quando inativo: ${p}`);
    }
});

test('Detail.jsx: os saltos para secções mudam primeiro de separador', () => {
    for (const id of ['docs-request-section', 'assignment-section']) {
        assert.match(detailSrc, new RegExp(`showSection\\('${id}'`), `salto para ${id} sem showSection`);
    }
    assert.match(detailSrc, /showSection\(`holder-\$\{holderId\}`/);
    assert.doesNotMatch(detailSrc, /document\.getElementById\('(docs-request-section|assignment-section)'\)/);
});

// ── Nenhum bloco sem separador (revisões rev-a/rev-b do PR 2) ─────────────────
// O defeito que esta reorganização pode trazer é um bloco que fica num painel
// sem gatilho: montado, escondido, inalcançável. Lê o Detail.jsx com o babel e
// confere a ligação entre o que cada painel desenha e o que decide se o seu
// separador existe.
const require = createRequire(import.meta.url);
const { parse } = require('@babel/parser');
const traverse = require('@babel/traverse').default;
const ast = parse(detailSrc, { sourceType: 'module', plugins: ['jsx'] });

const panels = {}; // value → { conds: Set, unconditional: bool }
let flags = null; // propriedade de availableDetailTabs → Set de identificadores
let showSectionSetsTab = false;
const idsIn = (node) => {
    const out = new Set(node.type === 'Identifier' ? [node.name] : []);
    traverse(node, { noScope: true, Identifier(q) { out.add(q.node.name); } }, null, {});
    return out;
};
traverse(ast, {
    JSXElement(p) {
        const op = p.node.openingElement;
        if (op.name.name !== 'TabsContent') return;
        const v = op.attributes.find((a) => a.name?.name === 'value');
        const info = { conds: new Set(), unconditional: false };
        for (const c of p.node.children) {
            if (c.type === 'JSXText' && !c.value.trim()) continue;
            if (c.type === 'JSXExpressionContainer' && c.expression.type === 'LogicalExpression' && c.expression.operator === '&&' && c.expression.left.type === 'Identifier') {
                info.conds.add(c.expression.left.name);
            } else if (c.type !== 'JSXExpressionContainer' || c.expression.type !== 'JSXEmptyExpression') {
                info.unconditional = true;
            }
        }
        panels[v?.value?.value] = info;
    },
    CallExpression(p) {
        const callee = p.node.callee;
        if (callee.name === 'availableDetailTabs' && p.node.arguments[0]?.type === 'ObjectExpression') {
            flags = {};
            for (const prop of p.node.arguments[0].properties) flags[prop.key.name] = idsIn(p.get(`arguments.0.properties.${p.node.arguments[0].properties.indexOf(prop)}.value`).node);
        }
        if (callee.name === 'useCallback') {
            const decl = p.parentPath.node;
            if (decl.type === 'VariableDeclarator' && decl.id.name === 'showSection') {
                traverse(p.node, { noScope: true, CallExpression(q) { if (q.node.callee.name === 'setActiveTabRaw') showSectionSetsTab = true; } }, null, {});
            }
        }
    },
});

test('Detail.jsx: um painel por separador, com os mesmos ids', () => {
    assert.deepEqual(Object.keys(panels).sort(), DETAIL_TABS.map((t) => t.id).sort());
});

test('Detail.jsx: cada bloco condicional de um painel conta para o separador existir', () => {
    assert.ok(flags, 'premissa: a página chama availableDetailTabs({...})');
    const FLAG_OF = { titulares: 'holders', documentos: 'documents', bancos: 'banks' };
    // Âncora: o painel dos documentos tem os seus três blocos condicionais.
    // Main (05/10) trouxe os Documentos do Imóvel (LF-1460) para este separador.
    assert.deepEqual([...panels.documentos.conds].sort(), ['showDocsPanel', 'showImportantDocs', 'showOtherDocsCard', 'showPropertyDocs']);
    for (const [tab, flag] of Object.entries(FLAG_OF)) {
        assert.equal(panels[tab].unconditional, false, `${tab}: um separador opcional só pode ter blocos condicionais`);
        for (const cond of panels[tab].conds) {
            assert.ok(flags[flag].has(cond), `${tab}: o bloco «${cond}» pode aparecer sem o separador existir (falta em ${flag}:)`);
        }
    }
});

test('Detail.jsx: showSection muda de separador antes do scroll', () => {
    assert.ok(showSectionSetsTab);
});

test('Detail.jsx: o endereço impresso na prova RGPD não leva o ?tab=', () => {
    assert.match(detailSrc, /const processUrl = \(\(\) => \{[\s\S]*?searchParams\.delete\('tab'\)/);
});
