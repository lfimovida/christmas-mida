// LF-1723 — Enter num campo do «Criar novo processo de crédito» não cria o
// processo; só o botão «Criar Processo» o faz. O mesmo nos passos do assistente
// de emissão de financiamento (só «Seguinte» avança), onde a validação do
// cliente provavelmente o viu (o valor de aquisição do LF-1589 vive lá).
//
// Correr: `node --test tests/js/processCreateEnter.test.mjs`.
import assert from 'node:assert';
import { test } from 'node:test';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { transformSync } from 'esbuild';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');
const { enterDoesNotSubmit } = await import(pathToFileURL(resolve(root, 'resources/js/lib/enterDoesNotSubmit.js')).href);

const keydown = (key, tagName, type = undefined, extra = {}) => {
    const ev = { key, target: { tagName, type }, prevented: false, ...extra };
    ev.preventDefault = () => { ev.prevented = true; };
    return ev;
};

test('Enter em campos de uma linha não faz o submit implícito', () => {
    for (const type of ['text', 'number', 'email', 'tel', 'date', 'search', undefined, 'checkbox', 'radio']) {
        const ev = keydown('Enter', 'INPUT', type);
        enterDoesNotSubmit(ev);
        assert.equal(ev.prevented, true, `input type=${type}`);
    }
});

test('Enter numa textarea, num botão ou no botão de submeter segue normal', () => {
    for (const [tag, type] of [['TEXTAREA'], ['BUTTON', 'submit'], ['BUTTON', 'button'], ['INPUT', 'submit'], ['INPUT', 'button'], ['INPUT', 'image'], ['SELECT']]) {
        const ev = keydown('Enter', tag, type);
        enterDoesNotSubmit(ev);
        assert.equal(ev.prevented, false, `${tag} ${type ?? ''}`);
    }
});

test('outras teclas e a composição de texto (IME) não são tocadas', () => {
    for (const ev of [keydown('Tab', 'INPUT', 'text'), keydown('a', 'INPUT', 'text'),
        keydown('Enter', 'INPUT', 'text', { isComposing: true }),
        keydown('Enter', 'INPUT', 'text', { nativeEvent: { isComposing: true } })]) {
        enterDoesNotSubmit(ev);
        assert.equal(ev.prevented, false, ev.key);
    }
    assert.doesNotThrow(() => enterDoesNotSubmit(undefined));
    assert.doesNotThrow(() => enterDoesNotSubmit({ key: 'Enter', target: null, preventDefault() {} }));
});

test('o formulário de criação de processo usa a guarda e mantém o botão de submeter', () => {
    const src = readFileSync(resolve(root, 'resources/js/Pages/ProcessManagement/Create.jsx'), 'utf8');
    // compila (JSX válido)
    transformSync(src, { loader: 'jsx' });
    const forms = src.match(/<form\b[^>]*>/g) || [];
    assert.equal(forms.length, 1, 'um só <form>');
    assert.match(forms[0], /onSubmit=\{submit\}/);
    assert.match(forms[0], /onKeyDown=\{enterDoesNotSubmit\}/);
    assert.match(src, /import \{ enterDoesNotSubmit \} from "@\/lib\/enterDoesNotSubmit"/);
    assert.match(src, /type="submit"[\s\S]{0,600}"Criar Processo"/);
});

test('os passos do assistente de emissão com campos também só avançam com «Seguinte»', () => {
    for (const step of ['FirstHolder', 'SecondHolder', 'FundingDetails']) {
        const src = readFileSync(resolve(root, `resources/js/Pages/Proposal/Funding/${step}.jsx`), 'utf8');
        transformSync(src, { loader: 'jsx' });
        const forms = src.match(/<form\b[^>]*>/g) || [];
        assert.equal(forms.length, 1, `${step}: um só <form>`);
        assert.match(forms[0], /onKeyDown=\{enterDoesNotSubmit\}/, step);
        assert.match(src, /import \{ enterDoesNotSubmit \} from "@\/lib\/enterDoesNotSubmit"/, step);
        assert.match(src, /Seguinte/, step);
    }
});

test('LF-100730: o «Criar Processo» de imobiliário também só cria com o botão', () => {
    const src = readFileSync(resolve(root, 'resources/js/Pages/RealEstateProcesses/Create.jsx'), 'utf8');
    transformSync(src, { loader: 'jsx' });
    const forms = src.match(/<form\b[^>]*>/g) || [];
    assert.equal(forms.length, 1, 'um só <form>');
    assert.match(forms[0], /onSubmit=\{submit\}/);
    assert.match(forms[0], /onKeyDown=\{enterDoesNotSubmit\}/);
    assert.match(src, /import \{ enterDoesNotSubmit \} from "@\/lib\/enterDoesNotSubmit"/);
    assert.match(src, /type="submit"[\s\S]{0,300}"Criar Processo"/);
});
