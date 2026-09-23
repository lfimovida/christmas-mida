// LF-100298 — inventário dos elementos `position: fixed` ancorados ao fundo.
//
// O avisoCookiesFixosAoFundo.test.mjs prova, num browser, que a regra
// partilhada (`lf-lift-above-cookies` em resources/css/app.css) levanta um
// elemento acima do aviso de cookies. Não prova que os elementos a USAM: um
// botão novo escrito com `fixed bottom-6`, ou com um `bottom` inline, volta a
// ficar por baixo do aviso e todos os testes continuam verdes. Este teste lê
// o código-fonte e recusa esses casos.
//
// O que conta como «fixo ao fundo»:
//   - uma string de classes com o token `fixed` e um token `bottom-*` (com ou
//     sem prefixo responsivo, ex.: `sm:bottom-4`);
//   - um `className` com `fixed` seguido, no mesmo elemento, de um `bottom:`
//     num `style` inline (era assim o botão da Mida).
// `inset-0` (sobreposições de ecrã inteiro) não entra: não estão ancoradas ao
// fundo, estão em toda a janela.
//
// Correr: `node --test tests/js/fixosAoFundoInventario.test.mjs`
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const jsRoot = join(root, 'resources', 'js');

// O próprio aviso é fixo ao fundo — é ele que os outros têm de evitar.
const PERMITIDOS = new Set(['resources/js/Components/CookieConsent/CookieConsentBanner.jsx']);

const LIFT = 'lf-lift-above-cookies';

function ficheiros() {
    return readdirSync(jsRoot, { withFileTypes: true, recursive: true })
        .filter((e) => e.isFile() && /\.(jsx?|tsx?)$/.test(e.name))
        .map((e) => join(e.parentPath ?? e.path, e.name));
}

const STRING = /"([^"\n]*)"|'([^'\n]*)'|`([^`]*)`/g;
const temToken = (classes, re) => classes.split(/\s+/).some((t) => re.test(t));
const FIXED = /^fixed$/;
const BOTTOM = /^(?:[a-z0-9-]+:)*-?bottom-/;

function varrer() {
    const achados = [];

    for (const ficheiro of ficheiros()) {
        const rel = relative(root, ficheiro).split('\\').join('/');
        const fonte = readFileSync(ficheiro, 'utf8');

        for (const m of fonte.matchAll(STRING)) {
            const classes = m[1] ?? m[2] ?? m[3];
            if (!temToken(classes, FIXED)) continue;

            const linha = fonte.slice(0, m.index).split('\n').length;
            // O elemento: desde a string de classes até ao fim da abertura da
            // tag (primeiro `>` que não pertence a `=>`), para apanhar o style.
            const resto = fonte.slice(m.index, m.index + 800);
            const fimTag = resto.search(/[^=]>/);
            const elemento = fimTag === -1 ? resto : resto.slice(0, fimTag + 1);
            const bottomInline = /style=\{\{[^}]*\bbottom\s*:/.test(elemento);

            if (temToken(classes, BOTTOM) || bottomInline || temToken(classes, new RegExp(`^${LIFT}$`))) {
                achados.push({
                    rel,
                    linha,
                    usaRegra: temToken(classes, new RegExp(`^${LIFT}$`)),
                    bottomProprio: temToken(classes, BOTTOM) || bottomInline,
                });
            }
        }
    }

    return achados;
}

const achados = varrer();

test('o inventário vê os elementos fixos ao fundo que existem', () => {
    // Âncora positiva: se a varredura não visse nada, tudo o resto passava.
    // O aviso (fixed inset-x-0 bottom-0) e os quatro que usam a regra têm de
    // aparecer — Mida, WhatsApp, e as duas barras «Guardar».
    const vistos = achados.map((a) => a.rel);
    assert.ok(vistos.includes('resources/js/Components/CookieConsent/CookieConsentBanner.jsx'), 'o aviso é visto');
    for (const f of [
        'resources/js/Components/Mida/MidaWidget.jsx',
        'resources/js/Pages/Welcome.jsx',
        'resources/js/Pages/Admin/EmailSettings.jsx',
        'resources/js/Pages/Admin/CommissionSettings.jsx',
    ]) {
        assert.ok(
            achados.some((a) => a.rel === f && a.usaRegra),
            `${f}: o elemento fixo ao fundo tem de usar a classe ${LIFT}`,
        );
    }
});

test('nenhum elemento fixo ao fundo fica fora da regra partilhada', () => {
    const fora = achados.filter((a) => !PERMITIDOS.has(a.rel) && (!a.usaRegra || a.bottomProprio));

    assert.deepEqual(
        fora.map((a) => `${a.rel}:${a.linha}${a.usaRegra ? ' (usa a regra mas também fixa o seu próprio bottom)' : ''}`),
        [],
        `elementos fixos ao fundo por baixo do aviso de cookies — usa a classe ${LIFT} e declara a distância ` +
            'em --lf-lift-base (ver resources/css/app.css, LF-100298), sem bottom-* nem bottom inline',
    );
});
