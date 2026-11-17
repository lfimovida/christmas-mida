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

        $postponed = [];
        foreach ($due as $send) {
            // LF-100506: servidor de email em baixo (disjuntor armado, também
            // por um envio desta corrida) — o agendamento fica «pending» e sai
            // na próxima corrida, em vez de ficar «failed» sem ter sido tentado.
            if (\App\Support\MailCircuitBreaker::shouldPostpone()) {
                $postponed[] = $send->id;
                continue;
            }

            $proposal = Proposal::find($send->proposal_id);
            if (!$proposal) {
                // The parked files belong to this send and nothing will ever
                // deliver them now. Leaving them on disk with the row marked
                // failed is client paperwork nobody can reach and nobody will
                // clean up — not even the RGPD purge, which walks by proposal.
                self::releaseAttachments($send);
                $send->update([
                    'status'      => 'failed',
                    'attachments' => null,
                    'error'       => 'Processo não encontrado.',
                ]);
                continue;
            }

            // LF-100464: o que valia quando foi agendado já pode não valer à
            // hora de sair (processo cancelado/escriturado entretanto, consentimento
            // retirado). Nada sai, e os ficheiros em espera vão com o agendamento.
            // LF-100476: um processo de novo na fase documental (devolvido ao
            // cliente, documento invalidado) não deve mandar o dossier aos bancos.
            $stageRefused = in_array($proposal->stage, array_merge(
                \App\Models\Proposal::BEFORE_DOCS_REQUEST_STAGES,
                \App\Models\Proposal::DOCS_WINDOW_STAGES
            ), true);
            $refusal = $stageRefused
                ? 'O processo está em «' . $proposal->stage . '»: o dossier não segue para os bancos.'
                : $proposal->outgoingSendRefusal();
            if ($refusal) {
                if ($stageRefused) {
                    try {
                        \App\Models\ProposalStatusHistory::create([
                            'proposal_id'        => $proposal->id,
                            'proposal_status_id' => $proposal->proposal_status_id,
                            'user_id'            => null,
                            'description'        => 'Envio agendado recusado: ' . $refusal,
                        ]);
                    } catch (\Throwable $e) {
                        Log::warning('Histórico da recusa do envio agendado não gravado', [
                            'scheduled_id' => $send->id,
                            'error'        => $e->getMessage(),
                        ]);
                    }
                }
                self::releaseAttachments($send);
                $send->update([
                    // `failed` e não `cancelled`: é o estado que a caixa dos bancos
                    // mostra à GC, com o motivo; um `cancelled` desaparecia da
                    // página e ela julgava o dossier entregue.
                    'status'      => 'failed',
                    'attachments' => null,
                    'error'       => $refusal,
                ]);
                continue;
            }

            try {
                [$sent, $failed, $noDocs, $blocked, $failureReasons] = $controller->dispatchBankDocuments(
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

                // When the relay refused the GC's own address (550
                // sender-verify) the actionable reason rides on the row —
                // dispatchBankDocuments also wrote a visible failure into the
                // process's email history, so the GC sees it without going
                // near the server log (LF-1118).
                $actionable = implode(' ', array_unique(array_filter($failureReasons ?? [])));
                $send->update([
                    'status' => empty($failed) ? 'sent' : 'failed',
                    'sent_at' => now(),
                    'attachments' => null,
                    'error' => empty($failed)
                        ? null
                        : ('Falha: ' . implode(', ', $failed) . ($actionable !== '' ? ' — ' . $actionable : '')),
                ]);

                $this->info("Agendamento #{$send->id}: enviado a " . count($sent) . " banco(s).");
            } catch (\Throwable $e) {
                // dispatchBankDocuments releases the files on each of its own
                // exits, but a throw can land before any of them (zipping, or
                // the proposal save). This row is terminal either way, so the
                // files go with it rather than outliving every reference.
                self::releaseAttachments($send);
                $send->update([
                    'status'      => 'failed',
                    'attachments' => null,
                    'error'       => $e->getMessage(),
                ]);
                Log::error('Falha no envio agendado aos bancos', ['scheduled_id' => $send->id, 'error' => $e->getMessage()]);
            }
        }

        if ($postponed !== []) {
            Log::warning('Envios agendados aos bancos adiados para a próxima corrida: ' . \App\Support\MailCircuitBreaker::reason() . '.', [
                'scheduled_ids' => $postponed,
            ]);
        }

        return self::SUCCESS;
    }

    /**
     * Best effort, and deliberately never fatal: failing to delete a file must
     * not stop the row from being marked failed, or the command would retry the
     * same broken send every minute.
     */
    private static function releaseAttachments(ScheduledBankSend $send): void
    {
        try {
            ProcessManagementController::deleteBankEmailAttachments($send->attachments ?? []);
        } catch (\Throwable $e) {
            Log::warning('Anexos de um agendamento falhado não puderam ser apagados', [
                'scheduled_id' => $send->id,
                'error'        => $e->getMessage(),
            ]);
        }
    }
}
