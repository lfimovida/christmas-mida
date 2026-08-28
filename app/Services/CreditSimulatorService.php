<?php

namespace App\Services;

// LF-264 — motor do simulador de crédito genérico (público + privado).
//
// Produz cenários no MESMO formato que o Mapa de Simulações da GC consome no
// frontend (resources/js/lib/simulationMap.js): um cenário por tipo de taxa,
// com uma única "coluna" (a estimativa L&F), para que as vistas
// Mensal/Anual/Até-ao-fim e os totais sejam calculados pela biblioteca
// partilhada — os números que o cliente vê são os mesmos que a GC veria.
//
// Regra D2 (20/08): a prestação calculada é SEMPRE a do período inicial; a
// prestação futura de taxa variável nunca é projetada — a estrutura da taxa
// é comunicada por extenso na linha "Estrutura da taxa".
class CreditSimulatorService
{
    public const COLUMN_LABEL = 'Estimativa L&F';

    /**
     * Prestação mensal por anuidade (sistema francês).
     *
     * @param float $principal capital em dívida (€)
     * @param float $tanPct    TAN anual em percentagem (ex.: 3.30)
     * @param int   $months    prazo em meses
     */
    public static function annuityPayment(float $principal, float $tanPct, int $months): float
    {
        if ($principal <= 0 || $months <= 0) {
            return 0.0;
        }
        $i = ($tanPct / 100) / 12;
        if (abs($i) < 1e-12) {
            return round($principal / $months, 2);
        }
        $payment = $principal * $i / (1 - pow(1 + $i, -$months));

        return round($payment, 2);
    }

    /**
     * IMT — habitação própria e permanente, Continente (tabela em config,
     * 2026 por defeito). Valores indicativos: outros regimes (secundária,
     * IMT Jovem, ilhas) não são considerados aqui.
     */
    public static function imt(float $acquisitionValue): float
    {
        if ($acquisitionValue <= 0) {
            return 0.0;
        }
        foreach (config('credit_simulator.imt_hpp_continente') as $bracket) {
            $limit = $bracket['limit'];
            if ($limit !== null && $acquisitionValue > $limit) {
                continue;
            }
            $imt = $acquisitionValue * $bracket['rate'] / 100;
            if ($bracket['abate'] !== null) {
                $imt -= $bracket['abate'];
            }

            return round(max(0.0, $imt), 2);
        }

        return 0.0; // unreachable com a tabela por defeito
    }

    /**
     * Impostos de escritura (IMT + Imposto do Selo), como a linha
     * "impostosEscritura" do mapa de simulações:
     *  - IMT sobre o valor de aquisição (quando existe aquisição);
     *  - Selo 0,8% sobre o valor de aquisição (quando existe aquisição);
     *  - Selo 0,6% sobre o capital mutuado (crédito >= 5 anos).
     */
    public static function deedTaxes(float $loanAmount, ?float $acquisitionValue, int $years): float
    {
        $selo = config('credit_simulator.selo');
        $total = 0.0;
        if ($acquisitionValue !== null && $acquisitionValue > 0) {
            $total += self::imt($acquisitionValue);
            $total += $acquisitionValue * $selo['aquisicao_pct'] / 100;
        }
        if ($loanAmount > 0 && $years >= 5) {
            $total += $loanAmount * $selo['credito_pct'] / 100;
        }

        return round($total, 2);
    }

    /**
     * Constrói os cenários (variável 6M / variável 12M / mista / fixa) para os
     * inputs dados, no formato "backend scenario" que simulationMap.js já sabe
     * mapear (banks[] com uma coluna).
     *
     * @param float      $loanAmount       montante do empréstimo (€)
     * @param float|null $acquisitionValue valor de aquisição (€) — para IMT/Selo
     * @param int        $years            prazo (anos)
     * @param float|null $lifeInsurance    prémio mensal do seguro de vida (€) ou
     *                                     null quando a cotação não está disponível
     * @return array<int, array<string, mixed>>
     */
    public function buildScenarios(float $loanAmount, ?float $acquisitionValue, int $years, ?float $lifeInsurance): array
    {
        $rates = config('credit_simulator.rates');
        $onetime = config('credit_simulator.onetime');
        $months = $years * 12;
        $taxes = self::deedTaxes($loanAmount, $acquisitionValue, $years);

        $fmtPct = fn (float $p) => number_format($p, 2, ',', '.');

        $tanVar6 = $rates['euribor_6m'] + $rates['spread'];
        $tanVar12 = $rates['euribor_12m'] + $rates['spread'];

        $definitions = [
            [
                'type' => 'variavel_6m',
                'tan' => $tanVar6,
                'estrutura' => sprintf(
                    'Euribor 6M (%s%%) + spread %s%% — a prestação é revista a cada 6 meses conforme a Euribor em vigor.',
                    $fmtPct($rates['euribor_6m']),
                    $fmtPct($rates['spread'])
                ),
            ],
            [
                'type' => 'variavel_12m',
                'tan' => $tanVar12,
                'estrutura' => sprintf(
                    'Euribor 12M (%s%%) + spread %s%% — a prestação é revista a cada 12 meses conforme a Euribor em vigor.',
                    $fmtPct($rates['euribor_12m']),
                    $fmtPct($rates['spread'])
                ),
            ],
            [
                'type' => 'mista',
                'tan' => $rates['mista_tan_fixa'],
                'estrutura' => sprintf(
                    'Fixa %s%% nos primeiros %d anos; depois Euribor 6M + spread %s%%, conforme a Euribor em vigor nessa data.',
                    $fmtPct($rates['mista_tan_fixa']),
                    $rates['mista_anos_fixos'],
                    $fmtPct($rates['spread'])
                ),
            ],
            [
                'type' => 'fixa',
                'tan' => $rates['fixa_tan'],
                'estrutura' => sprintf('Taxa fixa %s%% durante todo o prazo — a prestação não varia.', $fmtPct($rates['fixa_tan'])),
            ],
        ];

        $money = fn (float $v) => number_format($v, 2, ',', '.');

        return array_map(function (array $def) use ($loanAmount, $acquisitionValue, $years, $months, $taxes, $onetime, $lifeInsurance, $rates, $money, $fmtPct) {
            $prestacao = self::annuityPayment($loanAmount, $def['tan'], $months);

            return [
                'type' => $def['type'],
                'name' => '',
                'tan' => $def['tan'],
                'prestacao' => $prestacao,
                'banks' => [[
                    'bank_name' => self::COLUMN_LABEL,
                    'valor_aquisicao' => $acquisitionValue ? $money($acquisitionValue) : '',
                    'loan_amount' => $money($loanAmount),
                    'prestacao' => $money($prestacao),
                    'duracao' => (string) $years,
                    'seguro_vida' => $lifeInsurance !== null ? $money($lifeInsurance) : '',
                    'seguro_vida_fonte' => $lifeInsurance !== null ? 'simulador_lf' : '',
                    'multirriscos' => '',
                    'outras_obrigacoes' => $money($onetime['custos_contratuais']),
                    'custos_operacao' => $money($onetime['dpa']),
                    'impostos_escritura' => $money($taxes),
                    'spread' => $def['type'] === 'fixa' ? '' : $fmtPct($rates['spread']).'%',
                    'euribor' => $fmtPct($def['tan']).'%',
                    'estrutura_taxa' => $def['estrutura'],
                ]],
            ];
        }, $definitions);
    }
}
