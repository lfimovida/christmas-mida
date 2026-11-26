import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { fitFullFrame, FRAME_MARGIN, HEAD_TOP_CAP, modelTop } from '../../resources/js/Components/Mida/Avatar/avatarFraming.js';

// LF-1737 (dinner stage): V03 is taller than release 3 and wears a hat; at 390 px her head was above
// the canvas. The full-body camera now fits the model's own top; release 3 keeps its frame.

const here = dirname(fileURLToPath(import.meta.url));
const read = (p) => readFileSync(join(here, '../../', p), 'utf8');
const FOV = (2 * Math.atan(12 / 70) * 180) / Math.PI; // the stage's 70 mm full-body lens
const SCALE = Math.tan((17 * Math.PI) / 180) / Math.tan(((FOV / 2) * Math.PI) / 180);
const base = { targetY: 0.86, distance: 3.9 * SCALE, fov: FOV };
const edges = ({ targetY, distance }) => {
    const half = distance * Math.tan(((FOV / 2) * Math.PI) / 180);
    return { top: targetY + half, floor: targetY - half };
};

test('the release frame spans floor -0.34 m to 2.05 m (as tuned for release 3)', () => {
    const e = edges(base);
    assert.ok(Math.abs(e.top - 2.05) < 0.01, `top ${e.top}`);
    assert.ok(Math.abs(e.floor + 0.33) < 0.02, `floor ${e.floor}`);
});

test('release 3 (top 1.70 m) fits: the camera is exactly the release numbers', () => {
    assert.deepEqual(fitFullFrame({ ...base, top: 1.70 }), { targetY: base.targetY, distance: base.distance });
    assert.deepEqual(fitFullFrame({ ...base, top: null }), { targetY: base.targetY, distance: base.distance });
});

test('a taller model with a hat (top 2.10 m): same floor line, top + margin inside the frame', () => {
    const fit = fitFullFrame({ ...base, top: 2.10 });
    const e = edges(fit);
    assert.ok(Math.abs(e.top - (2.10 + FRAME_MARGIN)) < 1e-9, `top ${e.top}`);
    assert.ok(Math.abs(e.floor - edges(base).floor) < 1e-9, 'the floor line does not move');
    assert.ok(fit.distance > base.distance && fit.targetY > base.targetY);
});

test('modelTop caps a stray mesh at the head bone + HEAD_TOP_CAP, and takes the box without a head bone', () => {
    assert.equal(modelTop(1.70, 1.54), 1.70);
    assert.equal(modelTop(9.0, 1.70), 1.70 + HEAD_TOP_CAP);
    assert.equal(modelTop(1.9, null), 1.9);
    assert.equal(modelTop(NaN, 1.7), null);
});

test('wiring: the model reports its top once per scene, the scene fits the camera, the stage opens at the top', () => {
    const model = read('resources/js/Components/Mida/Avatar/MidaModel.jsx');
    const scene = read('resources/js/Components/Mida/Avatar/MidaAvatarScene.jsx');
    const stage = read('resources/js/Pages/Mida/Evento.jsx');
    assert.match(model, /boundsFor\.current === scene/, 'once per loaded scene');
    assert.match(model, /setFromObject\(scene, true\)/, 'skinned vertices, not the bind-pose boxes');
    assert.match(model, /useFrame\(\(\) => \{\s*reportBounds\(\);/, 'before the reduced-motion return');
    assert.match(scene, /fitFullFrame\(\{ targetY: config\?\.camera_target_y \?\? 0\.86/);
    assert.match(scene, /onBounds=\{variant === "full" \? setModelTop : null\}/, 'the bust is not refitted');
    assert.match(stage, /setStage\(true\);[\s\S]{0,200}window\.scrollTo\?\.\(0, 0\)/);
});
