// LF-1098 (Francisco, 28/08): how often the automatic reminder to the banks
// repeats, as an interval in WORKING days. Same list and labels as
// App\Console\Commands\SendDailyBankReminders::REMINDER_INTERVALS — the server
// validates against that one; tests/js/bankReminderIntervals.test.mjs keeps
// the two equal.
export const REMINDER_INTERVALS = [
    { value: 1, label: 'Todos os dias úteis' },
    { value: 2, label: 'De 2 em 2 dias úteis' },
    { value: 3, label: '2× por semana' },
    { value: 5, label: 'Semanal' },
];

// Anything off the list reads as the default, like intervalFor() on the server.
export const reminderIntervalLabel = (value) =>
    (REMINDER_INTERVALS.find((o) => o.value === Number(value)) || REMINDER_INTERVALS[0]).label;

// When the FIRST reminder leaves, for the box with the cadence still off.
// Arming stamps today as the last evaluated day, and the next send is that day
// plus N working days (SendDailyBankReminders::earliestByInterval): the next
// working day by default, five working days later with «Semanal» (#833).
export const firstReminderPhrase = (value) => {
    const n = (REMINDER_INTERVALS.find((o) => o.value === Number(value)) || REMINDER_INTERVALS[0]).value;

    return n === 1 ? 'no dia útil seguinte' : `${n} dias úteis depois`;
};
