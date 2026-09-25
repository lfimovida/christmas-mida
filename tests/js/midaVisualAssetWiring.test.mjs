import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const source = (path) => readFileSync(new URL(`../../resources/js/${path}`, import.meta.url), 'utf8');

test('active and preview GLB URLs reach the existing renderer for both variants', () => {
    const widget = source('Components/Mida/MidaWidget.jsx');
    const inline = source('Components/Mida/MidaInlinePanel.jsx');
    const avatar = source('Components/Mida/Avatar/MidaAvatar.jsx');
    const scene = source('Components/Mida/Avatar/MidaAvatarScene.jsx');
    const model = source('Components/Mida/Avatar/MidaModel.jsx');
    const preview = source('Pages/Admin/MidaVisualAssetPreview.jsx');

    assert.equal((widget.match(/assetUrls=\{currentVisualAssets\}/g) || []).length, 2, 'widget and fullscreen use the same active release');
    assert.match(inline, /assetUrls=\{midaVisualAssets\}/, 'Academia receives the active release');
    assert.match(avatar, /<MidaAvatarScene[^>]+assetUrls=\{assetUrls\}/);
    assert.match(scene, /<MidaModel[^>]+assetUrls=\{assetUrls\}/);
    assert.match(model, /variant === "full" \? assetUrls\?\.full \|\| MODEL_URL_FULL : assetUrls\?\.bust \|\| MODEL_URL/);
    assert.match(model, /useGLTF\(url\)/);
    assert.equal((preview.match(/assetUrls=\{assetUrls\}/g) || []).length, 2, 'preview passes its explicit release to bust and full');
    assert.doesNotMatch(preview, /MidaWidget|useMidaVoice|useMidaAzureVoice/, 'preview stays visual-only');
});
