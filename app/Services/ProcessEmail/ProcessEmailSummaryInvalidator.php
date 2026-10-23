<?php

namespace App\Services\ProcessEmail;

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
 *  - Resumos do #561 (LF-100455, ainda não fundido): QUEM FUNDIR o #561 depois
 *    deste PR acrescenta aqui o apagar das linhas dele que usaram este email
 *    (email_ai_summary_sources por process_email_id, e os resumos que
 *    ficarem sem fontes). Até lá é só o do #450.
 *
 * Chamado DENTRO da transação do unlink, com o processo bloqueado.
 */
final class ProcessEmailSummaryInvalidator
{
    public static function forgetEmail(int $proposalId, ProcessEmail $email): void
    {
        if ($email->sent_at !== null) {
            ProcessEmailSummary::where('proposal_id', $proposalId)
                ->whereDate('day', $email->sent_at->toDateString())
                ->delete();
        }

        self::forgetLf100455Summaries($proposalId, (int) $email->id);
    }

    /** Ponto de encaixe do #561 (LF-100455). Sem efeito até as tabelas dele existirem. */
    private static function forgetLf100455Summaries(int $proposalId, int $emailId): void
    {
    }
}
