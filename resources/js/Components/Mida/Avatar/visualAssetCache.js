import { useLayoutEffect } from "react";
import { useGLTF } from "@react-three/drei";

const leases = new Map();
const CLEANUP_DELAY = 0;

function entryFor(url) {
    let entry = leases.get(url);
    if (!entry) {
        entry = { users: 0, scene: null, timer: null };
        leases.set(url, entry);
    }
    return entry;
}

function disposeScene(scene) {
    if (!scene?.traverse) return;
    const geometries = new Set();
    const materials = new Set();
    const textures = new Set();
    scene.traverse((object) => {
        if (!object.isMesh) return;
        if (object.geometry) geometries.add(object.geometry);
        const meshMaterials = Array.isArray(object.material) ? object.material : [object.material];
        meshMaterials.filter(Boolean).forEach((material) => {
            Object.values(material).forEach((value) => {
                if (value?.isTexture) textures.add(value);
            });
            materials.add(material);
        });
    });
    geometries.forEach((geometry) => geometry.dispose?.());
    materials.forEach((material) => material.dispose?.());
    textures.forEach((texture) => texture.dispose?.());
}

function release(url) {
    const entry = leases.get(url);
    if (!entry) return;
    entry.users = Math.max(0, entry.users - 1);
    if (entry.users > 0 || entry.timer) return;
    entry.timer = setTimeout(() => {
        const current = leases.get(url);
        if (!current || current.users > 0) return;
        if (current.scene) disposeScene(current.scene);
        useGLTF.clear?.(url);
        leases.delete(url);
    }, CLEANUP_DELAY);
}

function retain(url, scene = null) {
    const entry = entryFor(url);
    if (entry.timer) {
        clearTimeout(entry.timer);
        entry.timer = null;
    }
    entry.users += 1;
    if (scene) entry.scene = scene;
}

export function useVisualAssetLease(url, scene) {
    useLayoutEffect(() => {
        if (!url) return undefined;
        retain(url, scene);
        return () => release(url);
    }, [url, scene]);
}

export function useVisualAssetLeases(urls) {
    useLayoutEffect(() => {
        const uniqueUrls = [...new Set(urls.filter(Boolean))];
        uniqueUrls.forEach((url) => retain(url));
        return () => uniqueUrls.forEach(release);
    }, [urls.join("\u0000")]);
}
