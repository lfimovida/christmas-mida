// LF-101082: a GLB that is incomplete must still load as the 3D Mida, and say what it lacks.
//
// Pure module (no three.js), so tests/js can run it in node on the same fixtures as the PHP
// validator (app/Support/MidaGlb.php keeps the same rules for the upload).
//
// 1. sanitizeGlb(bytes): reads the GLB JSON chunk before GLTFLoader sees it. A material texture
//    whose image is not in the file (no `source`, an image index out of range, an image without
//    a bufferView) makes GLTFLoader throw ("reading 'uri'") and the whole avatar became the 2D
//    portrait (Ingryd's MIDA_WEBP_v02 / release #4, 16/11). Those texture slots are removed from
//    the material, which keeps its colour factors (base colour, or neutral grey when it has none).
//    Every other problem is left for GLTFLoader, so it still ends in the 2D fallback.
// 2. glbReport(json, expectedClips): one report of what the model has for the full Mida
//    (clips, the 22 Azure visemes, the mouth-open fallback, blink, mouth at rest, clips that
//    move the mouth).

const GLB_MAGIC = 0x46546c67; // "glTF"
const CHUNK_JSON = 0x4e4f534a; // "JSON"

/** Same order as MOUTH_OPEN_CANDIDATES in MidaModel.jsx: the first one present drives the mouth. */
export const MOUTH_OPEN_CANDIDATES = ["viseme_aa", "aa_02", "aa_ah_ax_01", "jawOpen"];

/** Texture extensions whose `source` GLTFLoader loads (same list as MidaGlb::TEXTURE_SOURCE_EXTENSIONS). */
export const TEXTURE_SOURCE_EXTENSIONS = ["EXT_texture_webp"];

export const VISEME_COUNT = 22;

/** Clips each view looks for (CLIP_FOR_STATE in MidaModel.jsx). */
export const EXPECTED_CLIPS = {
    bust: ["idle", "listening", "thinking", "speaking", "greet"],
    full: ["stand", "talk", "wave", "walk_in"],
};

const NEUTRAL_GREY = [0.8, 0.8, 0.8, 1];

const SLOT_LABELS = {
    baseColorTexture: "cor base",
    metallicRoughnessTexture: "metal/rugosidade",
    normalTexture: "normal",
    occlusionTexture: "oclusão",
    emissiveTexture: "emissão",
};

const isIndex = (value, length) => Number.isInteger(value) && value >= 0 && value < length;

/** Viseme id (0..21) of a morph name, by its `_NN` suffix (as MidaModel resolves them), or null. */
export function visemeId(name) {
    const m = /_(\d{2})$/.exec(String(name));
    if (!m) return null;
    const id = parseInt(m[1], 10);
    return id < VISEME_COUNT ? id : null;
}

/** A morph that shapes the mouth: a viseme, a mouth-open candidate, or a name starting with mouth or jaw. */
export function isMouthMorph(name) {
    return visemeId(name) !== null || MOUTH_OPEN_CANDIDATES.includes(name) || /^(mouth|jaw)/i.test(String(name));
}

/** Reads the JSON chunk of a GLB. Returns null when the bytes are not a GLB (GLTFLoader decides then). */
export function readGlbJson(bytes) {
    if (!(bytes instanceof ArrayBuffer) || bytes.byteLength < 20) return null;
    const view = new DataView(bytes);
    if (view.getUint32(0, true) !== GLB_MAGIC || view.getUint32(16, true) !== CHUNK_JSON) return null;
    const jsonLength = view.getUint32(12, true);
    if (20 + jsonLength > bytes.byteLength) return null;
    try {
        const json = JSON.parse(new TextDecoder().decode(new Uint8Array(bytes, 20, jsonLength)));
        return json && typeof json === "object" ? { json, jsonLength } : null;
    } catch {
        return null;
    }
}

