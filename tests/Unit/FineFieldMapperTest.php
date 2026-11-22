<?php

namespace Tests\Unit;

use App\Services\Fine\FineFieldMapper;
use PHPUnit\Framework\TestCase;

class FineFieldMapperTest extends TestCase
{
    private FineFieldMapper $mapper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mapper = new FineFieldMapper();
    }

    /** @dataProvider moneyProvider */
    public function test_parses_money(string|int|float $input, ?float $expected): void
    {
        $this->assertSame($expected, FineFieldMapper::parseNumber($input));
    }

    public static function moneyProvider(): array
    {
        return [
            'euro formatted with symbol' => ['150.000,00 €', 150000.00],
            'euro thousands + decimals' => ['150.000,00', 150000.00],
            'plain dot decimal' => ['150000.00', 150000.00],
            'comma decimal only' => ['1234,56', 1234.56],
            'integer' => [150000, 150000.0],
            'non-breaking space' => ["1 234,56\u{00A0}€", 1234.56],
            'empty' => ['', null],
        ];
    }

    /** @dataProvider percentProvider */
    public function test_parses_percent(string $input, ?float $expected): void
    {
        $this->assertSame($expected, FineFieldMapper::parsePercent($input));
    }

    public static function percentProvider(): array
    {
        return [
            'percent with comma' => ['1,5%', 1.5],
            'percent with dot' => ['1.5%', 1.5],
            // LF-100212: a bare number is the percentage itself, never a
            // fraction ×100 (0,05 is 0,05%, not 5%); the doubt goes to «Rever».
            'bare small number stays' => ['0,015', 0.015],
            'whole percent no sign' => ['2', 2.0],
            'spread three decimals' => ['0,500%', 0.5],
            // Sub-1% spreads returned as the percentage number must pass through
            // unchanged — the <0.1 gate no longer multiplies them by 100.
            'sub-one-percent spread stays' => ['0.75', 0.75],
            'sub-one-percent spread comma' => ['0,70', 0.7],
            'sub-one-percent spread low' => ['0.65', 0.65],
            'high spread unaffected' => ['1.9', 1.9],
            'small spread with sign' => ['0,050%', 0.05],
        ];
    }

    public function test_parse_percent_scalars(): void
    {
        $this->assertSame(0.75, FineFieldMapper::parsePercent(0.75));
        $this->assertSame(0.015, FineFieldMapper::parsePercent(0.015));
        $this->assertSame(1.9, FineFieldMapper::parsePercent(1.9));
    }

    public function test_insurance_annual_basis_normalized_to_monthly(): void
    {
        // BPI-style FINE: "valor médio ANUAL 354,14" tagged basis=anual.
        $result = $this->mapper->normalize([
            'seguro_multirriscos' => ['value' => '354,14', 'confidence' => 0.9, 'basis' => 'anual'],
        ]);

        // Annual value divided by 12 -> monthly.
        $this->assertSame(29.51, $result['extracted']['seguro_multirriscos']['value']);
        // Formatted map cell reflects the monthly value.
        $this->assertSame('29,51€', $result['mapped']['multirriscos']['value']);
    }

    public function test_insurance_defaults_to_untouched_without_basis(): void
    {
        // No basis tag -> value trusted as-is (prompt already asks for monthly).
        $result = $this->mapper->normalize([
            'seguro_multirriscos' => ['value' => '29,51', 'confidence' => 0.9],
        ]);

        $this->assertSame(29.51, $result['extracted']['seguro_multirriscos']['value']);
    }

    /** @dataProvider monthsProvider */
    public function test_parses_months(string $input, ?int $expected): void
    {
        $this->assertSame($expected, FineFieldMapper::parseMonths($input));
    }

    public static function monthsProvider(): array
    {
        return [
            'bare months' => ['360', 360],
            'explicit months' => ['360 meses', 360],
            'years converted' => ['30 anos', 360],
            'single year' => ['1 ano', 12],
        ];
    }

    public function test_formats_money_like_editor(): void
    {
        // Mirrors simFmtMoney: no thousands separator, comma decimal, € suffix.
        $this->assertSame('150000,00€', FineFieldMapper::formatMoneyPt(150000));
        $this->assertSame('1234,56€', FineFieldMapper::formatMoneyPt(1234.559));
    }

    public function test_formats_percent_trimming_zeros(): void
    {
        $this->assertSame('1,5%', FineFieldMapper::formatPercentPt(1.5));
        $this->assertSame('1%', FineFieldMapper::formatPercentPt(1.0));
        $this->assertSame('0,5%', FineFieldMapper::formatPercentPt(0.5));
    }

    public function test_formats_years_from_months(): void
    {
        $this->assertSame('30', FineFieldMapper::formatYears(360));
        $this->assertSame('25,5', FineFieldMapper::formatYears(306));
    }

    public function test_normalize_maps_fine_fields_onto_map_columns(): void
    {
        $modelFields = [
            'valor_imovel' => ['value' => '200000', 'confidence' => 0.95],
            'montante_credito' => ['value' => '160.000,00', 'confidence' => 0.9],
            'prestacao' => ['value' => '650,00', 'confidence' => 0.8],
            'prazo_meses' => ['value' => '360', 'confidence' => 0.99],
            'spread' => ['value' => '1,0', 'confidence' => 0.85],
            'tan' => ['value' => '3,5', 'confidence' => 0.6],
        ];

        $result = $this->mapper->normalize($modelFields);
        $mapped = $result['mapped'];

        // Correct map columns, PT-formatted, matching the editor's own style.
        $this->assertSame('200000,00€', $mapped['valorAquisicao']['value']);
        $this->assertSame('160000,00€', $mapped['valorEmprestimo']['value']);
        $this->assertSame('650,00€', $mapped['prestacao']['value']);
        $this->assertSame('30', $mapped['duracao']['value']);
        $this->assertSame('1%', $mapped['spread']['value']);
        // "tan" feeds the map's TAN column, whose editor key is "euribor".
        $this->assertSame('3,5%', $mapped['euribor']['value']);

        // Confidence is carried through per mapped column.
        $this->assertSame(0.95, $mapped['valorAquisicao']['confidence']);
        $this->assertSame('valor_imovel', $mapped['valorAquisicao']['source']);
    }

    /**
     * Excel row 340 / LF-100079: "O campo do seguro de vida da FINE não será
     * tido em conta, sendo que o seguro de vida aplicado é o nosso." Whatever
     * the model returns, the life-insurance cell is never prefilled from a FINE.
     */
    public function test_life_insurance_from_the_fine_never_reaches_the_map(): void
    {
        $result = $this->mapper->normalize([
            'montante_credito' => ['value' => '160000', 'confidence' => 0.9],
            'seguro_vida' => ['value' => '25,00', 'confidence' => 0.99],
            'cenarios' => [
                ['tipo_cenario' => ['value' => 'fixa'], 'seguro_vida' => ['value' => '31,20', 'confidence' => 1.0]],
            ],
        ]);

        $this->assertArrayNotHasKey('seguroVida', $result['mapped']);
        $this->assertArrayNotHasKey('seguroVida', $result['scenarios'][0]['mapped']);
        // And it is not even part of the canonical schema any more.
        $this->assertArrayNotHasKey('seguro_vida', FineFieldMapper::FINE_FIELDS);
        $this->assertNotContains('seguroVida', array_keys(FineFieldMapper::MAP_COLUMNS));
    }

    /** A FINE describes several offers; each becomes one typed scenario (LF-343). */
    public function test_normalize_splits_the_fine_into_typed_scenarios(): void
    {
        $result = $this->mapper->normalize([
            'mutuante_nome' => ['value' => 'Caixa Geral de Depósitos', 'confidence' => 0.99],
            'valor_imovel' => ['value' => '200000', 'confidence' => 0.9],
            'cenarios' => [
                [
                    'tipo_cenario' => ['value' => 'variavel_6m', 'confidence' => 0.9],
                    'montante_credito' => ['value' => '160000', 'confidence' => 0.9],
                    'prazo_meses' => ['value' => '360', 'confidence' => 0.9],
                    'spread' => ['value' => '0,85', 'confidence' => 0.8],
                    'tan' => ['value' => '3,1', 'confidence' => 0.8],
                    'indexante' => ['value' => 'Euribor a 6 meses', 'confidence' => 0.9],
                    'prestacao' => ['value' => '683,20', 'confidence' => 0.8],
                ],
                [
                    'tipo_taxa' => ['value' => 'taxa mista', 'confidence' => 0.8],
                    'taxa_fixa_meses' => ['value' => '24', 'confidence' => 0.9],
                    'taxa_fixa_taxa' => ['value' => '3,1', 'confidence' => 0.9],
                    'spread' => ['value' => '0,9', 'confidence' => 0.8],
                    'indexante' => ['value' => 'Euribor a 12 meses', 'confidence' => 0.9],
                ],
            ],
        ]);

        $this->assertCount(2, $result['scenarios']);
        $this->assertSame('variavel_6m', $result['scenarios'][0]['type']);
        $this->assertSame('Taxa variável 6 meses', $result['scenarios'][0]['label']);
        $this->assertSame('mista', $result['scenarios'][1]['type']);

        // Document-level values ride along with every scenario…
        $this->assertSame('200000,00€', $result['scenarios'][1]['mapped']['valorAquisicao']['value']);
        // …and the scenario's own values only belong to it.
        $this->assertSame('160000,00€', $result['scenarios'][0]['mapped']['valorEmprestimo']['value']);
        $this->assertArrayNotHasKey('valorEmprestimo', $result['scenarios'][1]['mapped']);

        // The flat view stays the first scenario, so pre-LF-343 callers work.
        $this->assertSame('683,20€', $result['mapped']['prestacao']['value']);
    }

    /**
     * Decision D2 (20/08): the future variable rate is never computed. What the
     * map shows instead is the rate STRUCTURE, in words.
     */
    public function test_rate_structure_replaces_a_projected_instalment(): void
    {
        $result = $this->mapper->normalize([
            'cenarios' => [[
                'tipo_cenario' => ['value' => 'mista'],
                'taxa_fixa_meses' => ['value' => '24'],
                'taxa_fixa_taxa' => ['value' => '3,1'],
                'indexante' => ['value' => 'Euribor a 6 meses'],
                'spread' => ['value' => '0,9'],
            ]],
        ]);

        $this->assertSame(
            'Fixa 24 meses a 3,1%, depois Euribor a 6 meses + spread 0,9%',
            $result['scenarios'][0]['mapped']['estruturaTaxa']['value']
        );
    }

    /**
     * Escritura expenses and taxes go to SEPARATE rows. Summed into the single
     * DPA cell they inflated every bank column by the same amount (the taxes do
     * not depend on the bank) and hid the difference between banks, which is the
     * only thing a comparison map exists to show.
     */
    public function test_escritura_expenses_and_taxes_stay_on_separate_rows(): void
    {
        $result = $this->mapper->normalize([
            'cenarios' => [[
                'despesas_escritura' => ['value' => '600', 'confidence' => 0.8],
                'impostos_escritura' => ['value' => '1200', 'confidence' => 0.6],
            ]],
        ]);

        $mapped = $result['scenarios'][0]['mapped'];
        $this->assertSame('600,00€', $mapped['custosOperacao']['value']);
        $this->assertSame('despesas_escritura', $mapped['custosOperacao']['source']);
        $this->assertSame('1200,00€', $mapped['impostosEscritura']['value']);
        $this->assertSame('impostos_escritura', $mapped['impostosEscritura']['source']);
        $this->assertSame(0.6, $mapped['impostosEscritura']['confidence']);
    }

    /** The same offer described twice does not become two identical tabs. */
    public function test_identical_scenarios_are_collapsed(): void
    {
        $result = $this->mapper->normalize([
            'cenarios' => [
                ['tipo_cenario' => ['value' => 'fixa'], 'prestacao' => ['value' => '700']],
                ['tipo_cenario' => ['value' => 'fixa'], 'prestacao' => ['value' => '700']],
            ],
        ]);

        $this->assertCount(1, $result['scenarios']);
        $this->assertSame('700,00€', $result['scenarios'][0]['mapped']['prestacao']['value']);
    }

    /**
     * Two offers that merely share the catch-all "outros" type are two
     * DIFFERENT offers the bank made — dropping one hides a real option from
     * the client. Only an identical payload is a duplicate.
     */
    public function test_two_different_outros_offers_are_both_kept(): void
    {
        $result = $this->mapper->normalize([
            'cenarios' => [
                ['tipo_cenario' => ['value' => 'outros'], 'indexante' => ['value' => 'Euribor 3M'], 'spread' => ['value' => '0,90'], 'prestacao' => ['value' => '600']],
                ['tipo_cenario' => ['value' => 'outros'], 'indexante' => ['value' => 'Euribor 1M'], 'spread' => ['value' => '1,10'], 'prestacao' => ['value' => '620']],
            ],
        ]);

        $this->assertCount(2, $result['scenarios']);
        // Same type, so the labels are numbered to tell the tabs apart.
        $this->assertSame(['Outros 1', 'Outros 2'], array_column($result['scenarios'], 'label'));
        $this->assertSame('600,00€', $result['scenarios'][0]['mapped']['prestacao']['value']);
        $this->assertSame('620,00€', $result['scenarios'][1]['mapped']['prestacao']['value']);
    }

    /**
     * Real FINEs rarely write the word "mista": the Santander one says "fixa
     * nos primeiros 24 meses e depois variável". The numbers decide — a fixed
     * period shorter than the loan is a mixed rate — otherwise a mixed offer
     * reaches the client filed under the wrong tab.
     *
     * @dataProvider rateShapes
     */
    public function test_the_rate_shape_beats_the_wording(array $scenario, ?string $expected): void
    {
        $result = $this->mapper->normalize(['cenarios' => [$scenario]]);

        $this->assertSame($expected, $result['scenarios'][0]['type']);
    }

    public static function rateShapes(): array
    {
        return [
            'Santander wording, fixed leg shorter than the loan' => [[
                'tipo_taxa' => ['value' => 'fixa nos primeiros 24 meses e depois variável'],
                'taxa_fixa_meses' => ['value' => '24'],
                'prazo_meses' => ['value' => '360'],
                'indexante' => ['value' => 'Euribor a 6 meses'],
            ], 'mista'],
            'fixed leg covering the whole loan is fixed' => [[
                'tipo_taxa' => ['value' => 'taxa fixa'],
                'taxa_fixa_meses' => ['value' => '360'],
                'prazo_meses' => ['value' => '360'],
            ], 'fixa'],
            'no fixed leg leaves the wording in charge' => [[
                'tipo_taxa' => ['value' => 'taxa variável'],
                'indexante' => ['value' => 'Euribor a 12 meses'],
                'prazo_meses' => ['value' => '360'],
            ], 'variavel_12m'],
            // LF-1724 — the first revision period of a variable rate is not a fixed leg.
            'variable, Euribor 6 m, 6-month first period' => [[
                'tipo_taxa' => ['value' => 'taxa variável'],
                'taxa_fixa_meses' => ['value' => '6'],
                'taxa_fixa_taxa' => ['value' => '3,1'],
                'prazo_meses' => ['value' => '360'],
                'indexante' => ['value' => 'Euribor a 6 meses'],
            ], 'variavel_6m'],
            'variable, Euribor 12 m, 12-month first period' => [[
                'tipo_taxa' => ['value' => 'variável'],
                'taxa_fixa_meses' => ['value' => '12'],
                'prazo_meses' => ['value' => '360'],
                'indexante' => ['value' => 'Euribor 12M'],
            ], 'variavel_12m'],
            'no wording, Euribor 6 m, 6-month first period' => [[
                'taxa_fixa_meses' => ['value' => '6'],
                'prazo_meses' => ['value' => '360'],
                'indexante' => ['value' => 'Euribor a seis meses'],
            ], 'variavel_6m'],
            'the document says mista: stays mista at the tenor' => [[
                'tipo_taxa' => ['value' => 'taxa mista'],
                'taxa_fixa_meses' => ['value' => '12'],
                'prazo_meses' => ['value' => '360'],
                'indexante' => ['value' => 'Euribor a 12 meses'],
            ], 'mista'],
            // #1033 review: the model fills tipo_cenario, and writes «mista» from the same misreading.
            'model says mista, document says variável, 6 m on Euribor 6 m' => [[
                'tipo_cenario' => ['value' => 'mista'],
                'tipo_taxa' => ['value' => 'variável'],
                'taxa_fixa_meses' => ['value' => '6'],
                'prazo_meses' => ['value' => '360'],
                'indexante' => ['value' => 'Euribor a 6 meses'],
            ], 'variavel_6m'],
            'model says variavel_12m, unparseable index, 12-month first period' => [[
                'tipo_cenario' => ['value' => 'variavel_12m'],
                'taxa_fixa_meses' => ['value' => '12'],
                'prazo_meses' => ['value' => '360'],
                'indexante' => ['value' => 'indexante de referência'],
            ], 'variavel_12m'],
            'model says mista and so does the document: mista' => [[
                'tipo_cenario' => ['value' => 'mista'],
                'tipo_taxa' => ['value' => 'mista'],
                'taxa_fixa_meses' => ['value' => '6'],
                'prazo_meses' => ['value' => '360'],
                'indexante' => ['value' => 'Euribor a 6 meses'],
            ], 'mista'],
            'model says mista, 24 m fixed on Euribor 6 m: mista' => [[
                'tipo_cenario' => ['value' => 'mista'],
                'taxa_fixa_meses' => ['value' => '24'],
                'prazo_meses' => ['value' => '360'],
                'indexante' => ['value' => 'Euribor a 6 meses'],
            ], 'mista'],
            'a fixed period longer than the tenor stays mista' => [[
                'tipo_taxa' => ['value' => 'taxa variável'],
                'taxa_fixa_meses' => ['value' => '24'],
                'prazo_meses' => ['value' => '360'],
                'indexante' => ['value' => 'Euribor a 6 meses'],
            ], 'mista'],
            // #1033 a1 (t43): a real promo fits the tenor too; its rate is not the TAN.
            'promo 1,9% fixed 6 m, then Euribor 6 m, TAN 3,4: mista' => [[
                'tipo_taxa' => ['value' => 'variável'],
                'taxa_fixa_meses' => ['value' => '6'],
                'taxa_fixa_taxa' => ['value' => '1,9'],
                'tan' => ['value' => '3,4'],
                'prazo_meses' => ['value' => '360'],
                'indexante' => ['value' => 'Euribor a 6 meses'],
            ], 'mista'],
            'promo 2,0% fixed 12 m, then Euribor 12 m, TAN 3,5: mista' => [[
                'tipo_taxa' => ['value' => 'taxa variável'],
                'taxa_fixa_meses' => ['value' => '12'],
                'taxa_fixa_taxa' => ['value' => '2,0'],
                'tan' => ['value' => '3,5'],
                'prazo_meses' => ['value' => '360'],
                'indexante' => ['value' => 'Euribor 12M'],
            ], 'mista'],
            'first period at the TAN (3,40 vs 3,4): variavel_6m' => [[
                'tipo_taxa' => ['value' => 'variável'],
                'taxa_fixa_meses' => ['value' => '6'],
                'taxa_fixa_taxa' => ['value' => '3,40'],
                'tan' => ['value' => '3,4'],
                'prazo_meses' => ['value' => '360'],
                'indexante' => ['value' => 'Euribor a 6 meses'],
            ], 'variavel_6m'],
        ];
    }

    /** #1033 a1 (t43): the promo's fixed rate and months survive; the TAN stays the variable one. */
    public function test_a_promo_fixed_rate_below_the_tan_keeps_its_fixed_leg(): void
    {
        $result = $this->mapper->normalize(['cenarios' => [[
            'tipo_taxa' => ['value' => 'variável'],
            'taxa_fixa_meses' => ['value' => '6'],
            'taxa_fixa_taxa' => ['value' => '1,9'],
            'tan' => ['value' => '3,4'],
            'spread' => ['value' => '0,9'],
            'prazo_meses' => ['value' => '360'],
            'indexante' => ['value' => 'Euribor a 6 meses'],
        ]]]);

        $scenario = $result['scenarios'][0];
        $this->assertSame('mista', $scenario['type']);
        $this->assertEqualsWithDelta(1.9, (float) str_replace(',', '.', (string) $scenario['extracted']['taxa_fixa_taxa']['value']), 0.0001, 'o 1,9% não desaparece');
        $this->assertSame('6', (string) $scenario['extracted']['taxa_fixa_meses']['value']);
    }

    /** #1033 review: the first-period rate is not lost when the TAN came empty. */
    public function test_the_first_period_rate_becomes_the_tan_when_the_tan_is_empty(): void
    {
        $result = $this->mapper->normalize(['cenarios' => [[
            'tipo_cenario' => ['value' => 'mista'],
            'taxa_fixa_meses' => ['value' => '6'],
            'taxa_fixa_taxa' => ['value' => '3,1'],
            'spread' => ['value' => '0,8'],
            'prazo_meses' => ['value' => '360'],
            'indexante' => ['value' => 'Euribor a 6 meses'],
        ]]]);

        $scenario = $result['scenarios'][0];
        $this->assertSame('variavel_6m', $scenario['type']);
        $this->assertEqualsWithDelta(3.1, (float) str_replace(',', '.', (string) $scenario['extracted']['tan']['value']), 0.0001);
        $this->assertArrayNotHasKey('taxa_fixa_taxa', $scenario['extracted']);
    }

    /** @dataProvider tenorSpellings */
    public function test_the_index_tenor_is_read_from_the_spellings_the_model_returns(string $indexante, ?int $months): void
    {
        $this->assertSame($months, FineFieldMapper::indexTenorMonths($indexante));
    }

    public static function tenorSpellings(): array
    {
        return [
            ['Euribor a 6 meses', 6], ['Euribor 6M', 6], ['Euribor a 6 meses (2,5%)', 6], ['Euribor a 180 dias', 6],
            ['E6M', 6], ['Euribor 6-meses', 6], ['Euribor semestral', 6], ['Euribor 6', 6], ['Euribor a três meses', 3],
            ['Euribor a 12 meses', 12], ['Euribor 12M = 2.401 %', 12], ['Euribor 12 meses (média de 6 meses)', 12],
            // #1033 delta review: other words in the text never beat the stated tenor.
            ['Euribor a 3 meses (base 360 dias)', 3], ['Euribor a 6 meses; revisão anual', 6],
            ['Euribor a 6 meses (taxa anual 2,5%)', 6], ['Euribor a 6 meses, média mensal', 6], ['Euribor a 1 ano', 12],
            ['Euribor 3%', null], ['Euribor (3%)', null], ['Euribor 6,1', null],
            ['Euribor 2,536', null], ['Euribor', null], ['Lisbor 3 meses', null], ['', null],
        ];
    }

    /** LF-1724 — when the FINE itself says «mista», a fixed leg as short as the tenor keeps its numbers. */
    public function test_a_mista_offer_at_the_tenor_keeps_its_fixed_leg(): void
    {
        $result = $this->mapper->normalize(['cenarios' => [[
            'tipo_taxa' => ['value' => 'taxa mista'],
            'taxa_fixa_meses' => ['value' => '12'],
            'taxa_fixa_taxa' => ['value' => '2,9'],
            'spread' => ['value' => '0,8'],
            'prazo_meses' => ['value' => '360'],
            'indexante' => ['value' => 'Euribor a 12 meses'],
        ]]]);

        $this->assertSame('12', (string) $result['scenarios'][0]['extracted']['taxa_fixa_meses']['value']);
        $this->assertStringContainsStringIgnoringCase('fixa', (string) $result['scenarios'][0]['mapped']['estruturaTaxa']['value']);
    }

    /**
     * LF-1724 — a variable offer read with a first revision period gets the
     * structure of a variable rate (no «Fixa»), and in a FINE with several
     * offers the variable one is still the first type, the one pre-selected.
     */
    public function test_a_variable_offer_with_a_first_revision_period_is_variable_in_a_multi_offer_fine(): void
    {
        $result = $this->mapper->normalize(['cenarios' => [
            [
                'tipo_taxa' => ['value' => 'taxa variável'],
                'taxa_fixa_meses' => ['value' => '6'],
                'taxa_fixa_taxa' => ['value' => '3,1'],
                'tan' => ['value' => '3,1'],
                'spread' => ['value' => '0,8'],
                'prazo_meses' => ['value' => '360'],
                'indexante' => ['value' => 'Euribor a 6 meses'],
            ],
            [
                'taxa_fixa_meses' => ['value' => '60'],
                'taxa_fixa_taxa' => ['value' => '2,9'],
                'spread' => ['value' => '0,8'],
                'prazo_meses' => ['value' => '360'],
                'indexante' => ['value' => 'Euribor a 6 meses'],
            ],
            [
                'tipo_taxa' => ['value' => 'taxa fixa'],
                'taxa_fixa_meses' => ['value' => '360'],
                'taxa_fixa_taxa' => ['value' => '3,4'],
                'prazo_meses' => ['value' => '360'],
            ],
        ]]);

        $this->assertSame(['variavel_6m', 'mista', 'fixa'], array_column($result['scenarios'], 'type'));
        $structure = (string) ($result['scenarios'][0]['mapped']['estruturaTaxa']['value'] ?? '');
        $this->assertStringNotContainsStringIgnoringCase('fixa', $structure);
        $this->assertArrayNotHasKey('taxa_fixa_meses', $result['scenarios'][0]['extracted']);
        $this->assertStringContainsStringIgnoringCase('fixa', (string) $result['scenarios'][1]['mapped']['estruturaTaxa']['value']);
    }

    /**
     * D2, one step removed: the FINE quotes today's Euribor next to the index
     * name. The structure must NAME the index, never republish its value.
     *
     * @dataProvider indexNames
     */
    public function test_the_rate_structure_never_carries_todays_euribor(string $indexante, string $expected): void
    {
        $this->assertSame($expected, FineFieldMapper::indexNameOnly($indexante));
    }

    public static function indexNames(): array
    {
        return [
            'parenthesised value' => ['Euribor a 6 meses (2,536%)', 'Euribor a 6 meses'],
            'inline value' => ['Euribor a 6 meses de 2,536%', 'Euribor a 6 meses'],
            'equals value' => ['Euribor a 12 meses = 2.401 %', 'Euribor a 12 meses'],
            // O período sobrevive, normalizado para a forma por extenso.
            'period survives' => ['Euribor 3M', 'Euribor a 3 meses'],
            'already clean' => ['Euribor a 6 meses', 'Euribor a 6 meses'],
            // #190 review H-3 — as grafias SEM "%" que antes republicavam a
            // Euribor do dia dentro da "Estrutura da taxa".
            'dash, no percent sign' => ['Euribor a 6 meses - 2,536', 'Euribor a 6 meses'],
            'colon, no percent sign' => ['Euribor a 6 meses: 2.536', 'Euribor a 6 meses'],
            'short period, no percent sign' => ['Euribor 6M 2,536', 'Euribor a 6 meses'],
            'english period' => ['Euribor 6 month 2,536', 'Euribor a 6 meses'],
            // Índice não-Euribor: a limpeza genérica ainda tem de largar o valor.
            'other index, bare value' => ['Lisbor 3 meses 2,41', 'Lisbor 3 meses'],
            'no period at all' => ['Euribor', 'Euribor'],
        ];
    }

    /**
     * #190 review H-3, end-to-end: seja qual for a grafia com que a FINE (ou o
     * modelo) escreva o indexante, o valor do dia nunca chega à célula
     * "Estrutura da taxa" que o cliente lê.
     *
     * @dataProvider indexNames
     */
    public function test_the_index_value_never_reaches_the_rate_structure(string $indexante): void
    {
        $result = $this->mapper->normalize([
            'cenarios' => [[
                'taxa_fixa_meses' => ['value' => '24'],
                'prazo_meses' => ['value' => '360'],
                'taxa_fixa_taxa' => ['value' => '2,8'],
                'spread' => ['value' => '0,8'],
                'indexante' => ['value' => $indexante],
            ]],
        ]);

        $structure = $result['scenarios'][0]['mapped']['estruturaTaxa']['value'];

        foreach (['2,536', '2.536', '2,41', '2.401'] as $quotedValue) {
            $this->assertStringNotContainsString($quotedValue, $structure);
        }
    }

    /** A fully fixed loan has no variable leg to describe. */
    public function test_a_whole_term_fixed_rate_reads_as_fixed_for_the_whole_loan(): void
    {
        $result = $this->mapper->normalize([
            'cenarios' => [[
                'taxa_fixa_meses' => ['value' => '360'],
                'prazo_meses' => ['value' => '360'],
                'taxa_fixa_taxa' => ['value' => '3,4'],
                'spread' => ['value' => '0,9'],
                'indexante' => ['value' => 'Euribor a 6 meses'],
            ]],
        ]);

        $this->assertSame(
            'Fixa a 3,4% durante todo o prazo',
            $result['scenarios'][0]['mapped']['estruturaTaxa']['value']
        );
    }

    /**
     * LF-100131 — a real Santander FINE (E2E 24/08): instalment 738,33€ from the
     * 2,8% fixed period (204.000€ over 444 months), but the model returned the
     * variable period's TAN (3,336%). The map's TAN is the initial period's,
     * the same as the instalment.
     */
    public function test_a_mixed_rate_maps_the_initial_period_tan_not_the_variable_one(): void
    {
        $result = $this->mapper->normalize([
            'mutuante_nome' => ['value' => 'Banco Santander Totta', 'confidence' => 0.99],
            'cenarios' => [[
                'tipo_taxa' => ['value' => 'mista', 'confidence' => 0.9],
                'montante_credito' => ['value' => '204000', 'confidence' => 0.95],
                'prazo_meses' => ['value' => '444', 'confidence' => 0.95],
                'taxa_fixa_meses' => ['value' => '24', 'confidence' => 0.9],
                'taxa_fixa_taxa' => ['value' => '2,8', 'confidence' => 0.9],
                'spread' => ['value' => '0,8', 'confidence' => 0.9],
                'indexante' => ['value' => 'Euribor a 6 meses', 'confidence' => 0.9],
                'tan' => ['value' => '3,336', 'confidence' => 0.7],
                'prestacao' => ['value' => '738,33', 'confidence' => 0.9],
            ]],
        ]);

        $mapped = $result['scenarios'][0]['mapped'];
        $this->assertSame('mista', $result['scenarios'][0]['type']);
        $this->assertSame('2,8%', $mapped['euribor']['value']);
        $this->assertSame('taxa_fixa_taxa', $mapped['euribor']['source']);
        $this->assertSame(0.9, $mapped['euribor']['confidence']);
        $this->assertSame('738,33€', $mapped['prestacao']['value']);
        $this->assertSame('Fixa 24 meses a 2,8%, depois Euribor a 6 meses + spread 0,8%', $mapped['estruturaTaxa']['value']);
        // The flat view (first scenario) carries the same TAN.
        $this->assertSame('2,8%', $result['mapped']['euribor']['value']);
        // What the document said stays on record as the model read it.
        $this->assertSame(3.336, $result['scenarios'][0]['extracted']['tan']['value']);
    }

    /**
     * LF-100131 — replacing the TAN value keeps what LF-100212 found about the
     * TAN the model read: its «Rever» reasons, and a confidence already
     * lowered by them.
     */
    public function test_the_initial_period_tan_keeps_the_review_of_the_tan_read(): void
    {
        $result = $this->mapper->normalize(['cenarios' => [[
            'tipo_cenario' => ['value' => 'mista', 'confidence' => 1],
            'montante_credito' => ['value' => 200000, 'confidence' => 1],
            'prazo_meses' => ['value' => 360, 'confidence' => 1],
            'taxa_fixa_meses' => ['value' => 24, 'confidence' => 1],
            'taxa_fixa_taxa' => ['value' => 2.85, 'confidence' => 1],
            'tan' => ['value' => 80, 'confidence' => 1],
            'spread' => ['value' => 0.7, 'confidence' => 1],
            'indexante' => ['value' => 'Euribor a 6 meses', 'confidence' => 1],
            'prestacao' => ['value' => 827.11, 'confidence' => 1],
        ]]]);

        $cell = $result['scenarios'][0]['mapped']['euribor'];
        $this->assertSame('2,85%', $cell['value']);
        $this->assertSame('taxa_fixa_taxa', $cell['source']);
        $this->assertSame(0.5, $cell['confidence']);
        $this->assertContains('TAN fora do habitual (0,3% a 8,5%)', $cell['review']);
    }

    /**
     * LF-100131 — the override needs the instalment as proof. Cases from the
     * same E2E map, and the edges the card does not decide, keep the extracted
     * TAN.
     *
     * @dataProvider initialTanKeptProvider
     */
    public function test_the_extracted_tan_stays_unless_the_instalment_proves_it_is_not_the_initial_one(array $scenario, ?string $expected): void
    {
        $result = $this->mapper->normalize(['cenarios' => [$scenario]]);
        $mapped = $result['scenarios'][0]['mapped'];

        if ($expected === null) {
            $this->assertArrayNotHasKey('euribor', $mapped);

            return;
        }
        $this->assertSame($expected, $mapped['euribor']['value']);
        $this->assertSame('tan', $mapped['euribor']['source']);
    }

    public static function initialTanKeptProvider(): array
    {
        $mista = [
            'tipo_taxa' => ['value' => 'mista'],
            'taxa_fixa_meses' => ['value' => '24'],
            'spread' => ['value' => '0,75'],
            'indexante' => ['value' => 'Euribor a 6 meses'],
        ];

        return [
            // CGD: TAN = fixed rate, 859,41€ = 200.000€ at 2,8% over 336 months.
            'coherent mixed rate (CGD)' => [$mista + [
                'montante_credito' => ['value' => '200000'], 'prazo_meses' => ['value' => '336'],
                'taxa_fixa_taxa' => ['value' => '2,8'], 'tan' => ['value' => '2,8'], 'prestacao' => ['value' => '859,41'],
            ], '2,8%'],
            // BPI: 372,13€ = 100.000€ at the 2,65% TAN over 408 months; the 3,6%
            // fixed rate does not produce it, so the TAN is not replaced.
            'tan matches the instalment, fixed rate does not (BPI)' => [$mista + [
                'montante_credito' => ['value' => '100000'], 'prazo_meses' => ['value' => '408'],
                'taxa_fixa_taxa' => ['value' => '3,6'], 'tan' => ['value' => '2,65'], 'prestacao' => ['value' => '372,13'],
            ], '2,65%'],
            // A single (variable) period has no fixed leg: nothing to choose.
            'variable rate, one period' => [[
                'tipo_cenario' => ['value' => 'variavel_6m'], 'montante_credito' => ['value' => '204000'],
                'prazo_meses' => ['value' => '444'], 'spread' => ['value' => '0,8'],
                'tan' => ['value' => '3,336'], 'prestacao' => ['value' => '800,49'],
            ], '3,336%'],
            // No instalment to check against: the extracted TAN stays.
            'mixed rate without instalment' => [$mista + [
                'montante_credito' => ['value' => '204000'], 'prazo_meses' => ['value' => '444'],
                'taxa_fixa_taxa' => ['value' => '2,8'], 'tan' => ['value' => '3,336'],
            ], '3,336%'],
            // Neither rate reproduces the instalment: no evidence, no change.
            'neither rate matches the instalment' => [$mista + [
                'montante_credito' => ['value' => '204000'], 'prazo_meses' => ['value' => '444'],
                'taxa_fixa_taxa' => ['value' => '2,8'], 'tan' => ['value' => '3,336'], 'prestacao' => ['value' => '950,00'],
            ], '3,336%'],
            // The first period's TAN is missing: the TAN row stays empty for the GC.
            'missing tan' => [$mista + [
                'montante_credito' => ['value' => '204000'], 'prazo_meses' => ['value' => '444'],
                'taxa_fixa_taxa' => ['value' => '2,8'], 'prestacao' => ['value' => '738,33'],
            ], null],
        ];
    }

    /**
     * LF-100612 — the instalment now includes the stamp duty on the interest
     * (4% of the first month's interest), so the fixed-rate correction must
     * still recognise the annuity + stamp duty as proof.
     */
    public function test_the_fixed_rate_correction_accepts_an_instalment_with_stamp_duty(): void
    {
        // 204.000€ at 2,8% over 444 months: annuity 738,33 + 19,04 stamp = 757,37.
        $result = $this->mapper->normalize(['cenarios' => [[
            'tipo_taxa' => ['value' => 'mista'],
            'taxa_fixa_meses' => ['value' => '24'], 'spread' => ['value' => '0,8'],
            'indexante' => ['value' => 'Euribor a 6 meses'],
            'montante_credito' => ['value' => '204000'], 'prazo_meses' => ['value' => '444'],
            'taxa_fixa_taxa' => ['value' => '2,8'], 'tan' => ['value' => '3,336'], 'prestacao' => ['value' => '757,37'],
        ]]]);

        $cell = $result['scenarios'][0]['mapped']['euribor'];
        $this->assertSame('2,8%', $cell['value']);
        $this->assertSame('taxa_fixa_taxa', $cell['source']);
    }

    public function test_the_fixed_rate_correction_needs_annuity_or_annuity_plus_stamp_duty(): void
    {
        // 748,00 is neither 738,33 nor 757,37 within the tolerance (3,74€).
        $result = $this->mapper->normalize(['cenarios' => [[
            'tipo_taxa' => ['value' => 'mista'],
            'taxa_fixa_meses' => ['value' => '24'], 'spread' => ['value' => '0,8'],
            'indexante' => ['value' => 'Euribor a 6 meses'],
            'montante_credito' => ['value' => '204000'], 'prazo_meses' => ['value' => '444'],
            'taxa_fixa_taxa' => ['value' => '2,8'], 'tan' => ['value' => '3,336'], 'prestacao' => ['value' => '748,00'],
        ]]]);

        $cell = $result['scenarios'][0]['mapped']['euribor'];
        $this->assertSame('3,336%', $cell['value']);
        $this->assertSame('tan', $cell['source']);
    }

    public function test_normalize_skips_missing_and_empty_fields(): void
    {
        $result = $this->mapper->normalize([
            'montante_credito' => ['value' => '100000', 'confidence' => 0.9],
            'valor_imovel' => ['value' => null, 'confidence' => 0.0],
        ]);

        $this->assertArrayHasKey('valorEmprestimo', $result['mapped']);
        $this->assertArrayNotHasKey('valorAquisicao', $result['mapped']);
        $this->assertArrayNotHasKey('spread', $result['mapped']);
        // Extracted always carries every canonical field (null when absent).
        $this->assertNull($result['extracted']['valor_imovel']['value']);
    }

    public function test_normalize_accepts_bare_scalar_without_confidence_wrapper(): void
    {
        $result = $this->mapper->normalize([
            'montante_credito' => '150000',
        ]);

        $this->assertSame('150000,00€', $result['mapped']['valorEmprestimo']['value']);
        $this->assertNull($result['mapped']['valorEmprestimo']['confidence']);
    }
}
