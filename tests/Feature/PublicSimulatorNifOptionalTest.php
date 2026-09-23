<?php

namespace Tests\Feature;

use App\Models\Simulation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * LF-1136 — o NIF dos simuladores públicos é opcional: existe só porque a
 * Real Vida pode dar melhores condições a quem já é cliente. Sem NIF a
 * simulação corre e fica guardada sem ele; com NIF inválido continua a ser
 * recusada antes de falar com a seguradora; com NIF válido tudo como dantes.
 *
 * Revisão adversarial (05/09): cobre os CINCO endpoints públicos (o de
 * acidentes pessoais não validava o NIF no servidor), null / só espaços /
 * array / "0", e fixa o contrato do simulador interno para provar que não
 * mudou.
 */
class PublicSimulatorNifOptionalTest extends TestCase
{
    use RefreshDatabase;

    private const VH_SOAP_OK = '<?xml version="1.0" encoding="utf-8"?>'
        . '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
        . '<ObterResultadosSimulacaoRVHObjJsonResponse xmlns="http://tempuri.org/">'
        . '<ObterResultadosSimulacaoRVHObjJsonResult>'
        . '<Sucesso>true</Sucesso><PremioTotalAnual>123.45</PremioTotalAnual><PremioTotalFracionado>10.29</PremioTotalFracionado>'
        . '</ObterResultadosSimulacaoRVHObjJsonResult>'
        . '</ObterResultadosSimulacaoRVHObjJsonResponse></soap:Body></soap:Envelope>';

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([
            '*authentication/authenticate*' => Http::response(['token' => 'fake-token'], 200),
            '*apiSimuladorRH*'              => Http::response(self::VH_SOAP_OK, 200, ['Content-Type' => 'text/xml']),
            '*'                             => Http::response(['premioTotalAnual' => 123.45, 'premioTotalFracionado' => 10.29], 200),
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
            'capital'            => 150000,
            'deadLine'           => 30,
            'email'              => 'sem.nif@example.invalid',
            'phone'              => '912345678',
        ], $overrides);
    }

    private function vhPayload(array $overrides = []): array
    {
        return array_merge([
            'numPessoas'      => 1,
            'dataNascimento1' => '1978-04-17',
            'capitalEmDivida' => 150000,
            'prazo'           => 30,
            'parcel'          => 1,
            'risks'           => [],
            'email'           => 'sem.nif@example.invalid',
            'phone'           => '912345678',
        ], $overrides);
    }

    private function personalAccidentsPayload(array $overrides = []): array
    {
        return array_merge([
            'birthday' => '1978-04-17',
            'payment'  => 65,
            'version'  => 29,
            'email'    => 'sem.nif@example.invalid',
            'phone'    => '912345678',
        ], $overrides);
    }

    /** Os cinco simuladores públicos de seguros: rota → payload mínimo válido. */
    private function publicSimulators(): array
    {
        return [
            'simulate-health-public'             => $this->healthPayload(),
            'simulate-health-rvs-public'         => $this->healthPayload(),
            'simulate-vp-public'                 => $this->vpPayload(),
            'simulate-vh-public'                 => $this->vhPayload(),
            'simulate-personal-accidents-public' => $this->personalAccidentsPayload(),
        ];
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

    public function test_every_public_insurance_simulator_runs_without_a_nif(): void
    {
        foreach ($this->publicSimulators() as $routeName => $payload) {
            $response = $this->postJson(route($routeName), $payload);

            $response->assertOk()->assertJsonPath('success', true);
            $simulation = Simulation::latest('id')->first();
            $this->assertNotNull($simulation, "$routeName: a simulação não ficou guardada.");
            $this->assertTrue($simulation->is_public, "$routeName: a simulação não ficou marcada como pública.");
            $this->assertNull($simulation->form_data['policyHolderNIF'] ?? null, "$routeName: a simulação sem NIF ficou com um NIF inventado.");
        }

        $this->assertSame(count($this->publicSimulators()), Simulation::count());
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

    public function test_a_null_nif_is_the_same_as_no_nif(): void
    {
        $response = $this->postJson(route('simulate-health-public'), $this->healthPayload([
            'policyHolderNIF'          => null,
            'policyHolderNIFIsForeign' => false,
        ]));

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertSame(1, Simulation::count());
    }

    public function test_a_whitespace_only_nif_is_the_same_as_no_nif(): void
    {
        $response = $this->postJson(route('simulate-health-public'), $this->healthPayload([
            'policyHolderNIF' => '   ',
        ]));

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertSame(1, Simulation::count());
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

    public function test_every_public_insurance_simulator_rejects_an_invalid_nif_before_calling_the_insurer(): void
    {
        foreach ($this->publicSimulators() as $routeName => $payload) {
            $response = $this->postJson(route($routeName), $payload + ['policyHolderNIF' => '12345']);

            $response->assertStatus(400)
                ->assertJsonPath('success', false)
                ->assertJsonPath('error', 'O NIF deve ter exatamente 9 dígitos.');
        }

        $this->assertSame(0, Simulation::count(), 'Um NIF inválido ficou guardado numa simulação.');
        Http::assertNothingSent();
    }

    public function test_a_zero_nif_is_rejected_instead_of_passing_as_empty(): void
    {
        // empty("0") é true em PHP: antes um NIF "0" passava por «não preenchido»
        // e ficava guardado tal e qual.
        $response = $this->postJson(route('simulate-health-public'), $this->healthPayload([
            'policyHolderNIF' => '0',
        ]));

        $response->assertStatus(400)->assertJsonPath('error', 'O NIF deve ter exatamente 9 dígitos.');
        $this->assertSame(0, Simulation::count());
    }

    public function test_an_array_nif_is_rejected_with_400_not_500(): void
    {
        $response = $this->postJson(route('simulate-health-public'), $this->healthPayload([
            'policyHolderNIF' => ['512345678'],
        ]));

        $response->assertStatus(400)->assertJsonPath('error', 'O NIF deve ter exatamente 9 dígitos.');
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

    public function test_a_valid_nif_on_personal_accidents_is_stored_but_not_sent_to_the_insurer(): void
    {
        $response = $this->postJson(route('simulate-personal-accidents-public'), $this->personalAccidentsPayload([
            'policyHolderNIF' => '512345678',
        ]));

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertSame('512345678', Simulation::first()->form_data['policyHolderNIF']);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'sims.realvidaseguros.pt')
            && ! str_contains($request->url(), 'authentication')
            && ! str_contains($request->body(), '512345678'));
    }

    public function test_the_internal_authenticated_simulator_keeps_its_contract(): void
    {
        // Simulador interno (autenticado): o NIF já era opcional e já exigia
        // formato quando preenchido. Este PR não lhe toca — fica aqui fixado.
        // O default da coluna (true) só chega ao modelo depois de recarregar;
        // fixa-se aqui para o middleware insurance.access deixar passar.
        $user = User::factory()->create(['can_access_insurance' => true]);

        // O endpoint interno devolve a resposta da seguradora + simulation_id
        // (sem chave success) — contrato diferente do público, e é assim que fica.
        $this->actingAs($user)
            ->postJson(route('simulate-health'), ['policyHolderAge' => 47, 'amount' => 25000])
            ->assertOk()
            ->assertJsonPath('premioTotalAnual', 123.45)
            ->assertJsonStructure(['simulation_id']);

        $this->actingAs($user)
            ->postJson(route('simulate-health'), ['policyHolderAge' => 47, 'amount' => 25000, 'policyHolderNIF' => '12345'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'O NIF deve ter exatamente 9 dígitos.');

        $this->assertSame(1, Simulation::count());
        $this->assertFalse(Simulation::first()->is_public);
    }
}
