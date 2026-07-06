<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Schedule::command('rgpd:check-expired')
    ->dailyAt('07:00')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// Client birthday reminders. Runs daily; the command itself applies the
// weekend/holiday "previous business day" shift and the lead + day-of offsets,
// and is idempotent via the reminder_logs ledger.
// [GOD MODE] Envio automático de lembretes de aniversário desativado enquanto a
// feature "Aniversários" está em god mode. Descomentar para reativar o envio diário.
// Schedule::command('reminders:send-birthdays')
//     ->dailyAt('07:15')
//     ->timezone('Europe/Lisbon')
//     ->onOneServer()
//     ->withoutOverlapping();
