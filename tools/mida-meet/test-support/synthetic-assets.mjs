import zlib from 'node:zlib';
import { crc32 } from '../lib/assets.js';

function pngChunk(type, data) {
    const result = Buffer.alloc(12 + data.length);
    result.writeUInt32BE(data.length);
    result.write(type, 4);
    data.copy(result, 8);
    result.writeUInt32BE(crc32(result.subarray(4, 8 + data.length)), 8 + data.length);
    return result;
}

export function syntheticPng() {
    const header = Buffer.alloc(13);
    header.writeUInt32BE(1); header.writeUInt32BE(1, 4);
    header[8] = 8; header[9] = 6;
    return Buffer.concat([
        Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), pngChunk('IHDR', header),
        pngChunk('IDAT', zlib.deflateSync(Buffer.from([0, 30, 50, 70, 255]))), pngChunk('IEND', Buffer.alloc(0)),
    ]);
}

export function syntheticGlb() {
    const binary = Buffer.alloc(108);
    const positions = [-.1, -.1, 0, .1, -.1, 0, 0, .1, 0];
    const delta = [0, 0, 0, 0, 0, 0, 0, .05, 0];
    [...positions, ...delta, ...delta].forEach((value, i) => binary.writeFloatLE(value, i * 4));
    const model = {
        asset: { version: '2.0' }, scene: 0, scenes: [{ nodes: [0] }], nodes: [{ mesh: 0 }],
        meshes: [{ primitives: [{ attributes: { POSITION: 0 }, targets: [{ POSITION: 1 }, { POSITION: 2 }] }], weights: [0, 0], extras: { targetNames: ['aa_02', 'ee_03'] } }],
        buffers: [{ byteLength: binary.length }],
        bufferViews: [0, 36, 72].map((byteOffset) => ({ buffer: 0, byteOffset, byteLength: 36 })),
        accessors: [0, 1, 2].map((bufferView) => ({ bufferView, componentType: 5126, count: 3, type: 'VEC3', min: [-.1, -.1, 0], max: [.1, .15, 0] })),
    };
    const text = JSON.stringify(model);
    const json = Buffer.from(text.padEnd(Math.ceil(Buffer.byteLength(text) / 4) * 4, ' '));
    const header = Buffer.alloc(20);
    header.write('glTF'); header.writeUInt32LE(2, 4);
    header.writeUInt32LE(28 + json.length + binary.length, 8);
    header.writeUInt32LE(json.length, 12); header.write('JSON', 16);
    const binHeader = Buffer.alloc(8);
    binHeader.writeUInt32LE(binary.length); binHeader.writeUInt32LE(0x004e4942, 4);
    return Buffer.concat([header, json, binHeader, binary]);
}

export function syntheticMp3() {
    // MPEG-1 Layer III, 128 kbps / 44.1 kHz: zero side information yields silence.
    const frame = Buffer.alloc(417);
    Buffer.from([0xff, 0xfb, 0x90, 0x64]).copy(frame);
    return Buffer.concat(Array.from({ length: 100 }, () => frame));
}
