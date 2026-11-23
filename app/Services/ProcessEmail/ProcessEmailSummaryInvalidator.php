<?php

namespace App\Services\ProcessEmail;

use App\Models\EmailAiSummary;
use App\Models\ProcessEmail;
use App\Models\ProcessEmailSummary;

/**
 * LF-100454 (revisão da ronda 3) — quando o texto de um email sai de um
 * processo («Desligar do processo»), o que a IA escreveu a partir dele também
 * sai: um resumo é texto sobre o cliente derivado daquele email, e ficava no
 * processo depois de o email ter deixado de lá estar.
 *
 *  - Resumo por dia do #450 (process_email_summaries): apagado o do dia do
 *    email nesse processo. Um resumo novo pede-se de novo.
 *  - Resumos do #561: apagados integralmente se usaram este email,
 *    incluindo todas as ligações das restantes fontes do resumo misto.
 *
 * Chamado antes da transação da fonte, com o lifecycle do processo bloqueado.
 */
final class ProcessEmailSummaryInvalidator
{
    public static function forgetEmail(int $proposalId, ProcessEmail $email): void
    {
        self::forgetDaySummary($proposalId, $email);

        self::forgetLf100455Summaries($proposalId, (int) $email->id);
    }

    /**
     * Só o resumo por dia (#450). LF-100590 (R2): MailboxLinker::unlink chama-o
     * outra vez dentro da transação, depois de tirar o email do processo.
     */
    public static function forgetDaySummary(int $proposalId, ProcessEmail $email): void
    {
        if ($email->sent_at !== null) {
            ProcessEmailSummary::where('proposal_id', $proposalId)
                ->whereDate('day', $email->sent_at->toDateString())
                ->delete();
        }
    }

    /** Elimina também trabalho pendente e impede escritas tardias no mesmo id. */
    private static function forgetLf100455Summaries(int $proposalId, int $emailId): void
    {
        EmailAiSummary::purgeSource($proposalId, 'process_email', $emailId);
    }
}
