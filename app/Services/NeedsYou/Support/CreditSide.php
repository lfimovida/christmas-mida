<?php

namespace App\Services\NeedsYou\Support;

use App\Models\Proposal;
use App\Models\User;
use App\Support\FinancingType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * LF-1710 — as peças de SQL partilhadas pelos fornecedores de crédito, num só
 * sítio (§2.3 do cartão).
 *
 *  - «Processo vivo»: setor 2 e etapa fora de Proposal::COMPLETED_STAGES.
 *  - «Lado efetivo = X»: o espelho em SQL de Proposal::effectivePendingSide().
 *    A coluna pending_side pode estar desatualizada depois de um avanço de
 *    etapa em SQL cru (prática documentada em produção), por isso nunca se lê
 *    a coluna sozinha. CreditSideSqlMatchesModelTest compara os dois, linha a
 *    linha, para cada etapa × manual × lado.
 *  - O nome do titular para os ids mostrados, numa só consulta (a regra de
 *    PMC::transformProposal sem o loadProposalDetails por linha).
 */
final class CreditSide
{
    public const SUBJECT_TYPE = 'credit_process';

    public const CONSULTANT = 'C';
    public const GC = 'GC';
    public const CLIENT = 'Cliente';
    public const BANK = 'Banco';

    /** O id do setor «Financiamentos» que toda a app assume (ProposalFactory). */
    public const CREDIT_SECTOR_ID = 2;

    /** Etapas que os fornecedores da GC repartem entre si (listas disjuntas, §2.3). */
    public const STAGE_DOCS_IN_VALIDATION = 'Documentos em validação';
    public const STAGE_DOCS_APPROVED = 'Documentos Aprovados';
    public const STAGE_BANK_SIMULATION = 'Simulação banco';

    /** O que mostra um processo sem 1.º titular nem empresa (como o 'N/A' da lista). */
    public const HOLDER_FALLBACK = 'Processo sem titular';

    /** Memo por pedido: a GC tem algum processo vivo atribuído? (uma consulta para os 5 fornecedores). */
    private static array $managesLive = [];

    /** @return list<string> as etapas cujo lado automático é $side */
    public static function stagesFor(string $side): array
    {
        return array_values(array_keys(array_filter(
            Proposal::STAGE_TO_PENDING_SIDE,
            fn ($mapped) => $mapped === $side
        )));
    }

    /** @return list<string> as etapas com lado automático (não nulo) */
    public static function automaticStages(): array
    {
        return array_values(array_keys(array_filter(
            Proposal::STAGE_TO_PENDING_SIDE,
            fn ($mapped) => $mapped !== null
        )));
    }

    /** Processos de crédito ainda abertos. */
    public static function live(Builder $query): Builder
    {
        return $query
            ->where('proposals.business_sector_id', self::CREDIT_SECTOR_ID)
            ->whereNotIn('proposals.stage', Proposal::COMPLETED_STAGES);
    }

    public static function liveQuery(): Builder
    {
        return self::live(Proposal::query());
    }

    /**
     * Lado efetivo = $side, como effectivePendingSide(): sem pino manual e com
     * etapa automática, manda a etapa; com pino manual, etapa sem lado (final
     * ou desconhecida) ou nula, manda a coluna.
     */
    public static function whereEffectiveSide(Builder $query, string $side): Builder
    {
        $forSide = self::stagesFor($side);
        $automatic = self::automaticStages();

        return $query->where(function ($w) use ($side, $forSide, $automatic) {
            $w->where(function ($auto) use ($forSide) {
                $auto->where(fn ($m) => $m->whereNull('proposals.pending_side_manual')->orWhere('proposals.pending_side_manual', 0))
                    ->whereIn('proposals.stage', $forSide);
            })->orWhere(function ($stored) use ($side, $automatic) {
                $stored->where(fn ($m) => $m->where('proposals.pending_side_manual', 1)
                    ->orWhereNull('proposals.stage')
                    ->orWhereNotIn('proposals.stage', $automatic))
                    ->where('proposals.pending_side', $side);
            });
        });
    }

    /**
     * Os ids dos processos com documentos por validar: um documento de slot
     * (funding_required_document_id), fora dos slots do imóvel (LF-1460), com
     * review_status 'pending'. O predicado de MidaDigestService::processDocuments
     * e da lista de verificação do processo, para usar em whereIn/whereNotIn.
     */
    public static function pendingDocumentProposalIds(): \Illuminate\Database\Eloquent\Builder
    {
        return \App\Models\Document::query()
            ->select('documents.proposal_id')
            ->whereNotNull('documents.funding_required_document_id')
            ->outsidePropertySlots()
            ->where('documents.review_status', 'pending');
    }

    /**
     * A GC tem pelo menos um processo vivo atribuído? Memoizado por pedido
     * (NeedsYouService::for() limpa): os cinco fornecedores «a bola está do
     * teu lado» partilham UMA consulta, e um CEO (que passa em
     * offersDocumentReview mas nunca é gestora de caso) custa 1 consulta em
     * vez de 5.
     */
    public static function managesLiveProcesses(User $user): bool
    {
        $id = (int) $user->id;
        if (! array_key_exists($id, self::$managesLive)) {
            self::$managesLive[$id] = self::liveQuery()->where('credit_manager_id', $id)->exists();
        }

        return self::$managesLive[$id];
    }

    public static function forgetMemo(): void
    {
        self::$managesLive = [];
    }

    /**
     * proposal_id => nome a mostrar, numa só consulta: a empresa quando o tipo
     * de financiamento é de empresa (LF-1494), senão o 1.º titular.
     *
     * @param  list<int>  $proposalIds
     * @return array<int, string>
     */
    public static function holderLabels(array $proposalIds): array
    {
        $proposalIds = array_values(array_unique(array_map('intval', $proposalIds)));
        if ($proposalIds === []) {
            return [];
        }

        $rows = DB::table('funding_proposals as fp')
            ->leftJoin('account_holders as ah', function ($join) {
                $join->on('ah.funding_proposal_id', '=', 'fp.id')->where('ah.first_holder', 1);
            })
            ->whereIn('fp.proposal_id', $proposalIds)
            ->orderBy('ah.id')
            ->get(['fp.proposal_id', 'fp.financing_type', 'fp.company_name', 'ah.name']);

        $labels = [];
        foreach ($rows as $row) {
            $id = (int) $row->proposal_id;
            if (isset($labels[$id])) {
                continue; // first_holder repetido: fica o primeiro, como ->first()
            }
            $company = FinancingType::isCompany($row->financing_type) ? trim((string) $row->company_name) : '';
            $name = $company !== '' ? $company : trim((string) $row->name);
            $labels[$id] = $name !== '' ? $name : self::HOLDER_FALLBACK;
        }

        foreach ($proposalIds as $id) {
            $labels[$id] ??= self::HOLDER_FALLBACK;
        }

        return $labels;
    }
}
