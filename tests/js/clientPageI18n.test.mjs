// LF-1814 — tradução das páginas do cliente (fase 1: inglês, atrás de
// CLIENT_PAGE_TRANSLATION). Guarda quatro coisas:
//   1. o núcleo (core.js): línguas ligadas, escolha guardada, plurais, marcação;
//   2. cada dicionário de resources/js/i18n tem as MESMAS chaves, variáveis {x}
//      e etiquetas <b> em todas as línguas (uma chave em falta mostrava a chave);
//   3. uma página já migrada não volta a ter texto português solto no JSX;
//   4. a página de documentos: sem a flag fica em português e sem seletor;
//      com `en` ligado e escolhido, sai em inglês, com o aviso e com o texto
//      escrito pela equipa marcado como português.
//
// Correr: `node --test tests/js/clientPageI18n.test.mjs`.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { createRequire } from 'node:module';
import React from 'react';
import { act, render as renderInteractive } from './reactHarness.mjs';
import { loadPage, renderPage, plain } from './renderPage.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');
const require = createRequire(join(root, 'package.json'));
const { parse } = require('@babel/parser');
const traverse = require('@babel/traverse').default;

const core = await import(pathToFileURL(join(root, 'resources/js/i18n/core.js')).href);

// ── 1. núcleo ────────────────────────────────────────────────────────────────
test('línguas: português sempre; só as que o ambiente liga e que existem', () => {
    assert.deepEqual(core.enabledLanguages(undefined), ['pt']);
    assert.deepEqual(core.enabledLanguages({ clientPageLanguages: [] }), ['pt']);
    assert.deepEqual(core.enabledLanguages({ clientPageLanguages: ['en'] }), ['pt', 'en']);
    assert.deepEqual(core.enabledLanguages({ clientPageLanguages: ['en', 'xx', 'pt'] }), ['pt', 'en']);
    assert.deepEqual(core.enabledLanguages({ clientPageLanguages: 'en' }), ['pt'], 'lixo = desligado');
});

test('escolha guardada: só vale se a língua estiver ligada', () => {
    assert.equal(core.pickLanguage('en', ['pt', 'en']), 'en');
    assert.equal(core.pickLanguage('en', ['pt']), 'pt', 'flag desligada depois de escolher = português');
    assert.equal(core.pickLanguage(null, ['pt', 'en']), 'pt');
});

test('translate: variáveis, plurais, e português quando falta a chave', () => {
    const d = { pt: { a: 'Olá, {name}!', n_one: '{count} documento', n_other: '{count} documentos', only: 'só pt' }, en: { a: 'Hello, {name}!', n_one: '{count} document', n_other: '{count} documents' } };
    assert.equal(core.translate(d, 'en', 'a', { name: 'Ana' }), 'Hello, Ana!');
    assert.equal(core.translate(d, 'pt', 'n', { count: 1 }), '1 documento');
    assert.equal(core.translate(d, 'en', 'n', { count: 3 }), '3 documents');
    assert.equal(core.translate(d, 'en', 'only'), 'só pt');
    assert.equal(core.translate(d, 'en', 'nada'), 'nada');
});

test('parseRich: etiquetas viram pedaços, nunca HTML', () => {
    assert.deepEqual(core.parseRich('a <b>b</b> c'), ['a ', { tag: 'b', children: 'b' }, ' c']);
    assert.deepEqual(core.parseRich('<script>x</script>'), [{ tag: 'script', children: 'x' }], 'sem função para a etiqueta, o componente mostra só o texto');
});

// ── 2. dicionários ───────────────────────────────────────────────────────────
const i18nDir = join(root, 'resources/js/i18n');
const dictFiles = readdirSync(i18nDir).filter((f) => f.endsWith('.js') && f !== 'core.js');
test('premissa: há dicionários para verificar', () => assert.ok(dictFiles.length >= 1));

