<?php

namespace App\Console\Commands;

use App\Models\WhatsAppUnmatchedMessage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Retention sweep for `whatsapp_unmatched_messages` (LF-152 Phase 2).
 *
 * WHY THIS EXISTS. The webhook holds every inbound WhatsApp it cannot attach to
 * a credit process — a wrong number, a client writing from a handset the
 * process does not know, a stranger, a photo we cannot yet ingest. That is the
 * right call at ingestion time: dropping what a client sends is worse than
 * keeping it. But the table has no reader in the product, so without this
 * command it is write-only and unbounded: a permanent, growing store of phone
 * numbers and free text belonging to people who never consented to anything,
 * fed by a public endpoint. "We keep it forever in case someone looks one day"
 * is not a retention policy.
 *
 * So the rows are time-bounded. The window is
 * `services.whatsapp.unmatched_retention_days` (90 days by default, override
 * with WHATSAPP_UNMATCHED_RETENTION_DAYS or --days), which is generous enough
 * for a human to notice a client writing from a new number and correct the
 * contact on the process, and short enough that the table cannot quietly turn
 * into an archive.
 *
 * Deletion is a hard delete, deliberately: anonymising a row here would leave
 * nothing but a wamid and a timestamp, which is not an audit trail of anything.
 * The one fact worth keeping — how many messages we failed to attach — is
 * logged as a count.
 *
 * NOTE ON THE WAMID. Deleting a row frees its Meta message id, so a
 * redelivery of that same wamid more than `days` later would be ingested again
 * instead of deduped. Meta gives up retrying within 24 hours, so this cannot
 * happen in practice at any sane window; it is why the window is floored at
 * one day rather than allowed to reach zero.
 *
 * Runs daily from routes/console.php. `--dry-run` reports without deleting.
 */
class PurgeWhatsAppUnmatchedMessages extends Command
{
    protected $signature = 'whatsapp:purge-unmatched
                            {--days= : Retention window in days (default: services.whatsapp.unmatched_retention_days)}
                            {--dry-run : Report what would be deleted without deleting it}';

    protected $description = 'Apaga mensagens WhatsApp por associar mais antigas do que a janela de retenção.';

    public function handle(): int
    {
        $days = $this->option('days') !== null
            ? max((int) $this->option('days'), 1)
            : max((int) config('services.whatsapp.unmatched_retention_days', 90), 1);

        $dryRun = (bool) $this->option('dry-run');

        $count = WhatsAppUnmatchedMessage::beyondRetention($days)->count();

        if ($count === 0) {
            $this->info("Nada a apagar — nenhuma mensagem por associar com mais de {$days} dias.");

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->info("[dry-run] {$count} mensagem(ns) por associar com mais de {$days} dias seriam apagadas.");

            return self::SUCCESS;
        }

        $deleted = WhatsAppUnmatchedMessage::beyondRetention($days)->delete();

        $this->info("{$deleted} mensagem(ns) por associar apagada(s) (retenção: {$days} dias).");
        Log::info('WhatsApp unmatched messages purged', ['deleted' => $deleted, 'retention_days' => $days]);

        return self::SUCCESS;
    }
}
