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
                [$sent, $failed, $noDocs, $blocked] = $controller->dispatchBankDocuments(
                    $proposal,
                    $send->note,
                    $send->recipients ?? [],
                    $send->document_ids ?? [],
                    $send->attachments ?? [],
                    $send->subject
                );

                // dispatchBankDocuments consumes the parked files on every
                // path, so the column must stop pointing at them either way.
                if ($blocked) {
                    $send->update([
                        'status' => 'failed',
                        'attachments' => null,
                        'error' => 'Emails aos bancos desativados em Definições de Email.',
                    ]);
                    continue;
                }

                if ($noDocs) {
                    $send->update(['status' => 'failed', 'attachments' => null, 'error' => 'Sem documentos para enviar.']);
                    continue;
                }

                $send->update([
                    'status' => empty($failed) ? 'sent' : 'failed',
                    'sent_at' => now(),
                    'attachments' => null,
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
