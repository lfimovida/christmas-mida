// Component-level unit test for LF-100109: the "agendado para X às Y" bank card.
// Visibility is driven by the SERVER's status ('pending'), never by the wall
// clock — a due send stays visible ("a ser enviado…") until the server drops it
// from pending. This asserts the pure logic that drives that.
// Run: `node tests/js/bankSchedule.test.mjs`.
import assert from 'node:assert';
import { parseScheduledAt, nextPendingSend, isSendDue } from '../../resources/js/lib/bankSchedule.js';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

test('parseScheduledAt reads the timestamp as Europe/Lisbon, not browser-local', () => {
    // August → WEST (UTC+1): 14:30 Lisbon = 13:30 UTC.
    assert.strictEqual(parseScheduledAt('2026-08-23 14:30:00'), Date.UTC(2026, 7, 23, 13, 30, 0));
    // January → WET (UTC+0): 14:30 Lisbon = 14:30 UTC.
    assert.strictEqual(parseScheduledAt('2026-01-15 14:30:00'), Date.UTC(2026, 0, 15, 14, 30, 0));
    assert.ok(Number.isNaN(parseScheduledAt('not-a-date')));
    assert.ok(Number.isNaN(parseScheduledAt('')));
    assert.ok(Number.isNaN(parseScheduledAt(null)));
});

test('a pending send is shown before its moment', () => {
    const sends = [{ id: 1, status: 'pending', scheduled_at: '2026-08-23 14:30:00' }];
    const next = nextPendingSend(sends);
    assert.ok(next);
    assert.strictEqual(next.id, 1);
    assert.strictEqual(isSendDue(next, parseScheduledAt('2026-08-23 14:29:00')), false);
});

test('a pending send STAYS visible after its moment (only copy flips to due)', () => {
    const sends = [{ id: 1, status: 'pending', scheduled_at: '2026-08-23 14:30:00' }];
    const next = nextPendingSend(sends);          // still returned — not hidden by the clock
    assert.ok(next);
    assert.strictEqual(next.id, 1);
    assert.strictEqual(isSendDue(next, parseScheduledAt('2026-08-23 14:30:01')), true);
});

test('the server dropping a send from pending is what clears the card', () => {
    // Same send, now reported as sent by the server → no longer shown.
    const sends = [{ id: 1, status: 'sent', scheduled_at: '2026-08-23 14:30:00' }];
    assert.strictEqual(nextPendingSend(sends), null);
});

test('the soonest of several pending sends wins', () => {
    const sends = [
        { id: 1, status: 'pending', scheduled_at: '2026-08-25 10:00:00' },
        { id: 2, status: 'pending', scheduled_at: '2026-08-24 09:00:00' },
    ];
    assert.strictEqual(nextPendingSend(sends).id, 2);
});

test('empty / malformed inputs are safe', () => {
    assert.strictEqual(nextPendingSend(null), null);
    assert.strictEqual(nextPendingSend([{ status: 'pending', scheduled_at: 'x' }]), null);
    assert.strictEqual(isSendDue(null, Date.now()), false);
    assert.strictEqual(isSendDue({ scheduled_at: 'x' }, Date.now()), false);
});

console.log(`\n${passed} passing`);
