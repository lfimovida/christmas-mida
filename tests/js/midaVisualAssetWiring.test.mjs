import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { loadPage, renderPage, plain } from './renderPage.mjs';

const source = (path) => readFileSync(new URL(`../../resources/js/${path}`, import.meta.url), 'utf8');

test('active and preview releases render office and MIDA in one fullscreen Canvas', () => {
    const widget = source('Components/Mida/MidaWidget.jsx');
    const inline = source('Components/Mida/MidaInlinePanel.jsx');
    const avatar = source('Components/Mida/Avatar/MidaAvatar.jsx');
    const scene = source('Components/Mida/Avatar/MidaAvatarScene.jsx');
    const model = source('Components/Mida/Avatar/MidaModel.jsx');
    const environment = source('Components/Mida/Avatar/MidaEnvironment.jsx');
    const preview = source('Pages/Admin/MidaVisualAssetPreview.jsx');

    assert.equal((widget.match(/assetUrls=\{currentVisualAssets\}/g) || []).length, 2, 'widget and fullscreen use the same active release');
    assert.match(inline, /assetUrls=\{midaVisualAssets\}/, 'Academia receives the active release');
    assert.match(avatar, /<MidaAvatarScene[^>]+assetUrls=\{assetUrls\}/);
    assert.match(scene, /<MidaModel[^>]+assetUrls=\{assetUrls\}/);
    assert.match(model, /variant === "full" \? assetUrls\?\.full \|\| MODEL_URL_FULL : assetUrls\?\.bust \|\| MODEL_URL/);
    // LF-101082: the tolerant loader (glbReport.js) strips textures whose image is missing before parsing.
    assert.match(model, /useGLTF\(url, undefined, undefined, tolerantGlbLoader\)/);
    assert.match(model, /useGLTF\.preload\(MODEL_URL, undefined, undefined, tolerantGlbLoader\)/);
    assert.equal((preview.match(/assetUrls=\{assetUrls\}/g) || []).length, 2, 'preview passes its explicit release to bust and full');
    assert.match(widget, /sceneConfig=\{currentVisualAssets\?\.scene\}/, 'fullscreen receives the active scene config');
    assert.match(preview, /sceneConfig=\{assetUrls\.scene\}/, 'preview uses the draft scene config');
    assert.doesNotMatch(widget + preview, /backgroundImage.*office|assetUrls\.background|currentVisualAssets\.background/, 'office is not a CSS image');
    const canvas = scene.slice(scene.indexOf('<Canvas'), scene.lastIndexOf('</Canvas>'));
    assert.equal((canvas.match(/<Canvas\b/g) || []).length, 1);
    assert.match(canvas, /<MidaEnvironment url=\{office\} config=\{sceneConfig\}/);
    assert.match(canvas, /<MidaModel[^>]+sceneConfig=\{variant === "full" \? sceneConfig : null\}/);
    assert.match(scene, /variant === "full" \? assetUrls\?\.environment : null/);
    assert.match(environment, /useGLTF\(url\)/);
    assert.match(environment, /environment_x|environment_rotation_y|environment_scale/);
    assert.match(model, /avatar_x|avatar_rotation_y|model_scale/);
    assert.match(scene, /config\?\.camera_distance/, 'renderer applies camera settings');
    assert.match(scene, /sceneConfig\?\.light_intensity/, 'renderer applies lighting settings');
    assert.match(scene, /<EnvironmentBoundary key=\{office\}/, 'office failure is isolated from avatar');
    assert.match(scene, /onError=\{\(\) => setFailedOffice\(office\)\}/, 'failed office restores the previous visual setup');
    assert.match(scene, /variant === "full" && !office && \(/, 'the avatar keeps its contact shadow after office failure');
    assert.doesNotMatch(preview, /MidaWidget|useMidaVoice|useMidaAzureVoice/, 'preview stays visual-only');
});

test('release management and preview show the selected environment', async () => {
    const auth = { user: { name: 'Visual Artist' } };
    const Manage = await loadPage('Admin/MidaVisualAssets.jsx');
    const release = {
        id: 7, note: 'Escritório', created_at: '2026-09-25T10:00:00Z', creator_name: 'Visual Artist',
        bust: { original_name: 'mida.glb' }, full: { original_name: 'mida-full.glb' },
        environment: { original_name: 'office.glb' },
        scene: { camera_distance: 4.5, camera_x: 0, camera_target_y: 0.95, light_intensity: 1.2, model_scale: 0.9,
            avatar_x: 0.7, avatar_y: 0, avatar_z: -0.5, avatar_rotation_y: 0,
            environment_x: 0, environment_y: 0, environment_z: 0, environment_rotation_y: 0, environment_scale: 1 },
    };
    const management = plain(renderPage(Manage, { auth, releases: [release], activeReleaseId: null }));
    assert.match(management, /office\.glb/);
    assert.match(management, /distância 4\.5 m \/ altura 0\.95 m/);
    assert.match(management, /Ambiente 3D · escritório/);

    const Preview = await loadPage('Admin/MidaVisualAssetPreview.jsx');
    const html = renderPage(Preview, { auth, release, assetUrls: {
        bust: '/bust.glb', full: '/full.glb', environment: '/office.glb', scene: release.scene,
    } });
    assert.match(plain(html), /escritório 3D da release/);
    assert.match(plain(html), /Luz 1\.2× · Escala MIDA 0\.9×/);
});

test('one combined GLB drives both views: body clips everywhere, the bust frames the head', async () => {
    const model = source('Components/Mida/Avatar/MidaModel.jsx');
    assert.match(model, /const combined = !!assetUrls\?\.combined;/);
    assert.match(model, /CLIP_FOR_STATE\[combined \? "full" : variant\]/, 'a combined model plays stand/talk in the bust view too');
    assert.match(model, /combined && variant !== "full" \? combinedBustOffset\(scene\)/, 'only the bust view of a combined model is offset');
    // The animated group wraps the offset (review of #852): the tilt pivots at the head, not the feet.
    assert.match(model, /<group ref=\{group\} dispose=\{null\}>\s*<group position=\{bustOffset\}>\s*<primitive object=\{scene\} \/>/, 'the animated group wraps the offset');
    assert.doesNotMatch(model, /<group position=\{bustOffset\}>\s*<group ref=\{group\}/, 'the offset must not wrap the animated group');
    assert.match(model, /obj\.morphTargetDictionary && obj\.morphTargetInfluences/, 'lip-sync still finds the morphs of any mesh');
    // A single-model release is never offered as a plain bust (the server refuses it too).
    assert.match(source('Pages/Admin/MidaVisualAssets.jsx'), /sourceOptions\.filter\(\(release\) => slot !== "bust" \|\| !release\.combined\)/);

    const auth = { user: { name: 'Visual Artist' } };
    const Manage = await loadPage('Admin/MidaVisualAssets.jsx');
    const release = {
        id: 9, note: 'Indy v02', created_at: '2026-11-02T10:00:00Z', creator_name: 'Visual Artist', combined: true,
        bust: { original_name: 'MIDA_COMPLETA.glb' }, full: { original_name: 'MIDA_COMPLETA.glb' }, environment: null,
        scene: { camera_distance: 3.9, camera_x: 0, camera_target_y: 0.86, light_intensity: 1, model_scale: 1,
            avatar_x: 0, avatar_y: 0, avatar_z: 0, avatar_rotation_y: 0,
            environment_x: 0, environment_y: 0, environment_z: 0, environment_rotation_y: 0, environment_scale: 1 },
    };
    const html = plain(renderPage(Manage, { auth, releases: [release], activeReleaseId: null }));
    assert.match(html, /Modelo único · busto e corpo inteiro/);
    assert.match(html, /até 32 MB/);
    assert.doesNotMatch(html, /Modelo incompleto/, 'no warnings, no box');

    // A static model (02/11): accepted, and the backoffice says what is missing.
    const warnings = ['Sem animações: a Mida fica parada.', 'Sem morph de boca: sem lip-sync.'];
    const listed = plain(renderPage(Manage, { auth, releases: [{ ...release, warnings }], activeReleaseId: null }));
    assert.match(listed, /Modelo incompleto: a Mida funciona, mas não a 100%/);
    assert.match(listed, /Sem animações: a Mida fica parada\./);
    assert.match(listed, /Sem morph de boca: sem lip-sync\./);
    const Preview = await loadPage('Admin/MidaVisualAssetPreview.jsx');
    const preview = plain(renderPage(Preview, { auth, release, warnings, assetUrls: { bust: '/b.glb', full: '/f.glb', combined: true, environment: null, scene: release.scene } }));
    assert.match(preview, /Sem animações: a Mida fica parada\./);
});
