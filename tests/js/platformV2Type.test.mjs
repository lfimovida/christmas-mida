// LF-1681 (Plataforma 2.0, A2) — letra Geist e ícones do Design System 2.0.
//
//  - os ícones: exatamente os 73 nomes do Figma 703-851, cada um um componente
//    lucide-react que desenha um <svg> de traço 2; nome desconhecido rebenta;
//  - a escala tipográfica: as classes type-* saem do plugin com tamanho, peso,
//    maiúsculas (Overline) e algarismos tabulares (Numeric), e o Display/XL
//    cresce por breakpoint;
//  - a flag desligada não muda nada: em app.css a família Geist só é usada sob
//    html[data-type="v2"], e os ficheiros são servidos pela app (sem CDN).
//
// Correr: `node tests/js/platformV2Type.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import { existsSync, readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import postcss from 'postcss';
import tailwindcss from 'tailwindcss';
import { bundleDir } from './bundleDir.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');

// --- ícones -----------------------------------------------------------------
const FIGMA = `plus minus x check chevron-down chevron-up chevron-left chevron-right arrow-right arrow-left arrow-up-right
arrow-up-down trending-up trending-down search bell sparkles home layout-grid bar-chart users user
user-plus folder file-text file-plus calculator calendar clock phone mail message-circle send
mic video pencil copy trash eye more-vertical more-horizontal download upload paperclip
filter list menu euro receipt credit-card landmark alert-triangle alert-circle info check-circle
help-circle shield-check lock settings log-out undo refresh tag star target graduation-cap
map-pin image command wifi-off inbox car building`.split(/\s+/);
assert.strictEqual(FIGMA.length, 73);

const out = join(bundleDir('v2-icons-'), 'icons.mjs');
await build({
    entryPoints: [join(root, 'resources/js/Components/ui/v2/icons.jsx')],
    outfile: out, bundle: true, format: 'esm', platform: 'node', jsx: 'automatic', logLevel: 'silent',
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
});
const { ICONS, ICON_SIZES, Icon } = await import(pathToFileURL(out).href);

assert.deepStrictEqual(Object.keys(ICONS).sort(), [...FIGMA].sort(), 'ICONS tem de ser exatamente a lista do Figma 703-851');
for (const name of FIGMA) {
    const html = renderToStaticMarkup(React.createElement(Icon, { name }));
    assert.ok(/^<svg[^>]*stroke-width="2"/.test(html), `${name}: não desenha um <svg> de traço 2`);
    assert.ok(html.includes('width="16"') && html.includes('aria-hidden="true"'), `${name}: 16 px decorativo por omissão`);
}
assert.deepStrictEqual(ICON_SIZES, { xs: 14, sm: 16, md: 18, tab: 22, empty: 32 });
assert.ok(renderToStaticMarkup(React.createElement(Icon, { name: 'bell', size: 'tab', label: 'Notificações' })).includes('aria-label="Notificações"'));
assert.throws(() => renderToStaticMarkup(React.createElement(Icon, { name: 'rocket' })), /não é um ícone do Design System 2.0/);

// --- escala tipográfica -----------------------------------------------------
// O tailwind.config.js é carregado como o Vite o carrega (loadConfig/jiti).
const loadConfig = createRequire(import.meta.url)('tailwindcss/loadConfig');
const config = loadConfig(join(root, 'tailwind.config.js'));
const css = (await postcss([tailwindcss({
    ...config,
    content: [{ raw: '<p class="type-display-xl type-overline type-numeric-l type-label-m type-body-s"></p>' }],
})]).process('@tailwind utilities;', { from: undefined })).css;

const block = (sel) => {
    const m = css.match(new RegExp(`\\.${sel} \\{([^}]*)\\}`));
    assert.ok(m, `${sel} não foi gerada`);
    return m[1];
};
assert.match(block('type-overline'), /text-transform: uppercase/);
assert.match(block('type-overline'), /letter-spacing: 0\.06em/);
assert.match(block('type-numeric-l'), /font-variant-numeric: tabular-nums/);
assert.match(block('type-numeric-l'), /font-size: 30px/);
assert.match(block('type-label-m'), /font-weight: 500/);
assert.match(block('type-body-s'), /font-size: 12\.5px[\s\S]*line-height: 18px/);
assert.match(block('type-display-xl'), /font-size: 28px/);
assert.match(css, /@media \(min-width: 1024px\) \{\s*\.type-display-xl \{\s*font-size: 36px;\s*line-height: 40px/);
// Não usadas → não emitidas (nenhum CSS novo para quem não as usa).
assert.ok(!css.includes('.type-heading-l'), 'classes não usadas não podem entrar no CSS');

// --- a flag desligada não muda nada -----------------------------------------
const appCss = readFileSync(join(root, 'resources/css/app.css'), 'utf8');
const rules = [...appCss.matchAll(/([^{}]+)\{([^}]*)\}/g)];
const uses = rules.filter(([, sel, body]) => /font-family:\s*'Geist'/.test(body) && !sel.includes('@font-face'));
assert.ok(uses.length > 0, 'falta a regra que liga a Geist');
for (const [, sel] of uses) {
    for (const part of sel.split(',').map((s) => s.trim()).filter(Boolean)) {
        assert.ok(part.startsWith('html[data-type="v2"]'), `a Geist só pode ser usada sob html[data-type="v2"], não em «${part}»`);
    }
}
assert.ok(!/https?:\/\/[^)'"]*geist/i.test(appCss), 'a Geist é servida pela app, nunca por um CDN');
for (const w of ['Regular', 'Medium', 'SemiBold']) {
    assert.ok(existsSync(join(root, `public/fonts/geist/Geist-${w}.woff2`)), `falta Geist-${w}.woff2`);
}
assert.match(readFileSync(join(root, 'public/fonts/geist/OFL.txt'), 'utf8'), /SIL Open Font License/);

console.log(`  ok - platformV2Type (${FIGMA.length} ícones, escala tipográfica, Geist só sob a flag)`);
