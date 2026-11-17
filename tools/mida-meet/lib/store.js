// Per-meeting files under DATA_DIR/meetings/<sid>/: meta.json, live.jsonl (our Azure STT + Mida lines),
// recall.jsonl (Recall transcript.data, delayed), decisions.jsonl, report.json, recording.mp4.
import fs from 'node:fs';
import path from 'node:path';
import { config } from './config.js';

// Files hold meeting content and the callback token: owner-only (dirs 0700, files 0600).
const root = () => path.join(config.dataDir, 'meetings');
const releaseRoot = () => path.join(config.dataDir, 'releases');
const FILE_MODE = 0o600;
// Meetings deleted in this process: a late write from an in-flight task must not recreate the folder.
const deleted = new Set();

const checkSid = (sid) => {
    if (!/^[a-z0-9]{8,40}$/.test(sid)) throw new Error('bad sid');
};

export function dir(sid) {
    checkSid(sid);
    if (deleted.has(sid)) throw new Error('meeting deleted');
    const d = path.join(root(), sid);
    fs.mkdirSync(d, { recursive: true, mode: 0o700 });
    return d;
}

/** Delete every file of one meeting (retention). */
export function remove(sid) {
    checkSid(sid);
    deleted.add(sid);
    fs.rmSync(path.join(root(), sid), { recursive: true, force: true });
}
export function releaseReceipt(uuid, generation, ack) {
    if (readRelease(uuid)?.corrupt) throw new Error('release receipt unavailable');
    fs.mkdirSync(releaseRoot(), { recursive: true, mode: 0o700 });
    const safe = String(uuid).replace(/[^a-zA-Z0-9_-]/g, '_');
    writeFileAtomic(path.join(releaseRoot(), `${safe}.json`), JSON.stringify({ uuid, generation, ack, releasedAt: new Date().toISOString() }));
}
export function readRelease(uuid) {
    const p = path.join(releaseRoot(), `${String(uuid).replace(/[^a-zA-Z0-9_-]/g, '_')}.json`);
    if (!fs.existsSync(p)) return null;
    try {
        const receipt = JSON.parse(fs.readFileSync(p, 'utf8'));
        if (!receipt || receipt.uuid !== uuid || !/^[0-9a-f-]{36}$/i.test(receipt.generation || '')
            || !receipt.ack || typeof receipt.ack !== 'object' || !Number.isFinite(Date.parse(receipt.releasedAt))) throw new Error('invalid receipt');
        return receipt;
    } catch { console.error('invalid release receipt preserved'); return { corrupt: true }; }
}

export function archivedGeneration(sid, generation) {
    checkSid(sid);
    const sessions = path.join(root(), sid, 'sessions');
    if (!fs.existsSync(sessions)) return false;
    return fs.readdirSync(sessions).some((name) => {
        try {
            const meta = JSON.parse(fs.readFileSync(path.join(sessions, name, 'meta.json'), 'utf8'));
            if (!meta || !/^[0-9a-f-]{36}$/i.test(meta.generation || '')) throw new Error('unknown archived generation');
            return meta.generation === generation;
        } catch {
            // Preserve the damaged session as evidence; it must not prevent other generations.
            console.error(`[${sid}] invalid archived metadata preserved`);
            return true; // fail closed: an unknown archived generation must never be reused
        }
    });
}

export function hasMeta(sid) {
    checkSid(sid);
    return fs.existsSync(path.join(root(), sid, 'meta.json'));
}

/**
 * Move the files of the meeting's current session into sessions/<n>/ (outbox.json stays: undelivered
 * callbacks still go out). Returns n.
 */
export function archiveSession(sid) {
    const d = dir(sid);
    const sessions = path.join(d, 'sessions');
    fs.mkdirSync(sessions, { recursive: true, mode: 0o700 });
    const n = fs.readdirSync(sessions).length + 1;
    const target = path.join(sessions, String(n));
    fs.mkdirSync(target, { mode: 0o700 });
    for (const name of fs.readdirSync(d)) {
        if (name === 'sessions' || name === 'outbox.json' || name === 'outbox.json.tmp') continue;
        fs.renameSync(path.join(d, name), path.join(target, name));
    }
    return n;
}

/** A new meeting may reuse a deleted sid only through an explicit create. */
export function undelete(sid) {
    deleted.delete(sid);
}

export function writeFileAtomic(p, text) {
    const tmp = `${p}.${process.pid}.${Date.now()}.tmp`;
    const fd = fs.openSync(tmp, 'w', FILE_MODE);
    try { fs.writeFileSync(fd, text); fs.fsyncSync(fd); } finally { fs.closeSync(fd); }
    fs.renameSync(tmp, p);
}

export function file(sid, name) {
    return path.join(dir(sid), name);
}

export function saveMeta(meta) {
    writeFileAtomic(file(meta.sid, 'meta.json'), JSON.stringify(meta, null, 2));
}

export function loadAllMetas() {
    if (!fs.existsSync(root())) return [];
    return fs.readdirSync(root())
        .map((sid) => path.join(root(), sid, 'meta.json'))
        .filter((p) => fs.existsSync(p))
        .flatMap((p) => {
            try { const m = JSON.parse(fs.readFileSync(p, 'utf8')); if (!m || typeof m !== 'object' || m.sid !== path.basename(path.dirname(p)) || (m.uuid != null && !/^[0-9a-f-]{36}$/i.test(m.uuid)) || (m.generation != null && !/^[0-9a-f-]{36}$/i.test(m.generation))) throw new Error('invalid metadata shape'); return [m]; }
            catch { console.error(`invalid meeting metadata preserved: ${path.basename(path.dirname(p))}`); return []; }
        });
}

export function append(sid, name, obj) {
    fs.appendFileSync(file(sid, name), JSON.stringify(obj) + '\n', { mode: FILE_MODE });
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
    if (!fs.existsSync(p)) return null;
    try { return JSON.parse(fs.readFileSync(p, 'utf8')); }
    catch { console.error(`[${sid}] invalid ${name} preserved`); return null; }
}

export function writeJson(sid, name, obj) {
    const p = file(sid, name);
    if (fs.existsSync(p)) {
        try { JSON.parse(fs.readFileSync(p, 'utf8')); }
        catch { throw new Error('existing JSON unavailable; evidence preserved'); }
    }
    writeFileAtomic(p, JSON.stringify(obj, null, 2));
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
