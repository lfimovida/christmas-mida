<?php

namespace App\Console\Commands;

use App\Models\ReminderLog;
use App\Models\User;
use App\Notifications\ClientBirthdayUpcomingNotification;
use App\Services\EmailNotificationService;
use App\Services\Reminders\BirthdayReminderService;
use App\Services\Reminders\BusinessDayHelper;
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

            if ($log->exists) {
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

            try {
                $owner->notify(new ClientBirthdayUpcomingNotification([
                    'client_name'   => $item['name'],
                    'nif'           => $item['nif'],
                    'birthday'      => $item['occurrence_date'],
                    'observed_date' => BusinessDayHelper::previousBusinessDay(
                        Carbon::parse($item['occurrence_date'])
                    )->toDateString(),
                    'lead_days'     => $item['offset_days'],
                    'turning_age'   => Carbon::parse($item['occurrence_date'])->year - Carbon::parse($item['birth_date'])->year,
                    'policies_count' => count($item['policies'] ?? []),
                ]));

                $log->sent_at = now();
                $log->save();
                $sent++;
            } catch (\Throwable $e) {
                Log::error('Failed to send birthday reminder: ' . $e->getMessage(), ['item' => $label]);
                $this->error("  ✗ {$label}: {$e->getMessage()}");
            }
        }

        $this->info("Done. Sent: {$sent}" . ($skipped ? ", already-sent skipped: {$skipped}" : ''));

        return self::SUCCESS;
    }
}
