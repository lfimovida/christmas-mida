import { forwardRef, useEffect, useImperativeHandle, useMemo, useRef } from "react";
import { useFrame } from "@react-three/fiber";
import { useAnimations, useGLTF } from "@react-three/drei";
import * as THREE from "three";
import { useVisualAssetLease } from "./visualAssetCache";
import { applyIdleOffset, findBoneRoles, idleEntry, idleOffsets, motionClipNames, nextSaccade, switchClip } from "./proceduralIdle";
import { applyHairCutout } from "./hairCutout";
import { modelTop } from "./avatarFraming";
import { EXPECTED_CLIPS, reportForView, tolerantGlbLoader } from "./glbReport";

// Bump MODEL_VERSION whenever public/mida/avatar/mida.glb changes so browsers
// (and the CDN/proxy) do not keep serving the previous model.
export const MODEL_VERSION = "2026-09-06-v54";
const MODEL_URL = `/mida/avatar/mida.glb?v=${MODEL_VERSION}`;
// The standing, full-body Mida — used by the full-screen mode, where there is room for her.
const MODEL_URL_FULL = `/mida/avatar/mida-full.glb?v=${MODEL_VERSION}`;

// The bust carries head clips named after the states; the full body also carries mocap clips, so a
// standing presenter maps onto those instead (she talks with her hands, waves hello, walks in).
const CLIP_FOR_STATE = {
    bust: { idle: "idle", listening: "listening", thinking: "thinking", speaking: "speaking", greet: "greet" },
    full: { idle: "stand", listening: "stand", thinking: "stand", speaking: "talk", greet: "wave", entrance: "walk_in" },
};

// The mouth-open morph used for the wave-1 pseudo lip-sync. The MakeHuman/MPFB
// export names visemes after the Microsoft viseme table (aa_02 = viseme id 2,
// "aa"), which is also what Azure Speech emits — so the first name that exists
// wins.
const MOUTH_OPEN_CANDIDATES = ["viseme_aa", "aa_02", "aa_ah_ax_01", "jawOpen"];

const rand = (min, max) => min + Math.random() * (max - min);
// Scratch objects for the procedural bust (no allocation per frame).
const idleQuat = new THREE.Quaternion();
const idleEuler = new THREE.Euler();

// A combined GLB (one file with the whole character, origin at her feet) in the bust view: the
// bust camera looks at the model origin, so the model is moved down until the head centre sits
// there. The head centre is taken this far below the top of the model (hair to chin ~0.24 m).
export const COMBINED_HEAD_CENTRE_BELOW_TOP = 0.12;

/** The offset that puts the head of a combined model at the bust camera's origin (bind pose). */
export function combinedBustOffset(scene) {
    scene.updateMatrixWorld(true);
    const box = new THREE.Box3().setFromObject(scene);
    if (box.isEmpty()) return [0, 0, 0];
    const centre = box.getCenter(new THREE.Vector3());
    return [-centre.x, -(box.max.y - COMBINED_HEAD_CENTRE_BELOW_TOP), -centre.z];
}

/**
 * Loads the Mida bust (glTF, Y-up, metres, head centred at the origin, facing
 * +Z) and drives it for the given `state`. The GLB is a placeholder today —
 * see resources/js/Components/Mida/Avatar/MidaAvatarScene.jsx — but the
 * contract (clip names, morph target names) is the one the final model will
 * ship with, so nothing here should need to change when it's swapped in.
 *
 * Animation clips (any subset, possibly none): idle, listening, thinking,
 * speaking, greet. Morph targets (any subset, possibly none): viseme_* ,
 * blink / eyeBlinkLeft / eyeBlinkRight, mouthSmile, ...
 */

