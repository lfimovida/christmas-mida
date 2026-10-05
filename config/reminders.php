<?php

use App\Support\EnvDefault;

return [
    // Timezone used to decide "today" for the scheduled reminder command.
    'timezone' => env('REMINDERS_TIMEZONE', 'Europe/Lisbon'),

    // Client birthday reminders.
    'birthday' => [
        // Heads-up lead time (days before the birthday) in addition to the day-of
        // reminder. Set to 0 to disable the lead reminder.
        'lead_days' => (int) env('REMINDERS_BIRTHDAY_LEAD_DAYS', 7),

        // How far ahead the "Aniversários" page lists upcoming birthdays.
        // EnvDefault e não env(): no Coolify uma variável «limpa» chega como "" e
        // (int) "" = 0 — a página mostrava só os aniversários de hoje.
        'upcoming_window_days' => (int) EnvDefault::get('REMINDERS_BIRTHDAY_WINDOW_DAYS', 15),
    ],

    // Janela documental do crédito (LF-100081).
    'docs' => [
        // Data (Y-m-d) a partir da qual o cancelamento automático aos 30 dias
        // passa a valer. Só são cancelados os processos cujo dia 30 caia nesta
        // data ou depois: os que já tinham passado o prazo quando a regra
        // entrou em vigor nunca chegaram a receber a escada de lembretes, e
        // cancelá-los seria exatamente a surpresa que o email promete não
        // haver. Põe aqui a data do deploy. Vazio = sem corte, ficando só a
        // tolerância de docs:check-expired (LEGACY_GRACE_DAYS).
        'cancel_not_before' => env('DOCS_CANCEL_NOT_BEFORE'),
    ],
];
