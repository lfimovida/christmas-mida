<?php

namespace App\Services\ProcessEmail;

use App\Models\ProcessEmail;
use App\Models\ProcessEmailSuggestion;
use App\Models\Proposal;
use App\Models\User;
use App\Models\UserMailbox;
use App\Services\BankEmailCorrelation;
use App\Support\ProcessEmailAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * LF-100456 — emails perdidos. Um email recebido na caixa de uma gestora que
 * o ProcessEmailMatcher não casou (sem [LF-…] no assunto, sem resposta a um
 * email nosso) fica no índice da caixa, sem processo. Esta triagem:
 *
 *  1. 1.ª fase LOCAL (EmailTriageScorer), em todos: probabilidade + candidatos
 *     entre os processos DELA;
 *  2. acima de process_email.triage.min_likelihood, o modelo da Mida
 *     (EmailTriageSuggester) escolhe um candidato ou nenhum — exceto quando um
 *     sinal inequívoco (o remetente é o titular de um único processo) já
 *     responde, e aí não se gasta uma chamada;
 *  3. o resultado fica numa linha de process_email_suggestions (uma por email:
 *     nunca se reprocessa) e, se houver sugestão, aparece à dona na timeline
 *     do processo e na página Email para ela CONFIRMAR (o email é ligado como
 *     no «Ligar a um processo») ou REJEITAR. Nunca liga sozinho.
 *
 * Só usa o que já está guardado (o índice): não lê o servidor de email.
 * Desligado por omissão (PROCESS_EMAIL_TRIAGE). O consumo fica por linha
 * (prompt_tokens/completion_tokens) e por corrida no log (só contagens).
 */
class EmailTriage
{
    /** Abaixo disto o modelo não chega a sugerir. */
    public const MIN_CONFIDENCE = 50;

    public function __construct(
        private readonly EmailTriageScorer $scorer,
        private readonly EmailTriageSuggester $suggester,
    ) {
    }

    public static function enabled(): bool
    {
        return (bool) config('process_email.triage.enabled')
            && ProcessEmailAccess::enabled()
            && ! empty(config('services.mida.azure.endpoint'))
            && ! empty(config('services.mida.azure.api_key'));
    }

    /**
     * Uma corrida: os emails do índice ainda sem triagem, mais recentes primeiro.
     *
     * @return array{emails: int, none: int, suggested: int, failed: int, llm_calls: int, prompt_tokens: int, completion_tokens: int, stopped: bool}
     */
    public function run(?int $limit = null): array
    {
        $stats = ['emails' => 0, 'none' => 0, 'suggested' => 0, 'failed' => 0, 'llm_calls' => 0, 'prompt_tokens' => 0, 'completion_tokens' => 0, 'stopped' => false];
        if (! self::enabled()) {
            return $stats;
        }

        $limit = max(1, $limit ?? (int) config('process_email.triage.max_per_run', 40));
        $since = now()->subDays(max(1, (int) config('process_email.triage.lookback_days', 14)));

        $emails = ProcessEmail::query()
            ->indexOnly()
            ->where('direction', ProcessEmail::DIRECTION_IN)
            ->where('sent_at', '>=', $since)
            ->whereIn('user_id', UserMailbox::query()->select('user_id'))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                ->from('process_email_suggestions')
                ->whereColumn('process_email_suggestions.process_email_id', 'process_emails.id'))
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $owners = [];
        foreach ($emails as $email) {
            $owner = $owners[$email->user_id] ??= User::find($email->user_id);
            // Quem não pode usar a caixa (ou o lado do processo) não recebe sugestões;
            // não se guarda nada: se voltar a poder, o email ainda é tratado.
            if (! $owner || ! ProcessEmailAccess::canUseMailbox($owner) || ! ProcessEmailAccess::processVisible($owner)) {
                continue;
            }
            try {
                $this->triage($owner, $email, $stats);
            } catch (EmailTriageFailure $e) {
                // O modelo não respondeu: para aqui, sem guardar (volta na próxima).
                $stats['stopped'] = true;
                Log::warning('Triagem de emails perdidos: o modelo não respondeu', ['category' => $e->category] + ($e->status !== null ? ['status' => $e->status] : []));
                break;
            }
        }

