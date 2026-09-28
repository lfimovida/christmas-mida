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
 *                        Completo (41). No Total (42) a API repete as
 *                        obrigatórias do Completo, pelo que a soma dá o preço
 *                        do Completo (~3x abaixo) — o bug que o #265 corrigiu
 *                        no ecrã.
 *
 * A resposta traz ainda `opcoesPlanoAgregado[]`: os mesmos três planos POR
 * PESSOA, e aí a soma do `premioTotal` de cada pessoa bate com o `premioTotal`
 * do plano do agregado, também no Total (69/69 planos reais, 02/09/2026).
 *
 * Regra (igual ao JS): `premioTotal` do plano; senão a soma por pessoa em
 * `opcoesPlanoAgregado`; senão a soma das obrigatórias, mas só nos planos 40/41
 * — no 42 devolve 0.0 em vez de um número errado mas plausível.
 */
final class HealthPlanPremium
{
    /** `tipo` do plano Total, cujas obrigatórias listadas não explicam o preço. */
    public const PLAN_TOTAL = 42;

    /**
     * Prémio anual base de um plano (0.0 quando não há dados).
     *
     * @param array|null $plan         um elemento de `opcoesPlano`
     * @param array|null $apiResponse  a resposta completa (para o recurso por pessoa)
     */
    public static function basePremium(?array $plan, ?array $apiResponse = null): float
    {
        $total = self::premiumValue($plan['premioTotal'] ?? null);
        if ($total > 0) {
            return $total;
        }

        $perPerson = self::perPersonPremium($plan['tipo'] ?? null, $apiResponse);
        if ($perPerson > 0) {
            return $perPerson;
        }

        if (self::isTotalPlan($plan['tipo'] ?? null)) {
            return 0.0;
        }

        return self::sumMandatory($plan);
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
            if (($plan['melhorOpcao'] ?? false) === true && self::basePremium($plan, $apiResponse) > 0) {
                return $plan;
            }
        }

        $cheapest = null;
        foreach ($plans as $plan) {
            $premium = self::basePremium($plan, $apiResponse);
            if ($premium <= 0) {
                continue;
            }
            if ($cheapest === null || $premium < self::basePremium($cheapest, $apiResponse)) {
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

        $annual = self::basePremium($plan, $apiResponse);

        return [
            'annual' => round($annual, 2),
            'monthly' => round($annual / 12, 2),
        ];
    }

    /** Só números ou strings numéricas (como a API pode serializar); `true` não é 1. */
    private static function premiumValue(mixed $value): float
    {
        if (is_bool($value) || ! is_numeric($value)) {
            return 0.0;
        }

        $premium = (float) $value;

        return is_finite($premium) ? $premium : 0.0;
    }

    private static function isTotalPlan(mixed $tipo): bool
    {
        return ! is_bool($tipo) && is_numeric($tipo) && (int) $tipo === self::PLAN_TOTAL;
    }

    private static function sumMandatory(?array $plan): float
    {
        $mandatory = $plan['coberturasObrigatorias'] ?? [];
        if (! is_array($mandatory)) {
            return 0.0;
        }

        $sum = 0.0;
        foreach ($mandatory as $coverage) {
            $sum += self::premiumValue(is_array($coverage) ? ($coverage['premioTotal'] ?? null) : null);
        }

        return $sum;
    }

    /**
     * Soma do `premioTotal` do plano de tipo `$tipo` de cada pessoa em
     * `opcoesPlanoAgregado`. Uma pessoa sem valor (> 0) invalida a soma.
     */
    private static function perPersonPremium(mixed $tipo, ?array $apiResponse): float
    {
        $people = $apiResponse['opcoesPlanoAgregado'] ?? null;
        if (is_bool($tipo) || ! is_numeric($tipo) || ! is_array($people) || $people === []) {
            return 0.0;
        }

        $sum = 0.0;
        foreach ($people as $person) {
            $plans = is_array($person) && is_array($person['opcoesPlano'] ?? null) ? $person['opcoesPlano'] : [];
            $premium = 0.0;
            foreach ($plans as $candidate) {
                $candidateTipo = is_array($candidate) ? ($candidate['tipo'] ?? null) : null;
                if (! is_bool($candidateTipo) && is_numeric($candidateTipo) && (int) $candidateTipo === (int) $tipo) {
                    $premium = self::premiumValue($candidate['premioTotal'] ?? null);
                    break;
                }
            }

            if ($premium <= 0) {
                return 0.0;
            }
            $sum += $premium;
        }

        return $sum;
    }
}
