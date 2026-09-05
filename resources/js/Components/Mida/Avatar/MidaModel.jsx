import { forwardRef, useEffect, useImperativeHandle, useRef } from "react";
import { useFrame } from "@react-three/fiber";
import { useAnimations, useGLTF } from "@react-three/drei";
import * as THREE from "three";

// Bump MODEL_VERSION whenever public/mida/avatar/mida.glb changes so browsers
// (and the CDN/proxy) do not keep serving the previous model.
export const MODEL_VERSION = "2026-09-05-v12";
const MODEL_URL = `/mida/avatar/mida.glb?v=${MODEL_VERSION}`;

// The mouth-open morph used for the wave-1 pseudo lip-sync. The MakeHuman/MPFB
// export names visemes after the Microsoft viseme table (aa_02 = viseme id 2,
// "aa"), which is also what Azure Speech emits — so the first name that exists
// wins.
const MOUTH_OPEN_CANDIDATES = ["viseme_aa", "aa_02", "aa_ah_ax_01", "jawOpen"];

const rand = (min, max) => min + Math.random() * (max - min);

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
const MidaModel = forwardRef(function MidaModel({ state = "idle", reducedMotion = false }, ref) {
    const group = useRef(null);
    const { scene, animations } = useGLTF(MODEL_URL);
    const { actions, names } = useAnimations(animations, group);

    // Every mesh in the scene that carries morph targets, so setMorph/setViseme
    // can address them without the caller having to know the mesh names.
    const morphMeshes = useRef([]);
    useEffect(() => {
        const meshes = [];
        scene.traverse((obj) => {
            if (obj.isMesh && obj.morphTargetDictionary && obj.morphTargetInfluences) {
                meshes.push(obj);
            }
        });
        morphMeshes.current = meshes;
    }, [scene]);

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
    useImperativeHandle(ref, () => ({
        setViseme: (name, weight) => setMorph(name, weight),
        setMorph: (name, weight) => setMorph(name, weight),
    }));

    // Crossfade to the clip matching `state`, falling back to `idle` when the
    // specific clip is missing. No-op (procedural idle takes over in
    // useFrame) when the GLB has no clips at all.
    useEffect(() => {
        if (!names.length) return undefined;

        const targetName = names.includes(state)
            ? state
            : names.includes("idle")
                ? "idle"
                : names[0];
        const nextAction = actions[targetName];
        if (!nextAction) return undefined;

        Object.values(actions).forEach((action) => {
            if (action && action !== nextAction && action.isRunning()) {
                action.fadeOut(0.4);
            }
        });
        nextAction.reset().fadeIn(0.4).play();

        return () => {
            nextAction.fadeOut(0.4);
        };
    }, [state, actions, names]);

    const blinkRef = useRef({ start: null, next: rand(2.5, 6) });
    const visemeRef = useRef(0);

    useFrame(() => {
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
        const mouthOpen = MOUTH_OPEN_CANDIDATES.find(hasMorph);
        if (mouthOpen) {
            const target =
                state === "speaking"
                    ? Math.max(0, Math.min(0.6, 0.3 + 0.3 * Math.sin(t * 8 * 2 * Math.PI) * (0.7 + Math.random() * 0.3)))
                    : 0;
            visemeRef.current = THREE.MathUtils.lerp(visemeRef.current, target, state === "speaking" ? 0.35 : 0.2);
            setMorph(mouthOpen, visemeRef.current);
        }
    });

    return (
        <group ref={group} dispose={null}>
            <primitive object={scene} />
        </group>
    );
});

useGLTF.preload(MODEL_URL);

export default MidaModel;
