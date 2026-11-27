import { Component, Suspense, forwardRef, useEffect, useState } from "react";
import { Canvas, useThree } from "@react-three/fiber";
import { ContactShadows, Html } from "@react-three/drei";
import * as THREE from "three";
import { RoomEnvironment } from "three/examples/jsm/environments/RoomEnvironment.js";
import MidaModel from "./MidaModel";
import MidaEnvironment from "./MidaEnvironment";
import { useVisualAssetLeases } from "./visualAssetCache";
import { fitFullFrame } from "./avatarFraming";

class EnvironmentBoundary extends Component {
    constructor(props) {
        super(props);
        this.state = { failed: false };
    }

    static getDerivedStateFromError() {
        return { failed: true };
    }

    componentDidCatch(error) {
        console.error("Mida: escritório 3D indisponível; a mostrar o avatar sem escritório.", error?.message);
        this.props.onError();
    }

    render() {
        return this.state.failed
            ? <Html center><p role="alert" className="rounded-lg bg-white/90 p-2 text-xs text-red-700">Escritório 3D indisponível.</p></Html>
            : this.props.children;
    }
}

/**
 * Image-based lighting without any network fetch: three's procedural
 * RoomEnvironment is rendered once through a PMREM generator and set as the
 * scene environment. This is what removes the flat "CG" look from skin and
 * hair — direct lights alone cannot give soft fill and specular occlusion.
 */
function StudioEnvironment({ intensity = 0.32 }) {
    const { gl, scene } = useThree();
    useEffect(() => {
        const pmrem = new THREE.PMREMGenerator(gl);
        const envScene = new RoomEnvironment();
        const target = pmrem.fromScene(envScene, 0.04);
        scene.environment = target.texture;
        if ("environmentIntensity" in scene) scene.environmentIntensity = intensity;
        pmrem.dispose();
        return () => {
            scene.environment = null;
            target.dispose();
        };
    }, [gl, scene, intensity]);
    return null;
}

// LF-1737 (Indy, #lf-3d 26/11; tested by Francisco on DEV: «muito mais natural»): a portrait lens,
// 85 mm for the bust and 70 mm for the full body (35 mm film, 24 mm tall), with the camera moved back
// by the same ratio so she fills the frame exactly as before (a release's camera_distance keeps
// meaning «the distance at the old 34° lens»). The distance, not the fov, is what flattens the
// perspective that sat heavy on her.
const lensFov = (mm) => (2 * Math.atan(12 / mm) * 180) / Math.PI;
const BUST_FOV = lensFov(85); // ≈ 16.1° (was 30°)
const FULL_FOV = lensFov(70); // ≈ 19.4° (was 34°)
const keepFraming = (oldFov, newFov) => Math.tan(((oldFov / 2) * Math.PI) / 180) / Math.tan(((newFov / 2) * Math.PI) / 180);
const BUST_DISTANCE = 0.62 * keepFraming(30, BUST_FOV); // ≈ 1.17
const FULL_SCALE = keepFraming(34, FULL_FOV); // ≈ 1.78: 3.9 → ≈ 6.9

function CameraTarget({ variant, config, modelTop = null }) {
    const { camera, invalidate } = useThree();
    useEffect(() => {
        const full = variant === "full";
        // LF-1737: the full body frames the model it shows (avatarFraming.js): a taller model, or
        // one with a hat (V03), widens the frame upwards; release 3 fits and keeps these numbers.
        const fit = full
            ? fitFullFrame({ targetY: config?.camera_target_y ?? 0.86, distance: (config?.camera_distance ?? 3.9) * FULL_SCALE, fov: FULL_FOV, top: modelTop })
            : { targetY: -0.02, distance: BUST_DISTANCE };
        camera.position.set(full ? config?.camera_x ?? 0 : 0, fit.targetY, fit.distance);
        camera.fov = full ? FULL_FOV : BUST_FOV;
        camera.lookAt(0, fit.targetY, 0);
        camera.updateProjectionMatrix();
        invalidate();
    }, [camera, invalidate, variant, config?.camera_distance, config?.camera_x, config?.camera_target_y, modelTop]);
    return null;
}

/**
 * The R3F canvas for the Mida avatar. Transparent background so it sits on
 * whatever gradient/header the caller places behind it. No drei
 * <Environment> — that fetches an HDR from a CDN at runtime, which we don't
 * want for a small chat-panel avatar. Lighting is a plain 3-light studio rig
 * instead.
 */
