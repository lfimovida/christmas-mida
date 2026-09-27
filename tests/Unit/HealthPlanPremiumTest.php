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

    // ------------------------------------------------------------------------
    // Revisão adversarial (#272, 05/09): the «sum of mandatory coverages»
    // fallback reproduces, on the Total plan, exactly the bug this class exists
    // to avoid — the API lists Completo's mandatory coverages under tipo 42.
    // Real numbers: simulation 17 (29/01/2026, /root/Shared/LF-100173-evidencia),
    // household 59 (tomador) + 52 (cônjuge, 10 % off) + 15 (filho, 15 % off).
    // ------------------------------------------------------------------------

    private const SIM17_SIMPLES = 804.9547996875;
    private const SIM17_COMPLETO = 1137.0236810625;
    private const SIM17_TOTAL = 3596.5859593125;

    /** Mandatory coverages the API returns on BOTH tipo 41 and tipo 42 of sim. 17. */
    private function sim17MandatoryCompleto(): array
    {
        return [
            ['codigo' => 0, 'descricao' => 'COBERTURA PRINCIPAL', 'premioTotal' => 949.6376360625],
            ['codigo' => 19, 'descricao' => 'CMP SAUDE 3', 'premioTotal' => 15.8772796875],
            ['codigo' => 22, 'descricao' => 'PARTO', 'premioTotal' => 171.5087653125],
        ];
    }

    private function sim17(bool $withPlanTotals = true, bool $recommendTotal = false): array
    {
        $plan = function (int $tipo, float $premioComercial, float $premioTotal, array $mandatory, bool $melhor = false) use ($withPlanTotals) {
            $plan = [
                'tipo' => $tipo,
                'premioComercial' => $premioComercial,
                'melhorOpcao' => $melhor,
                'coberturasObrigatorias' => $mandatory,
                'coberturasOpcionais' => [],
            ];
            if ($withPlanTotals) {
                $plan['premioTotal'] = $premioTotal;
            }

            return $plan;
        };

        return [
            'descontoTomador' => 0,
            'opcoesPlano' => [
                $plan(40, 791.0595, self::SIM17_SIMPLES, [
                    ['codigo' => 0, 'descricao' => 'COBERTURA PRINCIPAL', 'premioTotal' => 789.07752],
                    ['codigo' => 19, 'descricao' => 'CMP SAUDE 3', 'premioTotal' => 15.8772796875],
                ]),
                $plan(41, 1118.74455, self::SIM17_COMPLETO, $this->sim17MandatoryCompleto()),
                $plan(42, 3569.6661, self::SIM17_TOTAL, $this->sim17MandatoryCompleto(), $recommendTotal),
            ],
            'opcoesPlanoAgregado' => [
                ['tipoAgregado' => 1, 'desconto' => 0, 'idade' => 59, 'opcoesPlano' => [
                    ['tipo' => 40, 'premioTotal' => 452.06324625],
                    ['tipo' => 41, 'premioTotal' => 641.522805],
                    ['tipo' => 42, 'premioTotal' => 1768.75689375],
                ]],
                ['tipoAgregado' => 2, 'desconto' => 0.1, 'idade' => 52, 'opcoesPlano' => [
                    ['tipo' => 40, 'premioTotal' => 257.66450325],
                    ['tipo' => 41, 'premioTotal' => 333.7636995],
                    ['tipo' => 42, 'premioTotal' => 1250.82047475],
                ]],
                ['tipoAgregado' => 3, 'desconto' => 0.15, 'idade' => 15, 'opcoesPlano' => [
                    ['tipo' => 40, 'premioTotal' => 95.2270501875],
                    ['tipo' => 41, 'premioTotal' => 161.7371765625],
                    ['tipo' => 42, 'premioTotal' => 577.0085908125],
                ]],
            ],
            'inem' => 0.05,
            'impostoSelo' => 0.025,
            'descontos' => [],
            'premioComercial' => 3569.6661,
        ];
    }

    public function test_sim17_per_person_sum_in_opcoes_plano_agregado_equals_each_plan_premio_total(): void
    {
        $response = $this->sim17();

        foreach ($response['opcoesPlano'] as $plan) {
            $perPerson = 0.0;
            foreach ($response['opcoesPlanoAgregado'] as $person) {
                foreach ($person['opcoesPlano'] as $candidate) {
                    if ($candidate['tipo'] === $plan['tipo']) {
                        $perPerson += $candidate['premioTotal'];
                    }
                }
            }

            $this->assertEqualsWithDelta($plan['premioTotal'], $perPerson, 1e-9, "tipo {$plan['tipo']}");
            $this->assertEqualsWithDelta($plan['premioTotal'], HealthPlanPremium::basePremium($plan, $response), 1e-9, "tipo {$plan['tipo']} with response");
        }
    }

    public function test_sim17_total_without_premio_total_falls_back_to_the_per_person_sum_never_to_the_mandatory_sum(): void
    {
        $response = $this->sim17(withPlanTotals: false);
        $total = $response['opcoesPlano'][2];
        $completo = $response['opcoesPlano'][1];

        $this->assertSame(42, $total['tipo']);
        $this->assertArrayNotHasKey('premioTotal', $total);

        // With the response: the per-person source gives the real Total price.
        $this->assertEqualsWithDelta(self::SIM17_TOTAL, HealthPlanPremium::basePremium($total, $response), 1e-9);
        $this->assertNotEquals(
            HealthPlanPremium::basePremium($completo, $response),
            HealthPlanPremium::basePremium($total, $response),
            'Total must not be priced as Completo.'
        );

        // Without a response (or without per-person plans) the mandatory sum
        // would be 1 137,02 = Completo; the helper must refuse to guess.
        $this->assertSame(0.0, HealthPlanPremium::basePremium($total));
        $this->assertSame(0.0, HealthPlanPremium::basePremium($total, ['opcoesPlanoAgregado' => []]));

        // Simples / Completo still fall back to their mandatory coverages.
        $this->assertEqualsWithDelta(self::SIM17_SIMPLES, HealthPlanPremium::basePremium($response['opcoesPlano'][0]), 1e-9);
        $this->assertEqualsWithDelta(self::SIM17_COMPLETO, HealthPlanPremium::basePremium($completo), 1e-9);
    }

    public function test_sim17_summary_with_total_recommended_and_no_premio_total_stores_the_total_price_not_completo(): void
    {
        // The latent bug from the #265 review: melhorOpcao = Total, premioTotal
        // absent → summary() used to store 1 137,02 (Completo) as premium_total.
        $response = $this->sim17(withPlanTotals: false, recommendTotal: true);

        $summary = HealthPlanPremium::summary($response);

        $this->assertSame(42, HealthPlanPremium::summaryPlan($response)['tipo']);
        $this->assertSame(['annual' => 3596.59, 'monthly' => 299.72], $summary);
        $this->assertNotEquals(round(self::SIM17_COMPLETO, 2), $summary['annual']);
    }

    public function test_per_person_fallback_needs_every_person_to_have_a_value(): void
    {
        $response = $this->sim17(withPlanTotals: false);
        unset($response['opcoesPlanoAgregado'][1]['opcoesPlano'][2]['premioTotal']);
        $total = $response['opcoesPlano'][2];

        $this->assertSame(0.0, HealthPlanPremium::basePremium($total, $response), 'One person without a Total price invalidates the sum.');

        // Strings are accepted the way the API might serialise them; booleans are not premiums.
        $response['opcoesPlanoAgregado'][1]['opcoesPlano'][2]['premioTotal'] = '1250.82047475';
        $this->assertEqualsWithDelta(self::SIM17_TOTAL, HealthPlanPremium::basePremium($total, $response), 1e-9);

        $response['opcoesPlanoAgregado'][1]['opcoesPlano'][2]['premioTotal'] = true;
        $this->assertSame(0.0, HealthPlanPremium::basePremium($total, $response));
    }
}
