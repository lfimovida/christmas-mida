<?php

return [
    // Timezone used to decide "today" for the scheduled reminder command.
    'timezone' => env('REMINDERS_TIMEZONE', 'Europe/Lisbon'),

    // Client birthday reminders.
    'birthday' => [
        // Heads-up lead time (days before the birthday) in addition to the day-of
        // reminder. Set to 0 to disable the lead reminder.
        'lead_days' => (int) env('REMINDERS_BIRTHDAY_LEAD_DAYS', 7),

        // How far ahead the "Aniversários" page lists upcoming birthdays.
        'upcoming_window_days' => (int) env('REMINDERS_BIRTHDAY_WINDOW_DAYS', 15),
    ],
];
