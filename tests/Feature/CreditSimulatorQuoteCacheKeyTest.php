<?php

namespace Tests\Feature;

use App\Models\CreditSimulatorSetting;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-100555 — a cotação do seguro de vida fica em sessão, mas a TAN é
 * recalculada da config a cada pedido. A chave da cache tem de incluir as
 * taxas, senão uma Euribor alterada com a simulação aberta mostra a TAN nova
 * ao lado de um prémio cotado com a antiga.
 */
class CreditSimulatorQuoteCacheKeyTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        CreditSimulatorSetting::updateOrCreate(['key' => 'simulador_publico_ativo'], ['value' => true]);

        $this->calls = [];
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) {
            $mock->shouldReceive('quoteMonthly')->andReturnUsing(function (array $input) {
                $this->calls[] = $input;

                return ['monthly' => 20 + $input['euribor'], 'annual' => 0, 'raw' => []];
            });
        });
    }

    private function openSimulation(): void
    {
        $this->post(route('credit-simulator.public.store'), [
            'loan_amount' => 180000,
            'acquisition_value' => 200000,
            'term_years' => 25,
            'birth_date_1' => now()->subYears(40)->format('Y-m-d'),
            'birth_date_2' => null,
        ])->assertRedirect(route('credit-simulator.public.results'));
    }

    public function test_a_refresh_with_unchanged_rates_does_not_requote(): void
    {
        $this->openSimulation();
        $this->get(route('credit-simulator.public.results'))->assertOk();
        $afterFirst = count($this->calls);
        $this->assertGreaterThan(0, $afterFirst);

        $this->get(route('credit-simulator.public.results'))->assertOk();
        $this->get(route('credit-simulator.public.results'))->assertOk();

        $this->assertCount($afterFirst, $this->calls, 'sem mudança de taxas, um refresh não volta ao segurador');
    }

    public function test_a_euribor_change_between_requests_requotes_with_the_new_rate(): void
    {
        $this->openSimulation();
        $this->get(route('credit-simulator.public.results'))->assertOk();
        $before = count($this->calls);

        config(['credit_simulator.rates.euribor_6m' => config('credit_simulator.rates.euribor_6m') + 0.5]);

        $this->get(route('credit-simulator.public.results'))->assertOk();

        $this->assertGreaterThan($before, count($this->calls), 'Euribor alterada: a cotação tem de ser refeita');
        $new = array_slice($this->calls, $before);
        // LF-1529: the insurer gets the Euribor itself, the spread goes apart.
        $this->assertEqualsWithDelta(config('credit_simulator.rates.euribor_6m'), $new[0]['euribor'], 0.0001, 'o prémio é cotado com a taxa nova');

        // E volta a estabilizar com a taxa nova.
        $stable = count($this->calls);
        $this->get(route('credit-simulator.public.results'))->assertOk();
        $this->assertCount($stable, $this->calls);
    }

    public function test_a_spread_change_between_requests_requotes(): void
    {
        $this->openSimulation();
        $this->get(route('credit-simulator.public.results'))->assertOk();
        $before = count($this->calls);

        config(['credit_simulator.rates.spread' => (float) config('credit_simulator.rates.spread') + 0.25]);

        $this->get(route('credit-simulator.public.results'))->assertOk();

        $this->assertGreaterThan($before, count($this->calls), 'spread alterado: a cotação tem de ser refeita');
    }

    public function test_the_quote_is_redone_after_midnight_but_not_within_the_same_day(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-10-25 10:00:00'));
        $this->openSimulation();
        $this->get(route('credit-simulator.public.results'))->assertOk();
        $first = count($this->calls);

        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-10-25 23:30:00'));
        $this->get(route('credit-simulator.public.results'))->assertOk();
        $this->assertCount($first, $this->calls, 'no mesmo dia não volta ao segurador');

        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-10-26 00:10:00'));
        $this->get(route('credit-simulator.public.results'))->assertOk();
        $this->assertGreaterThan($first, count($this->calls), 'depois da meia-noite a data de início mudou: refaz a cotação');
    }
}
