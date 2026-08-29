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
     * Os impostos de escritura DECOMPOSTOS. Existe para a TAEG: a lei separa
     * os encargos do CRÉDITO (Selo verba 17.1 sobre o capital mutuado) dos
     * custos da AQUISIÇÃO do imóvel (IMT e Selo verba 1.1), que se pagam com
     * ou sem crédito. deedTaxes() continua a devolver a soma — o número que a
     * linha "Impostos de escritura" do mapa mostra é exatamente o mesmo.
     *
     * @return array{imt: float, selo_aquisicao: float, selo_credito: float}
     */
    public static function deedTaxesBreakdown(float $loanAmount, ?float $acquisitionValue, int $years): array
    {
        $selo = config('credit_simulator.selo');
        $parts = ['imt' => 0.0, 'selo_aquisicao' => 0.0, 'selo_credito' => 0.0];

        if ($acquisitionValue !== null && $acquisitionValue > 0) {
            $parts['imt'] = self::imt($acquisitionValue);
            $parts['selo_aquisicao'] = $acquisitionValue * $selo['aquisicao_pct'] / 100;
        }
        if ($loanAmount > 0 && $years > 0) {
            $creditPct = $years >= 5
                ? $selo['credito_pct_5_ou_mais_anos']
                : $selo['credito_pct_ate_5_anos'];
            $parts['selo_credito'] = $loanAmount * $creditPct / 100;
        }

        return $parts;
    }

    /**
     * TAEG — Taxa Anual de Encargos Efetiva Global.
     *
     * É CALCULADA, nunca escrita à mão: é a taxa que iguala, na data do
     * contrato, o valor atual do que o consumidor RECEBE ao valor atual do que
     * PAGA (DL 74-A/2017, Anexo I; DL 133/2009, Anexo I). Com um plano francês
     * de prestação constante os fluxos são:
     *
     *   t = 0        + capital − encargos iniciais incluídos
     *   t = 1..n     − (prestação + encargos mensais incluídos)
     *
     * Resolve-se em i (taxa MENSAL) a equação
     *
     *   (capital − encargos iniciais) = P · [1 − (1+i)^−n] / i
     *
     * por bisseção (o lado direito é estritamente decrescente em i, logo a raiz
     * é única), e converte-se para taxa anual efetiva: TAEG = (1+i)^12 − 1.
     *
     * Devolve null quando não há TAEG definida (sem encargos e sem juros, ou
     * fluxos impossíveis) — a página mostra a linha vazia em vez de um número
     * inventado.
     *
     * @param  float  $loanAmount      capital mutuado (€)
     * @param  float  $monthlyPayment  prestação de capital e juros (€)
     * @param  int    $months          número de prestações
     * @param  float  $upfrontCharges  encargos pagos no início (€)
     * @param  float  $monthlyCharges  encargos mensais recorrentes (€)
     * @return float|null              TAEG em percentagem (ex.: 4.87)
     */
    public static function taeg(
        float $loanAmount,
        float $monthlyPayment,
        int $months,
        float $upfrontCharges = 0.0,
        float $monthlyCharges = 0.0
    ): ?float {
        $net = $loanAmount - $upfrontCharges;
        $payment = $monthlyPayment + $monthlyCharges;

        if ($net <= 0 || $payment <= 0 || $months <= 0) {
            return null;
        }
        // Sem custo total do crédito não há taxa a encontrar.
        if ($payment * $months <= $net) {
            return null;
        }

        // f(i) = valor atual dos pagamentos − líquido recebido. Decrescente.
        $f = function (float $i) use ($payment, $months, $net): float {
            if ($i < 1e-12) {
                return $payment * $months - $net;
            }

            return $payment * (1 - pow(1 + $i, -$months)) / $i - $net;
        };

        $lo = 0.0;      // f(lo) > 0, garantido acima
        $hi = 1.0;      // 100 % ao mês — muito acima de qualquer caso real
        if ($f($hi) > 0) {
            return null; // fora do intervalo: não apresentamos TAEG
        }

        for ($k = 0; $k < 200; $k++) {
            $mid = ($lo + $hi) / 2;
            if ($f($mid) > 0) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }
        $i = ($lo + $hi) / 2;

        return round((pow(1 + $i, 12) - 1) * 100, 2);
    }

    /**
     * Encargos iniciais que entram na TAEG, conforme os visto/não-visto
     * configurados em `credit_simulator.taeg_charges`.
     *
     * @param  array{imt: float, selo_aquisicao: float, selo_credito: float}  $taxes
     */
    private static function taegUpfrontCharges(array $taxes, array $onetime): float
    {
        $charges = config('credit_simulator.taeg_charges', []);
        $total = 0.0;

        if ($charges['custos_contratuais'] ?? false) {
            $total += (float) $onetime['custos_contratuais'];
        }
        if ($charges['dpa'] ?? false) {
            $total += (float) $onetime['dpa'];
        }
        if ($charges['imposto_selo_credito'] ?? false) {
            $total += $taxes['selo_credito'];
        }
        if ($charges['impostos_aquisicao'] ?? false) {
            $total += $taxes['imt'] + $taxes['selo_aquisicao'];
        }

        return $total;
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
        return round(array_sum(self::deedTaxesBreakdown($loanAmount, $acquisitionValue, $years)), 2);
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
        $breakdown = self::deedTaxesBreakdown($loanAmount, $acquisitionValue, $years);
        $taxes = round(array_sum($breakdown), 2);
        $taegUpfront = self::taegUpfrontCharges($breakdown, $onetime);
        $taegChargesLife = (bool) (config('credit_simulator.taeg_charges.seguro_vida') ?? false);

        $money = fn (float $v) => number_format($v, 2, ',', '.');

        return array_map(function (array $def) use ($loanAmount, $acquisitionValue, $years, $months, $taxes, $onetime, $lifeInsurance, $money, $taegUpfront, $taegChargesLife) {
            $prestacao = self::annuityPayment($loanAmount, $def['tan'], $months);
            $life = is_array($lifeInsurance) ? ($lifeInsurance[$def['type']] ?? null) : $lifeInsurance;
            $life = is_numeric($life) ? (float) $life : null;

            // A TAEG é calculada por cenário: cada tipo de taxa tem a sua TAN,
            // a sua prestação e o seu prémio de seguro.
            $taeg = self::taeg(
                $loanAmount,
                $prestacao,
                $months,
                $taegUpfront,
                $taegChargesLife && $life !== null ? $life : 0.0
            );

            return [
                'type' => $def['type'],
                'name' => '',
                'tan' => $def['tan'],
                'prestacao' => $prestacao,
                'taeg' => $taeg,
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
