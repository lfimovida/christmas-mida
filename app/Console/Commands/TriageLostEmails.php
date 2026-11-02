<?php

namespace App\Console\Commands;

use App\Models\ProcessEmailSuggestion;
use App\Services\ProcessEmail\EmailTriage;
use Illuminate\Console\Command;

/**
 * LF-100456 — a triagem dos emails perdidos (EmailTriage): os emails da caixa
 * sem processo que parecem de um processo da dona ficam como SUGESTÃO para ela
 * confirmar ou rejeitar. Agendado a cada 15 minutos com PROCESS_EMAIL_TRIAGE
 * ligado; não faz nada com ele desligado.
 *
 * --report mostra o consumo (para medir o custo): emails tratados, chamadas
 * ao modelo, tokens e o que ela decidiu, nos últimos N dias. Só números.
 */
class TriageLostEmails extends Command
{
    protected $signature = 'process-email:triage {--limit= : Emails tratados nesta corrida} {--report : Só o consumo} {--days=30 : Dias do relatório}';

    protected $description = 'Sugere o processo dos emails da caixa sem processo (1.ª fase local, 2.ª com o modelo da Mida). Nunca liga sozinho.';

    public function handle(EmailTriage $triage): int
    {
        if ($this->option('report')) {
            $this->report(max(1, (int) $this->option('days')));

            return self::SUCCESS;
        }

        if (! EmailTriage::enabled()) {
            $this->info('Triagem desligada (PROCESS_EMAIL_TRIAGE).');

            return self::SUCCESS;
        }

        $limit = $this->option('limit') !== null ? (int) $this->option('limit') : null;
        $s = $triage->run($limit);
        $this->info("Emails: {$s['emails']}; sugestões: {$s['suggested']}; sem processo: {$s['none']}; falhas: {$s['failed']}; chamadas ao modelo: {$s['llm_calls']}; tokens: {$s['prompt_tokens']} + {$s['completion_tokens']}" . ($s['stopped'] ? ' (parou: o modelo não respondeu)' : '') . '.');

        return self::SUCCESS;
    }

    /** @return array<string, int> */
    public static function usage(int $days): array
    {
        $rows = ProcessEmailSuggestion::where('created_at', '>=', now()->subDays($days));

        return [
            'emails'            => (clone $rows)->count(),
            'llm_calls'         => (clone $rows)->where('source', ProcessEmailSuggestion::SOURCE_LLM)->count(),
            'prompt_tokens'     => (int) (clone $rows)->sum('prompt_tokens'),
            'completion_tokens' => (int) (clone $rows)->sum('completion_tokens'),
            'pending'           => (clone $rows)->where('status', ProcessEmailSuggestion::STATUS_PENDING)->count(),
            'confirmed'         => (clone $rows)->where('status', ProcessEmailSuggestion::STATUS_CONFIRMED)->count(),
            'rejected'          => (clone $rows)->where('status', ProcessEmailSuggestion::STATUS_REJECTED)->count(),
        ];
    }

    private function report(int $days): void
    {
        $u = self::usage($days);
        $this->line(sprintf(
            'Triagem de emails (%d dias): %d emails; %d chamadas ao modelo; %d + %d tokens; sugestões: %d por decidir, %d confirmadas, %d rejeitadas.',
            $days, $u['emails'], $u['llm_calls'], $u['prompt_tokens'], $u['completion_tokens'], $u['pending'], $u['confirmed'], $u['rejected'],
        ));
    }
}
