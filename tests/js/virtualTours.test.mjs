import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

import {
    EXTERNAL_TOUR_HOSTS,
    PANNELLUM_CONTROL_LABELS,
    buildPannellumConfig,
    enhancePannellumControls,
    initialTourViewerState,
    isAllowedTourUrl,
    tourViewerReducer,
    moveItem,
    sceneKey,
    tourHost,
} from '../../resources/js/lib/virtualTours.js';

/**
 * Visitas virtuais 360° — LF-1554. As regras puras do ecrã (resources/js/lib/
 * virtualTours.js) e duas guardas estáticas: a lista de domínios é a mesma do
 * servidor, e o visualizador não vai buscar nada a uma CDN.
 */
const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const read = (path) => readFileSync(join(root, path), 'utf8');

test('a lista de domínios do ecrã é a mesma do servidor', () => {
    const php = read('app/Models/HouseVirtualTour.php');
    const match = php.match(/EXTERNAL_HOSTS = \[([^\]]*)\]/);
    assert.ok(match, 'EXTERNAL_HOSTS não encontrado em HouseVirtualTour.php');
    const server = [...match[1].matchAll(/'([^']+)'/g)].map((m) => m[1]);
    assert.deepEqual([...EXTERNAL_TOUR_HOSTS].sort(), server.sort());
});

test('o iframe só aceita https dos domínios da lista', () => {
    for (const url of [
        'https://kuula.co/share/collection/7Xyz',
        'https://my.matterport.com/show/?m=abc123',
        'https://app.cloudpano.com/tours/abc',
    ]) {
        assert.equal(isAllowedTourUrl(url, EXTERNAL_TOUR_HOSTS), true, url);
    }

    for (const url of [
        'http://kuula.co/share/abc',
        'https://kuula.co.exemplo.com/share',
        'https://kuula.co@exemplo.com/share',
        'https://evilkuula.co/',
        'https://kuula.co:8443/share',
        'javascript:alert(1)//kuula.co',
        // Diferenças de parser (revisão do PR #791).
        'https://evil.com\\.kuula.co/x',
        'https://evil.com;.kuula.co/x',
        'https://evil.com%2f.kuula.co/x',
        'https://evil.com\t.kuula.co/x',
        'https://kuula.co/share x',
        'https://user@kuula.co/share',
        '',
        null,
    ]) {
        assert.equal(isAllowedTourUrl(url, EXTERNAL_TOUR_HOSTS), false, String(url));
    }
});

test('a configuração do Pannellum entra pela primeira divisão e traduz os textos', () => {
    const scenes = [
        { id: 7, name: 'Sala', url: '/visitas-virtuais/divisoes/7/viewer', thumb_url: '/t/7' },
        { id: 3, name: 'Cozinha', url: '/visitas-virtuais/divisoes/3/viewer', thumb_url: '/t/3' },
    ];
    const config = buildPannellumConfig(scenes);

    assert.equal(config.default.firstScene, 's7');
    assert.equal(config.default.autoLoad, false);
    assert.deepEqual(Object.keys(config.scenes), ['s7', 's3']);
    assert.equal(config.scenes.s3.type, 'equirectangular');
    assert.equal(config.scenes.s3.panorama, '/visitas-virtuais/divisoes/3/viewer');
    assert.equal(config.scenes.s3.preview, '/t/3');
    assert.equal(config.scenes.s3.title, 'Cozinha');
    assert.match(config.default.strings.loadButtonLabel, /visita 360°/);
    assert.equal(sceneKey(scenes[1]), 's3');
    assert.equal(buildPannellumConfig(scenes, { autoLoad: true }).default.autoLoad, true);
});

test('mover uma divisão não mexe no array original e ignora posições fora', () => {
    const ids = [1, 2, 3];
    assert.deepEqual(moveItem(ids, 2, 0), [3, 1, 2]);
    assert.deepEqual(moveItem(ids, 0, 1), [2, 1, 3]);
    assert.deepEqual(moveItem(ids, 0, -1), [1, 2, 3]);
    assert.deepEqual(ids, [1, 2, 3]);
});

test('o domínio mostrado ao visitante sai do link', () => {
    assert.equal(tourHost('https://www.kuula.co/share/x'), 'kuula.co');
    assert.equal(tourHost('https://my.matterport.com/show/?m=1'), 'my.matterport.com');
    assert.equal(tourHost('não é url'), '');
});