/** Rebuilds the GLB with a new JSON chunk (padded with spaces to 4 bytes), the rest copied as is. */
export function writeGlbJson(bytes, jsonLength, json) {
    const encoded = new TextEncoder().encode(JSON.stringify(json));
    const padded = encoded.length + ((4 - (encoded.length % 4)) % 4);
    const rest = new Uint8Array(bytes, 20 + jsonLength);
    const out = new Uint8Array(20 + padded + rest.length);
    const view = new DataView(out.buffer);
    out.set(new Uint8Array(bytes, 0, 8), 0);
    view.setUint32(8, out.length, true);
    view.setUint32(12, padded, true);
    view.setUint32(16, CHUNK_JSON, true);
    out.set(encoded, 20);
    out.fill(0x20, 20 + encoded.length, 20 + padded);
    out.set(rest, 20 + padded);
    return out.buffer;
}

/** Why a texture cannot be loaded for lack of its image, or null when its image is in the file. */
function missingImage(json, textureIndex) {
    const textures = Array.isArray(json.textures) ? json.textures : [];
    const images = Array.isArray(json.images) ? json.images : [];
    const bufferViews = Array.isArray(json.bufferViews) ? json.bufferViews : [];
    if (!isIndex(textureIndex, textures.length) || !textures[textureIndex] || typeof textures[textureIndex] !== "object") {
        return { reason: "textura inexistente", imageName: null };
    }
    const texture = textures[textureIndex];
    const sources = [];
    if ("source" in texture) sources.push(texture.source);
    TEXTURE_SOURCE_EXTENSIONS.forEach((ext) => {
        const e = texture.extensions?.[ext];
        if (e && typeof e === "object") sources.push(e.source);
    });
    if (!sources.length) {
        // KTX2 (KHR_texture_basisu) is not decoded by the viewer yet (no transcoder wired): not «missing».
        const ktx2 = texture.extensions?.KHR_texture_basisu && typeof texture.extensions.KHR_texture_basisu === "object";
        return { reason: ktx2 ? "ktx2" : "sem imagem", imageName: null };
    }
    for (const source of sources) {
        if (!isIndex(source, images.length) || !images[source] || typeof images[source] !== "object") {
            return { reason: "imagem inexistente", imageName: null };
        }
        const image = images[source];
        // An image with a `uri` is an external file: not a missing image (the upload refuses it).
        if (!("uri" in image) && !isIndex(image.bufferView, bufferViews.length)) {
            return { reason: "imagem fora do ficheiro", imageName: typeof image.name === "string" ? image.name : null };
        }
    }
    return null;
}

/** Every `…Texture` textureInfo of a material (core + extensions), with its owner object and key. */
function textureSlots(node, path = []) {
    const slots = [];
    if (!node || typeof node !== "object") return slots;
    for (const [key, value] of Object.entries(node)) {
        if (!value || typeof value !== "object") continue;
        if (key.endsWith("Texture") && !Array.isArray(value)) {
            slots.push({ owner: node, key, index: value.index, path: [...path, key] });
        } else {
            slots.push(...textureSlots(value, [...path, key]));
        }
    }
    return slots;
}

/**
 * Removes from every material the textures whose image is not in the file. Mutates `json`.
 * @returns {Array<{material: string, materialIndex: number, slot: string, texture: number|null, image: string|null, reason: string, label: string}>}
 */
export function stripMissingTextures(json) {
    const missing = [];
    const materials = Array.isArray(json?.materials) ? json.materials : [];
    materials.forEach((material, materialIndex) => {
        if (!material || typeof material !== "object") return;
        const materialName = typeof material.name === "string" && material.name ? material.name : `material ${materialIndex}`;
        for (const slot of textureSlots(material)) {
            const problem = missingImage(json, slot.index);
            if (!problem) continue;
            delete slot.owner[slot.key];
            const slotLabel = SLOT_LABELS[slot.key] ?? slot.key;
            const textureName = typeof json.textures?.[slot.index]?.name === "string" ? json.textures[slot.index].name : null;
            const what = problem.imageName || textureName || `textura ${Number.isInteger(slot.index) ? slot.index : "?"}`;
            missing.push({
                material: materialName,
                materialIndex,
                slot: slot.path.join("."),
                texture: Number.isInteger(slot.index) ? slot.index : null,
                image: problem.imageName,
                reason: problem.reason,
                label: `${materialName}: ${what} (${slotLabel}) ${problem.reason === "ktx2" ? "só em KTX2, ainda não suportado" : "em falta"}`,
            });
            if (slot.key === "baseColorTexture" && slot.owner === material.pbrMetallicRoughness && !Array.isArray(slot.owner.baseColorFactor)) {
                slot.owner.baseColorFactor = [...NEUTRAL_GREY];
            }
        }
    });
    return missing;
}

