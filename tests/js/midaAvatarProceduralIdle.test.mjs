import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { applyHairCutout, HAIR_CUTOUT_ENABLED, HAIR_ROUGHNESS_MIN, needsHairCutout } from '../../resources/js/Components/Mida/Avatar/hairCutout.js';
import * as THREE from 'three';
import { applyIdleOffset, BONE_PATTERNS, findBoneRoles, idleEntry, idleOffsets, motionClipNames, nextSaccade, STATIC_CLIP_SECONDS, switchClip } from '../../resources/js/Components/Mida/Avatar/proceduralIdle.js';

// LF-1737 (André 26/11): Mida 3.0 (Ingryd's V03) ships one single-frame «Idle» pose and no motion.
// The pose is kept, and the bust breathes, drifts and looks around on top of it.

const here = dirname(fileURLToPath(import.meta.url));
const model = readFileSync(join(here, '../../resources/js/Components/Mida/Avatar/MidaModel.jsx'), 'utf8');

// V03's bones as GLTFLoader names them («.» stripped), plus the MPFB and Mixamo spellings.
const V03 = ['root', 'spine_01x', 'spine_02x', 'spine_03x', 'neckx', 'headx', 'shoulderl', 'shoulderr', 'c_eyel', 'c_eyer', 'c_eye_targetx', 'c_eye_offsetl', 'arm_stretchl'];

test('a single-frame pose is not motion; a real clip is', () => {
    assert.deepEqual(motionClipNames([{ name: 'Idle', duration: 0.04 }]), []);
    assert.deepEqual(motionClipNames([{ name: 'Idle', duration: 0.04 }, { name: 'talk', duration: 3.2 }]), ['talk']);
    assert.deepEqual(motionClipNames([]), []);
    assert.equal(STATIC_CLIP_SECONDS, 0.1);
});

test('bone roles: V03 (Auto-Rig Pro, sanitized), MPFB and Mixamo; controllers and offsets are not eyes', () => {
    const roles = findBoneRoles(V03);
    assert.deepEqual(roles, { spineLow: 'spine_02x', spineHigh: 'spine_03x', neck: 'neckx', head: 'headx', shoulderL: 'shoulderl', shoulderR: 'shoulderr', eyeL: 'c_eyel', eyeR: 'c_eyer' });
    assert.equal(findBoneRoles(['spine.02.x', 'head.x', 'c_eye.l']).head, 'head.x');
    assert.deepEqual(findBoneRoles(['mixamorigSpine1', 'mixamorigSpine2', 'mixamorigNeck', 'mixamorigHead', 'mixamorigLeftShoulder']),
        { spineLow: 'mixamorigSpine1', spineHigh: 'mixamorigSpine2', neck: 'mixamorigNeck', head: 'mixamorigHead', shoulderL: 'mixamorigLeftShoulder' });
    assert.equal(findBoneRoles(['spine02', 'head', 'neck01']).neck, 'neck01');
    assert.equal(BONE_PATTERNS.eyeL.test('c_eye_offsetl'), false);
});

test('offsets stay small (life, not twitches) and differ by state', () => {
    const max = (o) => Math.max(...Object.values(o).flat().map(Math.abs));
    for (let t = 0; t < 30; t += 0.37) {
        for (const s of ['idle', 'listening', 'thinking', 'speaking']) {
            assert.ok(max(idleOffsets(t, s)) < 5 * Math.PI / 180, `${s} at ${t}`);
        }
    }
    const t = 1.23;
    assert.notDeepEqual(idleOffsets(t, 'speaking').head, idleOffsets(t, 'idle').head, 'more head motion while speaking');
    assert.ok(idleOffsets(t, 'thinking').head[2] > idleOffsets(t, 'idle').head[2], 'thinking tilts the head');
    assert.notDeepEqual(idleOffsets(0.5).spineHigh, idleOffsets(2.6).spineHigh, 'she breathes');
});

test('saccades hold, then jump; mostly near the centre', () => {
    let seq = [0.9, 0.5, 0.5, 0.0];
    const rnd = () => seq.shift() ?? 0.5;
    const a = nextSaccade(0, null, rnd);
    assert.ok(a.until >= 0.4 && a.until <= 2.5);
    assert.equal(nextSaccade(a.until - 0.01, a, rnd), a, 'held until its time');
    const b = nextSaccade(a.until + 0.01, a, () => 0.99);
    assert.notEqual(b, a);
    assert.ok(Math.abs(b.y) <= 4 * Math.PI / 180);
});

