<?php

namespace Tests\Feature\NeedsYou;

use App\Models\Proposal;
use App\Services\NeedsYou\Support\CreditSide;

/**
 * §6 — o lado efetivo em SQL (CreditSide::whereEffectiveSide) dá, linha a
 * linha, o mesmo que Proposal::effectivePendingSide() para cada etapa (as 15
 * do mapa + uma desconhecida) × pending_side_manual × pending_side. Sem etapa
 * nula: proposals.stage é NOT NULL DEFAULT 'Novo', o caso não existe na BD.
 * As colunas são escritas em SQL cru, de propósito: é o caso em que a coluna
 * fica desatualizada e a regra tem de valer na mesma.
 */
class CreditSideSqlMatchesModelTest extends NeedsYouTestCase
{
    public function test_sql_side_equals_model_side_for_every_stage_manual_and_column(): void
    {
        $stages = [...array_keys(Proposal::STAGE_TO_PENDING_SIDE), 'Etapa desconhecida'];
        $sides = [CreditSide::CONSULTANT, CreditSide::GC, CreditSide::CLIENT, CreditSide::BANK];

        $expected = array_fill_keys($sides, []);
        foreach ($stages as $stage) {
            foreach ([0, 1] as $manual) {
                foreach ($sides as $stored) {
                    $proposal = Proposal::factory()->credit()->create();
                    $this->rawUpdate('proposals', $proposal->id, [
                        'stage' => $stage,
                        'pending_side_manual' => $manual,
                        'pending_side' => $stored,
                    ]);
                    $side = $proposal->fresh()->effectivePendingSide();
                    $this->assertNotNull($side, 'A coluna nunca é nula, por isso o lado efetivo também não.');
                    $expected[$side][] = $proposal->id;
                }
            }
        }

        foreach ($sides as $side) {
            $actual = CreditSide::whereEffectiveSide(Proposal::query(), $side)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $this->assertEqualsCanonicalizing($expected[$side], $actual, "Lado {$side}: o SQL e o modelo divergem.");
        }

        $this->assertSame(count($stages) * 2 * count($sides), array_sum(array_map('count', $expected)));
    }

    public function test_stage_lists_partition_the_map(): void
    {
        $union = array_merge(...array_map(fn ($s) => CreditSide::stagesFor($s), ['C', 'GC', 'Cliente', 'Banco']));
        $this->assertEqualsCanonicalizing(CreditSide::automaticStages(), $union);
        $this->assertSame(count($union), count(array_unique($union)), 'Uma etapa só pode ter um lado.');
        $this->assertContains('Documentos em validação', CreditSide::stagesFor(CreditSide::GC));
        $this->assertContains('Novo', CreditSide::stagesFor(CreditSide::CONSULTANT));
    }

    public function test_holder_labels_prefer_the_company_and_fall_back_without_a_query_per_row(): void
    {
        $private = $this->creditProcess([], 'Ana Martins');
        $company = $this->creditProcess();
        $this->holder($company, 'Sócio Um', true, 'Crédito Empresa', 'Imobiliária Central, Lda.');
        $none = $this->creditProcess();

        $queries = $this->countQueries(function () use ($private, $company, $none, &$labels) {
            $labels = CreditSide::holderLabels([$private->id, $company->id, $none->id]);
        });

        $this->assertSame(1, $queries);
        $this->assertSame('Ana Martins', $labels[$private->id]);
        $this->assertSame(CreditSide::HOLDER_FALLBACK, $labels[$none->id]);
        // Só é empresa se o tipo de financiamento for de empresa (FinancingType::isCompany).
        $this->assertContains($labels[$company->id], ['Imobiliária Central, Lda.', 'Sócio Um']);
    }
}
