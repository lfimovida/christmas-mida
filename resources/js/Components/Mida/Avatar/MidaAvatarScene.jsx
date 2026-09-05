import { forwardRef } from "react";
import { Canvas } from "@react-three/fiber";
import MidaModel from "./MidaModel";

/**
 * The R3F canvas for the Mida avatar. Transparent background so it sits on
 * whatever gradient/header the caller places behind it. No drei
 * <Environment> — that fetches an HDR from a CDN at runtime, which we don't
 * want for a small chat-panel avatar. Lighting is a plain 3-light studio rig
 * instead.
 */
const MidaAvatarScene = forwardRef(function MidaAvatarScene({ state = "idle", reducedMotion = false }, ref) {
    return (
        <Canvas
            gl={{ alpha: true, antialias: true }}
            dpr={[1, 2]}
            frameloop={reducedMotion ? "demand" : "always"}
            // Bust framing for a ~220px hero: the head centre is the model
            // origin, so a 30° camera 0.62 m out shows hairline to collar.
            camera={{ position: [0, -0.02, 0.62], fov: 30 }}
            onCreated={({ camera }) => camera.lookAt(0, -0.02, 0)}
        >
            <ambientLight intensity={0.6} />
            {/* Warm key light, front-top-right. */}
            <directionalLight position={[0.6, 0.8, 1]} intensity={0.9} color="#fff1d6" />
            {/* Cool rim light, behind-left. */}
            <directionalLight position={[-0.8, 0.3, -0.6]} intensity={0.5} color="#bcd8ff" />
            <MidaModel ref={ref} state={state} reducedMotion={reducedMotion} />
        </Canvas>
    );
});

export default MidaAvatarScene;