test('o visualizador vem do npm, sem CDN em runtime, e a página pública monta as visitas', () => {
    const viewer = read('resources/js/Components/VirtualTours/PanoramaViewer.jsx');
    assert.match(viewer, /import\("pannellum\/build\/pannellum\.js"\)/);
    assert.match(viewer, /import\("pannellum\/build\/pannellum\.css"\)/);
    for (const file of [
        'resources/js/Components/VirtualTours/PanoramaViewer.jsx',
        'resources/js/Components/VirtualTours/PropertyVirtualTours.jsx',
        'resources/js/lib/virtualTours.js',
    ]) {
        assert.doesNotMatch(read(file), /cdn\.|unpkg|jsdelivr|cdnjs/i, file);
    }

    const pkg = JSON.parse(read('package.json'));
    assert.match(pkg.dependencies.pannellum, /^\d+\.\d+\.\d+$/, 'pannellum com versão exacta');

    const page = read('resources/js/Pages/PropertyDetails.jsx');
    assert.match(page, /<PropertyVirtualTours tours=\{property\.virtual_tours \|\| \[\]\} \/>/);

    const card = read('resources/js/Components/RealEstateProcesses/MarketingCard.jsx');
    assert.match(card, /Array\.isArray\(marketing\.virtual_tours\) && \(/);
});

// ------------------------------------------------------------ LF-101088

test('antes de arrancar um 360°, mudar de visita mantém a miniatura e o botão', () => {
    let state = initialTourViewerState(1);
    assert.deepEqual(state, { activeId: 1, autoLoad: false, started: false });
    state = tourViewerReducer(state, { type: 'select', id: 2 });
    assert.deepEqual(state, { activeId: 2, autoLoad: false, started: false });
    state = tourViewerReducer(state, { type: 'select', id: 1 });
    assert.equal(state.autoLoad, false);
});

test('o primeiro arranque não muda o autoLoad do visualizador ativo; a visita seguinte abre sozinha', () => {
    const started = tourViewerReducer(initialTourViewerState(1), { type: 'start' });
    // O visualizador ativo continua com o valor com que foi criado: o efeito
    // não o destrói e recria a meio do carregamento.
    assert.deepEqual(started, { activeId: 1, autoLoad: false, started: true });
    assert.equal(tourViewerReducer(started, { type: 'start' }), started, 'arrancar outra vez não muda nada');

    // Mudar a meio do carregamento inicial (ainda sem «load») já abre sozinha.
    let state = tourViewerReducer(started, { type: 'select', id: 2 });
    assert.deepEqual(state, { activeId: 2, autoLoad: true, started: true });
    state = tourViewerReducer(state, { type: 'select', id: 3 });
    assert.equal(state.autoLoad, true);
    state = tourViewerReducer(state, { type: 'select', id: 1 });
    assert.equal(state.autoLoad, true);
});

test('escolher a visita que já está aberta não recria o visualizador', () => {
    const state = tourViewerReducer(initialTourViewerState(1), { type: 'start' });
    assert.equal(tourViewerReducer(state, { type: 'select', id: 1 }), state);
    assert.equal(tourViewerReducer(state, { type: 'desconhecida' }), state);
});

/** Um elemento mínimo, o bastante para o `enhancePannellumControls`. */
function fakeControl() {
    const listeners = {};
    return {
        attrs: {},
        clicks: 0,
        setAttribute(name, value) {
            this.attrs[name] = value;
        },
        addEventListener(type, fn) {
            listeners[type] = [...(listeners[type] || []), fn];
        },
        removeEventListener(type, fn) {
            listeners[type] = (listeners[type] || []).filter((f) => f !== fn);
        },
        click() {
            this.clicks += 1;
        },
        count(type) {
            return (listeners[type] || []).length;
        },
        press(key) {
            const event = {
                key,
                prevented: false,
                stopped: false,
                preventDefault() {
                    this.prevented = true;
                },
                stopPropagation() {
                    this.stopped = true;
                },
            };
            (listeners.keydown || []).forEach((fn) => fn(event));
            return event;
        },
    };
}

test('os três controlos do Pannellum ficam botões com nome, foco e Enter/Espaço', () => {
    const controls = {
        '.pnlm-zoom-in': fakeControl(),
        '.pnlm-zoom-out': fakeControl(),
        '.pnlm-fullscreen-toggle-button': fakeControl(),
    };
    const release = enhancePannellumControls({ querySelector: (selector) => controls[selector] || null });

    const expected = {
        '.pnlm-zoom-in': 'Aproximar',
        '.pnlm-zoom-out': 'Afastar',
        '.pnlm-fullscreen-toggle-button': 'Ecrã inteiro',
    };
    assert.deepEqual(Object.fromEntries(PANNELLUM_CONTROL_LABELS.map((c) => [c.selector, c.label])), expected);
    for (const [selector, label] of Object.entries(expected)) {
        const el = controls[selector];
        assert.deepEqual(el.attrs, { role: 'button', tabindex: '0', 'aria-label': label, title: label }, selector);
        const enter = el.press('Enter');
        assert.ok(enter.prevented && enter.stopped, `${selector}: Enter não chega ao Pannellum nem rola a página`);
        el.press(' ');
        assert.equal(el.clicks, 2, `${selector}: Enter e Espaço disparam o clique`);
        el.press('a');
        el.press('ArrowLeft');
        assert.equal(el.clicks, 2, `${selector}: as outras teclas ficam para o Pannellum`);
    }

    release();
    for (const el of Object.values(controls)) assert.equal(el.count('keydown'), 0, 'listeners tirados no destroy');
    assert.doesNotThrow(() => release(), 'duas vezes não rebenta');
});

test('sem ecrã inteiro no browser, só os controlos que o Pannellum pôs são tocados', () => {
    const zoomIn = fakeControl();
    const release = enhancePannellumControls({ querySelector: (s) => (s === '.pnlm-zoom-in' ? zoomIn : null) });
    assert.equal(zoomIn.attrs['aria-label'], 'Aproximar');
    release();
    assert.equal(zoomIn.count('keydown'), 0);
    assert.doesNotThrow(() => enhancePannellumControls(null)());
});

test('o Pannellum instalado ainda cria os três controlos com estas classes', () => {
    const src = read('node_modules/pannellum/src/js/pannellum.js');
    assert.match(src, /className = 'pnlm-zoom-in pnlm-sprite pnlm-control'/);
    assert.match(src, /className = 'pnlm-zoom-out pnlm-sprite pnlm-control'/);
    assert.match(src, /className = 'pnlm-fullscreen-toggle-button pnlm-sprite/);
    assert.match(src, /controls\.load\.className = 'pnlm-load-button'/);
});

test('a página pública dá ao visualizador o autoLoad memorizado, o onStart e os controlos de 44 px', () => {
    const tours = read('resources/js/Components/VirtualTours/PropertyVirtualTours.jsx');
    assert.match(tours, /useReducer\(tourViewerReducer/);
    assert.match(tours, /autoLoad=\{viewer\.autoLoad\}/);
    assert.match(tours, /onStart=\{\(\) => dispatch\(\{ type: "start" \}\)\}/);
    assert.match(tours, /largeControls/);
    assert.doesNotMatch(tours, /localStorage|sessionStorage/);

    const viewer = read('resources/js/Components/VirtualTours/PanoramaViewer.jsx');
    assert.match(viewer, /enhancePannellumControls\(container\)/);
    assert.match(viewer, /cleanupControls\(\);\s*try \{\s*viewerRef\.current\?\.destroy\(\)/);
    // O efeito só depende das divisões e do autoLoad (não do callback).
    assert.match(viewer, /\}, \[signature, autoLoad\]\);/);

    // A pré-visualização do backoffice continua com autoLoad e sem os 44 px.
    const backoffice = read('resources/js/Components/RealEstateProcesses/VirtualToursSection.jsx');
    assert.match(backoffice, /<PanoramaViewer\s+className="mt-3"\s+autoLoad/);
    assert.doesNotMatch(backoffice, /largeControls/);

    const css = read('resources/css/app.css');
    for (const selector of ['.pnlm-zoom-in', '.pnlm-zoom-out', '.pnlm-fullscreen-toggle-button']) {
        assert.ok(css.includes(`.lf-pano-large-controls ${selector}`), selector);
    }
    assert.match(css, /\.lf-pano-large-controls \.pnlm-zoom-controls \{\s*width: 44px;\s*height: 88px;/);
    assert.match(css, /width: 44px;\s*height: 44px;\s*background-size: 44px 352px;/);
    // O border-top de 1 px do «Afastar» não pode somar à altura (sobreporia o «Aproximar»).
    assert.match(css, /\.lf-pano-large-controls \.pnlm-zoom-out \{\s*box-sizing: border-box;/);
    assert.match(css, /\.pnlm-control:focus-visible/);
});