// t72 (#1854 a1 HIGH-1): three's PropertyMixer writes a bone only when the mixed value changes, so a
// one-key pose is written ONCE; multiplying onto the bone every frame then piles up (135° in 10 s).
// Real AnimationMixer, 60 fps, 60 s: the bone stays within the offsets' few degrees of the pose.
function runIdle({ withPose, seconds = 60, state = 'speaking' }) {
    const root = new THREE.Object3D();
    const bone = new THREE.Bone(); bone.name = 'headx'; root.add(bone);
    const rest = new THREE.Quaternion().setFromEuler(new THREE.Euler(0.05, 0, 0));
    bone.quaternion.copy(rest);
    const pose = new THREE.Quaternion().setFromEuler(new THREE.Euler(0.3, 0.1, 0));
    const mixer = new THREE.AnimationMixer(root);
    if (withPose) mixer.clipAction(new THREE.AnimationClip('Idle', -1, [new THREE.QuaternionKeyframeTrack('headx.quaternion', [0], pose.toArray())])).play();
    const entry = idleEntry('head', bone);
    const q = new THREE.Quaternion(), e = new THREE.Euler();
    let sac = null, worst = 0;
    const target = withPose ? pose : rest;
    for (let f = 1; f <= seconds * 60; f++) {
        const t = f / 60;
        mixer.update(1 / 60);
        sac = nextSaccade(t, sac);
        const o = idleOffsets(t, state, sac).head;
        applyIdleOffset(entry, q.setFromEuler(e.set(o[0], o[1], o[2])));
        worst = Math.max(worst, bone.quaternion.angleTo(target) * 180 / Math.PI);
    }
    return { worst, bone, pose, mixer, entry };
}

test('posed bone under a real AnimationMixer: offsets stay on the pose, never accumulate', () => {
    const { worst } = runIdle({ withPose: true });
    assert.ok(worst < 4, `head left the pose by ${worst.toFixed(1)}° (expected only the ~1-3° drift)`);
});

test('unposed bone (no track): offsets stay on the rest rotation', () => {
    const { worst } = runIdle({ withPose: false });
    assert.ok(worst < 4, `head left rest by ${worst.toFixed(1)}°`);
});

test('a new pose written by the mixer later becomes the base', () => {
    const { bone, mixer, entry } = runIdle({ withPose: true, seconds: 2 });
    const other = new THREE.Quaternion().setFromEuler(new THREE.Euler(-0.4, 0.2, 0));
    mixer.stopAllAction();
    bone.quaternion.copy(other); // what a newly played clip writes
    applyIdleOffset(entry, new THREE.Quaternion());
    assert.ok(bone.quaternion.angleTo(other) < 1e-6, 'identity offset on the new pose = the new pose');
});

test('remount on the cached scene bakes nothing in (t76 LOW-1)', () => {
    const bone = new THREE.Bone(); bone.name = 'neckx';
    const rest = new THREE.Quaternion().setFromEuler(new THREE.Euler(0.05, 0, 0));
    bone.quaternion.copy(rest);
    const off = new THREE.Quaternion().setFromEuler(new THREE.Euler(0.03, 0.02, 0));
    for (let mount = 0; mount < 5; mount++) {
        const entry = idleEntry('neck', bone);
        assert.ok(bone.quaternion.angleTo(rest) < 1e-6, `mount ${mount}: bone back on its rest`);
        applyIdleOffset(entry, off); // the bone is left holding rest × offset, as on unmount
    }
    const entry = idleEntry('neck', bone);
    applyIdleOffset(entry, new THREE.Quaternion());
    assert.ok(bone.quaternion.angleTo(rest) < 1e-6, 'after 5 remounts the base is still the rest');
});

