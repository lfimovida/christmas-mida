<?php

namespace Tests\Feature;

use App\Models\Simulation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * LF-1136 — o NIF dos simuladores públicos é opcional: existe só porque a
 * Real Vida pode dar melhores condições a quem já é cliente. Sem NIF a
 * simulação corre e fica guardada sem ele; com NIF inválido continua a ser
 * recusada antes de falar com a seguradora; com NIF válido tudo como dantes.
 */
class PublicSimulatorNifOptionalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([
            '*authentication/authenticate*' => Http::response(['token' => 'fake-token'], 200),
            '*' => Http::response(['premioTotalAnual' => 123.45, 'premioTotalFracionado' => 10.29], 200),
        ]);
    }

    private function healthPayload(array $overrides = []): array
    {
        return array_merge([
            'policyHolderAge'   => 47,
            'amount'            => 25000,
            'email'             => 'sem.nif@example.invalid',
            'phone'             => '912345678',
            'marketing_consent' => false,
        ], $overrides);
    }

    private function vpPayload(array $overrides = []): array
    {
        return array_merge([
            'numberOfInsurances' => 1,
            'birthDay1Insurance' => '1978-04-17',
            'capital'            => 100000,
            'deadLine'           => 30,
            'email'              => 'sem.nif@example.invalid',
            'phone'              => '912345678',
        ], $overrides);
    }

    public function test_a_public_health_simulation_runs_without_a_nif(): void
    {
        $response = $this->postJson(route('simulate-health-public'), $this->healthPayload());

        $response->assertOk()->assertJsonPath('success', true);

        $this->assertSame(1, Simulation::count());
        $simulation = Simulation::first();
        $this->assertTrue($simulation->is_public);
        $this->assertNull($simulation->form_data['policyHolderNIF'] ?? null, 'A simulação sem NIF ficou com um NIF inventado.');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'health/aggregate'));
    }

    public function test_an_empty_nif_field_is_the_same_as_no_nif(): void
    {
        $response = $this->postJson(route('simulate-health-public'), $this->healthPayload([
            'policyHolderNIF'          => '',
            'policyHolderNIFIsForeign' => false,
        ]));

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertSame('', (string) (Simulation::first()->form_data['policyHolderNIF'] ?? ''));
    }

    public function test_a_public_vp_simulation_runs_without_a_nif(): void
    {
        $response = $this->postJson(route('simulate-vp-public'), $this->vpPayload());

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertSame(1, Simulation::count());
        $this->assertNull(Simulation::first()->form_data['policyHolderNIF'] ?? null);
    }

    public function test_an_invalid_nif_is_still_rejected_before_calling_the_insurer(): void
    {
        $response = $this->postJson(route('simulate-health-public'), $this->healthPayload([
            'policyHolderNIF' => '12345',
        ]));

        $response->assertStatus(400)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', 'O NIF deve ter exatamente 9 dígitos.');

        $this->assertSame(0, Simulation::count());
        Http::assertNothingSent();
    }

    public function test_an_invalid_foreign_nif_is_still_rejected(): void
    {
        $response = $this->postJson(route('simulate-vp-public'), $this->vpPayload([
            'policyHolderNIF'          => 'AB1',
            'policyHolderNIFIsForeign' => true,
        ]));

        $response->assertStatus(400)
            ->assertJsonPath('error', 'O NIF estrangeiro deve ter pelo menos 5 caracteres.');
        $this->assertSame(0, Simulation::count());
    }

    public function test_a_valid_nif_is_stored_with_the_simulation_but_not_sent_to_the_insurer(): void
    {
        $response = $this->postJson(route('simulate-health-public'), $this->healthPayload([
            'policyHolderNIF'          => '512345678',
            'policyHolderNIFIsForeign' => false,
        ]));

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertSame('512345678', Simulation::first()->form_data['policyHolderNIF']);

        // Como hoje: o NIF fica na simulação (para o gestor), não vai no pedido de cotação.
        Http::assertSent(fn ($request) => str_contains($request->url(), 'health/aggregate')
            && ! str_contains($request->body(), '512345678'));
    }
}
