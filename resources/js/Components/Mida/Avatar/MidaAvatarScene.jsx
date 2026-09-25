import { forwardRef, useEffect } from "react";
import { Canvas, useThree } from "@react-three/fiber";
import { ContactShadows } from "@react-three/drei";
import * as THREE from "three";
import { RoomEnvironment } from "three/examples/jsm/environments/RoomEnvironment.js";
import MidaModel from "./MidaModel";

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

/**
 * The R3F canvas for the Mida avatar. Transparent background so it sits on
 * whatever gradient/header the caller places behind it. No drei
 * <Environment> — that fetches an HDR from a CDN at runtime, which we don't
 * want for a small chat-panel avatar. Lighting is a plain 3-light studio rig
 * instead.
 */
const MidaAvatarScene = forwardRef(function MidaAvatarScene({ state = "idle", reducedMotion = false, lipSync = false, variant = "bust", assetUrls = null }, ref) {
    return (
        <Canvas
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
                    ? { position: [0, 0.86, 3.9], fov: 34 }
                    : { position: [0, -0.02, 0.62], fov: 30 }
            }
            onCreated={({ camera }) => camera.lookAt(0, variant === "full" ? 0.86 : -0.02, 0)}
        >
            <StudioEnvironment />
            <ambientLight intensity={0.18} />
            {/* Warm key light, front-top-right. */}
            <directionalLight position={[0.6, 0.8, 1]} intensity={0.85} color="#fff1d6" />
            {/* Soft fill from the front-left, cooler. */}
            <directionalLight position={[-0.7, 0.2, 0.9]} intensity={0.3} color="#e8f0ff" />
            {/* Cool rim light, behind-left. */}
            <directionalLight position={[-0.8, 0.3, -0.6]} intensity={0.45} color="#bcd8ff" />
            <MidaModel ref={ref} state={state} reducedMotion={reducedMotion} lipSync={lipSync} variant={variant} assetUrls={assetUrls} />
            {/* Full body only: without a contact shadow she reads as pasted onto the gradient
                rather than standing on anything. The bust has no feet, so it needs none. */}
            {variant === "full" && (
                <ContactShadows
                    position={[0, 0.01, 0]}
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
