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

// Docs-window expiry: cancels processes whose documents were not submitted
// within 30 days of the request (day 30 gets the final reminder below; expiry
// fires from day 31 on). Runs before the reminders, like rgpd:check-expired.
Schedule::command('docs:check-expired')
    ->dailyAt('07:05')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// Credit-process client reminders (RGPD consent day 2/4/6/7; documents upload
// day 5/10/15/20/25 + daily on 26-30). Idempotent via proposal_email_logs
// dedupe keys. Runs after rgpd:check-expired so a consent expired today (day
// 8+) is already terminal before reminders are evaluated.
Schedule::command('reminders:credit-process')
    ->dailyAt('07:10')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// Client birthday reminders. Runs daily; the command itself applies the
// weekend/holiday "previous business day" shift and the lead + day-of offsets,
// and is idempotent via the reminder_logs ledger.
Schedule::command('reminders:send-birthdays')
    ->dailyAt('07:15')
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// Envios agendados de documentos aos bancos. Corre a cada minuto para respeitar
// a hora escolhida pela GC; só processa agendamentos "pending" já vencidos.
Schedule::command('banks:send-scheduled')
    ->everyMinute()
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// Lembrete diário aos bancos que ainda não responderam (LF-118). Corre a cada
// minuto para respeitar a hora diária de cada processo; o dedupe é a coluna
// banks_daily_reminder_last_sent_on (1 envio por processo por dia).
Schedule::command('banks:send-daily-reminders')
    ->everyMinute()
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping();

// Envio automático do teste de avaliação da academia (LF-258). Corre com
// frequência para apanhar as aulas cuja hora de fim já passou; marca-as como
// concluídas e atribui os testes do módulo aos formandos. Idempotente (só
// processa aulas ainda não concluídas e não re-atribui testes já atribuídos).
// NOTE (prod): on prod, schedule:run does not fire (proc_open disabled) — this
// entry must be mirrored as a direct artisan cron entry on the host, exactly
// like banks:send-*. See the PR deploy-checklist. The 10-min overlap expiry
// stops a hard-killed run from leaving a 24h lock that silently pauses sends.
Schedule::command('academy:auto-send-tests')
    ->everyFiveMinutes()
    ->timezone('Europe/Lisbon')
    ->onOneServer()
    ->withoutOverlapping(10);
