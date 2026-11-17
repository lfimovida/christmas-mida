import test from 'node:test';
import assert from 'node:assert/strict';
import { ask, buildBody, hmac, BUSY, SIGNATURE_HEADER } from './doorway.js';
import plugin from './index.js';

const KEY = 'k'.repeat(40);
const base = { url: 'http://platform.test/mida/channel/inbound', key: KEY, channel: 'discord', account: '123', messageId: 'm1', text: 'olá' };

/** A fake platform: checks the request signature and answers signed over nonce.body. */
function platform({ reply = 'Olá!', status = 200, sign = true, wrongKey = false, payload } = {}) {
  const seen = {};
  const fetchImpl = async (url, init) => {
    seen.url = url;
    assert.equal(init.headers[SIGNATURE_HEADER], hmac(KEY, init.body), 'request signed over the raw body');
    const { nonce } = JSON.parse(init.body);
    const out = JSON.stringify(payload ?? { reply });
    const headers = new Headers();
    if (sign) headers.set(SIGNATURE_HEADER, hmac(wrongKey ? 'other-key' : KEY, `${nonce}.${out}`));
    return new Response(out, { status, headers });
  };
  return { fetchImpl, seen };
}

test('buildBody carries the contract fields', () => {
  const b = JSON.parse(buildBody({ channel: 'discord', account: 7, messageId: 'x', text: 't' }));
  assert.deepEqual(Object.keys(b).sort(), ['account', 'channel', 'direct', 'message_id', 'nonce', 'sent_at', 'text']);
  assert.equal(b.direct, true);
  assert.equal(b.account, '7');
  assert.match(b.nonce, /^[A-Za-z0-9_-]{16,128}$/);
});

test('a signed answer is returned', async () => {
  const { fetchImpl, seen } = platform();
  assert.equal(await ask({ ...base, fetchImpl }), 'Olá!');
  assert.equal(seen.url, base.url);
});

test('each request has a fresh nonce', async () => {
  const nonces = [];
  const fetchImpl = async (u, init) => { nonces.push(JSON.parse(init.body).nonce); return platform().fetchImpl(u, init); };
  await ask({ ...base, fetchImpl });
  await ask({ ...base, fetchImpl });
  assert.notEqual(nonces[0], nonces[1]);
});

for (const [name, opts] of [
  ['unsigned answer', { sign: false }],
  ['answer signed with another key', { wrongKey: true }],
  ['HTTP 503', { status: 503 }],
  ['HTTP 401', { status: 401 }],
  ['answer without reply', { payload: { error: 'x' } }],
]) {
  test(`fallback on ${name}`, async () => {
    assert.equal(await ask({ ...base, fetchImpl: platform(opts).fetchImpl }), BUSY);
  });
}

test('an answer signed for another nonce (replayed) is refused', async () => {
  const fetchImpl = async () => {
    const out = JSON.stringify({ reply: 'velho' });
    return new Response(out, { headers: { [SIGNATURE_HEADER]: hmac(KEY, `someothernonce12345.${out}`) } });
  };
  assert.equal(await ask({ ...base, fetchImpl }), BUSY);
});

test('fallback on network error and on timeout', async () => {
  assert.equal(await ask({ ...base, fetchImpl: async () => { throw new Error('down'); } }), BUSY);
  const hang = (u, init) => new Promise((_, rej) => init.signal.addEventListener('abort', () => rej(init.signal.reason)));
  assert.equal(await ask({ ...base, fetchImpl: hang, timeoutMs: 20 }), BUSY);
});

test('missing url or key never calls the network', async () => {
  let called = false;
  const fetchImpl = async () => { called = true; };
  assert.equal(await ask({ ...base, key: '', fetchImpl }), BUSY);
  assert.equal(await ask({ ...base, url: undefined, fetchImpl }), BUSY);
  assert.equal(called, false);
});

test('the plugin claims the message with before_dispatch and never falls through', async () => {
  const hooks = {};
  plugin.register({ on: (name, fn) => { hooks[name] = fn; } });
  assert.deepEqual(Object.keys(hooks), ['before_dispatch']);
  process.env.MIDA_DOORWAY_URL = 'http://127.0.0.1:1/x'; // nothing listens: connection refused
  process.env.MIDA_DOORWAY_KEY = KEY;
  const r = await hooks.before_dispatch({ content: 'olá', channel: 'discord', messageId: 'm', isGroup: false }, { senderId: '1' });
  assert.deepEqual(r, { handled: true, text: BUSY });
  // Fail closed: a group message AND a message of unknown kind get silence, never a Mida answer.
  assert.deepEqual(await hooks.before_dispatch({ content: 'x', channel: 'discord', isGroup: true }, { senderId: '1' }), { handled: true });
  assert.deepEqual(await hooks.before_dispatch({ content: 'x', channel: 'discord' }, { senderId: '1' }), { handled: true });
  assert.deepEqual(await hooks.before_dispatch({ content: 'x', isGroup: false }, {}), { handled: true, text: BUSY });
});