/** Morph names per mesh index (from `extras.targetNames`, which GLTFLoader uses for the dictionary). */
function morphNamesByMesh(json) {
    const meshes = Array.isArray(json?.meshes) ? json.meshes : [];
    return meshes.map((mesh) => (Array.isArray(mesh?.extras?.targetNames) ? mesh.extras.targetNames.filter((n) => typeof n === "string") : []));
}

/**
 * What the model has for the full Mida.
 * @param {object} json the glTF JSON
 * @param {string[]} expectedClips the clip names the view uses (EXPECTED_CLIPS.bust / .full)
 * @param {Array} missingTextures what stripMissingTextures removed
 */
export function glbReport(json, expectedClips = [], missingTextures = []) {
    const animations = Array.isArray(json?.animations) ? json.animations : [];
    const clipNames = animations.map((a) => a?.name).filter((n) => typeof n === "string");
    const clips = {
        found: clipNames,
        missing: expectedClips.filter((name) => !clipNames.includes(name)),
    };

    const byMesh = morphNamesByMesh(json);
    const allMorphs = [...new Set(byMesh.flat())];
    const visemeIds = new Set(allMorphs.map(visemeId).filter((id) => id !== null));
    const visemes = {
        found: [...visemeIds].sort((a, b) => a - b),
        missing: Array.from({ length: VISEME_COUNT }, (_, i) => i).filter((i) => !visemeIds.has(i)),
    };
    const mouthFallback = MOUTH_OPEN_CANDIDATES.find((name) => allMorphs.includes(name)) ?? null;
    let lipSync;
    if (visemes.missing.length === 0) lipSync = "22 visemas";
    else if (visemes.found.length > 0) lipSync = `${visemes.found.length} de 22 visemas`;
    else if (mouthFallback) lipSync = `só boca aberta (${mouthFallback})`;
    else lipSync = "sem lip-sync";

    const blink = allMorphs.includes("blink")
        ? "blink"
        : allMorphs.includes("eyeBlinkLeft") && allMorphs.includes("eyeBlinkRight")
            ? "eyeBlinkLeft + eyeBlinkRight"
            : allMorphs.includes("eyeBlinkLeft") || allMorphs.includes("eyeBlinkRight")
                ? "só um olho"
                : null;

    // Mouth open in the rest pose: a mouth morph with a non-zero default weight in the mesh.
    const mouthAtRest = [];
    (Array.isArray(json?.meshes) ? json.meshes : []).forEach((mesh, i) => {
        const weights = Array.isArray(mesh?.weights) ? mesh.weights : [];
        byMesh[i].forEach((name, k) => {
            if (isMouthMorph(name) && typeof weights[k] === "number" && weights[k] !== 0) mouthAtRest.push({ morph: name, weight: weights[k] });
        });
    });

    // Clips that animate the mouth morphs (a `weights` channel on a node whose mesh has mouth morphs):
    // they fight the lip-sync for the mouth while she speaks.
    const nodes = Array.isArray(json?.nodes) ? json.nodes : [];
    const clipsMovingMouth = animations
        .filter((a) => Array.isArray(a?.channels) && a.channels.some((c) => {
            if (c?.target?.path !== "weights") return false;
            const mesh = nodes[c.target.node]?.mesh;
            return Number.isInteger(mesh) && (byMesh[mesh] ?? []).some(isMouthMorph);
        }))
        .map((a) => (typeof a.name === "string" ? a.name : "(sem nome)"));

    const report = { missingTextures, clips, visemes, mouthFallback, lipSync, blink, mouthAtRest, clipsMovingMouth };
    return { ...report, warnings: reportWarnings(report) };
}

