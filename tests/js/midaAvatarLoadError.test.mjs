// 16/11, release #4: a GLB that GLTFLoader cannot read fell back to the static portrait with no
// visible reason. The admin preview now says the 3D model did not load and why (sanitised);
// the widget and the Academia keep the silent fallback.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { loadModule } from './renderPage.mjs';

const source = (path) => readFileSync(new URL(`../../resources/js/${path}`, import.meta.url), 'utf8');
const { AvatarErrorBoundary, safeAvatarError } = await loadModule('Components/Mida/Avatar/MidaAvatar.jsx');
const fallback = React.createElement('img', { src: '/mida/avatar/mida-fallback.png', alt: 'Mida' });

function renderFailed(props, error) {
    const boundary = new AvatarErrorBoundary({ fallback, ...props });
    boundary.state = AvatarErrorBoundary.getDerivedStateFromError(error);
    return renderToStaticMarkup(boundary.render());
}

test('the loader error is described without URLs, paths, hashes or tokens', () => {
    assert.equal(safeAvatarError(new TypeError("Cannot read properties of undefined (reading 'uri')")), "Cannot read properties of undefined (reading 'uri')");
    const fetchError = safeAvatarError(new Error('Could not load https://dev.lf.pt/admin/mida-assets/4/files/full/9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08.glb?token=abc: fetch responded with 404'));
    assert.doesNotMatch(fetchError, /admin|mida-assets|9f86d081|token|abc|https?:/);
    assert.match(fetchError, /404/);
    assert.doesNotMatch(safeAvatarError(new Error('ENOENT C:\\Users\\franc\\storage\\app\\private\\mida-visual\\x.glb')), /Users|storage|private/);
    assert.doesNotMatch(safeAvatarError(new Error('failed /var/www/html/storage/app/x.glb')), /var|www|storage/);
    assert.doesNotMatch(safeAvatarError(new Error('ENOENT storage/app/private/mida-visual/x.glb')), /storage|private|mida-visual/);
    assert.doesNotMatch(safeAvatarError(new Error('Unauthorized eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.abcDEFghiJKLmnoPQRstu')), /eyJ|abcDEF/);
    assert.ok(safeAvatarError(new Error('x'.repeat(500))).length <= 160);
    assert.equal(safeAvatarError('weird'), 'Erro desconhecido.');
    assert.equal(safeAvatarError(new Error('')), 'Erro desconhecido.');
});

test('admin preview: the failure is shown next to the fallback portrait', () => {
    const html = renderFailed({ showLoadError: true }, new TypeError("Cannot read properties of undefined (reading 'uri')"));
    assert.match(html, /mida-fallback\.png/, 'the fallback stays');
    assert.match(html, /role="alert"/);
    assert.match(html, /O modelo 3D não foi carregado/);
    assert.match(html, /reading &#x27;uri&#x27;/);
});

test('widget and Academia keep the silent fallback (production behaviour unchanged)', () => {
    const html = renderFailed({}, new Error('boom'));
    assert.equal(html, renderToStaticMarkup(fallback));
    const preview = source('Pages/Admin/MidaVisualAssetPreview.jsx');
    assert.equal((preview.match(/<MidaAvatar [^>]*showLoadError/g) || []).length, 2, 'bust and full in the preview');
    for (const path of ['Components/Mida/MidaWidget.jsx', 'Components/Mida/MidaInlinePanel.jsx']) {
        assert.doesNotMatch(source(path), /showLoadError/, path);
    }
});
