<?php

namespace Tests\Feature;

use App\Models\CreditSimulatorSetting;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-1529 — the public credit simulator quotes the life premium once per
 * scenario. It sent each scenario's TAN as the Euribor (a variable TAN already
 * holds the spread, so the spread went twice) and a fixed TAN with spread 0:
 * a fixed TAN above 5% or a spread above 2,5% would be refused by Real Vida.
 * Each scenario now reaches the insurer as Euribor + spread within its limits.
 */
class CreditSimulatorLifeQuoteRateTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{euribor: float, spread: float}> what each quote sent, in call order */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        CreditSimulatorSetting::updateOrCreate(['key' => 'simulador_publico_ativo'], ['value' => true]);

        $this->calls = [];
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) {
            $mock->shouldReceive('quoteMonthly')->andReturnUsing(function (array $input) {
                $this->calls[] = ['euribor' => (float) $input['euribor'], 'spread' => (float) $input['spread']];

                return ['monthly' => 25.02, 'annual' => 300.19, 'raw' => []];
            });
        });
    }

    public function test_each_scenario_reaches_the_insurer_as_euribor_plus_spread_within_its_limits(): void
    {
        config([
            'credit_simulator.rates.euribor_6m' => 2.75,
            'credit_simulator.rates.euribor_12m' => 2.95,
            'credit_simulator.rates.spread' => 0.9,
            'credit_simulator.rates.mista_tan_fixa' => 3.1,
            'credit_simulator.rates.fixa_tan' => 5.5,
        ]);

        $this->post(route('credit-simulator.public.store'), [
            'loan_amount' => 180000,
            'acquisition_value' => 200000,
            'term_years' => 25,
            'birth_date_1' => now()->subYears(40)->format('Y-m-d'),
            'birth_date_2' => null,
        ])->assertRedirect(route('credit-simulator.public.results'));
        $this->get(route('credit-simulator.public.results'))->assertOk();

        // Order of CreditSimulatorService::scenarioDefinitions(): 6M, 12M, mista, fixa.
        $this->assertCount(4, $this->calls);
        $this->assertEqualsWithDelta(['euribor' => 2.75, 'spread' => 0.9], $this->calls[0], 0.0001, 'variable 6M: the real Euribor, the spread once');
        $this->assertEqualsWithDelta(['euribor' => 2.95, 'spread' => 0.9], $this->calls[1], 0.0001, 'variable 12M: the real Euribor, the spread once');
        $this->assertEqualsWithDelta(['euribor' => 2.2, 'spread' => 0.9], $this->calls[2], 0.0001, 'mixed: the fixed TAN split, adding up to 3,1%');
        $this->assertEqualsWithDelta(['euribor' => 5.0, 'spread' => 0.5], $this->calls[3], 0.0001, 'fixed 5,5%: at most 5% as Euribor, the rest as spread');
    }
}
