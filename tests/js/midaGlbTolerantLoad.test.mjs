// LF-101082: the Mida avatar loads a GLB whose textures lack their image (Indy's WebP export,
// release #4, 16/11) instead of falling back to the 2D portrait, and reports what the model lacks.
// Same mutations of public/mida/avatar/mida.glb as tests/Unit/Mida/MidaGlbTest.php.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import {
    EXPECTED_CLIPS, readGlbJson, reportForView, sanitizeGlb, tolerantGlbLoader,
} from '../../resources/js/Components/Mida/Avatar/glbReport.js';

const here = dirname(fileURLToPath(import.meta.url));
const raw = readFileSync(join(here, '../../public/mida/avatar/mida.glb'));
const original = raw.buffer.slice(raw.byteOffset, raw.byteOffset + raw.length);

/** mida.glb with its JSON changed by `change` (the same rebuild as MidaGlbTest::mutate). */
function mutate(change) {
    const { json, jsonLength } = readGlbJson(original);
    change(json);
    const encoded = new TextEncoder().encode(JSON.stringify(json));
    const padded = encoded.length + ((4 - (encoded.length % 4)) % 4);
    const rest = new Uint8Array(original, 20 + jsonLength);
    const out = new Uint8Array(20 + padded + rest.length);
    const view = new DataView(out.buffer);
    out.set(new Uint8Array(original, 0, 8));
    view.setUint32(8, out.length, true);
    view.setUint32(12, padded, true);
    view.setUint32(16, 0x4e4f534a, true);
    out.set(encoded, 20);
    out.fill(0x20, 20 + encoded.length, 20 + padded);
    out.set(rest, 20 + padded);
    return out.buffer;
}

const usedTexture = (json) => json.materials[0].pbrMetallicRoughness.baseColorTexture.index;
const BODY = 25; // mesh «Mida.body», the 74 morphs (node 56)

/** The GLB a loader would get is still a valid GLB: header length = file, JSON chunk 4-aligned. */
function assertValidGlb(bytes) {
    const view = new DataView(bytes);
    assert.equal(view.getUint32(0, true), 0x46546c67);
    assert.equal(view.getUint32(8, true), bytes.byteLength);
    assert.equal(view.getUint32(12, true) % 4, 0);
    const jsonLength = view.getUint32(12, true);
    assert.equal(new DataView(bytes, 20 + jsonLength + 4, 4).getUint32(0, true), 0x004e4942, 'BIN chunk follows the JSON');
}

test('the current model passes untouched (same bytes, nothing missing)', () => {
    const { data, report } = sanitizeGlb(original);
    assert.equal(data, original, 'no copy when nothing is stripped');
    assert.deepEqual(report.missingTextures, []);
    const bust = reportForView(report, EXPECTED_CLIPS.bust);
    assert.equal(bust.lipSync, '22 visemas');
    assert.equal(bust.blink, 'eyeBlinkLeft + eyeBlinkRight');
    assert.deepEqual(bust.clips.missing, []);
    assert.deepEqual(bust.warnings, []);
});

test('each missing-image shape is stripped from the material and named', () => {
    const cases = {
        'texture with no image (Indy #4)': (j) => { j.textures[usedTexture(j)] = { sampler: 0 }; },
        'EXT_texture_webp source out of range': (j) => { j.textures[usedTexture(j)].extensions.EXT_texture_webp.source = 999999; },
        'fallback source out of range': (j) => { j.textures[usedTexture(j)].source = 999999; },
        'material texture index out of range': (j) => { j.materials[0].pbrMetallicRoughness.baseColorTexture.index = 999999; },
        'image bufferView out of range': (j) => { j.images[0].bufferView = 999999; },
        'image without data': (j) => { j.images[0] = { mimeType: 'image/webp' }; },
    };
    for (const [label, change] of Object.entries(cases)) {
        const { data, report } = sanitizeGlb(mutate(change));
        assertValidGlb(data);
        assert.equal(report.missingTextures.length, 1, label);
        const [missing] = report.missingTextures;
        assert.equal(missing.material, 'MidaCollar', label);
        assert.equal(missing.slot, 'pbrMetallicRoughness.baseColorTexture', label);
        assert.match(missing.label, /^MidaCollar: .+ \(cor base\) em falta$/, label);
        const { json } = readGlbJson(data);
        assert.equal(json.materials[0].pbrMetallicRoughness.baseColorTexture, undefined, `${label}: slot removed`);
        assert.deepEqual(json.materials[0].pbrMetallicRoughness.baseColorFactor, [0.8, 0.8, 0.8, 1], `${label}: no colour factor -> neutral grey`);
        assert.equal(json.materials[0].pbrMetallicRoughness.metallicFactor, readGlbJson(original).json.materials[0].pbrMetallicRoughness.metallicFactor, `${label}: other factors kept`);
        assert.ok(json.materials[2].pbrMetallicRoughness.baseColorTexture, `${label}: other materials untouched`);
        assert.equal(sanitizeGlb(data).report.missingTextures.length, 0, `${label}: idempotent`);
    }
});

