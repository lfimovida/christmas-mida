// Component-level unit test for LF-100109: the "agendado para X às Y" bank card
// must clear on its own once the send fires, without an F5. The card derives its
// visibility from nextPendingScheduledSend(sends, now) — so this asserts the pure
// logic that drives it. Run: `node tests/js/bankSchedule.test.mjs`.
import assert from 'node:assert';
import { parseScheduledAt, nextPendingScheduledSend } from '../../resources/js/lib/bankSchedule.js';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

const at = (s) => parseScheduledAt(s);
const base = '2026-08-23 14:30:00';
const t = at(base);

test('parseScheduledAt parses a server timestamp to local epoch ms', () => {
    assert.ok(Number.isFinite(t));
    assert.ok(Number.isNaN(at('not-a-date')));
    assert.ok(Number.isNaN(at('')));
    assert.ok(Number.isNaN(at(null)));
});

test('a still-future pending send is shown', () => {
    const sends = [{ id: 1, status: 'pending', scheduled_at: base }];
    const next = nextPendingScheduledSend(sends, t - 60_000); // 1 min before
    assert.ok(next);
    assert.strictEqual(next.id, 1);
});

test('once the moment passes the card clears itself (send drops out)', () => {
    const sends = [{ id: 1, status: 'pending', scheduled_at: base }];
    const next = nextPendingScheduledSend(sends, t + 1); // 1 ms after
    assert.strictEqual(next, null);
});

test('a non-pending (already fired) send is never shown', () => {
    const sends = [{ id: 1, status: 'sent', scheduled_at: base }];
    assert.strictEqual(nextPendingScheduledSend(sends, t - 60_000), null);
});

test('the soonest of several future pending sends wins', () => {
    const sends = [
        { id: 1, status: 'pending', scheduled_at: '2026-08-25 10:00:00' },
        { id: 2, status: 'pending', scheduled_at: '2026-08-24 09:00:00' },
    ];
    const next = nextPendingScheduledSend(sends, at('2026-08-23 00:00:00'));
    assert.strictEqual(next.id, 2);
});

test('empty / malformed inputs are safe', () => {
    assert.strictEqual(nextPendingScheduledSend(null, Date.now()), null);
    assert.strictEqual(nextPendingScheduledSend([{ status: 'pending', scheduled_at: 'x' }], Date.now()), null);
});

console.log(`\n${passed} passing`);