/** The report's findings as short pt-PT lines (console + admin preview). */
export function reportWarnings(report) {
    const { missingTextures, clips, visemes, mouthFallback, blink, mouthAtRest, clipsMovingMouth } = report;
    const warnings = [];
    missingTextures.forEach((t) => warnings.push(`Textura ${t.label}: o material fica só com a sua cor.`));
    if (!clips.found.length) warnings.push("Sem animações: a Mida fica parada (movimento procedural).");
    else if (clips.missing.length) warnings.push(`Faltam as animações ${clips.missing.join(", ")}: nesses estados usa outra.`);
    if (visemes.found.length && visemes.missing.length) warnings.push(`Faltam visemas ${visemes.missing.map((i) => `_${String(i).padStart(2, "0")}`).join(", ")}.`);
    if (!visemes.found.length) warnings.push(mouthFallback ? `Sem visemas: o lip-sync só abre a boca (${mouthFallback}).` : "Sem morph de boca: sem lip-sync.");
    if (!blink) warnings.push("Sem piscar (blink ou eyeBlinkLeft + eyeBlinkRight).");
    else if (blink === "só um olho") warnings.push("Piscar só com um olho: faltam eyeBlinkLeft ou eyeBlinkRight.");
    mouthAtRest.forEach((m) => warnings.push(`Boca aberta em repouso: ${m.morph} com peso ${m.weight}.`));
    clipsMovingMouth.forEach((name) => warnings.push(`A animação ${name} mexe na boca: luta com o lip-sync.`));
    return warnings;
}

/** The same report for the clips one view uses (the loader does not know the view). */
export function reportForView(report, expectedClips) {
    if (!report) return null;
    const clips = { found: report.clips.found, missing: expectedClips.filter((name) => !report.clips.found.includes(name)) };
    const next = { ...report, clips };
    return { ...next, warnings: reportWarnings(next) };
}

/**
 * The pre-parse step: bytes in, bytes GLTFLoader can load + the report out.
 * Bytes that are not a GLB (or a .gltf JSON string) pass through untouched with report = null.
 */
export function sanitizeGlb(bytes, expectedClips = []) {
    const read = readGlbJson(bytes);
    if (!read) return { data: bytes, report: null };
    const missingTextures = stripMissingTextures(read.json);
    const data = missingTextures.length ? writeGlbJson(bytes, read.jsonLength, read.json) : bytes;
    return { data, report: glbReport(read.json, expectedClips, missingTextures) };
}

/**
 * drei `useGLTF` extendLoader: wraps the (shared, memoised) GLTFLoader's parse so every GLB goes
 * through sanitizeGlb first. The report rides on the result as `gltf.midaGlbReport`; each removed
 * texture is a console.warn naming material + texture. Wrapping twice is a no-op.
 */
export function tolerantGlbLoader(loader) {
    if (!loader || loader.__midaTolerantGlb) return;
    loader.__midaTolerantGlb = true;
    const parse = loader.parse.bind(loader);
    loader.parse = (data, path, onLoad, onError) => {
        let result = { data, report: null };
        try {
            result = sanitizeGlb(data);
        } catch {
            result = { data, report: null }; // never worse than before: GLTFLoader gets the original bytes
        }
        // One warn per GLB, a string only (t42 LOW; noConsoleLog allows warn without objects).
        const missing = result.report?.missingTextures ?? [];
        if (missing.length > 0) console.warn(`[Mida GLB] texturas em falta (${missing.length}): ${missing.map((t) => t.label).join("; ")}`);
        return parse(result.data, path, (gltf) => {
            if (gltf && result.report) gltf.midaGlbReport = result.report;
            onLoad(gltf);
        }, onError);
    };
}
