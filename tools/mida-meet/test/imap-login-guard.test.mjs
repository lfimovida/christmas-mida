import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import crypto from 'node:crypto';
import { spawn } from 'node:child_process';
import { EventEmitter } from 'node:events';
import { ImapFlow } from 'imapflow';
import { ImapLoginGuard } from '../lib/imap-login-guard.js';
import { InvitePoller } from '../lib/invites.js';
import { config } from '../lib/config.js';
import { legacyAdminRouter } from '../lib/legacy-admin.js';
import { homePage } from '../lib/admin.js';

const credentials = { host: 'mail.example.invalid', password: 'fake-password-A' };
const rejected = () => Object.assign(new Error('fake-password-A must never be logged'), { authenticationFailed: true });

function fixture(t) {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mida-imap-test-'));
    t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
    let time = 1_800_000_000_000;
    const logs = [];
    const options = { now: () => time, log: (status) => logs.push(status) };
    const guard = () => new ImapLoginGuard(dir, options);
    return { dir, logs, options, guard, advance: (ms) => { time += ms; }, now: () => time,
        state: () => JSON.parse(fs.readFileSync(path.join(dir, 'imap-login-guard.json'))) };
}

for (const [name, error] of [
    ['authenticationFailed', rejected()],
    ...['AUTHENTICATIONFAILED', 'AUTHORIZATIONFAILED', 'EXPIRED', 'UNAVAILABLE'].map(code => [
        `${code} before AUTH with connection error`, Object.assign(new Error(`NO [${code}] refusal`), { serverResponseCode: code, code: 'ECONNRESET' }),
    ]),
    ['UNAVAILABLE before AUTH', Object.assign(new Error('NO [UNAVAILABLE] server refusal'), { serverResponseCode: 'UNAVAILABLE' })],
    ['tagged NO during AUTH', Object.assign(new Error('NO'), { responseStatus: 'NO' })],
    ['tagged BAD during AUTH', Object.assign(new Error('BAD'), { responseStatus: 'BAD' })],
    ['ambiguous reset during AUTH', Object.assign(new Error('socket reset'), { code: 'ECONNRESET' })],
    ['ambiguous timeout during AUTH', Object.assign(new Error('timeout'), { code: 'ETIMEOUT' })],
    ['unknown failure before AUTH', new Error('unknown response')],
]) {
    test(`${name}: first failure blocks ticks and new instances indefinitely`, async (t) => {
        const f = fixture(t);
        let calls = 0;
        const poll = async (attempt) => { calls++; if (!name.includes('before AUTH')) attempt.beforeAuth(); throw error; };
        const first = await f.guard().run(credentials, poll);
        assert.equal(first.stopped, true);
        assert.equal(first.nextAttempt, null);
        f.advance(10 * 86400000);
        await f.guard().run(credentials, poll);
        await f.guard().run({ ...credentials, host: 'other.example.invalid' }, poll);
        assert.equal(calls, 1);
        const disk = fs.readFileSync(path.join(f.dir, 'imap-login-guard.json'), 'utf8');
        assert.ok(!disk.includes(credentials.password));
        assert.ok(!disk.includes(crypto.createHash('sha256').update(credentials.password).digest('hex')));
        assert.ok(!JSON.stringify(f.logs).includes(credentials.password));
        assert.equal(f.logs[0].host, credentials.host);
    });
}

test('only a different password allows a new attempt; previously refused passwords remain blocked', async (t) => {
    const f = fixture(t);
    let calls = 0;
    const poll = async (attempt) => { calls++; attempt.beforeAuth(); throw rejected(); };
    await f.guard().run(credentials, poll);
    await f.guard().run({ ...credentials, user: 'other-user', port: 143 }, poll);
    assert.equal(calls, 1);
    await f.guard().run({ ...credentials, password: 'fake-password-B' }, poll);
    assert.equal(calls, 2);
    await f.guard().run(credentials, poll);
    assert.equal(calls, 2);
});