test('a KTX2-only texture is stripped and named as KTX2, not as missing', () => {
    const { report } = sanitizeGlb(mutate((j) => { j.textures[usedTexture(j)] = { sampler: 0, extensions: { KHR_texture_basisu: { source: 0 } } }; }));
    assert.equal(report.missingTextures.length, 1);
    assert.equal(report.missingTextures[0].reason, 'ktx2');
    assert.match(report.missingTextures[0].label, /^MidaCollar: textura \d+ \(cor base\) só em KTX2, ainda não suportado$/);
});

test('the image name is used when the image entry survives without data', () => {
    const { report } = sanitizeGlb(mutate((j) => { j.images[0].bufferView = 999999; }));
    assert.equal(report.missingTextures[0].label, 'MidaCollar: MidaCollarTex (cor base) em falta');
});

test('a colour factor the material has is kept', () => {
    const { data } = sanitizeGlb(mutate((j) => {
        j.materials[0].pbrMetallicRoughness.baseColorFactor = [0.1, 0.1, 0.1, 1];
        j.textures[usedTexture(j)] = { sampler: 0 };
    }));
    assert.deepEqual(readGlbJson(data).json.materials[0].pbrMetallicRoughness.baseColorFactor, [0.1, 0.1, 0.1, 1]);
});

test('extension slots (clearcoat) are stripped too', () => {
    const { data, report } = sanitizeGlb(mutate((j) => { j.materials[0].extensions = { KHR_materials_clearcoat: { clearcoatTexture: { index: 999999 } } }; }));
    assert.equal(report.missingTextures[0].slot, 'extensions.KHR_materials_clearcoat.clearcoatTexture');
    assert.deepEqual(readGlbJson(data).json.materials[0].extensions.KHR_materials_clearcoat, {});
});

test('Indy shape: three base-colour textures without image, one entry per material', () => {
    const { report } = sanitizeGlb(mutate((j) => {
        for (const m of [0, 2, 6]) j.textures[j.materials[m].pbrMetallicRoughness.baseColorTexture.index] = { extensions: {}, sampler: 0 };
    }));
    assert.deepEqual(report.missingTextures.map((t) => t.material), ['MidaCollar', 'Mida.body', 'Mida.mida_suit']);
    assert.equal(report.warnings.filter((w) => w.startsWith('Textura ')).length, 3);
});

test('not a GLB: bytes pass through, no report (GLTFLoader decides)', () => {
    const notGlb = new TextEncoder().encode('{"asset":{"version":"2.0"}}').buffer;
    const { data, report } = sanitizeGlb(notGlb);
    assert.equal(data, notGlb);
    assert.equal(report, null);
    assert.deepEqual(sanitizeGlb('a string').report, null);
});

