<?php

namespace App\Services\ProcessEmail;

use App\Models\ProcessEmail;
use App\Models\Proposal;
use App\Models\User;
use App\Support\ProcessEmailAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * LF-100456 — 1.ª fase da triagem dos emails perdidos: LOCAL, sem IA, corre
 * em todos os emails da caixa sem processo. Diz quão provável é o email ser
 * de um processo de crédito DA DONA da caixa (0–100) e de quais (no máximo
 * MAX_CANDIDATES), a partir só do que o índice guarda (remetente, assunto):
 *
 *  - sender_is_holder  o endereço do remetente é o de um titular do processo;
 *  - holder_named      o nome de um titular aparece no assunto ou no nome do
 *                      remetente (pelo menos dois nomes dele, ou o nome todo);
 *  - bank_of_process   o domínio do remetente é o de um banco a que a
 *                      plataforma mandou os documentos deste processo;
 *  - um assunto com palavras de crédito soma um pouco à probabilidade.
 *
 * O card pedia o Jev (TypeSafe) nesta fase; o Jev é um fornecedor novo de
 * IA, que recebe dados pessoais — fica para decisão (ver o card). Esta classe
 * tem o mesmo contrato (probabilidade + candidatos) e pode ser trocada.
 *
 * Os candidatos são SÓ processos que ela gere (ProcessEmailAccess::scopeProposals)
 * e que não estão em «Recusado RGPD».
 */
class EmailTriageScorer
{
    public const MAX_CANDIDATES = 5;

    /** Pontos de cada sinal num processo. */
    public const SIGNALS = [
        'sender_is_holder' => 80,
        'holder_named'     => 60,
        'bank_of_process'  => 30,
    ];

    /** Um assunto que fala de crédito. */
    public const TOPIC_BONUS = 15;

    private const TOPIC_PATTERN = '/\b(cr[eé]dito|habita[cç][aã]o|financiamento|simula[cç][aã]o|empr[eé]stimo|m[uú]tuo|avalia[cç][aã]o|escritura|cpcv|fine|spread|euribor|taeg|aprova[cç][aã]o|hipoteca|im[oó]vel|irs|recibos?|declara[cç][aã]o|seguro de vida|documenta[cç][aã]o|proposta)\b/iu';

    /** Palavras que nunca identificam um titular. */
    private const STOPWORDS = [
        'de', 'da', 'do', 'das', 'dos', 'e', 'para', 'com', 'sem', 'por', 'pelo', 'pela', 'sobre',
        'reencaminhar', 'encaminhar', 'resposta', 'assunto', 'documentos', 'documento', 'processo',
        'credito', 'habitacao', 'pedido', 'envio', 'proposta', 'banco', 'senhor', 'senhora',
    ];

    /**
     * @return array{likelihood: int, candidates: array<int, array{proposal_id: int, score: int, signals: string[]}>}
     */
    public function score(User $owner, ProcessEmail $email): array
    {
        $topic = preg_match(self::TOPIC_PATTERN, (string) $email->subject) === 1;
        $signals = [];

        $from = mb_strtolower(trim((string) $email->from_email));
        if ($from !== '' && str_contains($from, '@')) {
            foreach ($this->holders($owner)->where('account_holders.email', $from)->limit(20)->pluck('funding_proposals.proposal_id') as $id) {
                $signals[(int) $id]['sender_is_holder'] = true;
            }
        }

        foreach ($this->namedHolders($owner, $email) as $id) {
            $signals[$id]['holder_named'] = true;
        }

        $domain = ProcessEmailMatcher::domainOf($from);
        if ($domain !== null && ! ProcessEmailMatcher::isPublicDomain($domain)) {
            $ids = DB::table('proposal_email_logs')
                ->where('email_type_key', 'documents_sent_to_bank')
                ->where('recipient_email', 'like', '%@' . addcslashes($domain, '\\%_'))
                ->whereIn('proposal_id', $this->scope($owner))
                ->distinct()
                ->limit(50)
                ->pluck('proposal_id');
            foreach ($ids as $id) {
                $signals[(int) $id]['bank_of_process'] = true;
            }
        }

        $candidates = [];
        foreach ($signals as $id => $found) {
            $score = 0;
            foreach (array_keys($found) as $signal) {
                $score += self::SIGNALS[$signal];
            }
            $candidates[] = ['proposal_id' => (int) $id, 'score' => min(100, $score), 'signals' => array_keys($found)];
        }
        usort($candidates, fn ($a, $b) => [$b['score'], $b['proposal_id']] <=> [$a['score'], $a['proposal_id']]);
        $candidates = array_slice($candidates, 0, self::MAX_CANDIDATES);

        $likelihood = $candidates === [] ? 0 : min(100, $candidates[0]['score'] + ($topic ? self::TOPIC_BONUS : 0));

        return ['likelihood' => $likelihood, 'candidates' => $candidates];
    }

    /**
     * Os processos cujo titular é nomeado no assunto ou no nome do remetente:
     * o nome todo, ou pelo menos dois dos nomes dele (sem acentos, sem «de»,
     * «da»…).
     *
     * @return int[]
     */
    private function namedHolders(User $owner, ProcessEmail $email): array
    {
        $text = self::words($email->subject . ' ' . $email->from_name);
        $tokens = array_values(array_unique(array_filter($text, fn ($w) => mb_strlen($w) >= 3)));
        if ($tokens === []) {
            return [];
        }
        $tokens = array_slice($tokens, 0, 12);

        // Pré-filtro na BD: um dos nomes. A decisão (dois nomes) é em PHP.
        $rows = $this->holders($owner)
            ->where(function ($q) use ($tokens) {
                foreach ($tokens as $token) {
                    $q->orWhere('account_holders.name', 'like', '%' . addcslashes($token, '\\%_') . '%');
                }
            })
            ->limit(300)
            ->get(['funding_proposals.proposal_id', 'account_holders.name']);

        $ids = [];
        foreach ($rows as $row) {
            $names = array_values(array_unique(array_filter(self::words($row->name), fn ($w) => mb_strlen($w) >= 3)));
            if ($names === []) {
                continue;
            }
            $hits = count(array_intersect($names, $tokens));
            if ($hits >= min(2, count($names))) {
                $ids[(int) $row->proposal_id] = true;
            }
        }

        return array_keys($ids);
    }

    /** @return string[] palavras em minúsculas, sem acentos e sem as que não nomeiam ninguém */
    public static function words(?string $text): array
    {
        $plain = mb_strtolower(Str::ascii((string) $text));
        $words = preg_split('/[^a-z]+/', $plain, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_diff($words, self::STOPWORDS));
    }

    /** Os titulares dos processos dela (query sobre account_holders). */
    private function holders(User $owner): \Illuminate\Database\Query\Builder
    {
        return DB::table('account_holders')
            ->join('funding_proposals', 'funding_proposals.id', '=', 'account_holders.funding_proposal_id')
            ->whereIn('funding_proposals.proposal_id', $this->scope($owner));
    }

    /** Os ids dos processos que ela gere e que ainda aceitam dados (subquery). */
    private function scope(User $owner): Builder
    {
        return self::candidateScope($owner)->select('proposals.id');
    }

    public static function candidateScope(User $owner): Builder
    {
        return ProcessEmailAccess::scopeProposals(Proposal::query(), $owner)
            ->where(fn ($q) => $q->whereNull('stage')->orWhere('stage', '!=', 'Recusado RGPD'));
    }
}