test('connection backoff is 5, 15, 30, 60, 60 minutes, persisted across restart and credential changes', async (t) => {
    const f = fixture(t);
    let calls = 0;
    const poll = async () => { calls++; throw Object.assign(new Error('connection refused'), { code: 'ECONNREFUSED' }); };
    for (const minutes of [5, 15, 30, 60, 60]) {
        const status = await f.guard().run(credentials, poll);
        const expectedCalls = calls;
        assert.equal(status.stopped, false);
        assert.equal(status.reason, 'connection-failed');
        assert.equal(Date.parse(status.nextAttempt), f.now() + minutes * 60000);
        f.advance(minutes * 60000 - 1);
        await f.guard().run({ ...credentials, password: 'fake-password-B' }, poll);
        assert.equal(calls, expectedCalls);
        f.advance(1);
    }
    assert.equal(calls, 5);
    await f.guard().run(credentials, async (attempt) => { attempt.beforeAuth(); attempt.authenticated(); });
    assert.equal(f.state().failures, 0);
    f.advance(60000);
    const status = await f.guard().run(credentials, poll);
    assert.equal(Date.parse(status.nextAttempt), f.now() + 5 * 60000);
});

test('successful poll enforces a shared minute interval; failures after proven login use backoff', async (t) => {
    const f = fixture(t);
    let calls = 0;
    const poll = async (attempt) => { calls++; attempt.beforeAuth(); attempt.authenticated(); };
    await f.guard().run(credentials, poll);
    await f.guard().run(credentials, poll);
    assert.equal(calls, 1);
    f.advance(60000);
    const status = await f.guard().run(credentials, async (attempt) => {
        attempt.beforeAuth(); attempt.authenticated();
        throw Object.assign(new Error('socket lost after successful login'), { code: 'ECONNRESET' });
    });
    assert.equal(status.reason, 'connection-failed');
    assert.equal(status.stopped, false);
});

test('legacy refusal migrates to a durable block, never to a fresh retry', async (t) => {
    const f = fixture(t);
    fs.writeFileSync(path.join(f.dir, 'invites.json'), JSON.stringify({ imap: { authFailures: 1, stopped: false } }));
    let calls = 0;
    const status = await f.guard().run(credentials, async () => { calls++; });
    assert.equal(calls, 0);
    assert.equal(status.reason, 'legacy-block');
});

for (const failure of ['open', 'write', 'fsync', 'rename', 'read', 'unlock']) {
    test(`persistence ${failure} failure prevents further attempts, including restart`, async (t) => {
        const f = fixture(t);
        await f.guard().run(credentials, async () => {});
        f.advance(60000);
        const method = { open: 'openSync', write: 'writeFileSync', fsync: 'fsyncSync', rename: 'renameSync', read: 'readFileSync', unlock: 'rmdirSync' }[failure];
        const io = { ...fs, [method]: () => { throw new Error('fake-password-A secret storage error'); } };
        const guard = new ImapLoginGuard(f.dir, { ...f.options, io });
        let calls = 0;
        const poll = async () => { calls++; };
        assert.equal((await guard.run(credentials, poll)).reason, 'persistence-failed');
        await guard.run(credentials, poll);
        await f.guard().run(credentials, poll);
        assert.equal(calls, failure === 'unlock' ? 1 : 0);
        assert.ok(!JSON.stringify(f.logs).includes(credentials.password));
    });
}

test('failed result persistence retains precommitted block and lock', async (t) => {
    const f = fixture(t);
    await f.guard().run(credentials, async () => {});
    f.advance(60000);
    let writes = 0, calls = 0;
    const io = { ...fs, renameSync: (...args) => { if (++writes === 2) throw new Error('disk full'); fs.renameSync(...args); } };
    await new ImapLoginGuard(f.dir, { ...f.options, io }).run(credentials, async (attempt) => { calls++; attempt.beforeAuth(); throw rejected(); });
    assert.equal(f.state().reason, 'authentication-outcome-unknown');
    await f.guard().run(credentials, async () => { calls++; });
    assert.equal(calls, 1);
    // Offline recovery of an orphan lock still cannot erase the committed credential block.
    fs.rmdirSync(path.join(f.dir, 'imap-login-guard.lock'));
    await f.guard().run(credentials, async () => { calls++; });
    assert.equal(calls, 1);
});

