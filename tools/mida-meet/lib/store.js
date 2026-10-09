// Per-meeting files under DATA_DIR/meetings/<sid>/: meta.json, live.jsonl (our Azure STT + Mida lines),
// recall.jsonl (Recall transcript.data, delayed), decisions.jsonl, report.json, recording.mp4.
import fs from 'node:fs';
import path from 'node:path';
import { config } from './config.js';

const root = () => path.join(config.dataDir, 'meetings');

export function dir(sid) {
    if (!/^[a-z0-9]{8,40}$/.test(sid)) throw new Error('bad sid');
    const d = path.join(root(), sid);
    fs.mkdirSync(d, { recursive: true });
    return d;
}

export function file(sid, name) {
    return path.join(dir(sid), name);
}

export function saveMeta(meta) {
    const p = file(meta.sid, 'meta.json');
    fs.writeFileSync(p + '.tmp', JSON.stringify(meta, null, 2));
    fs.renameSync(p + '.tmp', p);
}

export function loadAllMetas() {
    if (!fs.existsSync(root())) return [];
    return fs.readdirSync(root())
        .map((sid) => path.join(root(), sid, 'meta.json'))
        .filter((p) => fs.existsSync(p))
        .map((p) => JSON.parse(fs.readFileSync(p, 'utf8')));
}

export function append(sid, name, obj) {
    fs.appendFileSync(file(sid, name), JSON.stringify(obj) + '\n');
}

export function readJsonl(sid, name) {
    const p = file(sid, name);
    if (!fs.existsSync(p)) return [];
    return fs.readFileSync(p, 'utf8').split('\n').filter(Boolean).map((l) => {
        try { return JSON.parse(l); } catch { return null; }
    }).filter(Boolean);
}

export function readJson(sid, name) {
    const p = file(sid, name);
    return fs.existsSync(p) ? JSON.parse(fs.readFileSync(p, 'utf8')) : null;
}

export function writeJson(sid, name, obj) {
    fs.writeFileSync(file(sid, name), JSON.stringify(obj, null, 2));
}

export function settingsPath() {
    return path.join(config.dataDir, 'settings.json');
}

export function loadSettings() {
    try { return { proactiveDefault: true, ...JSON.parse(fs.readFileSync(settingsPath(), 'utf8')) }; } catch { return { proactiveDefault: true }; }
}

export function saveSettings(s) {
    fs.writeFileSync(settingsPath(), JSON.stringify(s, null, 2));
}
