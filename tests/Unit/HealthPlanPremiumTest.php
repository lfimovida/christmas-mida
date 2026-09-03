<?php

namespace Tests\Unit;

use App\Services\Insurance\HealthPlanPremium;
use PHPUnit\Framework\TestCase;

/**
 * LF-100177 — server-side twin of tests/js/healthPlanPremium.test.mjs (PR #265).
 * The numbers are the real `sims/health/aggregate/ext` answer for one person
 * aged 31 (LF-100173 evidence, call A), so a divergence between what the result
 * screen shows and what simulations.premium_total stores is caught here.
 */
class HealthPlanPremiumTest extends TestCase
{
    private const SIMPLES_ANNUAL = 151.1125914375;
    private const COMPLETO_ANNUAL = 403.9012333125;
    private const TOTAL_ANNUAL = 1205.3416134375;

    private function plan(int $tipo, float $premioTotal, bool $melhorOpcao = false): array
    {
        return [
            'tipo' => $tipo,
            'premioComercial' => 140.5698525,
            'premioTotal' => $premioTotal,
            'melhorOpcao' => $melhorOpcao,
            // Completo and Total list the same mandatory coverages (the API
            // does not itemise what makes Total ~3x dearer).
            'coberturasObrigatorias' => [
                ['codigo' => 0, 'descricao' => 'COBERTURA PRINCIPAL', 'premioTotal' => 332.35],
                ['codigo' => 19, 'descricao' => 'CMP SAUDE 3', 'premioTotal' => 6.06],
                ['codigo' => 22, 'descricao' => 'PARTO', 'premioTotal' => 65.49],
            ],
            'coberturasOpcionais' => [],
        ];
    }

    private function response(bool $recommendCompleto = false): array
    {
        return [
            'descontoTomador' => 0,
            'opcoesPlano' => [
                $this->plan(40, self::SIMPLES_ANNUAL),
                $this->plan(41, self::COMPLETO_ANNUAL, $recommendCompleto),
                $this->plan(42, self::TOTAL_ANNUAL),
            ],
            'inem' => 0.05,
            'impostoSelo' => 0.025,
            'premioComercial' => 110,
        ];
    }

    public function test_base_premium_is_the_plan_premio_total_not_the_sum_of_mandatory_coverages(): void
    {
        $total = $this->plan(42, self::TOTAL_ANNUAL);

        $this->assertSame(self::TOTAL_ANNUAL, HealthPlanPremium::basePremium($total));
        $this->assertNotEquals(
            HealthPlanPremium::basePremium($this->plan(41, self::COMPLETO_ANNUAL)),
            HealthPlanPremium::basePremium($total),
            'Total must not cost the same as Completo (the bug PR #265 fixed on screen).'
        );
    }

    public function test_base_premium_falls_back_to_the_mandatory_coverages_when_premio_total_is_missing(): void
    {
        $plan = $this->plan(41, 0.0);
        unset($plan['premioTotal']);

        $this->assertEqualsWithDelta(332.35 + 6.06 + 65.49, HealthPlanPremium::basePremium($plan), 0.0001);
        $this->assertSame(0.0, HealthPlanPremium::basePremium(null));
        $this->assertSame(0.0, HealthPlanPremium::basePremium(['premioTotal' => 'n/a']));
    }

    public function test_summary_plan_is_the_cheapest_when_the_api_recommends_nothing(): void
    {
        $plan = HealthPlanPremium::summaryPlan($this->response());

        $this->assertSame(40, $plan['tipo']);
    }

    public function test_summary_plan_is_the_recommended_one_when_the_api_marks_melhor_opcao(): void
    {
        $plan = HealthPlanPremium::summaryPlan($this->response(recommendCompleto: true));

        $this->assertSame(41, $plan['tipo']);
    }

    public function test_summary_stores_the_annual_premium_and_its_monthly_twelfth_rounded_to_cents(): void
    {
        $summary = HealthPlanPremium::summary($this->response());

        $this->assertSame(['annual' => 151.11, 'monthly' => 12.59], $summary);

        $summary = HealthPlanPremium::summary($this->response(recommendCompleto: true));

        $this->assertSame(['annual' => 403.90, 'monthly' => 33.66], $summary);
    }

    public function test_summary_is_null_when_the_response_has_no_plans(): void
    {
        $this->assertSame(['annual' => null, 'monthly' => null], HealthPlanPremium::summary(null));
        $this->assertSame(['annual' => null, 'monthly' => null], HealthPlanPremium::summary([]));
        $this->assertSame(['annual' => null, 'monthly' => null], HealthPlanPremium::summary(['opcoesPlano' => 'oops']));
        $this->assertSame(['annual' => null, 'monthly' => null], HealthPlanPremium::summary(['opcoesPlano' => [['tipo' => 40]]]));
    }
}