for (const damage of ['corrupt-state', 'missing-state', 'missing-key', 'changed-key', 'corrupt-legacy']) {
    test(`${damage} fails closed`, async (t) => {
        const f = fixture(t);
        if (damage === 'corrupt-legacy') fs.writeFileSync(path.join(f.dir, 'invites.json'), '{');
        else {
            await f.guard().run(credentials, async (attempt) => { attempt.beforeAuth(); throw rejected(); });
            if (damage === 'corrupt-state') fs.writeFileSync(path.join(f.dir, 'imap-login-guard.json'), '{}');
            if (damage === 'missing-state') fs.unlinkSync(path.join(f.dir, 'imap-login-guard.json'));
            if (damage === 'missing-key') fs.unlinkSync(path.join(f.dir, 'imap-login-guard.key'));
            if (damage === 'changed-key') fs.writeFileSync(path.join(f.dir, 'imap-login-guard.key'), crypto.randomBytes(32));
        }
        let calls = 0;
        assert.equal((await f.guard().run({ ...credentials, password: 'fake-password-B' }, async () => { calls++; })).reason, 'persistence-failed');
        assert.equal(calls, 0);
    });
}

function child(dir, mode) {
    const worker = spawn(process.execPath, ['--import', './test-support/offline-guard.mjs', './test-support/imap-guard-child.mjs', dir, mode], { stdio: ['ignore', 'pipe', 'pipe'] });
    return new Promise((resolve, reject) => {
        let stderr = '';
        worker.stderr.on('data', (chunk) => { stderr += chunk; });
        worker.on('error', reject);
        worker.on('exit', (code) => code === 0 ? resolve() : reject(new Error(stderr || `child exit ${code}`)));
    });
}

test('independent concurrent processes perform only one login', async (t) => {
    const f = fixture(t);
    await Promise.all([child(f.dir, 'refuse'), child(f.dir, 'refuse'), child(f.dir, 'refuse')]);
    assert.equal(fs.readFileSync(path.join(f.dir, 'fake-auths.txt'), 'utf8').trim().split('\n').length, 1);
});

test('abrupt process restart never repeats an uncertain login, even after orphan lock recovery', async (t) => {
    const f = fixture(t);
    await child(f.dir, 'crash');
    await child(f.dir, 'refuse');
    assert.equal(fs.readFileSync(path.join(f.dir, 'fake-auths.txt'), 'utf8').trim().split('\n').length, 1);
    fs.rmdirSync(path.join(f.dir, 'imap-login-guard.lock'));
    await child(f.dir, 'refuse');
    assert.equal(fs.readFileSync(path.join(f.dir, 'fake-auths.txt'), 'utf8').trim().split('\n').length, 1);
});

