import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

import {
    EXTERNAL_TOUR_HOSTS,
    buildPannellumConfig,
    isAllowedTourUrl,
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
