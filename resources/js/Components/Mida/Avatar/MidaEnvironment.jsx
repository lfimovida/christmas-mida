import { useEffect } from "react";
import { useGLTF } from "@react-three/drei";
import * as THREE from "three";
import { useVisualAssetLease } from "./visualAssetCache";

export default function MidaEnvironment({ url, config }) {
    const { scene } = useGLTF(url);

    useVisualAssetLease(url, scene);

    useEffect(() => {
        scene.traverse((object) => {
            if (object.isMesh) object.receiveShadow = true;
        });
    }, [scene]);

    return <group
        position={[config?.environment_x ?? 0, config?.environment_y ?? 0, config?.environment_z ?? 0]}
        rotation={[0, THREE.MathUtils.degToRad(config?.environment_rotation_y ?? 0), 0]}
        scale={config?.environment_scale ?? 1}
    >
        <primitive object={scene} dispose={null} />
    </group>;
}
