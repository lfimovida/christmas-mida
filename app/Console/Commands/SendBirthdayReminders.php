<?php

namespace App\Console\Commands;

use App\Mail\Transport\MailLoginsExhausted;
use App\Mail\Transport\MailServerUnavailable;
use App\Models\ReminderLog;
use App\Models\User;
use App\Notifications\ClientBirthdayUpcomingNotification;
use App\Services\EmailNotificationService;
use App\Services\Reminders\BirthdayReminderService;
use App\Services\Reminders\BusinessDayHelper;
use App\Support\MailCircuitBreaker;
use App\Support\VisualDesignerAccess;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SendBirthdayReminders extends Command
{
    protected $signature = 'reminders:send-birthdays
        {--date= : Override "today" (Y-m-d) — for testing}
        {--dry-run : Resolve and report due reminders without sending}';

    protected $description = 'Notify consultants of upcoming/today client birthdays (weekend & holiday aware)';

    public function handle(BirthdayReminderService $service): int
    {
        $tz = $service->tz();
        $today = $this->option('date')
            ? Carbon::parse($this->option('date'), $tz)->startOfDay()
            : Carbon::now($tz)->startOfDay();

        $dryRun = (bool) $this->option('dry-run');

        $this->info("Birthday reminders for {$today->toDateString()} ({$tz})" . ($dryRun ? ' [DRY RUN]' : ''));

        $due = $service->dueOn($today);

        // LF-100429 — a Designer 3D (externa, sem acesso aos clientes) não
        // recebe aniversários de clientes, mesmo que uma apólice ainda esteja
        // em seu nome. Antes do dry-run, para o relatório dizer o mesmo.
        $designerIds = VisualDesignerAccess::userIds();
        $due = $due->reject(fn (array $item) => in_array((int) ($item['owner_user_id'] ?? 0), $designerIds, true))->values();

        if ($due->isEmpty()) {
            $this->info('No reminders due today.');
            return self::SUCCESS;
        }

        $enabled = EmailNotificationService::isEnabled('client_birthday_upcoming');
        if (! $enabled && ! $dryRun) {
            $this->warn("Notification type 'client_birthday_upcoming' is disabled — nothing will be sent.");
        }

        $sent = 0;
        $skipped = 0;
        $postponed = 0;

        foreach ($due as $item) {
            $ownerId = $item['owner_user_id'] ?? null;
            if (! $ownerId) {
                continue;
            }

            $label = sprintf(
                '%s → %s (offset %dd, %s)',
                $item['owner_name'] ?? "user#{$ownerId}",
                $item['name'] ?? $item['nif'] ?? 'cliente',
                $item['offset_days'],
                $item['occurrence_date']
            );

            if ($dryRun) {
                $this->line("  • {$label}");
                $sent++;
                continue;
            }

            // Idempotency: one reminder per (type, recipient, client, occurrence,
            // offset). Use the resolved client key (NIF, or a proposal-based key
            // for clients without a NIF) so two NIF-less clients of the same
            // consultant on the same date aren't collapsed into one (a NULL
            // client_nif would make firstOrNew match the first one and skip the
            // rest).
            $log = ReminderLog::firstOrNew([
                'reminder_type'     => ReminderLog::TYPE_CLIENT_BIRTHDAY,
                'recipient_user_id' => $ownerId,
                'client_nif'        => $item['client_key'] ?? ($item['nif'] !== '' ? $item['nif'] : null),
                'occurrence_date'   => $item['occurrence_date'],
                'offset_days'       => $item['offset_days'],
            ]);

            // LF-1635: a row without sent_at means the bell went out but the email
            // did not (mail server down). Only the email is still owed.
            $emailOwed = $log->exists && $log->sent_at === null;

            if ($log->exists && ! $emailOwed) {
                $skipped++;
                continue;
            }

            $owner = User::find($ownerId);
            if (! $owner) {
                continue;
            }

            // Type disabled: do NOT advance the ledger, otherwise these reminders
            // would be permanently suppressed once the type is re-enabled.
            if (! $enabled) {
                $skipped++;
                continue;
            }

            $notification = new ClientBirthdayUpcomingNotification([
                'client_name'   => $item['name'],
                'nif'           => $item['nif'],
                'birthday'      => $item['occurrence_date'],
                'observed_date' => BusinessDayHelper::previousBusinessDay(
                    Carbon::parse($item['occurrence_date'])
                )->toDateString(),
                'lead_days'     => $item['offset_days'],
                'turning_age'   => Carbon::parse($item['occurrence_date'])->year - Carbon::parse($item['birth_date'])->year,
                'policies_count' => count($item['policies'] ?? []),
            ]);

            try {
                // LF-1635: mail breaker armed. The bell still goes out on time,
                // once; the email waits for a later run of today's schedule.
                if (MailCircuitBreaker::shouldPostpone()) {
                    if (! $emailOwed) {
                        $owner->notifyNow($notification, ['database']);
                        $log->save();
                    }
                    $postponed++;
                    continue;
                }

                if ($emailOwed) {
                    $owner->notifyNow($notification, array_values(array_diff($notification->via($owner), ['database'])));
                } else {
                    $owner->notify($notification);
                }

                $log->sent_at = now();
                $log->save();
                $sent++;
            } catch (MailServerUnavailable | MailLoginsExhausted) {
                // Not attempted: the breaker armed, or the login guard filled up
                // (or stayed busy), between the check above and the send. The
                // server was never asked, so the email is owed.
                $this->recordEmailOwed($log);
                $postponed++;
            } catch (\Throwable $e) {
                Log::error('Failed to send birthday reminder: ' . $e->getMessage(), ['item' => $label]);
                $this->error("  ✗ {$label}: {$e->getMessage()}");
                if (! MailCircuitBreaker::isAuthRefusal($e) && ! MailCircuitBreaker::isConnectionFailure($e)) {
                    // The server refused this message (e.g. 550), or something else
                    // broke (the template, a bad address, the ledger). Retrying
                    // hourly would repeat the bell and the ERROR up to 14 times a
                    // day: give up once, as the daily run did.
                    $log->sent_at = now();
                }
                // Otherwise the server is down or refused our login: the bell is
                // out, the email is owed and a later run retries it.
                $this->recordEmailOwed($log);
            }
        }

        if ($postponed > 0) {
            $reason = MailCircuitBreaker::reason();
            Log::warning("Lembretes de aniversário: email adiado para a próxima corrida: {$reason}.", ['postponed' => $postponed]);
            $this->warn("{$postponed} email(s) adiado(s): {$reason}.");
        }

        $this->info("Done. Sent: {$sent}" . ($skipped ? ", already-sent skipped: {$skipped}" : ''));

        return self::SUCCESS;
    }

    /**
     * BaseNotification::via() sends the bell before the email, so after a failed
     * send the bell is already out: the retry must send the email alone.
     */
    private function recordEmailOwed(ReminderLog $log): void
    {
        try {
            $log->save();
        } catch (\Throwable $e) {
            // No row means the retry repeats the bell; never stop the other reminders.
            Log::warning('Could not record the birthday reminder email as owed: ' . $e->getMessage());
        }
    }
}
