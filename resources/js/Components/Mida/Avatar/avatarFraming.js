// LF-1737 (Christmas dinner, Mida 3.0 / V03): the full-body camera was tuned for release 3 (head bone
// 1.54 m, top of the hair 1.70 m): aimed at 0.86 m it shows the floor at -0.34 m and headroom to 2.05 m.
// V03 is taller (head bone 1.70 m) and wears a hat, so her head reached the top edge. The camera now
// fits the model it shows: when the model's top (plus a margin) is above the frame, the frame grows
// upwards from the same floor line; a model that already fits (release 3) keeps the release's numbers.
// Plain math (no three.js), so tests/js runs it in node.

/** Air kept above the top of the model (metres). */
export const FRAME_MARGIN = 0.08;
/** A model's top is never taken higher than this above its head bone (a stray prop mesh, a light). */
export const HEAD_TOP_CAP = 0.45;

/**
 * The top of the model in world metres: the measured bounding box, capped at the head bone + HEAD_TOP_CAP
 * when the rig has a head bone (headBoneY = null otherwise).
 */
export function modelTop(boxTop, headBoneY = null) {
    if (!Number.isFinite(boxTop)) return null;
    return Number.isFinite(headBoneY) ? Math.min(boxTop, headBoneY + HEAD_TOP_CAP) : boxTop;
}

/**
 * Camera target height and distance for the full-body view. `fov` is the vertical field of view in
 * degrees; `top` the model's top (world metres) or null. Returns the inputs unchanged when the top fits.
 */
export function fitFullFrame({ targetY, distance, fov, top, margin = FRAME_MARGIN }) {
    const tan = Math.tan(((fov / 2) * Math.PI) / 180);
    const half = distance * tan;
    const frameTop = targetY + half;
    if (!Number.isFinite(top) || top + margin <= frameTop) return { targetY, distance };
    const floor = targetY - half;
    const newHalf = (top + margin - floor) / 2;
    return { targetY: floor + newHalf, distance: newHalf / tan };
}
