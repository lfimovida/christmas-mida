// Local provisioned assets are served only after structure and manifest integrity checks.
import fs from 'node:fs';
import crypto from 'node:crypto';
import path from 'node:path';

export const THREE_FILES = ['build/three.module.js', 'build/three.core.js', 'examples/jsm/loaders/GLTFLoader.js', 'examples/jsm/utils/BufferGeometryUtils.js', 'examples/jsm/utils/SkeletonUtils.js'];
const sha = (bytes) => crypto.createHash('sha256').update(bytes).digest('hex');

export function crc32(bytes) {
    let crc = 0xffffffff;
    for (const byte of bytes) {
        crc ^= byte;
        for (let bit = 0; bit < 8; bit++) crc = (crc >>> 1) ^ (crc & 1 ? 0xedb88320 : 0);
    }
    return (crc ^ 0xffffffff) >>> 0;
}

function localBytes(root, name) {
    if (typeof name !== 'string' || !name || name.includes('\\') || name.includes(':') || name.split('/').some((part) => !part || part === '..' || part === '.') || path.isAbsolute(name)) throw Error('invalid asset path');
    const base = fs.realpathSync(root);
    const file = path.join(base, name);
    const resolved = fs.realpathSync(file);
    if (resolved !== file || !resolved.startsWith(base + path.sep)) throw Error('asset path escape');
    return fs.readFileSync(file);
}

function structure(bytes, format) {
    if (format === 'glb') {
        if (bytes.length < 20 || bytes.toString('ascii', 0, 4) !== 'glTF' || bytes.readUInt32LE(4) !== 2 || bytes.readUInt32LE(8) !== bytes.length) throw Error('invalid GLB');
        let offset = 12;
        let document;
        let binLength = 0;
        while (offset + 8 <= bytes.length) {
            const size = bytes.readUInt32LE(offset);
            const type = bytes.readUInt32LE(offset + 4);
            if (size % 4 || offset + 8 + size > bytes.length) throw Error('invalid GLB chunk');
            if (offset === 12 && type === 0x4e4f534a) document = JSON.parse(bytes.toString('utf8', offset + 8, offset + 8 + size).trim());
            else if (document && type === 0x004e4942 && binLength === 0) binLength = size;
            else throw Error('invalid GLB chunk order');
            offset += 8 + size;
        }
        if (offset !== bytes.length || document?.asset?.version !== '2.0' || (document.buffers || []).some((buffer) => buffer.uri || buffer.byteLength > binLength)
            || (document.images || []).some((image) => image.uri && !image.uri.startsWith('data:'))) throw Error('invalid or external GLB resource');
    } else if (format === 'png') {
        if (!bytes.subarray(0, 8).equals(Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]))) throw Error('invalid PNG signature');
        let offset = 8;
        let data = false;
        let end = false;
        while (offset + 12 <= bytes.length) {
            const size = bytes.readUInt32BE(offset);
            const type = bytes.toString('ascii', offset + 4, offset + 8);
            if (offset + 12 + size > bytes.length || crc32(bytes.subarray(offset + 4, offset + 8 + size)) !== bytes.readUInt32BE(offset + 8 + size)) throw Error('invalid PNG chunk');
            if (offset === 8 && (type !== 'IHDR' || size !== 13 || !bytes.readUInt32BE(offset + 8) || !bytes.readUInt32BE(offset + 12))) throw Error('invalid PNG header');
            if (type === 'IDAT') data = true;
            if (type === 'IEND') { if (size !== 0) throw Error('invalid PNG end'); end = true; offset += 12; break; }
            offset += 12 + size;
        }
        if (!data || !end || offset !== bytes.length) throw Error('incomplete PNG');
    } else if (format === 'jpeg' || format === 'jpg') {
        if (bytes.length < 4 || bytes.readUInt16BE(0) !== 0xffd8 || bytes.readUInt16BE(bytes.length - 2) !== 0xffd9) throw Error('invalid JPEG');
        let offset = 2;
        let frame = false;
        let scan = false;
        while (offset + 4 <= bytes.length - 2) {
            if (bytes[offset] !== 0xff) throw Error('invalid JPEG marker');
            const marker = bytes[offset + 1];
            const size = bytes.readUInt16BE(offset + 2);
            if (size < 2 || offset + 2 + size > bytes.length) throw Error('invalid JPEG segment');
            if ([0xc0, 0xc1, 0xc2].includes(marker)) frame = size >= 8 && bytes.readUInt16BE(offset + 5) > 0 && bytes.readUInt16BE(offset + 7) > 0;
            if (marker === 0xda) { scan = true; break; }
            offset += 2 + size;
        }
        if (!frame || !scan) throw Error('incomplete JPEG');
    } else throw Error('unsupported asset format');
}