test('MidaModel wiring: pose-only models get the procedural bust; offsets never pile up; reduced motion respected', () => {
    assert.match(model, /motionClipNames\(animations\)\.length === 0/);
    assert.match(model, /applyIdleOffset\(entry, idleQuat/, 'offsets go through applyIdleOffset (base kept, no pile-up)');
    assert.doesNotMatch(model, /bone\.quaternion\.multiply\(idleQuat/, 'never multiply straight onto the bone');
    assert.match(model, /if \(reducedMotion\) return;[\s\S]*LF-1737: the procedural body/, 'reduced motion returns before the procedural body');
    assert.match(model, /useEffect\(\(\) => \{ applyHairCutout\(scene\); \}, \[scene\]\)/, 'hair cut-out applied per loaded scene');
    assert.match(model, /!idleRig\?\.entries\.some\(\(e\) => e\.role === "head"\)/, 'the old head drift does not run twice');
});

// Event port: V03's opaque hair cards become cut-outs; release 3's eyelashes (MASK, not «hair») and
// hair without a texture are left alone.
test('hair cut-out: only opaque, textured «hair» materials; gloss off; once each', () => {
    const map = {};
    const hair = new THREE.MeshPhysicalMaterial({ name: 'Women_ShortHair_01_Hair01_Texture Region', map, clearcoat: 1 });
    const lashes = new THREE.MeshStandardMaterial({ name: 'Mida.eyelashes02', map, alphaTest: 0.5 });
    const plain = new THREE.MeshStandardMaterial({ name: 'Hair_solid' });
    const blended = new THREE.MeshStandardMaterial({ name: 'Hair_blend', map, transparent: true });
    const skin = new THREE.MeshStandardMaterial({ name: 'Material.002', map });
    assert.equal(needsHairCutout(hair), true);
    [lashes, plain, blended, skin].forEach((m) => assert.equal(needsHairCutout(m), false, m.name));
    const scene = new THREE.Group();
    [hair, hair, lashes, plain, blended, skin].forEach((m) => scene.add(new THREE.Mesh(new THREE.BufferGeometry(), m)));
    assert.deepEqual(applyHairCutout(scene), [hair.name]);
    // 27/11: the cut-out made V03 bald (2-5 % of each hair texture has alpha); the hair stays opaque.
    assert.equal(HAIR_CUTOUT_ENABLED, false);
    assert.equal(hair.alphaToCoverage, false, 'hair stays opaque (no cut-out)');
    assert.equal(hair.alphaTest, 0, 'no strand is dropped');
    assert.equal(hair.transparent, false);
    assert.equal(hair.clearcoat, 0);
    assert.ok(hair.roughness >= HAIR_ROUGHNESS_MIN, 'matte, not plastic');
    assert.equal(lashes.alphaTest, 0.5, 'eyelashes as exported');
    assert.equal(skin.alphaTest, 0);
    assert.deepEqual(applyHairCutout(scene), [], 'a second pass changes nothing');
});

// LF-1737 (Christmas dinner, André 27/11 on PROD): V03 snapped to the bind A-pose (arms out, tablet
// floating) on every state change, then back to Idle. Real AnimationMixer, V03's shape: one one-key
// «Idle» pose for every state, bind pose ≠ pose.
function poseRig() {
    const root = new THREE.Object3D();
    const bone = new THREE.Bone(); bone.name = 'arm_stretchl'; root.add(bone);
    const bind = new THREE.Quaternion(); // A-pose: arm out
    bone.quaternion.copy(bind);
    const pose = new THREE.Quaternion().setFromEuler(new THREE.Euler(0, 0, 1.2)); // arm hugging the tablet
    const mixer = new THREE.AnimationMixer(root);
    const idle = mixer.clipAction(new THREE.AnimationClip('Idle', -1, [new THREE.QuaternionKeyframeTrack('arm_stretchl.quaternion', [0], pose.toArray())]));
    return { bone, pose, mixer, actions: { Idle: idle } };
}
const loops = { LoopOnce: THREE.LoopOnce, LoopRepeat: THREE.LoopRepeat };
const worstOver = (rig, frames) => {
    let worst = 0;
    for (let f = 0; f < frames; f++) { rig.mixer.update(1 / 60); worst = Math.max(worst, rig.bone.quaternion.angleTo(rig.pose) * 180 / Math.PI); }
    return worst;
};

test('pose-only model: state changes keep the pose, the bind A-pose never shows (Christmas snap)', () => {
    const rig = poseRig();
    let current = switchClip(rig.actions, rig.actions.Idle, null, { procedural: true, ...loops });
    let worst = worstOver(rig, 2);
    for (const state of ['listening', 'thinking', 'speaking', 'idle', 'listening']) {
        current = switchClip(rig.actions, rig.actions.Idle, current, { procedural: true, ...loops });
        worst = Math.max(worst, worstOver(rig, 40));
        assert.equal(current, rig.actions.Idle, state);
    }
    assert.ok(worst < 0.5, `arm left the Idle pose by ${worst.toFixed(1)}° on a state change`);
});

test('control: the old fade-out + reset/fade-in of the SAME pose shows the bind pose (the bug)', () => {
    const rig = poseRig();
    rig.actions.Idle.reset().fadeIn(0.4).play();
    worstOver(rig, 60);
    rig.actions.Idle.fadeOut(0.4); // old effect cleanup
    rig.actions.Idle.reset().fadeIn(0.4).play(); // old effect body, same action
    const worst = worstOver(rig, 30);
    assert.ok(worst > 20, `expected the A-pose to show through, got ${worst.toFixed(1)}°`);
});

test('models with real clips still crossfade: the old clip fades out, the new one fades in', () => {
    const root = new THREE.Object3D();
    const bone = new THREE.Bone(); bone.name = 'headx'; root.add(bone);
    const mixer = new THREE.AnimationMixer(root);
    const clip = (name) => new THREE.AnimationClip(name, 2, [new THREE.NumberKeyframeTrack('headx.position[x]', [0, 2], [0, 1])]);
    const actions = { idle: mixer.clipAction(clip('idle')), speaking: mixer.clipAction(clip('speaking')) };
    let current = switchClip(actions, actions.idle, null, loops);
    mixer.update(0.5);
    current = switchClip(actions, actions.speaking, current, loops);
    assert.equal(current, actions.speaking);
    mixer.update(0.2);
    const wi = actions.idle.getEffectiveWeight(), ws = actions.speaking.getEffectiveWeight();
    assert.ok(wi > 0 && wi < 1 && ws > 0 && ws < 1, `mid-crossfade weights ${wi} / ${ws}`);
    assert.equal(switchClip(actions, actions.speaking, current, loops), actions.speaking, 'same clip again: kept');
});

test('MidaModel wiring: state changes go through switchClip; no cleanup fade of the playing action', () => {
    assert.match(model, /currentAction\.current = switchClip\(actions, nextAction, currentAction\.current, \{\s*procedural,/);
    assert.doesNotMatch(model, /nextAction\.reset\(\)\.fadeIn/);
    assert.doesNotMatch(model, /return \(\) => \{\s*nextAction\.fadeOut/);
});