test('face report: lip-sync ladder, blink, mouth at rest, clips moving the mouth', () => {
    const rename = (j, map) => { j.meshes[BODY].extras.targetNames = j.meshes[BODY].extras.targetNames.map((n) => map[n] ?? n); };
    const bust = (change) => reportForView(sanitizeGlb(mutate(change)).report, EXPECTED_CLIPS.bust);

    let r = bust((j) => rename(j, { sil_00: 'silence', p_b_m_21: 'pbm' }));
    assert.equal(r.lipSync, '20 de 22 visemas');
    assert.deepEqual(r.visemes.missing, [0, 21]);
    assert.deepEqual(r.warnings, ['Faltam visemas _00, _21.']);

    r = bust((j) => {
        j.meshes[BODY].extras.targetNames = j.meshes[BODY].extras.targetNames.map((n) => (/_\d{2}$/.test(n) ? `x${n.replace(/_(\d{2})$/, '-$1')}` : n));
        j.meshes[BODY].extras.targetNames[0] = 'jawOpen';
    });
    assert.equal(r.lipSync, 'só boca aberta (jawOpen)');
    assert.equal(r.mouthFallback, 'jawOpen');

    r = bust((j) => { j.meshes[BODY].extras.targetNames = []; });
    assert.equal(r.lipSync, 'sem lip-sync');
    assert.equal(r.blink, null);

    assert.equal(bust((j) => rename(j, { eyeBlinkRight: 'x' })).blink, 'só um olho');
    assert.equal(bust((j) => rename(j, { eyeBlinkRight: 'x', eyeBlinkLeft: 'blink' })).blink, 'blink');

    r = bust((j) => {
        const names = j.meshes[BODY].extras.targetNames;
        j.meshes[BODY].weights[names.indexOf('aa_02')] = 0.4;
        j.meshes[BODY].weights[names.indexOf('eyeBlinkLeft')] = 0.5; // not a mouth morph
    });
    assert.deepEqual(r.mouthAtRest, [{ morph: 'aa_02', weight: 0.4 }]);

    r = bust((j) => { j.animations[0].channels.push({ sampler: 0, target: { node: 56, path: 'weights' } }); });
    assert.deepEqual(r.clipsMovingMouth, ['idle']);
});

test('clips are reported per view', () => {
    const { report } = sanitizeGlb(original);
    assert.deepEqual(reportForView(report, EXPECTED_CLIPS.full).clips.missing, ['stand', 'talk', 'wave', 'walk_in']);
    const none = reportForView(sanitizeGlb(mutate((j) => { delete j.animations; })).report, EXPECTED_CLIPS.bust);
    assert.deepEqual(none.clips.found, []);
    assert.ok(none.warnings.includes('Sem animações: a Mida fica parada (movimento procedural).'));
});

test('tolerantGlbLoader: parse gets the stripped bytes, the report rides on the result, wrap once', () => {
    const seen = [];
    const loader = { parse(data, path, onLoad) { seen.push(data); onLoad({ scene: {} }); } };
    tolerantGlbLoader(loader);
    const wrapped = loader.parse;
    tolerantGlbLoader(loader);
    assert.equal(loader.parse, wrapped, 'a second extendLoader call does not wrap again');

    const warn = console.warn;
    const warned = [];
    console.warn = (m) => warned.push(m);
    try {
        let result;
        loader.parse(mutate((j) => { j.textures[usedTexture(j)] = { sampler: 0 }; }), '', (g) => { result = g; }, () => {});
        assert.equal(readGlbJson(seen[0]).json.materials[0].pbrMetallicRoughness.baseColorTexture, undefined);
        assert.equal(result.midaGlbReport.missingTextures.length, 1);
        assert.equal(warned.length, 1);
        assert.match(warned[0], /^\[Mida GLB\] texturas em falta \(1\): MidaCollar: /);
        assert.equal(typeof warned[0], 'string');
    } finally {
        console.warn = warn;
    }

    // A sanitiser crash never makes things worse: the original bytes reach GLTFLoader.
    const evil = { byteLength: 100 };
    let got;
    loader.parse(evil, '', (g) => { got = g; }, () => {});
    assert.equal(seen.at(-1), evil);
    assert.equal(got.midaGlbReport, undefined);
});

test('tolerantGlbLoader: one string warn per GLB, however many textures are missing (t42 LOW)', () => {
    const loader = { parse(data, path, onLoad) { onLoad({ scene: {} }); } };
    tolerantGlbLoader(loader);
    const warn = console.warn;
    const warned = [];
    console.warn = (...args) => warned.push(args);
    try {
        loader.parse(mutate((j) => {
            for (const m of [0, 2, 6]) j.textures[j.materials[m].pbrMetallicRoughness.baseColorTexture.index] = { sampler: 0 };
        }), '', () => {}, () => {});
        loader.parse(original, '', () => {}, () => {});
    } finally {
        console.warn = warn;
    }
    assert.equal(warned.length, 1, 'the intact model warns nothing');
    assert.equal(warned[0].length, 1, 'a single string argument, no objects');
    assert.match(warned[0][0], /^\[Mida GLB\] texturas em falta \(3\): MidaCollar: .+; Mida\.body: .+; Mida\.mida_suit: /);
});
