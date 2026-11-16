// LF-100943 — flyer «Moderno» sem fotografia.
//
// 1. Sem fotografia, o moderno sai sobre o azul da marca: sem o marcador claro
//    «Sem fotografia escolhida» por trás do texto branco, sem o gradiente.
// 2. Com fotografia: fotografia + gradiente, como antes.
// 3. Só o Moderno pede para preservar as cores na impressão.
//
// Run: `node tests/js/flyerModernoSemFoto.test.mjs`.
import assert from 'node:assert';
import { loadComponent, loadPage, renderPage, plain } from './renderPage.mjs';

let passed = 0;
let failed = 0;
function test(name, fn) {
    try {
        fn();
        passed++;
        console.log('  ok -', name);
    } catch (e) {
        failed++;
        console.log('  FAIL -', name, '\n        ', e.message.split('\n').slice(0, 4).join('\n         '));
    }
}

const FlyerPreview = await loadComponent('Components/RealEstateProcesses/FlyerPreview.jsx');
const FlyerPrint = await loadPage('RealEstateProcesses/FlyerPrint.jsx');

const flyer = (template, hero_src = null) => ({
    id: 3, template, hero_src, hero_status: hero_src ? 'ok' : 'none',
    fields: { kicker: 'Vende-se', title: 'T2', location: 'Porto', price: '250.000 €', body: 'Apartamento T2.', cta: 'Marca a tua visita.' },
});

test('moderno sem fotografia: azul da marca, sem marcador nem gradiente', () => {
    const html = renderPage(FlyerPreview, { flyer: flyer('moderno') });
    assert.ok(html.includes('bg-brand-navy'), 'falta o fundo azul');
    assert.ok(!plain(html).includes('Sem fotografia escolhida'), 'o marcador ficou por trás do texto');
    assert.ok(!html.includes('bg-gradient-to-t'), 'o gradiente ficou sem fotografia');
});

test('moderno com fotografia: fotografia + gradiente, como antes', () => {
    const html = renderPage(FlyerPreview, { flyer: flyer('moderno', '/storage/x.jpg') });
    assert.ok(html.includes('src="/storage/x.jpg"'), 'falta a fotografia');
    assert.ok(html.includes('bg-gradient-to-t'), 'falta o gradiente');
    assert.ok(!html.includes('data-flyer-no-photo'), 'fundo de «sem fotografia» com fotografia');
});

test('clássico sem fotografia: igual (marcador na sua caixa)', () => {
    const html = renderPage(FlyerPreview, { flyer: flyer('classico') });
    assert.ok(plain(html).includes('Sem fotografia escolhida'));
});

test('só o Moderno pede para preservar as cores na impressão', () => {
    for (const template of ['moderno', 'classico', 'minimal']) {
        for (const hero of [null, '/storage/x.jpg']) {
            const html = renderPage(FlyerPrint, {
                flyer: { ...flyer(template, hero), template_label: template, changes: [] },
                process: { id: 1, number: 'LFI.09.001' },
            });
            const sheet = html.match(/<div\b[^>]*class="flyer-sheet [^"]*"[^>]*>/)?.[0];
            assert.ok(sheet?.includes(`data-flyer-template="${template}"`), 'falta identificar o modelo na folha');
            assert.match(html, /\.flyer-sheet\[data-flyer-template=moderno\],\s*\.flyer-sheet\[data-flyer-template=moderno\] \*\s*\{[^}]*;\s*print-color-adjust: exact;/);
            assert.doesNotMatch(html, /\.flyer-sheet\s*(?:,\s*\.flyer-sheet\s*\*\s*)?\{[^}]*print-color-adjust/);
        }
    }
});

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
