// LF-1737 (André 26/11): Mida 3.0 arrives with no body clips (one single-frame «Idle» pose).
// Until her clips exist, the bust is kept alive procedurally: breathing in the spine and shoulders,
// a slow neck/head drift (more while she speaks), and small eye saccades. Plain math (no three.js), so
// tests/js runs it in node. MidaModel applies the angles on top of the pose the model stands in.

/** A clip this short (one keyframe, or nearly) is a pose, not motion. */
export const STATIC_CLIP_SECONDS = 0.1;

/** The clips that actually move (name + duration); a GLB whose clips are all poses has none. */
export function motionClipNames(clips = []) {
    return clips.filter((c) => c && typeof c.name === "string" && Number(c.duration) > STATIC_CLIP_SECONDS).map((c) => c.name);
}

/** Bone roles, matched by name across the rigs we have (Auto-Rig Pro «spine_02.x», MPFB «spine02», Mixamo «Spine1»). */
// GLTFLoader strips «.» and «:» from node names (PropertyBinding.sanitizeNodeName): «spine_02.x» arrives as
// «spine_02x», «mixamorig:Spine1» as «mixamorigSpine1», so every separator is optional.
export const BONE_PATTERNS = {
    spineLow: /^(spine_?0?2(\.?x)?|mixamorig:?spine1|spine1)$/i,
    spineHigh: /^(spine_?0?3(\.?x)?|mixamorig:?spine2|spine2|chest)$/i,
    neck: /^(neck(_?0?1)?(\.?x)?|mixamorig:?neck)$/i,
    head: /^(head(\.?x)?|mixamorig:?head)$/i,
    shoulderL: /^(shoulder\.?l|clavicle[._]?l|mixamorig:?leftshoulder|leftshoulder)$/i,
    shoulderR: /^(shoulder\.?r|clavicle[._]?r|mixamorig:?rightshoulder|rightshoulder)$/i,
    eyeL: /^(c_eye\.?l|eye[._]?l|lefteye|mixamorig:?lefteye)$/i,
    eyeR: /^(c_eye\.?r|eye[._]?r|righteye|mixamorig:?righteye)$/i,
};

/** The first bone name matching each role, from a list of names. */
export function findBoneRoles(names = []) {
    const roles = {};
    for (const [role, re] of Object.entries(BONE_PATTERNS)) {
        const hit = names.find((n) => re.test(String(n)));
        if (hit) roles[role] = hit;
    }
    return roles;
}

const DEG = Math.PI / 180;

/**
 * Euler offsets (radians, [x, y, z]) per role at time `t` (seconds) for `state`, plus the eye
 * gaze from `saccade`. Small on purpose: at the portrait lens a degree reads as life, three as a twitch.
 */
export function idleOffsets(t, state = "idle", saccade = { x: 0, y: 0 }) {
    const speaking = state === "speaking";
    const listening = state === "listening";
    const breath = Math.sin(t * 2 * Math.PI * 0.23); // ~14 breaths a minute
    const amp = speaking ? 1 : listening ? 0.6 : 0.4;
    const nod = Math.sin(t * 1.7) * 1.1 * amp + Math.sin(t * 0.37) * 0.8;
    const turn = Math.sin(t * 0.23) * 1.6 + (speaking ? Math.sin(t * 2.9) * 0.7 : 0);
    const tilt = state === "thinking" ? 3.4 : Math.sin(t * 0.31) * 0.6;
    return {
        spineLow: [breath * 0.5 * DEG, Math.sin(t * 0.17) * 0.6 * DEG, 0],
        spineHigh: [breath * 0.7 * DEG, 0, Math.sin(t * 0.21) * 0.4 * DEG],
        neck: [nod * 0.4 * DEG, turn * 0.4 * DEG, tilt * 0.3 * DEG],
        head: [nod * 0.6 * DEG, turn * 0.6 * DEG, tilt * 0.7 * DEG],
        shoulderL: [0, 0, breath * 0.6 * DEG],
        shoulderR: [0, 0, -breath * 0.6 * DEG],
        eyeL: [saccade.x, saccade.y, 0],
        eyeR: [saccade.x, saccade.y, 0],
    };
}

/**
 * Eye saccades: hold a small gaze offset for 0.4-2.5 s, then jump to the next one; mostly near the
 * centre (she looks at the person), sometimes a little aside. `random` is injectable for tests.
 */
export function nextSaccade(t, current, random = Math.random) {
    if (current && t < current.until) return current;
    const aside = random() < 0.25;
    const range = aside ? 4 : 1.5;
    return {
        x: (random() * 2 - 1) * range * 0.6 * DEG,
        y: (random() * 2 - 1) * range * DEG,
        until: t + 0.4 + random() * 2.1,
    };
}

/**
 * One rig entry: the bone and the rotation the offset goes on top of. useGLTF caches the scene, so
 * on a remount the bone still holds our last offset: its true rest is kept once on the bone
 * (userData.midaIdleRest, t76 #1854 LOW-1) and the bone is put back on it, so remounts bake nothing in.
 * `written` = rest: until the mixer writes a pose, the base stays the rest.
 */
export function idleEntry(role, bone) {
    const rest = (bone.userData.midaIdleRest ??= bone.quaternion.clone());
    bone.quaternion.copy(rest);
    return { role, bone, base: rest.clone(), written: rest.clone() };
}

/**
 * Sets entry.bone to base × offset (offset = a quaternion). three's PropertyMixer writes a bone only
 * when the mixed value CHANGES (a one-key pose is written once, then never again), so the bone can
 * not be trusted to hold the pose next frame: it still holds what we wrote. The base is re-read only
 * when something else (the mixer, a new clip) wrote the bone since our last frame; otherwise the
 * stored base is reused, so offsets never pile up whether the mixer writes every frame or once.
 */
export function applyIdleOffset(entry, offset) {
    const q = entry.bone.quaternion;
    if (!q.equals(entry.written)) entry.base.copy(q);
    q.copy(entry.base).multiply(offset);
    entry.written.copy(q);
}

/**
 * Plays `next` for a state change (LF-1737, Christmas dinner 27/11). V03 has ONE clip («Idle», a pose)
 * for every state: fading that action out and back in from weight 0 let the bind A-pose show through
 * for the length of the fade (arms out, the tablet floating at the chest). So the action already
 * playing is kept as it is, other running actions fade out, and a pose-only model starts at full
 * weight instead of fading in from the bind pose. Returns the action now playing.
 */
export function switchClip(actions, next, current, { procedural = false, once = false, LoopOnce, LoopRepeat, fade = 0.4 } = {}) {
    if (!next) return current;
    if (next === current && next.isRunning()) return current;
    Object.values(actions).forEach((action) => {
        if (action && action !== next && action.isRunning()) action.fadeOut(fade);
    });
    if (once) {
        next.setLoop(LoopOnce, 1);
        next.clampWhenFinished = false;
    } else {
        next.setLoop(LoopRepeat, Infinity);
    }
    next.reset();
    if (procedural) next.setEffectiveWeight(1).play();
    else next.fadeIn(fade).play();
    return next;
}
