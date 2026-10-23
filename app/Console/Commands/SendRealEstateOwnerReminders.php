<?php

namespace App\Console\Commands;

use App\Models\RealEstateProcess;
use App\Models\RealEstateReminderLog;
use App\Services\RealEstateOwnerReminderService;
use App\Support\MailCircuitBreaker;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Lembrete DIÁRIO ao proprietário de cada processo de imobiliário cuja
 * pendência está do seu lado (decisão Margarida 09/09: «sempre diários; o
 * detalhe mostra a data do próximo»).
 *
 * Corre a cada minuto (como banks:send-daily-reminders) para respeitar a hora
 * escolhida em cada processo («Alterar horário»); só dispara quando a hora de
 * Lisboa já passou a hora do processo e ainda não saiu nenhum hoje. A
 * idempotência está em dois sítios que concordam: last_reminder_sent_on no
 * processo e a dedupe_key única no registo.
 */
class SendRealEstateOwnerReminders extends Command
{
    protected $signature = 'reminders:real-estate-owner {--process= : Limitar a um processo} {--force : Ignorar a hora configurada (não ignora o envio de hoje)}';

    protected $description = 'Envia o lembrete diário ao proprietário dos processos de imobiliário com pendência do seu lado.';

    public function handle(): int
    {
        $now = Carbon::now(RealEstateProcess::OFFICE_TIMEZONE);
        $today = $now->toDateString();
        $processId = $this->option('process') ? (int) $this->option('process') : null;

        $processes = RealEstateProcess::query()
            ->active()
            ->where('reminders_enabled', true)
            ->whereNotNull('owner_email')
            ->where(fn ($q) => $q->whereNull('last_reminder_sent_on')->orWhere('last_reminder_sent_on', '<', $today))
            ->when($processId, fn ($q) => $q->where('id', $processId))
            ->with(['house', 'assignee', 'creator'])
            ->get();

        $sent = 0;
        $postponed = [];
        foreach ($processes as $process) {
            try {
                if (! $process->ownerRemindersDue()) {
                    continue;
                }

                // A request email went out today: that is today's nudge.
                if ($process->ownerRequestSentOn($now)) {
                    continue;
                }

                if (! $this->option('force')) {
                    [$h, $m] = array_map('intval', explode(':', $process->reminder_time ?: RealEstateProcess::DEFAULT_REMINDER_TIME) + [0, 0]);
                    if ($now->lt($now->copy()->setTime($h, $m, 0))) {
                        continue;
                    }
                }

                $dedupeKey = RealEstateReminderLog::dedupeKeyFor($process, $today);
                if (RealEstateReminderLog::where('dedupe_key', $dedupeKey)->exists()) {
                    continue;
                }

                // LF-100506: servidor de email em baixo (disjuntor armado,
                // também por um envio desta corrida) — não se tenta: fica para
                // a próxima corrida, que volta a apanhar o processo porque
                // nada foi registado. Uma linha no fim, não uma por processo.
                if (MailCircuitBreaker::shouldPostpone()) {
                    $postponed[] = $process->id;
                    continue;
                }

                $log = RealEstateOwnerReminderService::send($process, RealEstateReminderLog::KIND_AUTO, null, $dedupeKey);
                if ($log) {
                    $sent++;
                    $this->line("Lembrete → processo {$process->number} ({$process->owner_email})");
                }
            } catch (\Throwable $e) {
                Log::error('Falha no lembrete diário ao proprietário (imobiliário)', [
                    'process_id' => $process->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($postponed !== []) {
            Log::warning('Lembretes ao proprietário adiados para a próxima corrida: ' . MailCircuitBreaker::reason() . '.', [
                'process_ids' => $postponed,
            ]);
            $this->warn(count($postponed) . ' lembrete(s) adiado(s): ' . MailCircuitBreaker::reason() . '.');
        }

        $this->info("Enviados {$sent} lembrete(s) ao proprietário.");

        return self::SUCCESS;
    }
}