for (const f of dictFiles) {
    test(`${f}: mesmas chaves, variáveis e etiquetas em todas as línguas`, async () => {
        const dict = (await import(pathToFileURL(join(i18nDir, f)).href)).default;
        assert.ok(dict.pt && Object.keys(dict.pt).length > 0, 'o português é a fonte');
        for (const lang of Object.keys(dict).filter((l) => l !== 'pt')) {
            assert.ok(Object.prototype.hasOwnProperty.call(core.LANGUAGES, lang), `${lang} não está em LANGUAGES`);
            assert.deepEqual(Object.keys(dict[lang]).sort(), Object.keys(dict.pt).sort(), `${lang}: chaves diferentes do pt`);
            for (const k of Object.keys(dict.pt)) {
                assert.deepEqual(core.placeholders(dict[lang][k]), core.placeholders(dict.pt[k]), `${lang}.${k}: variáveis`);
                assert.deepEqual(core.richTags(dict[lang][k]), core.richTags(dict.pt[k]), `${lang}.${k}: etiquetas`);
                assert.ok(dict[lang][k].trim(), `${lang}.${k}: vazio`);
            }
        }
    });
}

// ── 3. páginas migradas sem texto solto ──────────────────────────────────────
// Uma página entra aqui quando toda a sua cópia passa pelo dicionário.
const MIGRATED = ['resources/js/Pages/Public/DocumentsRequest.jsx'];
// Texto que não se traduz: marcas, contactos, símbolos.
const ALLOWED = [/^L&F$/, /^\+351[\d ]+$/, /financiamento@lfimovida\.pt$/, /^📍 Rua João Pinto Delgado/, /^Urbanização Encosta do Vau da Rocha/];
const isProse = (txt) => {
    const t = txt.replace(/\s+/g, ' ').trim();
    if (!/\p{L}{2,}/u.test(t)) return false;
    return !ALLOWED.some((re) => re.test(t));
};
export function looseText(src) {
    const ast = parse(src, { sourceType: 'module', plugins: ['jsx'] });
    const out = [];
    const ATTRS = new Set(['title', 'placeholder', 'aria-label', 'alt']);
    traverse(ast, {
        JSXText(p) { if (isProse(p.node.value)) out.push(`${p.node.loc.start.line}: ${p.node.value.trim().slice(0, 60)}`); },
        JSXAttribute(p) {
            const v = p.node.value;
            if (ATTRS.has(p.node.name.name) && v?.type === 'StringLiteral' && isProse(v.value)) out.push(`${p.node.loc.start.line}: ${p.node.name.name}="${v.value.slice(0, 60)}"`);
        },
        'StringLiteral|TemplateLiteral'(p) {
            // texto dentro de {…} entre filhos JSX (ex.: {x ? 'Sim' : 'Não'})
            const inChild = p.findParent((q) => q.isJSXExpressionContainer() && !q.parentPath.isJSXAttribute());
            if (!inChild) return;
            if (p.findParent((q) => q.isCallExpression())) return; // t("…"), route("…"), cn("…")
            if (p.parentPath.isJSXAttribute() || p.findParent((q) => q.isJSXAttribute())) return;
            const val = p.node.type === 'StringLiteral' ? p.node.value : p.node.quasis.map((q) => q.value.cooked).join(' ');
            if (p.parentPath.isBinaryExpression() || p.parentPath.isObjectProperty()) return; // comparações e chaves
            if (/\s/.test(val.trim()) || /[À-ú]/.test(val) ? isProse(val) : false) out.push(`${p.node.loc.start.line}: '${val.slice(0, 60)}'`);
        },
    });
    return out;
}
test('âncora: texto solto é apanhado; chaves e marcas não', () => {
    assert.equal(looseText('const x = <p>Olá mundo</p>;').length, 1);
    assert.equal(looseText('const x = <p>{ok ? "Já enviado" : "Por enviar"}</p>;').length, 2);
    assert.equal(looseText('const x = <a title="Abrir numa nova aba">x</a>;').length, 1, 'o título conta; um «x» de uma letra não');
    assert.equal(looseText('const x = <p>{t("a.b")} <strong>L&F</strong> {" "}</p>;').length, 0);
});
for (const f of MIGRATED) {
    test(`${f}: sem texto português solto no JSX`, () => {
        const found = looseText(readFileSync(join(root, f), 'utf8'));
        assert.deepEqual(found, [], `texto por traduzir (passa-o para o dicionário):\n${found.join('\n')}`);
    });
}