        if ($stats['emails'] > 0 || $stats['stopped']) {
            // Só contagens: nunca assunto, remetente ou processo.
            Log::info('Triagem de emails perdidos', $stats);
        }

        return $stats;
    }

    /** @param array<string, int|bool> $stats */
    private function triage(User $owner, ProcessEmail $email, array &$stats): void
    {
        $stats['emails']++;

        // Um [LF-…] no assunto que não casou (processo de outra pessoa, número
        // que não existe): a triagem não adivinha outro.
        if (BankEmailCorrelation::processReferenceFromSubject(MimeParser::decodeHeader((string) $email->subject)) !== null) {
            $this->store($email, ['status' => ProcessEmailSuggestion::STATUS_NONE]);
            $stats['none']++;

            return;
        }

        $scored = $this->scorer->score($owner, $email);
        $base = ['likelihood' => $scored['likelihood']];
        if ($scored['candidates'] === [] || $scored['likelihood'] < (int) config('process_email.triage.min_likelihood', 50)) {
            $this->store($email, $base + ['status' => ProcessEmailSuggestion::STATUS_NONE]);
            $stats['none']++;

            return;
        }

        $top = $scored['candidates'][0];
        $second = $scored['candidates'][1] ?? null;
        if (in_array('sender_is_holder', $top['signals'], true) && ($second === null || ! in_array('sender_is_holder', $second['signals'], true)) && ($second === null || $second['score'] < $top['score'])) {
            // O remetente é o titular de UM processo: não é preciso o modelo.
            $this->suggest($owner, $email, (int) $top['proposal_id'], $base + [
                'source' => ProcessEmailSuggestion::SOURCE_RULES,
                'confidence' => $top['score'],
                'reason' => 'sender_is_holder',
            ], $stats);

            return;
        }

        // A regra do OCR (André 28/10): IA só depois de o consentimento RGPD
        // estar assinado. Um candidato sem consentimento assinado não vai ao
        // modelo; se foi um NOME que o fez candidato (o remetente ou o assunto
        // nomeiam um titular dele), nem o remetente vai, e o email fica só com
        // as regras de cima.
        $consented = [];
        foreach ($scored['candidates'] as $candidate) {
            if (self::consentAllowsAi((int) $candidate['proposal_id'])) {
                $consented[] = $candidate;
            } elseif (array_intersect($candidate['signals'], ['sender_is_holder', 'holder_named']) !== []) {
                $this->store($email, $base + ['status' => ProcessEmailSuggestion::STATUS_NONE, 'source' => ProcessEmailSuggestion::SOURCE_RULES]);
                $stats['none']++;

                return;
            }
        }
        if ($consented === []) {
            $this->store($email, $base + ['status' => ProcessEmailSuggestion::STATUS_NONE, 'source' => ProcessEmailSuggestion::SOURCE_RULES]);
            $stats['none']++;

            return;
        }

        $stats['llm_calls']++;
        try {
            $answer = $this->suggester->choose([
                'subject' => mb_substr((string) $email->subject, 0, 300),
                'from_name' => $email->from_name !== null ? mb_substr($email->from_name, 0, 120) : null,
                'from_domain' => ProcessEmailMatcher::domainOf($email->from_email),
                'has_attachments' => (bool) $email->has_attachments,
            ], $this->describe($consented));
        } catch (EmailTriageFailure $e) {
            if ($e->category === 'provider_error') {
                $stats['llm_calls']--;
                throw $e;
            }
            $stats['prompt_tokens'] += (int) ($e->usage['prompt_tokens'] ?? 0);
            $stats['completion_tokens'] += (int) ($e->usage['completion_tokens'] ?? 0);
            $this->store($email, $base + [
                'status' => ProcessEmailSuggestion::STATUS_FAILED,
                'source' => ProcessEmailSuggestion::SOURCE_LLM,
                'prompt_version' => EmailTriageSuggester::VERSION,
                'model' => $e->usage['model'] ?? null,
                'prompt_tokens' => (int) ($e->usage['prompt_tokens'] ?? 0),
                'completion_tokens' => (int) ($e->usage['completion_tokens'] ?? 0),
            ]);
            $stats['failed']++;
            Log::warning('Triagem de emails perdidos: resposta do modelo inválida', ['email_id' => $email->id, 'category' => $e->category]);

            return;
        }

        $stats['prompt_tokens'] += $answer['prompt_tokens'];
        $stats['completion_tokens'] += $answer['completion_tokens'];
        $llm = $base + [
            'source' => ProcessEmailSuggestion::SOURCE_LLM,
            'confidence' => $answer['confidence'],
            'prompt_version' => EmailTriageSuggester::VERSION,
            'model' => $answer['model'],
            'prompt_tokens' => $answer['prompt_tokens'],
            'completion_tokens' => $answer['completion_tokens'],
        ];

        if ($answer['proposal_id'] === null || $answer['confidence'] < self::MIN_CONFIDENCE) {
            $this->store($email, $llm + ['status' => ProcessEmailSuggestion::STATUS_NONE]);
            $stats['none']++;

            return;
        }

        $this->suggest($owner, $email, $answer['proposal_id'], $llm + ['reason' => $answer['reason']], $stats);
    }

    /**
     * O processo pode ir ao modelo: o consentimento RGPD está aceite por todos
     * os titulares (Proposal::rgpdFullyAccepted, o mesmo critério do envio de
     * documentos). Processos antigos sem consentimento ficam só com as regras.
     */
    private static function consentAllowsAi(int $proposalId): bool
    {
        return (bool) Proposal::find($proposalId)?->rgpdFullyAccepted();
    }

    /** Guarda a sugestão, relendo tudo depois da chamada lenta. */
    private function suggest(User $owner, ProcessEmail $email, int $proposalId, array $row, array &$stats): void
    {
        $fresh = ProcessEmail::whereKey($email->id)->indexOnly()->first();
        $proposal = EmailTriageScorer::candidateScope(User::find($owner->id) ?? $owner)->whereKey($proposalId)->first();
        $consentLapsed = $proposal && ($row['source'] ?? null) === ProcessEmailSuggestion::SOURCE_LLM && ! self::consentAllowsAi((int) $proposal->id);
        if (! $fresh || ! $proposal || $consentLapsed) {
            // Ligado entretanto, apagado, ou o processo deixou de ser dela / foi retirado.
            $this->store($email, ['status' => ProcessEmailSuggestion::STATUS_NONE] + array_diff_key($row, ['reason' => 1]));
            $stats['none']++;

            return;
        }

        $this->store($email, $row + ['status' => ProcessEmailSuggestion::STATUS_PENDING, 'proposal_id' => $proposal->id]);
        $stats['suggested']++;
    }

    private function store(ProcessEmail $email, array $row): void
    {
        // insertOrIgnore: a linha é única por email; uma corrida concorrente não duplica.
        DB::table('process_email_suggestions')->insertOrIgnore($row + [
            'process_email_id' => $email->id,
            'user_id' => $email->user_id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * O que o modelo vê de cada candidato: titulares, bancos contactados,
     * etapa, sinais. Nem id, nem número, nem NIF, nem contactos.
     *
     * @param  array<int, array{proposal_id: int, score: int, signals: string[]}>  $candidates
     */
    private function describe(array $candidates): array
    {
        $ids = array_column($candidates, 'proposal_id');
        $holders = DB::table('account_holders')
            ->join('funding_proposals', 'funding_proposals.id', '=', 'account_holders.funding_proposal_id')
            ->whereIn('funding_proposals.proposal_id', $ids)
            ->orderByDesc('account_holders.first_holder')
            ->orderBy('account_holders.id')
            ->get(['funding_proposals.proposal_id', 'account_holders.name'])
            ->groupBy('proposal_id');
        $banks = DB::table('proposal_email_logs')
            ->whereIn('proposal_id', $ids)
            ->where('email_type_key', 'documents_sent_to_bank')
            ->whereNotNull('recipient_name')
            ->distinct()
            ->get(['proposal_id', 'recipient_name'])
            ->groupBy('proposal_id');
        $stages = Proposal::whereIn('id', $ids)->pluck('stage', 'id');

        return array_map(fn (array $c) => [
            'proposal_id' => $c['proposal_id'],
            'holders' => collect($holders->get($c['proposal_id'], []))->pluck('name')->filter()->take(4)->values()->all(),
            'banks' => collect($banks->get($c['proposal_id'], []))->pluck('recipient_name')->filter()->unique()->take(6)->values()->all(),
            'stage' => $stages[$c['proposal_id']] ?? null,
            'signals' => $c['signals'],
        ], $candidates);
    }

    // ------------------------------------------------------------------
    // O que a dona vê
    // ------------------------------------------------------------------

    /**
     * As sugestões à espera dela, por email (só os emails da caixa DELA ainda
     * sem processo, e só para processos que ela gere e que não foram
     * retirados). Vazio com a triagem desligada.
     *
     * @param  int[]|null  $emailIds  null = todos
     * @return Collection<int, ProcessEmailSuggestion> process_email_id => sugestão
     */
    public static function pendingFor(User $user, ?array $emailIds = null, ?int $proposalId = null): Collection
    {
        if (! self::enabled() || ($emailIds !== null && $emailIds === [])) {
            return collect();
        }

        $query = ProcessEmailSuggestion::query()
            ->where('user_id', $user->id)
            ->where('status', ProcessEmailSuggestion::STATUS_PENDING)
            ->whereIn('process_email_id', ProcessEmail::query()->where('user_id', $user->id)->indexOnly()->select('id'))
            ->whereIn('proposal_id', EmailTriageScorer::candidateScope($user)->select('proposals.id'));
        if ($emailIds !== null) {
            $query->whereIn('process_email_id', $emailIds);
        }
        if ($proposalId !== null) {
            $query->where('proposal_id', $proposalId);
        }

        return $query->orderByDesc('id')->limit(100)->get()->keyBy('process_email_id');
    }

    /**
     * A secção «Emails que podem ser deste processo» da timeline (#512): as
     * sugestões DELA para este processo, no formato de um item da timeline.
     * Só cabeçalhos (o índice não tem texto); abrir o email é na página Email.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function timelineCandidates(User $user, Proposal $proposal): array
    {
        $suggestions = self::pendingFor($user, null, (int) $proposal->id);
        if ($suggestions->isEmpty()) {
            return [];
        }
        $emails = ProcessEmail::whereIn('id', $suggestions->keys())->orderByDesc('sent_at')->get();

        return $emails->map(function (ProcessEmail $e) use ($suggestions) {
            $s = $suggestions->get($e->id);
            $at = $e->sent_at ?? $e->created_at;
            $from = $e->from_name ? $e->from_name . ' <' . $e->from_email . '>' : (string) $e->from_email;

            return [
                'key'          => 'candidate:' . $e->id,
                'id'           => $e->id,
                'source'       => 'email',
                'direction'    => 'in',
                'at'           => $at->toIso8601String(),
                'at_formatted' => $at->format('d-m-Y H:i'),
                'day'          => $at->toDateString(),
                'author'       => ['name' => $from ?: 'Remetente desconhecido', 'role' => 'Externo', 'kind' => 'client'],
                'title'        => $e->subject ?: '(sem assunto)',
                'channel'      => ['kind' => 'mailbox', 'label' => 'Na tua caixa de email · ainda não está no processo'],
                'preview'      => 'Sugestão da triagem: ' . ProcessEmailSuggestion::reasonLabel($s->reason)
                    . ($s->confidence !== null ? ' (' . $s->confidence . '%)' : '') . '.',
                'body'         => '',
                'recipients'   => [],
                'attachments'  => [],
                'status'       => null,
                'meta'         => [
                    'candidate'  => true,
                    'can_reply'  => false,
                    'purged'     => false,
                    'truncated'  => false,
                    'badges'     => ['Sugestão'],
                    'confidence' => $s->confidence,
                    'reason'     => ProcessEmailSuggestion::reasonLabel($s->reason),
                    'open_url'   => route('process-email.inbox', ['email' => $e->id]),
                    'confirm_url' => route('process-email.suggestion.confirm', ['emailId' => $e->id]),
                    'reject_url' => route('process-email.suggestion.reject', ['emailId' => $e->id]),
                ],
            ];
        })->values()->all();
    }
}
