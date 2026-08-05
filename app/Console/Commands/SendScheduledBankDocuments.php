<?php

namespace App\Console\Commands;

use App\Http\Controllers\ProcessManagementController;
use App\Models\Proposal;
use App\Models\ScheduledBankSend;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Envia os agendamentos de documentos aos bancos cuja data/hora já chegou.
 * Corre com frequência (a cada minuto) via o scheduler.
 */
class SendScheduledBankDocuments extends Command
{
    protected $signature = 'banks:send-scheduled';

    protected $description = 'Envia os documentos aos bancos que foram agendados e cuja hora já chegou.';

    public function handle(ProcessManagementController $controller): int
    {
        $due = ScheduledBankSend::where('status', 'pending')
            ->where('scheduled_at', '<=', now())
            ->get();

        if ($due->isEmpty()) {
            return self::SUCCESS;
        }

        foreach ($due as $send) {
            $proposal = Proposal::find($send->proposal_id);
            if (!$proposal) {
                $send->update(['status' => 'failed', 'error' => 'Processo não encontrado.']);
                continue;
            }

            try {
                [$sent, $failed, $noDocs] = $controller->dispatchBankDocuments(
                    $proposal,
                    $send->note,
                    $send->recipients ?? [],
                    $send->document_ids ?: null
                );

                if ($noDocs) {
                    $send->update(['status' => 'failed', 'error' => 'Sem documentos para enviar.']);
                    continue;
                }

                $send->update([
                    'status' => empty($failed) ? 'sent' : 'failed',
                    'sent_at' => now(),
                    'error' => empty($failed) ? null : ('Falha: ' . implode(', ', $failed)),
                ]);

                $this->info("Agendamento #{$send->id}: enviado a " . count($sent) . " banco(s).");
            } catch (\Throwable $e) {
                $send->update(['status' => 'failed', 'error' => $e->getMessage()]);
                Log::error('Falha no envio agendado aos bancos', ['scheduled_id' => $send->id, 'error' => $e->getMessage()]);
            }
        }

        return self::SUCCESS;
    }
}