// ── 4. a página de documentos, renderizada ───────────────────────────────────
const stub = `
export const router = { post(...args) { globalThis.__documentPost?.(...args); }, get() {}, visit() {}, delete() {}, on() { return () => {}; } };
export const usePage = () => ({ props: { errors: {}, auth: { user: null }, creditIntermediary: { entity: 'LIBERDADE FINANCEIRA, LDA', nif: '517750201', group: 'G', bdpRegistrationNumber: '1', address: 'a', addressFull: 'a', lenders: [], lendersSentence: '' }, features: globalThis.__features ?? {} } });
export const Link = ({ children }) => children ?? null;
export const Head = () => null;
export const useForm = (data = {}) => ({ data, setData() {}, post() {}, errors: {}, processing: false });
`;
const DocumentsRequest = await loadPage('Public/DocumentsRequest.jsx', { inertiaStub: stub });
const props = {
    token: 'tok', financingType: 'Crédito Pessoal', isSubmitted: false, isApproved: false, canSubmit: false,
    hasPending: false, firstHolder: { name: 'Ana Sousa' }, hasSecondHolder: false, rejectionPending: true,
    rejectionNote: 'Falta a página 2 do recibo.',
    requiredDocuments: [{ id: 19, order: 1, title: 'Cartão de Cidadão', subtitle: '', is_required: true, is_cc: true, slots: [{ holder_id: 1, holder_label: '1.º Titular', holder_name: 'Ana Sousa', uploaded: [] }] }],
};
const render = (features, stored, extra = {}) => {
    globalThis.__features = features;
    globalThis.window = { location: { origin: 'https://lf.test', href: 'https://lf.test/docs/tok', search: '' }, localStorage: { getItem: () => stored ?? null, setItem() {} } };
    globalThis.document = { querySelector: () => null, getElementById: () => null, documentElement: {} };
    try { return renderPage(DocumentsRequest, { ...props, ...extra }); } finally { delete globalThis.window; delete globalThis.document; }
};

test('sem a flag: português, sem seletor, sem aviso — mesmo com «en» guardado', () => {
    const html = render({}, 'en');
    assert.ok(plain(html).includes('Documentos necessários para'));
    assert.ok(plain(html).includes('Este link é pessoal e intransmissível.'));
    assert.ok(!html.includes('aria-haspopup="listbox"'), 'sem seletor');
    assert.ok(!html.includes('role="note"'), 'sem aviso');
    assert.ok(!plain(html).includes('Required documents'));
});

test('flag com en, português escolhido: seletor visível, página igual', () => {
    const html = render({ clientPageLanguages: ['en'] }, null);
    assert.ok(html.includes('aria-haspopup="listbox"'), 'o seletor aparece');
    assert.ok(plain(html).includes('Documentos necessários para'));
    assert.ok(!html.includes('role="note"'));
});

test('flag com en e inglês escolhido: inglês, aviso, nota da equipa marcada', () => {
    const html = render({ clientPageLanguages: ['en'] }, 'en');
    const text = plain(html);
    assert.ok(text.includes('Documents required for'), text.slice(0, 300));
    assert.ok(text.includes('This link is personal and must not be shared.'));
    assert.ok(text.includes('The Portuguese text is the one that applies.'), 'o aviso');
    const backButton = html.match(/<button\b[^>]*>View in Portuguese<\/button>/)?.[0];
    assert.ok(backButton, 'o aviso tem um botão para voltar à versão portuguesa');
    assert.doesNotMatch(backButton, /\blang="pt-PT"/, 'o rótulo inglês deve ser lido em inglês');
    assert.ok(html.includes('<span lang="pt-PT">Falta a página 2 do recibo.</span>'), 'a nota da gestora fica em português, marcada');
    assert.ok(text.includes('Written in Portuguese by your credit manager; not translated.'));
    assert.ok(text.includes('Front of ID card') && text.includes('Upload front'));
    assert.ok(!text.includes('Documentos necessários para'));
});

