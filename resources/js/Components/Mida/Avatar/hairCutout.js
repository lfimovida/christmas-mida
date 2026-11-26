// LF-1737 (Christmas dinner, Mida 3.0 / Ingryd's V03): her hair cards are exported OPAQUE although
// their colour textures are 98-99 % transparent, so the empty part of each card drew as a dark, glossy
// patch. The full material pass is PR #1786 (main); for the event, only this: a material named «hair»
// that is opaque, has a colour texture and no cut-out yet is drawn as a cut-out (alpha-to-coverage,
// strands fainter than HAIR_ALPHA_CUTOFF dropped) and its clearcoat is turned off. Any other material
// (release 3's eyelashes are already MASK, and are not called «hair») is left as exported.

export const HAIR_ALPHA_CUTOFF = 0.3;
const HAIR = /hair|cabelo/i;

/** True for the materials the cut-out applies to. */
export function needsHairCutout(material) {
    return !!material && HAIR.test(String(material.name ?? "")) && !material.transparent && !(material.alphaTest > 0) && !!material.map;
}

/** Applies the cut-out to every such material of a loaded scene, once each; returns their names. */
export function applyHairCutout(scene) {
    const done = [];
    const seen = new Set();
    scene?.traverse?.((obj) => {
        const list = Array.isArray(obj.material) ? obj.material : obj.material ? [obj.material] : [];
        list.forEach((m) => {
            if (seen.has(m)) return;
            seen.add(m);
            if (!needsHairCutout(m)) return;
            m.alphaToCoverage = true;
            m.alphaTest = HAIR_ALPHA_CUTOFF;
            m.depthWrite = true;
            if ("clearcoat" in m) m.clearcoat = 0;
            m.needsUpdate = true;
            done.push(m.name);
        });
    });
    return done;
}
