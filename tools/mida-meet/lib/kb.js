// Shared immutable knowledge; authorization is checked before every cache reuse.
import fs from 'node:fs';
import path from 'node:path';
import { config } from './config.js';
import { embed } from './azure.js';
import { recoverSnapshot, validateSnapshot, readAuthorization } from './snapshot.js';

let cached = null;
let signature = null;
let authorizationSignature = null;
let chunks = [];
const allowedIds = () => new Set((process.env.MIDA_KB_ALLOWED_DOCS || '').split(',').map((v) => v.trim()).filter(Boolean));
function flatten(snapshot) {
    const ids = allowedIds();
    return Object.freeze(snapshot.documents.filter((doc) => !ids.size || ids.has(doc.id))
        .flatMap((doc) => doc.chunks).map((chunk) => Object.freeze({ ...chunk, e: Object.freeze([...chunk.e]), n: Math.hypot(...chunk.e) })));
}

export function readKbFile(file = path.join(config.dataDir, 'kb.json')) {
    const snapshot = JSON.parse(fs.readFileSync(file, 'utf8'));
    validateSnapshot(snapshot, { authorization: readAuthorization(path.dirname(file)) });
    return flatten(snapshot);
}

function load(force = false) {
    let authorization;
    try {
        authorization = readAuthorization(config.dataDir);
    } catch (error) {
        cached = null; chunks = []; signature = null; authorizationSignature = null;
        if (force) throw error;
        return chunks;
    }
    const authSignature = JSON.stringify(authorization);
    if (cached && (force || authorizationSignature !== authSignature)) {
        try { validateSnapshot(cached, { authorization }); }
        catch { cached = null; chunks = []; signature = null; }
    }
    let nextSignature;
    try {
        const pointer = path.join(config.dataDir, 'CURRENT');
        if (fs.existsSync(pointer) && fs.lstatSync(pointer).isSymbolicLink()) throw Error('invalid CURRENT path');
        nextSignature = authSignature + (process.env.MIDA_KB_ALLOWED_DOCS || '')
            + (fs.existsSync(pointer) ? fs.readFileSync(pointer, 'utf8') : '');
    } catch (error) {
        if (force) throw error;
        return cached ? flatten(cached) : [];
    }
    if (!force && cached && signature === nextSignature) return chunks;
    try {
        cached = recoverSnapshot(config.dataDir);
        chunks = flatten(cached);
        signature = nextSignature;
        authorizationSignature = authSignature;
    } catch (error) {
        // The cached version survived current authorization validation above.
        chunks = cached ? flatten(cached) : [];
        signature = null;
        if (force) throw error;
    }
    return chunks;
}

export function reloadKb() {
    const next = load(true);
    if (!next.length) throw Error('snapshot empty or has no authorised chunks');
    return next.length;
}
export function kbSize() { return load().length; }

export async function searchKb(query, topK = 4, minScore = 0.3, { onUsage = null, onRequest = null } = {}) {
    const all = load();
    if (!all.length || !query.trim() || !config.azure.embeddingDeployment) return [];
    let vector;
    try { onRequest?.(); vector = await embed(query, { onUsage }); } catch { return []; }
    // Authorization may change while the embedding request is pending.
    const current = load();
    const norm = Math.hypot(...vector);
    if (!vector.length || !Number.isFinite(norm) || norm === 0 || vector.some((n) => !Number.isFinite(n))) return [];
    return current.filter((chunk) => chunk.e.length === vector.length).map((chunk) => {
        const dot = vector.reduce((sum, value, i) => sum + value * chunk.e[i], 0);
        return { src: chunk.src, h: chunk.h, c: chunk.c, score: dot / (norm * chunk.n) };
    }).filter((row) => row.score >= minScore).sort((a, b) => b.score - a.score).slice(0, topK);
}
