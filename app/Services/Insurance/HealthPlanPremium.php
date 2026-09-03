<?php

namespace App\Services\Insurance;

/**
 * Prémio base de um plano do seguro de saúde (Real Vida), tal como a API
 * `sims/health/aggregate/ext` o devolve.
 *
 * Espelho server-side do helper JS `resources/js/lib/healthPlanPremium.js`
 * (PR #265, LF-100173): os dois têm de dar o mesmo número, senão a lista de
 * simulações mostra um prémio diferente do que o cliente viu no ecrã.
 *
 * Cada plano em `opcoesPlano[]` traz:
 *  - `premioTotal`     — prémio ANUAL do plano sem opcionais, já com o desconto
 *                        de agregado e com os encargos legais (INEM 5% + Imposto
 *                        do Selo 2,5%). É o que o simulador da Real Vida mostra
 *                        e o que o cliente paga.
 *  - `premioComercial` — antes do desconto de agregado e sem encargos; NÃO usar.
 *  - `coberturasObrigatorias[].premioTotal` — a soma só coincide com o
 *                        `premioTotal` do plano nos planos Simples (40) e
 *                        Completo (41); no Total (42) fica ~3x abaixo. Serve só
 *                        de recurso quando a API não traz `premioTotal`.
 */
final class HealthPlanPremium
{
    /**
     * Prémio anual base de um plano (0.0 quando não há dados).
     */
    public static function basePremium(?array $plan): float
    {
        $total = is_numeric($plan['premioTotal'] ?? null) ? (float) $plan['premioTotal'] : 0.0;

        if ($total > 0) {
            return $total;
        }

        $mandatory = $plan['coberturasObrigatorias'] ?? [];
        if (! is_array($mandatory)) {
            return 0.0;
        }

        $sum = 0.0;
        foreach ($mandatory as $coverage) {
            $premium = $coverage['premioTotal'] ?? null;
            if (is_numeric($premium)) {
                $sum += (float) $premium;
            }
        }

        return $sum;
    }

    /**
     * O plano que resume a simulação: o `melhorOpcao` quando a API o marca
     * (só acontece quando foi enviado `valorPretendido`), senão o mais barato
     * — o «Desde …» que os dois ecrãs de resultado apresentam primeiro.
     */
    public static function summaryPlan(?array $apiResponse): ?array
    {
        $plans = $apiResponse['opcoesPlano'] ?? null;
        if (! is_array($plans) || $plans === []) {
            return null;
        }

        $plans = array_values(array_filter($plans, 'is_array'));

        foreach ($plans as $plan) {
            if (($plan['melhorOpcao'] ?? false) === true && self::basePremium($plan) > 0) {
                return $plan;
            }
        }

        $cheapest = null;
        foreach ($plans as $plan) {
            $premium = self::basePremium($plan);
            if ($premium <= 0) {
                continue;
            }
            if ($cheapest === null || $premium < self::basePremium($cheapest)) {
                $cheapest = $plan;
            }
        }

        return $cheapest;
    }

    /**
     * Resumo para `simulations.premium_total` / `premium_fractioned`.
     *
     * A API de saúde não tem fracionamento: o prémio é anual e os ecrãs mostram
     * `premioTotal ÷ 12` como mensalidade. `premium_fractioned` guarda essa
     * mensalidade (a coluna é decimal(10,2), daí o arredondamento).
     *
     * @return array{annual: float|null, monthly: float|null}
     */
    public static function summary(?array $apiResponse): array
    {
        $plan = self::summaryPlan($apiResponse);
        if ($plan === null) {
            return ['annual' => null, 'monthly' => null];
        }

        $annual = self::basePremium($plan);

        return [
            'annual' => round($annual, 2),
            'monthly' => round($annual / 12, 2),
        ];
    }
}
