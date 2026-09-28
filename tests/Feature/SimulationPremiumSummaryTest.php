<?php

namespace Tests\Feature;

use App\Models\Simulation;
use App\Services\Insurance\PersonalAccidentsPremium;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Support\FakesRealVida;
use Tests\TestCase;

/**
 * LF-100259 item 2 — `simulations.premium_total` estava NULL em TODAS as
 * simulações Vida Pleno (18/18 em dev) e Acidentes Pessoais (3/3); `vh`
 * sempre teve valor e `health` passou a ter com o LF-100177. Sem ele as
 * listagens e o Centro de Leads não mostram o prémio destas simulações.
 *
 * Um teste por tipo, a afirmar o valor guardado a partir da resposta falsa da
 * seguradora.
 */
class SimulationPremiumSummaryTest extends TestCase
{
    use RefreshDatabase;
    use FakesRealVida;

    public function test_a_vida_pleno_simulation_stores_the_annual_and_fractioned_premium(): void
    {
        $this->fakeRealVida([self::VP_QUOTE => Http::response($this->vpQuote([
            'premioTotal' => 112.32,
            'premioTotalFrac' => 9.36,
        ]), 200)]);

        $this->postJson(route('simulate-vp-public'), $this->vpPayload())->assertOk();

        $simulation = Simulation::sole();
        $this->assertSame('vp', $simulation->simulation_type);
        $this->assertSame('112.32', $simulation->premium_total);
        $this->assertSame('9.36', $simulation->premium_fractioned);
    }

    public function test_a_vida_pleno_answer_without_premiums_stays_null_instead_of_zero(): void
    {
        $quote = $this->vpQuote();
        unset($quote['premioTotal'], $quote['premioTotalFrac']);
        $this->fakeRealVida([self::VP_QUOTE => Http::response($quote, 200)]);

        $this->postJson(route('simulate-vp-public'), $this->vpPayload())->assertOk();

        $simulation = Simulation::sole();
        $this->assertNull($simulation->premium_total);
        $this->assertNull($simulation->premium_fractioned);
    }

    public function test_a_monthly_personal_accidents_simulation_stores_the_cheapest_plan_annualised(): void
    {
        $this->fakeRealVida(); // S = 8,50 €/mês

        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload(['payment' => 77]))->assertOk();

        $simulation = Simulation::sole();
        $this->assertSame('personal-accidents', $simulation->simulation_type);
        $this->assertSame('102.00', $simulation->premium_total, '8,50 × 12 meses');
        $this->assertSame('8.50', $simulation->premium_fractioned);
    }

    public function test_a_yearly_personal_accidents_simulation_stores_the_plan_value_as_the_annual_premium(): void
    {
        $this->fakeRealVida([self::PA_QUOTE => Http::response($this->paQuote([
            'results' => [
                ['name' => 'M', 'value' => 140.0, 'options' => []],
                ['name' => 'S', 'value' => 96.30, 'options' => []],
            ],
        ]), 200)]);

        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload(['payment' => 65]))->assertOk();

        $simulation = Simulation::sole();
        $this->assertSame('96.30', $simulation->premium_total);
        $this->assertSame('96.30', $simulation->premium_fractioned);
    }

    public function test_the_personal_accidents_summary_helper_matches_the_screen(): void
    {
        $quote = $this->paQuote();

        $this->assertSame(['annual' => 17.0, 'fractioned' => 8.5, 'plan' => 'S'], PersonalAccidentsPremium::summary($quote, 83));
        $this->assertSame(['annual' => 34.0, 'fractioned' => 8.5, 'plan' => 'S'], PersonalAccidentsPremium::summary($quote, 84));
        $this->assertSame(['annual' => null, 'fractioned' => 8.5, 'plan' => 'S'], PersonalAccidentsPremium::summary($quote, 999));
        $this->assertSame(['annual' => null, 'fractioned' => null, 'plan' => null], PersonalAccidentsPremium::summary(['results' => []], 77));
        $this->assertSame(['annual' => null, 'fractioned' => null, 'plan' => null], PersonalAccidentsPremium::summary(['message' => 'sem planos'], 77));
        // Um `value` a 0 ou não numérico não conta como «mais barato».
        $this->assertSame(['annual' => 144.0, 'fractioned' => 12.0, 'plan' => 'M'], PersonalAccidentsPremium::summary([
            'results' => [['name' => 'S', 'value' => 0], ['name' => 'M', 'value' => '12'], ['name' => 'L', 'value' => true]],
        ], 77));
    }

    public function test_vida_habitacao_and_health_keep_their_premiums(): void
    {
        $this->fakeRealVida([self::VH_QUOTE => Http::response(
            $this->vhSoap(true, '', [[1, 150000, 123.45]], '123.45', '10.29'),
            200,
            ['Content-Type' => 'text/xml']
        )]);

        $this->postJson(route('simulate-vh-public'), $this->vhPayload())->assertOk();

        $simulation = Simulation::sole();
        $this->assertSame('vh', $simulation->simulation_type);
        $this->assertSame('123.45', $simulation->premium_total);
        $this->assertSame('10.29', $simulation->premium_fractioned);
    }
}
