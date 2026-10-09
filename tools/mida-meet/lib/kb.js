// Read-only knowledge base: a snapshot of Mida's PUBLIC product documents (Real Vida IPC / Condições
// Gerais) and GENERAL manual articles, exported with their embeddings to DATA_DIR/kb.json.
// No database connection and no client, proposal or person data ever reaches this service.
import fs from 'node:fs';
import path from 'node:path';
import { config } from './config.js';
import { embed } from './azure.js';

// Read-only cache shared by every meeting on purpose: the same public documents for all of them.
let chunks = null;

function load() {
    if (chunks) return chunks;
    const p = path.join(config.dataDir, 'kb.json');
    chunks = fs.existsSync(p) ? JSON.parse(fs.readFileSync(p, 'utf8')) : [];
    for (const c of chunks) c.n = Math.hypot(...c.e);
    return chunks;
}

export function kbSize() { return load().length; }

export async function searchKb(query, topK = 4, minScore = 0.3, { onUsage = null } = {}) {
    const all = load();
    if (!all.length || !query.trim()) return [];
    let q;
    try { q = await embed(query, { onUsage }); } catch { return []; }
    if (!q.length) return [];
    const qn = Math.hypot(...q);
    return all.map((c) => {
        let dot = 0;
        for (let i = 0; i < q.length; i++) dot += q[i] * (c.e[i] || 0);
        return { src: c.src, h: c.h, c: c.c, score: dot / (qn * c.n || 1) };
    }).filter((r) => r.score >= minScore).sort((a, b) => b.score - a.score).slice(0, topK);
}