// A2: um pedido manual da gestora (LF-1101) fica com o título em português e diz,
// no próprio cartão, que não foi traduzido; um opcional do catálogo não. A mesma
// frase aparece na nota da gestora, por isso verifica-se dentro de cada cartão.
const manualTitle = 'mensal de rendimentos – teste A2';
const twoOptional = {
    rejectionPending: false, rejectionNote: null,
    requiredDocuments: [
        { id: 30, order: 1, title: manualTitle, subtitle: '', is_required: false, is_cc: false, is_team_written: true, slots: [{ holder_id: null, uploaded: [] }] },
        { id: 31, order: 2, title: 'Mapa de responsabilidades', subtitle: '', is_required: false, is_cc: false, is_team_written: false, slots: [{ holder_id: null, uploaded: [] }] },
    ],
};
const cards = (html) => html.split('rounded-2xl p-4 sm:p-6 shadow-sm').slice(1);
const card = (html, title) => cards(html).find((c) => plain(c).includes(title));
const notice = 'Written in Portuguese by your credit manager; not translated.';

test('A2: em inglês, o pedido manual fica em português, marcado, com o aviso no cartão', () => {
    const html = render({ clientPageLanguages: ['en'] }, 'en', twoOptional);
    const manual = card(html, manualTitle);
    assert.ok(manual, 'o cartão do pedido manual');
    assert.ok(manual.includes(`<span lang="pt-PT">${manualTitle}</span>`), 'só o título é marcado pt-PT');
    assert.ok(plain(manual).includes('(optional)'));
    assert.doesNotMatch(manual, /lang="pt-PT">[^<]*\(optional\)/, 'o rótulo lê-se em inglês');
    assert.ok(plain(manual).includes(notice), 'o aviso no próprio cartão');
    const catalogue = card(html, 'Mapa de responsabilidades');
    assert.ok(catalogue && plain(catalogue).includes('(optional)'));
    assert.ok(!plain(catalogue).includes(notice), 'o catálogo fica sem o aviso');
    assert.ok(!catalogue.includes('lang="pt-PT"'));
});

test('A2: em português e sem a flag, o pedido manual fica como estava', () => {
    for (const [features, stored] of [[{ clientPageLanguages: ['en'] }, 'pt'], [{}, 'en']]) {
        const html = render(features, stored, twoOptional);
        const manual = card(html, manualTitle);
        assert.ok(manual && plain(manual).includes('(opcional)'), JSON.stringify(features));
        assert.ok(!plain(html).includes(notice), 'sem aviso');
        assert.ok(!manual.includes('lang="pt-PT"'), 'sem marca: a página é toda portuguesa');
    }
});

// ── 5. mensagens do servidor (fase 1b) ───────────────────────────────────────
// O que o servidor devolve à página (erros de validação, recusas) sai na língua
// da página: a página manda o cabeçalho X-Client-Lang, o ClientPageLocale.php
// aplica-o e lang/en.json tem cada frase. Guarda: o cabeçalho, o mesmo axios
// que o Inertia usa, e lang/en.json = exatamente as chaves __('…') do servidor.
test('cabeçalho: inglês põe X-Client-Lang, português tira-o', () => {
    const h = { Accept: 'x' };
    assert.deepEqual(core.applyLanguageHeader(h, 'en'), { Accept: 'x', 'X-Client-Lang': 'en' });
    assert.deepEqual(core.applyLanguageHeader(h, 'pt'), { Accept: 'x' });
    assert.deepEqual(core.applyLanguageHeader({ 'X-Client-Lang': 'en' }, undefined), {});
    const php = readFileSync(join(root, 'app/Http/Middleware/ClientPageLocale.php'), 'utf8');
    assert.match(php, new RegExp(`HEADER = '${core.CLIENT_LANG_HEADER}'`), 'o nome do cabeçalho é o mesmo dos dois lados');
});