test('poller stays disabled by default, then routes a fake client through the guard without a second AUTH', async (t) => {
    const f = fixture(t);
    const previous = { dataDir: config.dataDir, invites: config.invites };
    const oldEnv = { ...process.env };
    t.after(() => {
        Object.assign(config, previous);
        for (const key of ['MIDA_IMAP_HOST', 'MIDA_IMAP_USER', 'MIDA_IMAP_PASSWORD']) {
            if (oldEnv[key] === undefined) delete process.env[key]; else process.env[key] = oldEnv[key];
        }
    });
    config.dataDir = f.dir;
    Object.assign(process.env, { MIDA_IMAP_HOST: credentials.host, MIDA_IMAP_USER: 'fake-user', MIDA_IMAP_PASSWORD: credentials.password });
    const commands = [];
    let options, clients = 0;
    const deps = { imapClient: (opts) => {
        clients++; options = opts;
        const client = new EventEmitter();
        client.run = async (command) => { commands.push(command); throw rejected(); };
        client.close = () => {};
        client.connect = async () => {
            // A misbehaving fallback must be stopped before a second protocol dispatch.
            try { await client.run('LOGIN'); } catch { await client.run('AUTHENTICATE'); }
        };
        return client;
    } };
    const poller = new InvitePoller(deps);
    poller.loginGuard = f.guard();
    config.invites = false;
    await poller.pollImap();
    assert.equal(clients, 0);
    config.invites = true;
    await poller.pollImap();
    await poller.pollImap();
    const restarted = new InvitePoller(deps);
    restarted.loginGuard = f.guard();
    await restarted.pollImap();
    assert.equal(clients, 1);
    assert.deepEqual(commands, ['LOGIN']);
    assert.equal(options.auth.loginMethod, 'LOGIN');
    assert.equal(options.secure, true);
    assert.equal(options.logger, false);
    assert.equal(poller.state.imap.stopped, true);
    assert.equal(poller.resume, undefined);
});

test('installed ImapFlow sends exactly one mechanism when LOGIN is pinned, with PLAIN and LOGIN advertised', async () => {
    const client = new ImapFlow({ host: credentials.host, secure: true, logger: false,
        auth: { user: 'fake-user', pass: credentials.password, loginMethod: 'LOGIN' } });
    client.state = client.states.NOT_AUTHENTICATED;
    client.capabilities = new Map([['AUTH=PLAIN', true], ['AUTH=LOGIN', true]]);
    const commands = [];
    client.run = async (command) => { commands.push(command); throw rejected(); };
    await assert.rejects(client.authenticate(), /must never be logged/);
    assert.deepEqual(commands, ['LOGIN']);
});

test('ticks observe a changed password despite an old stopped UI snapshot; no flag or resume resets the guard', async (t) => {
    const f = fixture(t);
    const previous = { dataDir: config.dataDir, invites: config.invites };
    const oldEnv = { ...process.env };
    t.after(() => {
        Object.assign(config, previous);
        for (const key of ['MIDA_IMAP_HOST', 'MIDA_IMAP_USER', 'MIDA_IMAP_PASSWORD']) {
            if (oldEnv[key] === undefined) delete process.env[key]; else process.env[key] = oldEnv[key];
        }
    });
    config.dataDir = f.dir; config.invites = true;
    Object.assign(process.env, { MIDA_IMAP_HOST: credentials.host, MIDA_IMAP_USER: 'fake-user', MIDA_IMAP_PASSWORD: credentials.password });
    let calls = 0;
    const poller = new InvitePoller({ imapClient: () => {
        const client = new EventEmitter();
        client.run = async () => { calls++; throw rejected(); };
        client.connect = async () => client.run('LOGIN');
        client.close = () => {};
        return client;
    } });
    poller.loginGuard = f.guard();
    await poller.tick();
    config.invites = false; await poller.tick();
    config.invites = true; await poller.tick();
    assert.equal(calls, 1);
    process.env.MIDA_IMAP_PASSWORD = 'fake-password-B';
    await poller.tick();
    assert.equal(calls, 2);
    let resumed = false, httpStatus;
    const router = legacyAdminRouter({ meetings: new Map(), invites: () => ({ resume: () => { resumed = true; } }) });
    const route = router.stack.find((layer) => layer.route?.path === '/invites/resume');
    route.route.stack[0].handle({}, { status: (code) => { httpStatus = code; return { send: () => {} }; } });
    assert.equal(httpStatus, 409);
    assert.equal(resumed, false);
    const html = homePage([], {}, 0, { enabled: true, state: poller.state, meetings: {} });
    assert.ok(!html.includes('/invites/resume'));
    assert.ok(html.includes(credentials.host));
});
