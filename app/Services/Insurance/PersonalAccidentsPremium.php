<?php

namespace App\Services\Insurance;

/**
 * Resumo do prémio de uma simulação de Acidentes Pessoais (API APG,
 * `sims/apg/quote`) para `simulations.premium_total` / `premium_fractioned`
 * (LF-100259 item 2 — estavam NULL em todas as simulações deste tipo).
 *
 * A API não devolve um prémio único: devolve `results[]`, um plano por
 * tamanho (S, M, L, XL) com `value` = prémio base POR PERÍODO de pagamento
 * (o que o ecrã mostra como «8,50 € /mensal») e `options[]` com as garantias
 * complementares. Mesmo critério do seguro de saúde (HealthPlanPremium):
 * o resumo é o plano mais barato — o «Desde …» que o cliente viu primeiro.
 *
 *  - `premium_total`      — esse prémio ANUALIZADO (× períodos por ano do
 *                           código de pagamento), para bater com o «Prémio
 *                           Total Anual» dos outros tipos e das listagens;
 *  - `premium_fractioned` — o valor de cada prestação, tal como cotado.
 */
final class PersonalAccidentsPremium
{
    /** Períodos por ano de cada código de pagamento da API (PaymentEnumDto). */
    public const PERIODS_PER_YEAR = [
        65 => 1,  // Anual
        83 => 2,  // Semestral
        84 => 4,  // Trimestral
        77 => 12, // Mensal
    ];

    /**
     * @return array{annual: float|null, fractioned: float|null, plan: string|null}
     */
    public static function summary(?array $apiResponse, mixed $payment): array
    {
        $none = ['annual' => null, 'fractioned' => null, 'plan' => null];

        $plans = $apiResponse['results'] ?? null;
        if (! is_array($plans) || $plans === []) {
            return $none;
        }

        $cheapest = null;
        foreach ($plans as $plan) {
            if (! is_array($plan)) {
                continue;
            }
            $value = $plan['value'] ?? null;
            if (is_bool($value) || ! is_numeric($value) || (float) $value <= 0 || ! is_finite((float) $value)) {
                continue;
            }
            if ($cheapest === null || (float) $value < $cheapest['value']) {
                $cheapest = ['value' => (float) $value, 'name' => is_scalar($plan['name'] ?? null) ? (string) $plan['name'] : null];
            }
        }

        if ($cheapest === null) {
            return $none;
        }

        $periods = self::PERIODS_PER_YEAR[(int) $payment] ?? null;
        if ($periods === null || ! is_numeric($payment)) {
            // Código de pagamento desconhecido: guarda-se a prestação tal como
            // veio, mas não se inventa um anual.
            return ['annual' => null, 'fractioned' => round($cheapest['value'], 2), 'plan' => $cheapest['name']];
        }

        return [
            'annual' => round($cheapest['value'] * $periods, 2),
            'fractioned' => round($cheapest['value'], 2),
            'plan' => $cheapest['name'],
        ];
    }
}
