// Offline snapshots are usable only with the current external document authorization.
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';

const hash = (value) => crypto.createHash('sha256').update(value).digest('hex');
const readJson = (file) => JSON.parse(fs.readFileSync(file, 'utf8'));
const canonical = (value) => Array.isArray(value) ? `[${value.map(canonical).join(',')}]`
    : value && typeof value === 'object' ? `{${Object.keys(value).sort().map((key) => `${JSON.stringify(key)}:${canonical(value[key])}`).join(',')}}`
        : JSON.stringify(value);
export const documentDigest = (chunks) => hash(canonical(chunks.map(({ src, h = '', c, e }) => ({ src, h, c, e }))));
const validName = (name) => typeof name === 'string' && /^snapshot-[a-f0-9]{64}\.json$/.test(name);
const onlyKeys = (value, allowed) => Object.keys(value).every((key) => allowed.includes(key));

export function validateAuthorization(auth) {
    if (!auth || auth.schema !== 'mida-kb-authorization' || auth.version !== '1.0' || !Array.isArray(auth.documents) || !auth.documents.length) throw Error('invalid authorization');
    const ids = new Set();
    let dimensions;
    for (const doc of auth.documents) {
        if (!doc || typeof doc.id !== 'string' || !doc.id.trim() || ids.has(doc.id)
            || !['manual', 'document'].includes(doc.kind) || typeof doc.source !== 'string' || !doc.source.trim()
            || !/^[a-f0-9]{64}$/.test(doc.sha256) || !Number.isInteger(doc.chunks) || doc.chunks < 1
            || !Number.isInteger(doc.embedding_dimensions) || doc.embedding_dimensions < 1) throw Error('invalid authorized document');
        dimensions ??= doc.embedding_dimensions;
        if (dimensions !== doc.embedding_dimensions) throw Error('embedding dimension mismatch');
        ids.add(doc.id);
    }
    return auth;
}

export function validateSnapshot(snapshot, { authorization, dimensions = null } = {}) {
    if (!snapshot || snapshot.schema !== 'mida-kb' || snapshot.version !== '1.0' || !Array.isArray(snapshot.documents) || !snapshot.documents.length
        || !onlyKeys(snapshot, ['schema', 'version', 'documents', 'revision'])
        || snapshot.revision !== undefined && (!Number.isSafeInteger(snapshot.revision) || snapshot.revision < 1)) throw Error('invalid snapshot version or documents');
    const approved = new Map(validateAuthorization(authorization).documents.map((doc) => [doc.id, doc]));
    if (snapshot.documents.length !== approved.size) throw Error('snapshot document set is incomplete');
    const ids = new Set();
    const allChunks = new Set();
    for (const doc of snapshot.documents) {
        const auth = approved.get(doc?.id);
        if (!auth || ids.has(doc.id) || !onlyKeys(doc, ['id', 'source', 'sha256', 'chunks']) || !Array.isArray(doc.chunks) || doc.chunks.length !== auth.chunks
            || doc.source !== auth.source || doc.sha256 !== auth.sha256) throw Error('document provenance or chunk count mismatch');
        ids.add(doc.id);
        for (const chunk of doc.chunks) {
            if (!chunk || !onlyKeys(chunk, ['src', 'h', 'c', 'e']) || chunk.src !== doc.id || typeof chunk.c !== 'string' || !chunk.c.trim()
                || !Array.isArray(chunk.e) || chunk.e.length !== auth.embedding_dimensions
                || dimensions !== null && chunk.e.length !== dimensions || chunk.e.some((n) => !Number.isFinite(n))
                || !Number.isFinite(Math.hypot(...chunk.e)) || chunk.e.every((n) => n === 0)
                || chunk.h !== undefined && typeof chunk.h !== 'string') throw Error('invalid chunk structure');
            const digest = hash(canonical(chunk));
            if (allChunks.has(digest)) throw Error('duplicate chunk');
            allChunks.add(digest);
        }
        if (documentDigest(doc.chunks) !== auth.sha256) throw Error('document integrity failure');
    }
    return snapshot;
}

function localFile(root, name) {
    const base = fs.realpathSync(root);
    const file = path.join(base, name);
    const resolved = fs.realpathSync(file);
    if (resolved !== file || !resolved.startsWith(base + path.sep)) throw Error('snapshot path escape');
    return file;
}

export function readAuthorization(root) {
    return validateAuthorization(readJson(localFile(root, 'AUTH.json')));
}

function registry(root) {
    const file = path.join(root, 'CURRENT');
    if (!fs.existsSync(file)) return { current: null, previous: [] };
    const value = readJson(localFile(root, 'CURRENT'));
    if (!value || value.schema !== 'mida-kb-registry' || value.version !== '1.0' || !validName(value.current)
        || !Array.isArray(value.previous) || value.previous.length > 1 || value.previous.some((name) => !validName(name))) throw Error('invalid CURRENT registry');
    return value;
}

function readPublished(root, name, authorization, dimensions) {
    if (!validName(name)) throw Error('invalid snapshot name');
    const bytes = fs.readFileSync(localFile(root, name));
    if (hash(bytes) !== name.slice(9, -5)) throw Error('snapshot integrity failure');
    return validateSnapshot(JSON.parse(bytes), { authorization, dimensions });
}

export function publishSnapshot({ input, root, dimensions = null }) {
    fs.mkdirSync(root, { recursive: true });
    const authorization = readAuthorization(root);
    const snapshot = validateSnapshot(readJson(input), { authorization, dimensions });
    const bytes = Buffer.from(JSON.stringify(snapshot) + '\n');
    const name = `snapshot-${hash(bytes)}.json`;
    const target = path.join(root, name);
    const old = registry(root);
    const suffix = crypto.randomUUID() + '.tmp';
    const tmp = target + '.' + suffix;
    const pointer = path.join(root, 'CURRENT.' + suffix);
    try {
        fs.writeFileSync(tmp, bytes, { mode: 0o640, flag: 'wx' });
        fs.renameSync(tmp, target);
        // Recheck authorization before committing a prepared snapshot.
        validateSnapshot(snapshot, { authorization: readAuthorization(root), dimensions });
        const previous = [old.current, ...old.previous].filter((n, i, list) => n && n !== name && list.indexOf(n) === i).slice(0, 1);
        fs.writeFileSync(pointer, JSON.stringify({ schema: 'mida-kb-registry', version: '1.0', current: name, previous }) + '\n', { mode: 0o640, flag: 'wx' });
        fs.renameSync(pointer, path.join(root, 'CURRENT'));
    } finally {
        for (const file of [tmp, pointer]) fs.rmSync(file, { force: true });
    }
    return { id: name.slice(0, -5), path: target };
}

export function recoverSnapshot(root, { dimensions = null } = {}) {
    const authorization = readAuthorization(root);
    const value = registry(root);
    if (!value.current) throw Error('CURRENT is missing');
    let last;
    for (const name of [value.current, ...value.previous]) {
        try { return readPublished(root, name, authorization, dimensions); }
        catch (error) { last = error; }
    }
    throw last;
}
