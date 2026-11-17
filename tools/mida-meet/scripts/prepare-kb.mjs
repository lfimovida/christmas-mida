#!/usr/bin/env node
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { publishSnapshot } from '../lib/snapshot.js';

const [recordsPath, outputRoot, ...ids] = process.argv.slice(2);
if (!recordsPath || !outputRoot || !ids.length || new Set(ids).size !== ids.length) throw Error('usage: prepare-kb.mjs RECORDS.json OUTPUT_DIR AUTHORIZED_ID...');
const records = JSON.parse(fs.readFileSync(recordsPath, 'utf8'));
if (!Array.isArray(records)) throw Error('records must be an array');
const selected = ids.map((id) => {
    const matches = records.filter((record) => record?.id === id);
    if (matches.length !== 1) throw Error('each selected document must exist exactly once');
    return matches[0];
});
const documents = selected.map(({ id, source, sha256, chunks }) => {
    if (!Array.isArray(chunks) || !chunks.length || chunks.some((chunk) => !chunk || chunk.src !== id)) throw Error('invalid document chunks');
    return { id, source, sha256, chunks: chunks.map(({ src, h, c, e }) => ({ src, h, c, e })) };
});
// Authorization is an independently approved input, never generated from these records.
if (!fs.existsSync(path.join(outputRoot, 'AUTH.json'))) throw Error('trusted AUTH.json is required');
const input = path.join(outputRoot, '.snapshot-' + crypto.randomUUID() + '.json');
try {
    fs.writeFileSync(input, JSON.stringify({ schema: 'mida-kb', version: '1.0', documents }), { mode: 0o640, flag: 'wx' });
    console.log(JSON.stringify(publishSnapshot({ input, root: outputRoot })));
} finally {
    fs.rmSync(input, { force: true });
}
