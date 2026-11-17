<?php

namespace Tests\Feature;

use App\Models\Simulation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Support\FakesRealVida;
use Tests\TestCase;

/**
 * LF-100649 (auditoria, leads #61, #62, #69) — os simuladores públicos:
 * as rotas de consulta anónimas sem limite e com login novo na Real Vida a
 * cada pedido; form_data a guardar o corpo inteiro do pedido; id da profissão
 * sem validação a entrar no URL da seguradora. A Real Vida nunca é chamada.
 */
class PublicSimulatorHardeningTest extends TestCase
{
    use RefreshDatabase;
    use FakesRealVida;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'services.real_vida.vp.username' => 'u',
            'services.real_vida.vp.password' => 'p',
        ]);
    }

    public function test_question_lookup_is_throttled_per_ip(): void
    {
        $this->fakeRealVida(['*sims/apg/question/*' => Http::response([], 200)]);

        for ($i = 0; $i < 60; $i++) {
            $this->assertNotSame(429, $this->getJson('/simular/acidentes-pessoais/perguntas/5')->status(), "request {$i}");
        }

        $this->getJson('/simular/acidentes-pessoais/perguntas/5')->assertStatus(429);
    }

    public function test_non_numeric_profession_id_is_a_404_and_never_reaches_the_insurer(): void
    {
        $this->fakeRealVida();

        $this->getJson('/simular/acidentes-pessoais/perguntas/abc')->assertNotFound();
        $this->getJson('/simular/acidentes-pessoais/perguntas/5..%2Fadmin')->assertNotFound();

        $this->assertRealVidaNotCalled();
    }

    public function test_public_simulation_stores_only_the_known_fields(): void
    {
        $this->fakeRealVida();

        $this->postJson(route('simulate-vp-public'), $this->vpPayload([
            'lixo' => str_repeat('x', 50000),
            'outro' => ['a' => 1],
        ]))->assertOk();

        $stored = Simulation::firstOrFail()->form_data;
        $this->assertArrayNotHasKey('lixo', $stored);
        $this->assertArrayNotHasKey('outro', $stored);
        $this->assertSame(150000, $stored['capital']);
        $this->assertSame([0, 3], $stored['risks']);
    }

    public function test_public_personal_accidents_keeps_what_the_result_needs(): void
    {
        $this->fakeRealVida();

        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload(['lixo' => 'x']))->assertOk();

        $simulation = Simulation::firstOrFail();
        $this->assertArrayNotHasKey('lixo', $simulation->form_data);
        $this->assertSame(77, $simulation->form_data['payment']);
        $this->assertNotNull($simulation->premium_total);
    }

    public function test_nested_values_are_bounded(): void
    {
        $this->fakeRealVida();

        $this->postJson(route('simulate-vp-public'), $this->vpPayload([
            'name1' => str_repeat('a', 900),
            'risks' => range(1, 50),
        ]))->assertOk();

        $stored = Simulation::firstOrFail()->form_data;
        $this->assertSame(500, mb_strlen($stored['name1']));
        $this->assertCount(20, $stored['risks']);
    }

    public function test_an_array_under_a_plain_field_is_not_stored(): void
    {
        $this->fakeRealVida();

        $this->postJson(route('simulate-vp-public'), $this->vpPayload([
            'name1' => [str_repeat('x', 50000)],
        ]))->assertOk();

        $this->assertNull(Simulation::firstOrFail()->form_data['name1']);
    }

    public function test_health_household_is_limited_to_ten_people(): void
    {
        $this->seed(\Database\Seeders\FamilyRelationshipSeeder::class);
        $this->fakeRealVida();
        $code = (int) \App\Models\FamilyRelationship::whereNotIn('name', ['Tomador', 'Nenhum', 'Cônjuge'])->value('rv_code');
        $rows = fn (int $n) => array_fill(0, $n, ['age' => 30, 'relationship' => $code]);

        $this->postJson(route('simulate-health-public'), ['policyHolderAge' => 40, 'houseHolders' => $rows(11)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('houseHolders');
        $this->assertSame(0, Simulation::count());
    }

    public function test_health_household_blank_padding_row_does_not_count(): void
    {
        $this->seed(\Database\Seeders\FamilyRelationshipSeeder::class);
        $this->fakeRealVida(['*sims/health/aggregate/ext*' => Http::response([], 200)]);
        $code = (int) \App\Models\FamilyRelationship::whereNotIn('name', ['Tomador', 'Nenhum', 'Cônjuge'])->value('rv_code');
        $rows = array_fill(0, 10, ['age' => 30, 'relationship' => $code]);
        $rows[] = ['age' => '', 'relationship' => ''];

        $this->postJson(route('simulate-health-public'), ['policyHolderAge' => 40, 'houseHolders' => $rows])
            ->assertJsonMissingValidationErrors('houseHolders');
    }
}