function entry(asset, root) {
    if (!asset || !['glb', 'png', 'jpg', 'jpeg'].includes(asset.format) || !/^[a-f0-9]{64}$/.test(asset.sha256)) throw Error('invalid asset entry');
    const bytes = localBytes(root, asset.path);
    if (sha(bytes) !== asset.sha256) throw Error('asset integrity failure');
    structure(bytes, asset.format);
}

function header(manifest) {
    if (!manifest || manifest.schema !== 'mida-assets' || manifest.version !== '1.0' || !Array.isArray(manifest.assets) || !manifest.assets.length
        || typeof manifest.fallback !== 'string' || new Set(manifest.assets.map((asset) => asset.path)).size !== manifest.assets.length) throw Error('invalid asset manifest');
}

export function validateAssets(manifest, root) {
    header(manifest);
    for (const asset of manifest.assets) entry(asset, root);
    const fallback = manifest.assets.find((asset) => asset.path === manifest.fallback);
    if (!fallback || !['png', 'jpg', 'jpeg'].includes(fallback.format)) throw Error('fallback must be a raster asset');
    return manifest;
}

function dependencies(manifest, threeRoot) {
    const dependency = manifest.dependencies?.find((item) => item.name === 'three');
    if (!dependency || dependency.version !== '0.185.1' || !Array.isArray(dependency.files)) throw Error('missing Three dependency manifest');
    const pkg = localBytes(threeRoot, 'package.json');
    if (sha(pkg) !== dependency.sha256 || JSON.parse(pkg).version !== dependency.version) throw Error('Three version or integrity mismatch');
    for (const name of THREE_FILES) {
        const file = dependency.files.find((item) => item.path === name);
        if (!file || sha(localBytes(threeRoot, name)) !== file.sha256) throw Error('Three module integrity mismatch');
    }
}

function computeAvailability(root, threeRoot) {
    let manifest;
    try { manifest = JSON.parse(localBytes(root, 'manifest.json')); header(manifest); } catch { return { fallback: false, three: false }; }
    let fallback = false;
    let three = false;
    try {
        if (manifest.fallback !== 'mida-fallback.png') throw Error('unexpected fallback');
        const asset = manifest.assets.find((item) => item.path === manifest.fallback);
        if (asset?.format !== 'png') throw Error('unexpected fallback format');
        entry(asset, root); fallback = true;
    } catch { /* An unverified portrait is never served. */ }
    try {
        validateAssets(manifest, root);
        entry(manifest.assets.find((asset) => asset.path === 'mida.glb'), root);
        dependencies(manifest, threeRoot); three = fallback;
    } catch { /* Existing avatar code falls back to the independently valid portrait. */ }
    return { fallback, three };
}

// Availability is verified by hashing several MB, so it is memoised until the manifest or any file it
// covers changes (mtime, size, inode). An unchanged tree costs a handful of stat calls per request.
const availabilityCache = new Map();

function fingerprint(root, threeRoot, manifestFiles) {
    const names = [[root, 'manifest.json'], [threeRoot, 'package.json'], ...THREE_FILES.map((n) => [threeRoot, n]),
        ...manifestFiles.map((n) => [root, n])];
    return names.map(([base, name]) => {
        try {
            const st = fs.statSync(path.join(base, name), { bigint: true });
            return `${st.mtimeNs}:${st.ctimeNs}:${st.size}:${st.ino}`;
        } catch { return 'x'; }
    }).join('|');
}

export function assetAvailability(root, threeRoot) {
    const key = `${root}\0${threeRoot}`;
    const hit = availabilityCache.get(key);
    if (hit && fingerprint(root, threeRoot, hit.files) === hit.fingerprint) return { ...hit.result };
    // Stat before verifying: a file changed mid-verification mismatches on the next call and is re-verified.
    let files = [];
    try {
        const manifest = JSON.parse(fs.readFileSync(path.join(root, 'manifest.json'), 'utf8'));
        if (Array.isArray(manifest.assets)) files = manifest.assets.map((a) => a?.path).filter((n) => typeof n === 'string');
    } catch { /* unreadable manifest: nothing is available */ }
    const before = fingerprint(root, threeRoot, files);
    const result = computeAvailability(root, threeRoot);
    availabilityCache.set(key, { fingerprint: before, files, result });
    return { ...result };
}

export function inventoryAssets(root, threeRoot) {
    const assets = ['mida.glb', 'mida-fallback.png'].map((name) => ({ path: name, format: name.endsWith('.glb') ? 'glb' : 'png', sha256: sha(localBytes(root, name)) }));
    const pkg = localBytes(threeRoot, 'package.json');
    const manifest = {
        schema: 'mida-assets', version: '1.0', fallback: 'mida-fallback.png', assets,
        dependencies: [{ name: 'three', version: JSON.parse(pkg).version, sha256: sha(pkg), files: THREE_FILES.map((name) => ({ path: name, sha256: sha(localBytes(threeRoot, name)) })) }],
    };
    validateAssets(manifest, root);
    dependencies(manifest, threeRoot);
    return manifest;
}