const MidaAvatarScene = forwardRef(function MidaAvatarScene({ state = "idle", reducedMotion = false, lipSync = false, variant = "bust", assetUrls = null, sceneConfig = null, onReport = null }, ref) {
    const light = variant === "full" ? sceneConfig?.light_intensity ?? 1 : 1;
    const [failedOffice, setFailedOffice] = useState(null);
    const requestedOffice = variant === "full" ? assetUrls?.environment : null;
    const office = requestedOffice === failedOffice ? null : requestedOffice;
    // LF-1737: the top of the full-body model, measured once it is in the scene (MidaModel onBounds).
    const [modelTop, setModelTop] = useState(null);
    useVisualAssetLeases(variant === "full" ? [assetUrls?.full, requestedOffice] : [assetUrls?.bust]);
    return (
        <Canvas
            shadows={!!office}
            gl={{
                alpha: true,
                antialias: true,
                toneMapping: THREE.ACESFilmicToneMapping,
                toneMappingExposure: 0.92,
                outputColorSpace: THREE.SRGBColorSpace,
            }}
            dpr={[1, 2]}
            frameloop={reducedMotion ? "demand" : "always"}
            // Bust framing for a ~220px hero: the head centre is the model
            // origin, so a 30° camera 0.62 m out shows hairline to collar.
            //
            // Full body: she is 1.72 m with the origin at her feet. The old 32° at 3.3 m spanned
            // exactly 1.89 m, so her shoes sat ON the bottom edge of the canvas and were clipped.
            // 34° at 3.9 m spans 2.39 m — aimed at 0.86 that is floor at -0.34 and headroom to 2.05,
            // so she stands inside the frame with air above and ground below her.
            camera={
                variant === "full"
                    ? { position: [0, 0.86, 3.9 * FULL_SCALE], fov: FULL_FOV }
                    : { position: [0, -0.02, BUST_DISTANCE], fov: BUST_FOV }
            }
        >
            <CameraTarget variant={variant} config={sceneConfig} modelTop={variant === "full" ? modelTop : null} />
            <StudioEnvironment intensity={0.32 * light} />
            <ambientLight intensity={0.18 * light} />
            {/* Warm key light, front-top-right. */}
            <directionalLight position={office ? [5, 8, 5] : [0.6, 0.8, 1]} intensity={0.85 * light} color="#fff1d6" castShadow={!!office} shadow-mapSize={[1024, 1024]} shadow-camera-left={-10} shadow-camera-right={10} shadow-camera-top={10} shadow-camera-bottom={-10} />
            {/* Soft fill from the front-left, cooler. */}
            <directionalLight position={[-0.7, 0.2, 0.9]} intensity={0.3 * light} color="#e8f0ff" />
            {/* Cool rim light, behind-left. */}
            <directionalLight position={[-0.8, 0.3, -0.6]} intensity={0.45 * light} color="#bcd8ff" />
            {office && <EnvironmentBoundary key={office} onError={() => setFailedOffice(office)}>
                <Suspense fallback={<Html center><p role="status" className="rounded-lg bg-white/90 p-2 text-xs">A carregar escritório 3D…</p></Html>}>
                    <MidaEnvironment url={office} config={sceneConfig} />
                </Suspense>
            </EnvironmentBoundary>}
            {requestedOffice && !office && <Html center><p role="alert" className="rounded-lg bg-white/90 p-2 text-xs text-red-700">Escritório 3D indisponível.</p></Html>}
            <MidaModel ref={ref} state={state} reducedMotion={reducedMotion} lipSync={lipSync} variant={variant} assetUrls={assetUrls} sceneConfig={variant === "full" ? sceneConfig : null} onReport={onReport} onBounds={variant === "full" ? setModelTop : null} />
            {/* Full body only: without a contact shadow she reads as pasted onto the gradient
                rather than standing on anything. The bust has no feet, so it needs none. */}
            {variant === "full" && !office && (
                <ContactShadows
                    position={[sceneConfig?.avatar_x ?? 0, (sceneConfig?.avatar_y ?? 0) + 0.01, sceneConfig?.avatar_z ?? 0]}
                    opacity={0.42}
                    scale={4}
                    blur={2.4}
                    far={1.6}
                    resolution={512}
                    color="#3b2a06"
                />
            )}
        </Canvas>
    );
});

export default MidaAvatarScene;
