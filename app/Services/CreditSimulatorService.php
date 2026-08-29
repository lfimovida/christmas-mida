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
     * IMT — habitação própria e permanente, Continente (tabela em config).
     * ESTIMATIVA: a tabela de 2026 aguarda confirmação da L&F, e outros
     * regimes (2.ª habitação, IMT Jovem, Açores/Madeira) não são considerados.
     * O algoritmo (marginal por escalão com parcela a abater, taxa única no
     * topo) está fixado por testes; os VALORES não.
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
     *  - Selo verba 1.1 sobre o valor de aquisição (quando existe aquisição);
     *  - Selo sobre o capital mutuado, SEMPRE que há crédito: verba 17.1.2 em
     *    prazos inferiores a 5 anos, verba 17.1.3 de 5 anos em diante. Um
     *    crédito curto paga selo — a versão anterior devolvia 0 € abaixo de 5
     *    anos, o que subestimava a escritura.
     */
    public static function deedTaxes(float $loanAmount, ?float $acquisitionValue, int $years): float
    {
        $selo = config('credit_simulator.selo');
        $total = 0.0;
        if ($acquisitionValue !== null && $acquisitionValue > 0) {
            $total += self::imt($acquisitionValue);
            $total += $acquisitionValue * $selo['aquisicao_pct'] / 100;
        }
        if ($loanAmount > 0 && $years > 0) {
            $creditPct = $years >= 5
                ? $selo['credito_pct_5_ou_mais_anos']
                : $selo['credito_pct_ate_5_anos'];
            $total += $loanAmount * $creditPct / 100;
        }

        return round($total, 2);
    }

    /** Percentagem no formato PT do mapa ("3,65"). */
    private static function fmtPct(float $p): string
    {
        return number_format($p, 2, ',', '.');
    }

    /**
     * Os quatro cenários de taxa que o simulador produz, com a TAN e — o ponto
     * importante — o spread e a TAN que vão ser ESCRITOS nas linhas "Spread" e
     * "TAN" do mapa.
     *
     * Fonte única de verdade a dois clientes: buildScenarios() escreve estes
     * valores nas células, e CreditSimulatorController cota o seguro de vida
     * com EXATAMENTE os mesmos valores. É essa a correção do M-1: a cotação
     * pública passava spread/euribor a zero e uma única cotação era reutilizada
     * nos quatro cenários, pelo que o prémio divergia do que a GC obtém ao
     * clicar em "simular seguro" no mapa dela para os mesmos inputs. Agora o
     * par (spread, euribor) enviado ao segurador é o mesmo par que a GC enviaria
     * a partir deste mapa — e é um par por cenário, porque as quatro TAN são
     * diferentes.
     *
     * `spread` é null no cenário de taxa fixa (a célula "Spread" fica vazia,
     * como no mapa), e `euribor` é sempre a TAN do cenário: é isso que a linha
     * "TAN" do mapa transporta (SIM_RATE_ROWS: key "euribor", label "TAN").
     *
     * @return array<int, array{type:string, tan:float, spread:?float, euribor:float, estrutura:string}>
     */
    public static function scenarioDefinitions(): array
    {
        $rates = config('credit_simulator.rates');
        $spread = (float) $rates['spread'];

        $tanVar6 = $rates['euribor_6m'] + $spread;
        $tanVar12 = $rates['euribor_12m'] + $spread;

        return [
            [
                'type' => 'variavel_6m',
                'tan' => $tanVar6,
                'spread' => $spread,
                'euribor' => $tanVar6,
                'estrutura' => sprintf(
                    'Euribor 6M (%s%%) + spread %s%% — a prestação é revista a cada 6 meses conforme a Euribor em vigor.',
                    self::fmtPct($rates['euribor_6m']),
                    self::fmtPct($spread)
                ),
            ],
            [
                'type' => 'variavel_12m',
                'tan' => $tanVar12,
                'spread' => $spread,
                'euribor' => $tanVar12,
                'estrutura' => sprintf(
                    'Euribor 12M (%s%%) + spread %s%% — a prestação é revista a cada 12 meses conforme a Euribor em vigor.',
                    self::fmtPct($rates['euribor_12m']),
                    self::fmtPct($spread)
                ),
            ],
            [
                'type' => 'mista',
                'tan' => (float) $rates['mista_tan_fixa'],
                'spread' => $spread,
                'euribor' => (float) $rates['mista_tan_fixa'],
                'estrutura' => sprintf(
                    'Fixa %s%% nos primeiros %d anos; depois Euribor 6M + spread %s%%, conforme a Euribor em vigor nessa data.',
                    self::fmtPct($rates['mista_tan_fixa']),
                    $rates['mista_anos_fixos'],
                    self::fmtPct($spread)
                ),
            ],
            [
                'type' => 'fixa',
                'tan' => (float) $rates['fixa_tan'],
                'spread' => null,
                'euribor' => (float) $rates['fixa_tan'],
                'estrutura' => sprintf('Taxa fixa %s%% durante todo o prazo — a prestação não varia.', self::fmtPct($rates['fixa_tan'])),
            ],
        ];
    }

    /**
     * Constrói os cenários (variável 6M / variável 12M / mista / fixa) para os
     * inputs dados, no formato "backend scenario" que simulationMap.js já sabe
     * mapear (banks[] com uma coluna).
     *
     * @param float      $loanAmount       montante do empréstimo (€)
     * @param float|null $acquisitionValue valor de aquisição (€) — para IMT/Selo
     * @param int        $years            prazo (anos)
     * @param float|array<string, float|null>|null $lifeInsurance prémio mensal do
     *   seguro de vida (€): um float aplica-se a todos os cenários, um array
     *   traz o prémio POR TIPO de cenário (['fixa' => 24.10, ...]), e null (ou
     *   a ausência da chave) deixa a linha vazia — nunca 0,00 €.
     * @return array<int, array<string, mixed>>
     */
    public function buildScenarios(float $loanAmount, ?float $acquisitionValue, int $years, float|array|null $lifeInsurance): array
    {
        $onetime = config('credit_simulator.onetime');
        $months = $years * 12;
        $taxes = self::deedTaxes($loanAmount, $acquisitionValue, $years);

        $money = fn (float $v) => number_format($v, 2, ',', '.');

        return array_map(function (array $def) use ($loanAmount, $acquisitionValue, $years, $months, $taxes, $onetime, $lifeInsurance, $money) {
            $prestacao = self::annuityPayment($loanAmount, $def['tan'], $months);
            $life = is_array($lifeInsurance) ? ($lifeInsurance[$def['type']] ?? null) : $lifeInsurance;
            $life = is_numeric($life) ? (float) $life : null;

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
                    'seguro_vida' => $life !== null ? $money($life) : '',
                    'seguro_vida_fonte' => $life !== null ? 'simulador_lf' : '',
                    'multirriscos' => '',
                    'outras_obrigacoes' => $money($onetime['custos_contratuais']),
                    'custos_operacao' => $money($onetime['dpa']),
                    'impostos_escritura' => $money($taxes),
                    'spread' => $def['spread'] === null ? '' : self::fmtPct($def['spread']).'%',
                    'euribor' => self::fmtPct($def['euribor']).'%',
                    'estrutura_taxa' => $def['estrutura'],
                ]],
            ];
        }, self::scenarioDefinitions());
    }
}