test('o provider põe o cabeçalho no axios que o Inertia usa', () => {
    const hook = readFileSync(join(root, 'resources/js/i18n/useClientPageLanguage.jsx'), 'utf8');
    assert.match(hook, /^import axios from "axios";$/m);
    assert.match(hook, /applyLanguageHeader\(axios\.defaults\.headers\.common, lang\)/);
    const inertiaRequire = createRequire(require.resolve('@inertiajs/core'));
    assert.equal(inertiaRequire.resolve('axios'), require.resolve('axios'), 'o Inertia tem um axios seu: o cabeçalho não chegava aos pedidos');
});

const SERVER_FILES = ['app/Http/Controllers/DocumentUploadController.php', 'app/Services/PropertyDocumentRequestService.php'];
const unquote = (s) => s.replace(/\\'/g, "'");
// __(self::CONSTANTE) também é uma frase: resolve-se o texto da constante no
// mesmo ficheiro (ex.: FILE_TYPE_MESSAGE, o erro de tipo de ficheiro).
const phpKeys = (src) => {
    const consts = Object.fromEntries([...src.matchAll(/const\s+(\w+)\s*=\s*'((?:[^'\\]|\\.)*)'\s*;/g)].map((m) => [m[1], unquote(m[2])]));
    const literal = [...src.matchAll(/__\('((?:[^'\\]|\\.)*)'/g)].map((m) => unquote(m[1]));
    const viaConst = [...src.matchAll(/__\(self::(\w+)\)/g)].map((m) => {
        assert.ok(m[1] in consts, `__(self::${m[1]}): constante não encontrada`);
        return consts[m[1]];
    });
    return [...literal, ...viaConst];
};
const colonVars = (s) => [...s.matchAll(/:(\w+)/g)].map((m) => m[1]).sort();
test('lang/en.json: cada frase do servidor tem inglês, e nada sobra', () => {
    const en = JSON.parse(readFileSync(join(root, 'lang/en.json'), 'utf8'));
    const keys = new Set(SERVER_FILES.flatMap((f) => phpKeys(readFileSync(join(root, f), 'utf8'))));
    assert.ok(keys.size >= 20, `premissa: as frases foram encontradas (${keys.size})`);
    assert.ok(keys.has('O documento tem de ser um PDF ou uma fotografia (JPG ou PNG).'), 'premissa: __(self::FILE_TYPE_MESSAGE) é lido');
    assert.deepEqual([...keys].filter((k) => !(k in en)), [], 'frase sem inglês (o cliente lia português)');
    assert.deepEqual(Object.keys(en).filter((k) => !keys.has(k)), [], 'inglês para uma frase que já não existe');
    for (const [k, v] of Object.entries(en)) assert.deepEqual(colonVars(v), colonVars(k), `variáveis diferentes: ${k}`);
});

test('a página de documentos não devolve erros em português solto', () => {
    const src = readFileSync(join(root, SERVER_FILES[0]), 'utf8');
    const loose = [...src.matchAll(/(?:withErrors\(\[|withMessages\(\[|=>\s*)\s*'([A-ZÀ-Ú][^']*\s[^']*)'/g)].map((m) => m[1]);
    assert.deepEqual(loose, [], `frase sem __(): ${loose.join(' | ')}`);
    assert.equal(phpKeys("__('a') . __('b\\'c')").length, 2, 'âncora do extrator');
});

// ── 6. revisão t40 do #1381 ──────────────────────────────────────────────────
test('translateRich: «<b>» num nome (variável) fica texto; a marcação do dicionário vale', () => {
    const d = { pt: { k: 'Olá <b>{name}</b>, banco {bank}' }, en: { k: 'Hi <b>{name}</b>, bank {bank}' } };
    assert.deepEqual(core.translateRich(d, 'en', 'k', { name: '<b>Ana</b>', bank: '<i>X</i> & <b>Y</b>' }), [
        'Hi ',
        { tag: 'b', children: '<b>Ana</b>' },
        ', bank <i>X</i> & <b>Y</b>',
    ]);
    assert.deepEqual(core.translateRich(d, 'en', 'nada'), ['nada']);
    const hook = readFileSync(join(root, 'resources/js/i18n/useClientPageLanguage.jsx'), 'utf8');
    assert.doesNotMatch(hook, /parseRich\(t\(/, 'o rich() voltava a ler a marcação depois das variáveis');
});

const InteractiveDocumentsRequest = await loadPage('Public/DocumentsRequest.jsx', { inertiaStub: stub });
const textOf = (node) => node.text ?? (node.children ?? []).map(textOf).join('');
function findElement(node, predicate) {
    if (predicate(node)) return node;
    for (const child of node.children ?? []) {
        const match = findElement(child, predicate);
        if (match) return match;
    }
    return null;
}

function mountEnglishDocuments(t) {
    const rootElement = { lang: 'pt-PT' };
    globalThis.__features = { clientPageLanguages: ['en'] };
    globalThis.window = {
        location: { origin: 'https://lf.test', href: 'https://lf.test/docs/tok', search: '' },
        localStorage: { getItem: () => 'en', setItem() {} },
    };
    globalThis.document = { querySelector: () => null, getElementById: () => null, documentElement: rootElement };
    let tree;
    const unmount = () => {
        tree?.unmount();
        tree = null;
    };
    t.after(() => {
        unmount();
        delete globalThis.__features;
        delete globalThis.__documentPost;
        delete globalThis.window;
        delete globalThis.document;
    });
    tree = renderInteractive(React.createElement(InteractiveDocumentsRequest, props));
    return { tree, rootElement, unmount };
}

test('<html lang> segue o inglês guardado e volta a português quando se sai da página', (t) => {
    const { rootElement, unmount } = mountEnglishDocuments(t);
    assert.equal(rootElement.lang, 'en');
    unmount();
    assert.equal(rootElement.lang, 'pt-PT');
});

test('o aviso de ficheiro acima de 16 MB acompanha a mudança de idioma sem recarregar', async (t) => {
    const { tree } = mountEnglishDocuments(t);
    const upload = findElement(tree, (node) => node.type === 'input' && node.props.type === 'file');
    const file = { name: 'teste.pdf', type: 'application/pdf', size: 17 * 1024 * 1024 };
    await act(() => upload.props.onChange({ target: { files: [file] } }));
    assert.match(textOf(tree), /The file was not uploaded correctly/);

    const back = findElement(tree, (node) => node.type === 'button' && textOf(node) === 'View in Portuguese');
    act(() => back.props.onClick());
    assert.match(textOf(tree), /O ficheiro não foi carregado corretamente/);
    assert.doesNotMatch(textOf(tree), /The file was not uploaded correctly/);
});

test('se o idioma mudar durante o pedido, a falha mostra o aviso na língua atual', async (t) => {
    const { tree } = mountEnglishDocuments(t);
    const upload = findElement(tree, (node) => node.type === 'input' && node.props.type === 'file');
    const secondUpload = findElement(tree, (node) => node !== upload && node.type === 'input' && node.props.type === 'file');
    const file = { name: 'teste.pdf', type: 'application/pdf', size: 100 };
    const selectFile = (input) => input.props.onChange({ target: { files: [file] } });

    globalThis.__documentPost = (_url, _data, visit) => {
        visit.onError({ file: 'The document could not be saved.' });
        visit.onFinish();
    };
    await act(() => selectFile(upload));
    assert.match(textOf(tree), /The document could not be saved/);

    let pending;
    globalThis.__documentPost = (_url, _data, visit) => { pending = visit; };
    let uploading;
    act(() => { uploading = selectFile(secondUpload); });
    assert.ok(pending, 'o pedido foi enviado antes de mudar de idioma');
    const back = findElement(tree, (node) => node.type === 'button' && textOf(node) === 'View in Portuguese');
    act(() => back.props.onClick());
    await act(async () => {
        pending.onError({ file: 'This document is not part of the request.' });
        pending.onFinish();
        await uploading;
    });
    assert.doesNotMatch(textOf(tree), /The document could not be saved|This document is not part of the request/);
    assert.match(textOf(tree), /Falha ao enviar\./);
});
