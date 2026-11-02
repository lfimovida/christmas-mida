// LF-1098: the frequency selector of the automatic bank reminder offers
// exactly the intervals the server accepts, with the same labels — the server
// validates `interval` against SendDailyBankReminders::REMINDER_INTERVALS, so
// an option that drifts from it would be refused with a 422 on save.
// Run: `node tests/js/bankReminderIntervals.test.mjs`.
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { REMINDER_INTERVALS, reminderIntervalLabel } from '../../resources/js/lib/bankReminderIntervals.js';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

test('the options match the server list, value and label', () => {
    const php = readFileSync(join(root, 'app/Console/Commands/SendDailyBankReminders.php'), 'utf8');
    const block = php.match(/REMINDER_INTERVALS = \[([\s\S]*?)\];/);
    assert.ok(block, 'REMINDER_INTERVALS not found in the command');
    const server = [...block[1].matchAll(/(\d+)\s*=>\s*'([^']+)'/g)].map((m) => ({ value: Number(m[1]), label: m[2] }));
    assert.deepStrictEqual(REMINDER_INTERVALS, server);
});

test('the default is every working day, first in the list', () => {
    assert.strictEqual(REMINDER_INTERVALS[0].value, 1);
    assert.strictEqual(reminderIntervalLabel(1), 'Todos os dias úteis');
});

test('an unknown or missing value reads as the default', () => {
    assert.strictEqual(reminderIntervalLabel(4), 'Todos os dias úteis');
    assert.strictEqual(reminderIntervalLabel(null), 'Todos os dias úteis');
    assert.strictEqual(reminderIntervalLabel('5'), 'Semanal');
});

test('the card offers the selector next to the hour and posts the interval', () => {
    const jsx = readFileSync(join(root, 'resources/js/Components/ProcessManagement/BanksCommunicationCard.jsx'), 'utf8');
    assert.match(jsx, /REMINDER_INTERVALS\.map/);
    assert.match(jsx, /'process\.banks-daily-reminder', \{ time: dailyTime, interval: dailyInterval \}/);
});

console.log(`bankReminderIntervals: ${passed} passed`);
