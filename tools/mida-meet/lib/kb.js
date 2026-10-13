// Read-only knowledge base: a snapshot of Mida's PUBLIC product documents (Real Vida IPC / Condições
// Gerais) and GENERAL manual articles, exported with their embeddings to DATA_DIR/kb.json.
// No database connection and no client, proposal or person data ever reaches this service.
import fs from 'node:fs';
import path from 'node:path';
import { config } from './config.js';
import { embed } from './azure.js';

// Read-only cache shared by every meeting on purpose: the same public documents for all of them.
let chunks = null;

const kbPath = () => path.join(config.dataDir, 'kb.json');

/** Read DATA_DIR/kb.json: [{src, h, c, e: float[]}]. Malformed chunks are skipped (and counted in the log). */
export function readKbFile(p = kbPath()) {
    if (!fs.existsSync(p)) return [];
    const raw = JSON.parse(fs.readFileSync(p, 'utf8'));
    if (!Array.isArray(raw)) throw new Error('kb.json is not an array');
    const ok = raw.filter((c) => c && typeof c.src === 'string' && typeof c.c === 'string' && Array.isArray(c.e) && c.e.length);
    if (ok.length !== raw.length) console.warn(`kb.json: skipped ${raw.length - ok.length} malformed chunks`);
    for (const c of ok) c.n = Math.hypot(...c.e);
    return ok;
}

function load() {
    if (chunks) return chunks;
    try {
        chunks = readKbFile();
    } catch (e) {
        console.error('kb.json unreadable: ' + e.message);
        chunks = [];
    }
    if (!chunks.length) console.warn(`knowledge base EMPTY: no ${kbPath()} (see README «Knowledge base»)`);
    return chunks;
}

/** Re-read kb.json (SIGHUP or POST /api/kb/reload). A broken file keeps the previous base. */
export function reloadKb() {
    const next = readKbFile();
    chunks = next;
    if (!chunks.length) console.warn(`knowledge base EMPTY after reload: ${kbPath()}`);
    return chunks.length;
}

export function kbSize() { return load().length; }

export async function searchKb(query, topK = 4, minScore = 0.3, { onUsage = null, onRequest = null } = {}) {
    const all = load();
    if (!all.length || !query.trim() || !config.azure.embeddingDeployment) return [];
    let q;
    try { onRequest?.(); q = await embed(query, { onUsage }); } catch { return []; }
    if (!q.length) return [];
    const qn = Math.hypot(...q);
    return all.map((c) => {
        let dot = 0;
        for (let i = 0; i < q.length; i++) dot += q[i] * (c.e[i] || 0);
        return { src: c.src, h: c.h, c: c.c, score: dot / (qn * c.n || 1) };
    }).filter((r) => r.score >= minScore).sort((a, b) => b.score - a.score).slice(0, topK);
}