const MidaModel = forwardRef(function MidaModel({ state = "idle", reducedMotion = false, lipSync = false, variant = "bust", assetUrls = null, sceneConfig = null, onReport = null, onBounds = null }, ref) {
    const group = useRef(null);
    const url = variant === "full" ? assetUrls?.full || MODEL_URL_FULL : assetUrls?.bust || MODEL_URL;
    // LF-101082: tolerant load, a texture whose image is missing is dropped (warning) instead of
    // turning the whole avatar into the 2D portrait.
    const gltf = useGLTF(url, undefined, undefined, tolerantGlbLoader);
    const { scene, animations } = gltf;
    const dynamicUrl = assetUrls?.[variant] || null;
    useVisualAssetLease(dynamicUrl, scene);
    const { actions, names } = useAnimations(animations, group);
    // LF-1737: a GLB whose clips are all single-frame poses (Mida 3.0's «Idle») has no motion: the
    // pose is still played (her arms down, the tablet in her hands) and the body is kept alive on top.
    const procedural = useMemo(() => motionClipNames(animations).length === 0, [animations]);
    const idleRig = useMemo(() => {
        if (!procedural) return null;
        const bones = [];
        scene.traverse((o) => { if (o.isBone) bones.push(o); });
        const roles = findBoneRoles(bones.map((b) => b.name));
        const byName = new Map(bones.map((b) => [b.name, b]));
        // The offset goes on top of whatever the bone holds (rest, or the mixer's pose); applyIdleOffset
        // keeps that base itself, because the mixer writes a one-key pose only once (t72, #1854).
        const entries = Object.entries(roles).map(([role, name]) => idleEntry(role, byName.get(name)));
        return { entries, saccade: null };
    }, [procedural, scene, animations]);
    // LF-1737: V03's opaque hair cards drawn as cut-outs (hairCutout.js); other models untouched.
    useEffect(() => { applyHairCutout(scene); }, [scene]);
    // One combined GLB serves both views: it carries the body clips, so both views use the
    // full-body clip map, and the bust view frames her head instead of loading a head-only file.
    const combined = !!assetUrls?.combined;
    const clipMap = CLIP_FOR_STATE[combined ? "full" : variant];
    const report = useMemo(() => reportForView(gltf.midaGlbReport, combined || variant === "full" ? EXPECTED_CLIPS.full : EXPECTED_CLIPS.bust), [gltf, combined, variant]);
    // The report goes to the admin preview («O que o modelo tem»), never to the console:
    // console.info/log become GlitchTip breadcrumbs (LF-100173, tests/js/noConsoleLog).
    useEffect(() => {
        if (report) onReport?.(report);
    }, [report, onReport]);
    const bustOffset = useMemo(() => (combined && variant !== "full" ? combinedBustOffset(scene) : [0, 0, 0]), [scene, combined, variant]);

    // Every mesh in the scene that carries morph targets, so setMorph/setViseme
    // can address them without the caller having to know the mesh names.
    const morphMeshes = useRef([]);
    useEffect(() => {
        const meshes = [];
        scene.traverse((obj) => {
            if (obj.isMesh && variant === "full") obj.castShadow = true;
            if (obj.isMesh && obj.morphTargetDictionary && obj.morphTargetInfluences) {
                meshes.push(obj);
            }
        });
        morphMeshes.current = meshes;
    }, [scene, variant]);

    const hasMorph = (name) =>
        morphMeshes.current.some((mesh) => mesh.morphTargetDictionary[name] !== undefined);

    const setMorph = (name, weight) => {
        morphMeshes.current.forEach((mesh) => {
            const idx = mesh.morphTargetDictionary[name];
            if (idx !== undefined) mesh.morphTargetInfluences[idx] = weight;
        });
    };

    const getMorph = (name) => {
        for (const mesh of morphMeshes.current) {
            const idx = mesh.morphTargetDictionary[name];
            if (idx !== undefined) return mesh.morphTargetInfluences[idx];
        }
        return undefined;
    };

    // Exposed for the later lip-sync wave: setViseme/setMorph let a caller
    // drive specific morph targets directly (e.g. from real TTS phoneme data).
    // Azure Speech viseme ids (0..21) → the MPFB/Microsoft viseme morph names,
    // whose numeric suffix IS the id. Resolved lazily against what the GLB has.
    const visemeNameById = useRef(null);
    const resolveVisemeNames = () => {
        if (visemeNameById.current) return visemeNameById.current;
        const map = {};
        morphMeshes.current.forEach((mesh) => {
            Object.keys(mesh.morphTargetDictionary).forEach((name) => {
                const m = /_(\d{2})$/.exec(name);
                if (m) map[parseInt(m[1], 10)] = name;
            });
        });
        visemeNameById.current = map;
        return map;
    };
    // Lip-sync state: the current target viseme (name) and its weight target;
    // useFrame eases the morphs towards it so consecutive visemes blend.
    const lipRef = useRef({ active: null, weight: 0, lastAt: 0 });

    useImperativeHandle(ref, () => ({
        setViseme: (nameOrId, weight) => {
            const name = typeof nameOrId === "number" ? resolveVisemeNames()[nameOrId] : nameOrId;
            if (name) setMorph(name, weight);
        },
        setMorph: (name, weight) => setMorph(name, weight),
        // Called by the voice layer on every Azure viseme event. id 0 = silence.
        applyViseme: (id) => {
            const name = id === 0 ? null : resolveVisemeNames()[id] || null;
            lipRef.current = { active: name, weight: id === 0 ? 0 : 0.85, lastAt: performance.now() };
        },
    }));

    // Head bone (skinned GLB): tiny life-like motion layered on top of the
    // group-level state pose. Found once by name (MPFB game-engine rig: "head").
    const headBone = useRef(null);
    const headBase = useRef(null);
    useEffect(() => {
        let bone = null;
        scene.traverse((o) => {
            if (!bone && o.isBone && /^head$/i.test(o.name)) bone = o;
        });
        if (!bone) scene.traverse((o) => { if (!bone && o.isBone && /head/i.test(o.name)) bone = o; });
        headBone.current = bone;
        headBase.current = bone ? bone.rotation.clone() : null;
    }, [scene]);

    // Crossfade to the clip matching `state`, falling back to `idle` when the
    // specific clip is missing. No-op (procedural idle takes over in
    // useFrame) when the GLB has no clips at all.
    // LF-1737 (Christmas dinner, André 27/11): V03 has ONE clip («Idle», a pose) for every state, so the
    // old code faded that same action out and back in from weight 0 on each state change, and the bind
    // A-pose showed through for 0.4 s. The action already playing is kept as it is, and a pose-only
    // model starts at full weight (no fade from the bind pose).
    const currentAction = useRef(null);
    useEffect(() => {
        if (!names.length) return undefined;

        const mapped = clipMap?.[state] ?? state;
        const targetName = names.includes(mapped)
            ? mapped
            : names.includes(state)
                ? state
                : names.includes(clipMap?.idle ?? "idle")
                    ? clipMap?.idle ?? "idle"
                    : names[0];
        const nextAction = actions[targetName];
        if (!nextAction) return undefined;
        currentAction.current = switchClip(actions, nextAction, currentAction.current, {
            procedural,
            once: targetName === "greet" || targetName === "wave" || targetName === "walk_in",
            LoopOnce: THREE.LoopOnce,
            LoopRepeat: THREE.LoopRepeat,
        });
        return undefined;
    }, [state, actions, names, clipMap, procedural]);

    // Clip time scale: idle/thinking run at authored speed, speaking a little faster.
    useEffect(() => {
        Object.entries(actions).forEach(([name, action]) => {
            if (action) action.timeScale = name === "speaking" ? 1.1 : 1.0;
        });
    }, [actions]);

    const blinkRef = useRef({ start: null, next: rand(2.5, 6) });
    const visemeRef = useRef(0);

    // LF-1737: report the top of the model once per loaded scene, from the first rendered frame
    // (world matrices, pose and the release's scale/offset applied), so the camera can fit it.
    const boundsFor = useRef(null);
    const reportBounds = () => {
        if (!onBounds || boundsFor.current === scene || !group.current) return;
        boundsFor.current = scene;
        group.current.updateMatrixWorld(true);
        let head = null;
        scene.traverse((o) => {
            if (o.isSkinnedMesh) o.skeleton?.update();
            if (!head && o.isBone && /^head(\.?x)?$/i.test(o.name)) head = o;
        });
        const box = new THREE.Box3().setFromObject(scene, true);
        const headY = head ? head.getWorldPosition(new THREE.Vector3()).y : null;
        onBounds(modelTop(box.isEmpty() ? NaN : box.max.y, headY));
    };

    useFrame(() => {
        reportBounds();
        // prefers-reduced-motion: no continuous animation loops. Clip
        // crossfades above still happen (they're one-off, not looping).
        if (reducedMotion) return;

        const t = performance.now() / 1000;

        // No clips at all: drive a very subtle procedural idle ourselves.
        if (!names.length && group.current) {
            group.current.position.y = Math.sin(t * 2 * Math.PI * 0.25) * 0.003;
            group.current.rotation.y = THREE.MathUtils.degToRad(
                Math.sin(t * 2 * Math.PI * 0.1) * 2
            );
        }

        // Small state-driven layering on top of whatever clip is playing.
        if (group.current) {
            const targetTiltX = state === "thinking" ? THREE.MathUtils.degToRad(6) : 0;
            const targetZ = state === "listening" ? 0.02 : 0;
            group.current.rotation.x = THREE.MathUtils.lerp(group.current.rotation.x, targetTiltX, 0.05);
            group.current.position.z = THREE.MathUtils.lerp(group.current.position.z, targetZ, 0.05);
        }

        // Blink automation: every 2.5-6s, animate blink (or both eyelids) 0→1→0
        // over ~150ms, whichever morph target the GLB actually has.
        const blink = blinkRef.current;
        if (blink.start === null && t >= blink.next) {
            blink.start = t;
        }
        if (blink.start !== null) {
            const duration = 0.15;
            const elapsed = t - blink.start;
            let weight = 0;
            if (elapsed < duration) {
                const half = duration / 2;
                weight = elapsed < half ? elapsed / half : 1 - (elapsed - half) / half;
            } else {
                blink.start = null;
                blink.next = t + rand(2.5, 6);
            }
            if (hasMorph("blink")) {
                setMorph("blink", weight);
            } else {
                if (hasMorph("eyeBlinkLeft")) setMorph("eyeBlinkLeft", weight);
                if (hasMorph("eyeBlinkRight")) setMorph("eyeBlinkRight", weight);
            }
        }

        // Wave-1 speaking mouth movement: no viseme data yet, so drive
        // viseme_aa with a pseudo-random envelope while TTS plays.
        // Real lip-sync (Azure visemes): ease every viseme morph towards its
        // target — the active one up, the rest down — then skip the fake envelope.
        const lip = lipRef.current;
        const visemes = resolveVisemeNames();
        const haveVisemes = Object.keys(visemes).length > 0;
        // With a real viseme stream (Azure), the stream is the single source of truth: it sends
        // viseme 0 for silence and stops while audio is paused. Falling back to the wave-1 fake
        // envelope after a short gap made the mouth keep moving through her pauses.
        const lipLive = haveVisemes && (lipSync || lip.active !== null || performance.now() - lip.lastAt < 400);
        if (lipLive) {
            Object.values(visemes).forEach((name) => {
                const cur = getMorph(name) ?? 0;
                const target = name === lip.active ? lip.weight : 0;
                setMorph(name, THREE.MathUtils.lerp(cur, target, name === lip.active ? 0.45 : 0.3));
            });
        }

        // Head bone: breathing-scale nods and a slow drift; more when speaking.
        if (!names.length && headBone.current && headBase.current && !idleRig?.entries.some((e) => e.role === "head")) {
            const b = headBone.current, base = headBase.current;
            const amp = state === "speaking" ? 1.0 : state === "listening" ? 0.5 : 0.35;
            const nod = Math.sin(t * 1.7) * 0.02 * amp + Math.sin(t * 0.37) * 0.015;
            const turn = Math.sin(t * 0.23) * 0.03 + (state === "speaking" ? Math.sin(t * 2.9) * 0.012 : 0);
            const tilt = state === "thinking" ? 0.06 : Math.sin(t * 0.31) * 0.01;
            b.rotation.x = THREE.MathUtils.lerp(b.rotation.x, base.x + nod, 0.08);
            b.rotation.y = THREE.MathUtils.lerp(b.rotation.y, base.y + turn, 0.08);
            b.rotation.z = THREE.MathUtils.lerp(b.rotation.z, base.z + tilt, 0.08);
        }

        // LF-1737: the procedural body (breathing, neck/head drift, eye saccades) on a pose-only model.
        if (idleRig) {
            idleRig.saccade = nextSaccade(t, idleRig.saccade);
            const offsets = idleOffsets(t, state, idleRig.saccade);
            idleRig.entries.forEach((entry) => {
                const o = offsets[entry.role];
                if (!o) return;
                applyIdleOffset(entry, idleQuat.setFromEuler(idleEuler.set(o[0], o[1], o[2])));
            });
        }

        const mouthOpen = MOUTH_OPEN_CANDIDATES.find(hasMorph);
        if (mouthOpen && !lipLive && !lipSync) {
            const target =
                state === "speaking"
                    ? Math.max(0, Math.min(0.6, 0.3 + 0.3 * Math.sin(t * 8 * 2 * Math.PI) * (0.7 + Math.random() * 0.3)))
                    : 0;
            visemeRef.current = THREE.MathUtils.lerp(visemeRef.current, target, state === "speaking" ? 0.35 : 0.2);
            setMorph(mouthOpen, visemeRef.current);
        }
    });

    return (
        <group
            position={[sceneConfig?.avatar_x ?? 0, sceneConfig?.avatar_y ?? 0, sceneConfig?.avatar_z ?? 0]}
            rotation={[0, THREE.MathUtils.degToRad(sceneConfig?.avatar_rotation_y ?? 0), 0]}
            scale={sceneConfig?.model_scale ?? 1}
        >
            {/* The animated group is the OUTER one, so its tilt/bob pivots at the bust camera
                origin (the head of a combined model, as with the two-file bust). With the offset
                outside it, the "thinking" tilt pivoted at her feet and swung the head ~17 cm
                toward the camera (Francisco's review of #852, 02/11). */}
            <group ref={group} dispose={null}>
                <group position={bustOffset}>
                    <primitive object={scene} />
                </group>
            </group>
        </group>
    );
});

useGLTF.preload(MODEL_URL, undefined, undefined, tolerantGlbLoader);   // only the bust; the full body loads when full-screen mode opens

export default MidaModel;
