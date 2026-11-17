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
     * LF-1163 — proveniência de uma célula «Impostos de escritura» do Mapa de
     * Simulações calculada com deedTaxesBreakdown() (e não escrita à mão).
     * Espelho de SIM_TAX_SOURCE_CALCULATED em resources/js/lib/simulationMap.js.
     */
    public const DEED_TAXES_SOURCE = 'calculado_lf';

    // LF-14 — tipo de financiamento. O cálculo dos impostos da ESCRITURA varia:
    //  - aquisição: paga IMT + Selo verba 1.1 sobre o valor de aquisição;
    //  - transferência (mudança de banco) e medida 100%: NÃO há compra de imóvel
    //    a tributar, logo não há IMT nem Selo da aquisição (decisão LF: na medida
    //    100% ficam de fora exatamente os dois impostos da compra). O Selo do
    //    CRÉDITO (verba 17.1, sobre o capital mutuado) e os custos de escritura
    //    continuam em todos os tipos.
    public const FINANCING_ACQUISITION = 'aquisicao';
    public const FINANCING_TRANSFER = 'transferencia';
    public const FINANCING_MEASURE_100 = 'medida_100';

    /**
     * LF-100235 — acima desta percentagem a taxa de esforço passa a mostrar-se
     * como «> 1.000%». Ver effortRateLabel().
     */
    public const EFFORT_RATE_DISPLAY_CAP_PCT = 1000.0;

    /**
     * LF-100280 — PORQUÊ não entraram impostos da compra neste cenário.
     *
     * O booleano sozinho não chega, e a revisão do #349 mostrou porquê: são
     * dois casos com consequências opostas para o cliente, e a página dizia a
     * frase de um deles aos dois.
     *
     *  - SEM_COMPRA: transferência (ou medida 100%) — não há compra de imóvel a
     *    tributar, e dizê-lo é correto.
     *  - SEM_VALOR: é uma AQUISIÇÃO, mas o valor de aquisição não foi indicado
     *    (o campo é opcional). Não há número para estimar o IMT — mas a compra
     *    existe e o imposto é devido. Dizer «não há compra a tributar» a este
     *    cliente é uma afirmação sobre a OBRIGAÇÃO FISCAL dele, não sobre o
     *    número, e é falsa.
     *
     * `null` = não se afirma nada, e a página mostra a ressalva completa do IMT.
     * É o lado seguro: avisar a mais sobre um imposto que existe é inofensivo;
     * negar um que existe não é.
     */
    public const NO_ACQUISITION_TAXES_NO_PURCHASE = 'sem_compra';
    public const NO_ACQUISITION_TAXES_NO_VALUE = 'sem_valor';

    /** @return array<int, string> */
    public static function financingTypes(): array
    {
        return [self::FINANCING_ACQUISITION, self::FINANCING_TRANSFER, self::FINANCING_MEASURE_100];
    }

    /** Só a aquisição paga os impostos da compra (IMT + Selo verba 1.1). */
    public static function paysAcquisitionTaxes(string $financingType): bool
    {
        return $financingType === self::FINANCING_ACQUISITION;
    }

    /**
     * LF-100235 — os rótulos PT dos tipos de financiamento, numa só definição.
     *
     * São mostrados em três sítios (o seletor dos dois simuladores, a página de
     * resultados pública e o cartão da lead no Centro de Leads); escritos à mão
     * em cada um, um dia o cliente escolhe «Medida 100%» e a Gestora lê outra
     * coisa. Ver financingTypeOptions() para a lista que o frontend consome.
     *
     * @return array<string, string>
     */
    public static function financingTypeLabels(): array
    {
        return [
            self::FINANCING_ACQUISITION => 'Aquisição',
            self::FINANCING_TRANSFER => 'Transferência (mudança de banco)',
            self::FINANCING_MEASURE_100 => 'Medida 100%',
        ];
    }

    /** O rótulo PT de um tipo de financiamento (o do tipo desconhecido é ele próprio). */
    public static function financingTypeLabel(?string $financingType): string
    {
        $type = $financingType ?: self::FINANCING_ACQUISITION;

        return self::financingTypeLabels()[$type] ?? $type;
    }

    /** @return array<int, array<string, string>> `[['value' => …, 'label' => …], …]` */
    public static function financingTypeOptions(): array
    {
        $options = [];
        foreach (self::financingTypeLabels() as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return $options;
    }

    /**
     * LF-1726 — o prazo máximo (anos) que os simuladores de crédito aceitam:
     * `credit_simulator.max_term_years` (40 por omissão, também quando o valor
     * é ilegível), nunca acima do teto do segurador.
     */
    public static function maxTermYears(): int
    {
        $configured = (int) config('credit_simulator.max_term_years', 40);
        if ($configured < 1) {
            // Valor ilegível no ambiente (ex.: gralha → 0): o padrão, nunca «1 ano».
            $configured = 40;
        }

        return max(1, min(\App\Services\Insurance\RealVidaHabitacaoSimulator::MAX_TERM_YEARS, $configured));
    }

    /**
     * LF-14 — prazo máximo (anos) para o crédito estar pago à idade limite,
     * partindo da idade ATUAL do proponente MAIS VELHO (decisão LF): dois
     * titulares com 40 e 55 → manda o de 55, e o máximo é `maxAge − 55`.
     *
     * Devolve 0 quando já não há prazo possível (proponente com a idade limite
     * ou mais); o chamador limita ainda pelo teto do segurador e pelo piso do
     * crédito à habitação. Datas vazias/inválidas são ignoradas; sem nenhuma
     * data válida, o limite de idade não se aplica e devolve `$ceiling`.
     *
     * LF-100235 — ignorar a data ilegível é o lado seguro APENAS porque
     * `birth_date_1` é obrigatória e validada (`required|date|before:today`) em
     * CreditSimulatorController::simulationRules(): uma data que aqui não conta
     * faz o pedido inteiro falhar ali, e nenhuma simulação passa sem a regra da
     * idade ter corrido sobre uma data boa. Se um dia a data deixar de ser
     * obrigatória, esta função passa a deixar passar qualquer prazo — é o que o
     * teste `birth_date_1 continua obrigatória` guarda.
     *
     * @param  array<int, ?string>  $birthDates
     */
    public static function maxTermYearsByAge(array $birthDates, int $maxAgeAtPayoff, int $ceiling): int
    {
        $oldestAge = self::oldestAgeOf($birthDates);

        if ($oldestAge === null) {
            return $ceiling;
        }

        return max(0, min($ceiling, $maxAgeAtPayoff - $oldestAge));
    }

    /**
     * LF-100235 — «com esta idade não há prazo nenhum que sirva».
     *
     * O máximo pela idade cai ABAIXO do piso do crédito à habitação: não é um
     * prazo a corrigir, é a ausência de qualquer prazo válido. É o que faz a
     * mensagem dizer «não é possível simular» em vez de «o prazo máximo é de 0
     * anos», que manda a pessoa procurar um número que não existe.
     *
     * Tem nome próprio para a DECISÃO ter um só dono: a validação do controlador
     * chama-a, e o teste dos casos partilhados com o JS
     * (tests/fixtures/credit_term_by_age_cases.json) afirma-a sobre ESTA função
     * e não sobre uma cópia da conta escrita no próprio teste — senão o ficheiro
     * que diz garantir a paridade estaria a comparar-se a si mesmo.
     */
    public static function ageMakesSimulationImpossible(int $maxTermByAge, int $minTermYears): bool
    {
        return $maxTermByAge < $minTermYears;
    }

    /**
     * LF-100235 — a idade (anos completos) do proponente MAIS VELHO de entre as
     * datas legíveis; null quando nenhuma o é.
     *
     * Vive à parte de maxTermYearsByAge() porque a MENSAGEM precisa da idade em
     * bruto: `maxTermYearsByAge` corta o resultado em 0 (não há prazos
     * negativos), e a mensagem que dizia «sobrariam 0 anos» a quem tem 76 estava
     * a arredondar a verdade — sobram −1.
     *
     * @param  array<int, ?string>  $birthDates
     */
    public static function oldestAgeOf(array $birthDates): ?int
    {
        $oldestAge = null;
        foreach ($birthDates as $birthDate) {
            if (! $birthDate || ! is_string($birthDate)) {
                continue;
            }
            try {
                // Anos COMPLETOS: o diffInYears do Carbon devolve um float (as
                // horas desde a meia-noite da data), e sem truncar aqui o
                // `maxAge − idade` acabava a perder um ano no cast final a int.
                $age = (int) \Carbon\Carbon::parse($birthDate)->diffInYears(now());
            } catch (\Throwable $e) {
                continue;
            }
            // Uma data no FUTURO não é uma idade negativa — seria uma idade
            // negativa a ALARGAR o prazo máximo para lá do limite de idade
            // (com "nasce daqui a 5 anos", 75 − (−5) = 80). Trata-se como
            // ilegível: a validação recusa-a à parte (`before:today`).
            //
            // A guarda é INOBSERVÁVEL com os valores de hoje (75 − negativo
            // excede sempre o teto do segurador, 57) — é o teste
            // `maxTermYearsByAge([$futuro], 75, 200)` que a pinta de vermelho
            // quando alguém a apaga. Ver a revisão do #348 (mutação M7).
            if ($age < 0) {
                continue;
            }
            $oldestAge = $oldestAge === null ? $age : max($oldestAge, $age);
        }

        return $oldestAge;
    }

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
        return self::imtWith(config('credit_simulator.imt_hpp_continente'), $acquisitionValue);
    }

    /**
     * O MESMO algoritmo, aplicado a uma tabela arbitrária.
     *
     * Existe para a pré-visualização do backoffice (M-B): quem edita a tabela
     * vê o IMT que a tabela PROPOSTA produziria, lado a lado com o da tabela em
     * vigor, antes de guardar. Se a pré-visualização usasse uma segunda cópia
     * do algoritmo, deixaria de provar seja o que for — por isso é esta função
     * que ambos os caminhos chamam.
     *
     * @param  array<int, array{limit: ?float, rate: float, abate: ?float}>  $brackets
     */
    public static function imtWith(array $brackets, float $acquisitionValue): float
    {
        if ($acquisitionValue <= 0) {
            return 0.0;
        }
        foreach ($brackets as $bracket) {
            $limit = $bracket['limit'] ?? null;
            if ($limit !== null && $acquisitionValue > $limit) {
                continue;
            }
            $imt = $acquisitionValue * ($bracket['rate'] ?? 0) / 100;
            if (($bracket['abate'] ?? null) !== null) {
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
    public static function deedTaxesBreakdown(
        float $loanAmount,
        ?float $acquisitionValue,
        int $years,
        string $financingType = self::FINANCING_ACQUISITION
    ): array {
        $selo = config('credit_simulator.selo');
        $parts = ['imt' => 0.0, 'selo_aquisicao' => 0.0, 'selo_credito' => 0.0];

        // LF-14 — numa transferência ou na medida 100% não há compra a tributar:
        // nem IMT nem Selo verba 1.1, mesmo que um valor de aquisição venha
        // preenchido (a medida 100% financia a compra, mas esses impostos ficam
        // de fora do cálculo). O Selo do crédito, abaixo, mantém-se.
        if ($acquisitionValue !== null && $acquisitionValue > 0 && self::paysAcquisitionTaxes($financingType)) {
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
     * fluxos impossíveis) — a página mostra uma explicação em vez de um número
     * inventado (M-D) e nunca "0,0%" (L-B).
     *
     * ARREDONDAMENTO (M-C): o Anexo I manda arredondar À DÉCIMA, e é aqui que
     * isso acontece — uma só vez. A versão anterior arredondava a duas casas
     * aqui e o React voltava a arredondar à décima com `toFixed(1)`; o
     * arredondamento duplo divergia da lei em 353 combinações realistas
     * (4,1466% → a lei diz 4,1%, saía 4,2%).
     *
     * @param  float  $loanAmount      capital mutuado (€)
     * @param  float  $monthlyPayment  prestação de capital e juros (€)
     * @param  int    $months          número de prestações
     * @param  float  $upfrontCharges  encargos pagos no início (€)
     * @param  float  $monthlyCharges  encargos mensais recorrentes (€)
     * @return float|null              TAEG em percentagem, à décima (ex.: 4.9)
     */
    public static function taeg(
        float $loanAmount,
        float $monthlyPayment,
        int $months,
        float $upfrontCharges = 0.0,
        float $monthlyCharges = 0.0
    ): ?float {
        return self::taegFromPhases(
            $loanAmount,
            [['payment' => $monthlyPayment, 'months' => $months]],
            $upfrontCharges,
            $monthlyCharges
        );
    }

    /**
     * A TAEG de um plano com prestação em FASES (H-C).
     *
     * A taxa mista não tem uma prestação só: os primeiros anos correm à taxa
     * fixa e o resto do prazo à taxa variável. Descontar 360 prestações da taxa
     * fixa — o que a versão anterior fazia — dava uma TAEG estruturalmente
     * subestimada (medido: 3,4% na mista contra 4,0% na variável 6M, para dois
     * créditos economicamente quase iguais a partir do 3.º ano), e um
     * consumidor a comparar separadores era empurrado para a mista por um
     * número que não descrevia o crédito.
     *
     * O Anexo I resolve isto explicitamente: quando a taxa é variável, a TAEG
     * calcula-se no pressuposto de que a taxa em vigor à data se MANTÉM até ao
     * fim. Não colide com a regra D2 (20/08): D2 proíbe MOSTRAR uma prestação
     * futura projetada — e continuamos a não mostrar nenhuma, a prestação
     * apresentada é sempre a do período inicial. A TAEG é outra coisa: uma
     * figura única, definida por lei, cuja definição obriga a projetar a taxa
     * corrente. Esconder essa projeção do cálculo não cumpre D2, deforma a TAEG.
     *
     * @param  array<int, array{payment: float, months: int}>  $phases  fases consecutivas
     */
    public static function taegFromPhases(
        float $loanAmount,
        array $phases,
        float $upfrontCharges = 0.0,
        float $monthlyCharges = 0.0
    ): ?float {
        $net = $loanAmount - $upfrontCharges;
        $months = 0;
        $totalPaid = 0.0;
        $flows = [];

        foreach ($phases as $phase) {
            $n = (int) $phase['months'];
            $payment = (float) $phase['payment'] + $monthlyCharges;
            if ($n <= 0 || $payment <= 0) {
                continue;
            }
            $flows[] = ['payment' => $payment, 'months' => $n, 'offset' => $months];
            $months += $n;
            $totalPaid += $payment * $n;
        }

        if ($net <= 0 || $months <= 0 || $flows === []) {
            return null;
        }
        // Sem custo total do crédito não há taxa a encontrar.
        if ($totalPaid <= $net) {
            return null;
        }

        // f(i) = valor atual dos pagamentos − líquido recebido. Cada fase é uma
        // anuidade diferida: soma de funções estritamente decrescentes em i,
        // logo f é decrescente e a raiz é única (a bisseção continua válida).
        $f = function (float $i) use ($flows, $net, $totalPaid): float {
            if ($i < 1e-12) {
                return $totalPaid - $net;
            }
            $pv = 0.0;
            foreach ($flows as $flow) {
                $annuity = $flow['payment'] * (1 - pow(1 + $i, -$flow['months'])) / $i;
                $pv += $annuity * pow(1 + $i, -$flow['offset']);
            }

            return $pv - $net;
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

        // L-B — a página promete "nunca 0%". Um plano cujo custo total do
        // crédito é só o cêntimo do arredondamento da prestação dá uma taxa que
        // arredonda a 0,0: isso não é uma TAEG de zero, é a ausência de TAEG.
        $taeg = round((pow(1 + $i, 12) - 1) * 100, 1);

        return $taeg > 0 ? $taeg : null;
    }

    /**
     * Capital em dívida depois de `$paid` prestações de um plano francês.
     * Usado pela TAEG da taxa mista para saber o que sobra para amortizar à
     * taxa variável quando o período fixo termina.
     */
    public static function remainingBalance(float $principal, float $tanPct, float $payment, int $paid): float
    {
        if ($paid <= 0) {
            return $principal;
        }
        $i = ($tanPct / 100) / 12;
        if (abs($i) < 1e-12) {
            return max(0.0, $principal - $payment * $paid);
        }
        $growth = pow(1 + $i, $paid);

        return max(0.0, $principal * $growth - $payment * ($growth - 1) / $i);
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
    public static function deedTaxes(
        float $loanAmount,
        ?float $acquisitionValue,
        int $years,
        string $financingType = self::FINANCING_ACQUISITION
    ): float {
        return round(array_sum(self::deedTaxesBreakdown($loanAmount, $acquisitionValue, $years, $financingType)), 2);
    }

    /**
     * LF-1163 — os impostos de escritura com os PRESSUPOSTOS por extenso, para
     * quem os mostra a uma pessoa: a célula do Mapa de Simulações e a Mida.
     *
     * É deedTaxesBreakdown() — a mesma tabela de IMT e as mesmas taxas de Selo
     * que o simulador público usa, lidas de Administração → Simulador de
     * Crédito (apply()). Nenhuma segunda tabela. O que o simulador não modela
     * (2.ª habitação, IMT Jovem, Açores/Madeira) fica dito nos pressupostos.
     *
     * @return array{total: float, imt: float, selo_aquisicao: float, selo_credito: float, assumptions: array<int, string>, estimated: bool}
     */
    public static function deedTaxesQuote(
        float $loanAmount,
        ?float $acquisitionValue,
        int $years,
        string $financingType = self::FINANCING_ACQUISITION
    ): array {
        CreditSimulatorSettings::apply();

        $parts = self::deedTaxesBreakdown($loanAmount, $acquisitionValue, $years, $financingType);
        $selo = config('credit_simulator.selo');
        $creditPct = $years >= 5 ? $selo['credito_pct_5_ou_mais_anos'] : $selo['credito_pct_ate_5_anos'];

        $assumptions = [];
        if ($financingType === self::FINANCING_MEASURE_100) {
            // Há compra, mas a decisão da L&F (LF-14) tira-lhe os dois impostos.
            $assumptions[] = self::financingTypeLabel($financingType) . ': sem IMT nem Imposto do Selo da aquisição, só o Imposto do Selo sobre o crédito.';
        } elseif (! self::paysAcquisitionTaxes($financingType)) {
            $assumptions[] = self::financingTypeLabel($financingType) . ': sem compra a tributar, só o Imposto do Selo sobre o crédito.';
        } elseif ($acquisitionValue === null || $acquisitionValue <= 0) {
            $assumptions[] = 'Sem valor de aquisição: só o Imposto do Selo sobre o crédito.';
        } else {
            $assumptions[] = 'IMT de habitação própria e permanente, Continente (2.ª habitação, IMT Jovem e regiões autónomas não considerados).';
            $assumptions[] = 'Imposto do Selo de ' . self::fmtPct((float) $selo['aquisicao_pct']) . '% sobre a aquisição.';
        }
        if ($loanAmount > 0 && $years > 0) {
            $assumptions[] = 'Imposto do Selo de ' . self::fmtPct((float) $creditPct) . '% sobre o crédito (prazo de ' . $years . ' anos).';
        }

        return [
            'total' => round(array_sum($parts), 2),
            'imt' => round($parts['imt'], 2),
            'selo_aquisicao' => round($parts['selo_aquisicao'], 2),
            'selo_credito' => round($parts['selo_credito'], 2),
            'assumptions' => $assumptions,
            // Enquanto a L&F não confirmar a tabela em vigor, é uma estimativa.
            'estimated' => ! CreditSimulatorSettings::confirmationHolds(),
        ];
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
                // H-C — a TAEG da mista corre em duas fases: `tan` durante o
                // período fixo, depois a taxa variável CORRENTE (Euribor 6M +
                // spread) até ao fim. Estes dois campos existem só para a TAEG;
                // a prestação apresentada continua a ser a do período inicial.
                'taeg_fixed_months' => max(0, (int) $rates['mista_anos_fixos']) * 12,
                'taeg_variable_tan' => $tanVar6,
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
    public function buildScenarios(
        float $loanAmount,
        ?float $acquisitionValue,
        int $years,
        float|array|null $lifeInsurance,
        string $financingType = self::FINANCING_ACQUISITION,
        ?float $monthlyIncome = null
    ): array {
        $onetime = config('credit_simulator.onetime');
        $months = $years * 12;
        $breakdown = self::deedTaxesBreakdown($loanAmount, $acquisitionValue, $years, $financingType);
        $taxes = round(array_sum($breakdown), 2);
        $taegUpfront = self::taegUpfrontCharges($breakdown, $onetime);
        $taegChargesLife = (bool) (config('credit_simulator.taeg_charges.seguro_vida') ?? false);
        // LF-14 — taxa de esforço (só quando há rendimento, i.e. simulador
        // interno da GC): prestação ÷ rendimento mensal dos tomadores. É por
        // cenário, porque cada tipo de taxa tem a sua prestação. O limite (45%)
        // não bloqueia — assinala-se a vermelho no frontend (decisão LF).
        $effortLimit = (float) config('credit_simulator.max_effort_rate_pct', 45);
        $hasIncome = $monthlyIncome !== null && $monthlyIncome > 0;
        // LF-100235 — rendimento ESCRITO como 0 (≠ campo vazio). A taxa de
        // esforço não existe, mas a linha não pode desaparecer em silêncio:
        // é o mesmo defeito que o M-D corrigiu na TAEG — dizer porquê.
        $incomeIsZero = $monthlyIncome !== null && $monthlyIncome <= 0;
        // LF-100235 — numa transferência/medida 100% o breakdown já traz o IMT
        // e o Selo da aquisição a ZERO, logo não entram na TAEG. A FRASE é que
        // continuava a anunciá-los. Mesmo remédio do M-A para o seguro de vida:
        // a nota descreve o que ENTROU no cálculo deste cenário.
        //
        // LF-100280 — o nome mudou de `...InTaeg` para `...InScenario` porque a
        // pergunta não é da TAEG, é do CENÁRIO: «os impostos da COMPRA entraram
        // nestes impostos de escritura?». A TAEG era só o primeiro a precisar da
        // resposta; a validação em browser encontrou uma segunda frase a fazer a
        // mesma afirmação sem a fazer (o aviso de estimativa do IMT). A resposta
        // passa a ir no payload, para que nenhuma terceira frase tenha de a
        // adivinhar a partir do tipo de financiamento.
        //
        // A SOMA é deliberada e não estética: o primeiro escalão da tabela em
        // vigor é 0% até 106 346 €, por isso `imt > 0` sozinho teria suprimido a
        // ressalva em TODAS as compras abaixo desse valor (uma compra de
        // 100 000 € tem imt = 0,00 e selo_aquisicao = 800,00). Soma de dois
        // não-negativos só é zero quando ambos são zero. Não trocar por um `||`
        // sobre uma das parcelas.
        $acquisitionTaxesInScenario = ($breakdown['imt'] + $breakdown['selo_aquisicao']) > 0;

        // LF-100280 — e PORQUÊ, quando não entraram. Ver as constantes: a mesma
        // origem, um campo a mais, nenhum segundo mecanismo. O servidor é o
        // único sítio onde as duas coisas se sabem ao mesmo tempo (o tipo de
        // financiamento e o valor de aquisição); no componente uma transferência
        // e uma aquisição sem valor são indistinguíveis, porque as duas deixam o
        // campo vazio.
        $acquisitionValueGiven = $acquisitionValue !== null && $acquisitionValue > 0;
        $acquisitionTaxesReason = match (true) {
            $acquisitionTaxesInScenario => null,
            ! self::paysAcquisitionTaxes($financingType) => self::NO_ACQUISITION_TAXES_NO_PURCHASE,
            ! $acquisitionValueGiven => self::NO_ACQUISITION_TAXES_NO_VALUE,
            // Uma compra COM valor cujos impostos deram zero (só possível com a
            // configuração alterada). Não se afirma nada: fica a ressalva
            // completa, que é sempre verdadeira para quem compra.
            default => null,
        };

        $money = fn (float $v) => number_format($v, 2, ',', '.');

        return array_map(function (array $def) use ($loanAmount, $acquisitionValue, $years, $months, $taxes, $onetime, $lifeInsurance, $money, $taegUpfront, $taegChargesLife, $hasIncome, $incomeIsZero, $monthlyIncome, $effortLimit, $acquisitionTaxesInScenario, $acquisitionTaxesReason) {
            $prestacao = self::annuityPayment($loanAmount, $def['tan'], $months);
            $life = is_array($lifeInsurance) ? ($lifeInsurance[$def['type']] ?? null) : $lifeInsurance;
            $life = is_numeric($life) ? (float) $life : null;

            // LF-14 — taxa de esforço sobre a prestação do crédito (o seguro de
            // vida não entra: pode faltar por o segurador estar em baixo, e o
            // esforço não pode oscilar com isso). null quando não há rendimento.
            $effortRate = $hasIncome ? round($prestacao / $monthlyIncome * 100, 1) : null;

            // M-A — o prémio só entra na TAEG deste cenário se a cotação DESTE
            // cenário existir. A cotação é por cenário e pode falhar em uns e
            // não noutros, por isso a resposta é por cenário — não a bandeira
            // global, que fica falsa assim que UM cenário tenha prémio.
            $lifeInTaeg = $taegChargesLife && $life !== null;

            // A TAEG é calculada por cenário: cada tipo de taxa tem a sua TAN,
            // a sua prestação e o seu prémio de seguro. H-C: a mista corre em
            // duas fases.
            $taeg = self::taegFromPhases(
                $loanAmount,
                self::taegPaymentPhases($def, $loanAmount, $months, $prestacao),
                $taegUpfront,
                $lifeInTaeg ? $life : 0.0
            );

            return [
                'type' => $def['type'],
                'name' => '',
                'tan' => $def['tan'],
                'prestacao' => $prestacao,
                'taeg' => $taeg,
                // M-A — a frase "a TAEG inclui …" passa a descrever o que
                // ENTROU no cálculo deste cenário, não o que está ligado na
                // configuração. Antes a página podia dizer "inclui seguro de
                // vida" sobre uma TAEG calculada sem prémio nenhum.
                'taeg_includes' => CreditSimulatorSettings::taegChargeLabels($lifeInTaeg, $acquisitionTaxesInScenario),
                // LF-100280 — o IMT e o Selo da aquisição ENTRARAM nestes
                // impostos de escritura? Numa transferência ou medida 100% não
                // há compra a tributar e os dois vêm a zero, ficando só o Selo
                // do CRÉDITO. Vai no payload porque é uma pergunta que a página
                // faz mais do que uma vez — a nota da TAEG e o aviso de que os
                // impostos são estimativas — e nenhuma das duas a deve responder
                // a partir do tipo de financiamento: a pergunta é sobre o que
                // entrou na conta, não sobre o rótulo do produto.
                'impostos_aquisicao_incluidos' => $acquisitionTaxesInScenario,
                // LF-100280 — o motivo, quando não entraram. Ver as constantes.
                'impostos_aquisicao_motivo' => $acquisitionTaxesReason,
                // M-D — quando não há TAEG, dizer porquê em vez de a linha
                // simplesmente desaparecer.
                'taeg_note' => $taeg === null
                    ? self::taegUnavailableNote($loanAmount, $taegUpfront)
                    : null,
                // LF-14 — taxa de esforço deste cenário (null no público, onde
                // não se pede rendimento). `excede` diz se passa o limite dos
                // 45%; a página mostra na mesma, a vermelho.
                'taxa_esforco' => $effortRate,
                'taxa_esforco_excede' => $effortRate !== null && $effortRate > $effortLimit,
                'taxa_esforco_limite' => $effortLimit,
                // LF-100235 — o número TAL COMO se escreve. Com 0,01 € de
                // rendimento a percentagem verdadeira é 9 156 700%, que só
                // parece uma avaria: acima de 1 000% o valor exato não informa
                // ninguém e a frase «acima de 45%» já diz o que interessa.
                'taxa_esforco_label' => self::effortRateLabel($effortRate),
                // Rendimento escrito a 0 — sem taxa de esforço, mas dito.
                'taxa_esforco_nota' => $incomeIsZero
                    ? 'Sem taxa de esforço: o rendimento indicado é 0 €.'
                    : null,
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

    /**
     * LF-100235 — a taxa de esforço COMO SE ESCREVE (pt-PT), ou null quando não
     * há rendimento.
     *
     * Acima de 1 000% o número deixa de informar: é o que sai de um rendimento
     * de 0,01 € e lê-se como uma avaria do simulador, não como um aviso. O
     * limite (45%) e a caixa vermelha continuam a dizer tudo o que a Gestora
     * precisa de saber.
     */
    public static function effortRateLabel(?float $effortRate): ?string
    {
        if ($effortRate === null) {
            return null;
        }

        if ($effortRate >= self::EFFORT_RATE_DISPLAY_CAP_PCT) {
            return '> '.number_format(self::EFFORT_RATE_DISPLAY_CAP_PCT, 0, ',', '.').'%';
        }

        return number_format($effortRate, 1, ',', '.').'%';
    }

    /**
     * H-C — as fases de prestação que a TAEG desconta.
     *
     * Um cenário normal tem uma fase (a prestação do plano, do princípio ao
     * fim). A taxa mista tem duas: a prestação do período fixo e, a partir daí,
     * a prestação que amortiza o capital ainda em dívida à taxa variável
     * corrente. Se o período fixo cobrir o prazo todo (mista de 30 anos fixos
     * num crédito a 20), volta a haver uma só fase.
     *
     * @param  array<string, mixed>  $def  um cenário de scenarioDefinitions()
     * @return array<int, array{payment: float, months: int}>
     */
    public static function taegPaymentPhases(array $def, float $loanAmount, int $months, ?float $payment = null): array
    {
        $payment ??= self::annuityPayment($loanAmount, (float) $def['tan'], $months);
        $single = [['payment' => $payment, 'months' => $months]];

        $fixedMonths = (int) ($def['taeg_fixed_months'] ?? 0);
        $variableTan = $def['taeg_variable_tan'] ?? null;

        if ($fixedMonths <= 0 || $variableTan === null || $fixedMonths >= $months) {
            return $single;
        }

        $balance = self::remainingBalance($loanAmount, (float) $def['tan'], $payment, $fixedMonths);
        $remainingMonths = $months - $fixedMonths;
        $secondPayment = self::annuityPayment($balance, (float) $variableTan, $remainingMonths);

        if ($secondPayment <= 0) {
            return $single;
        }

        return [
            ['payment' => $payment, 'months' => $fixedMonths],
            ['payment' => $secondPayment, 'months' => $remainingMonths],
        ];
    }

    /**
     * M-D — a razão, em português, por que não há TAEG a mostrar.
     *
     * O caso alcançável a partir da página: com "IMT e Selo da aquisição"
     * ligados nos encargos, um empréstimo pequeno sobre um imóvel caro tem
     * encargos iniciais maiores do que o capital, o líquido recebido fica
     * negativo e a equação da TAEG deixa de ter solução. Antes a linha
     * desaparecia sem uma palavra.
     */
    private static function taegUnavailableNote(float $loanAmount, float $upfrontCharges): string
    {
        if ($upfrontCharges >= $loanAmount) {
            return 'Não é possível apresentar a TAEG nesta simulação: os encargos incluídos no cálculo '
                .'(nomeadamente os impostos da aquisição) igualam ou ultrapassam o montante financiado. '
                .'Fale connosco para uma análise ajustada ao seu caso.';
        }

        return 'Não é possível apresentar a TAEG nesta simulação com os pressupostos usados. '
            .'Fale connosco para uma análise ajustada ao seu caso.';
    }
}
