<?php

namespace Tests\Feature;

use App\Models\Simulation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100331 — restos do microsite (revisão do #381).
 *
 *  (1) A vista de simulação do staff (simulacoes/{id}/ver) mostrava o slug do
 *      microsite (form_data.consultor) como se fosse um campo do cliente:
 *      «Consultor: utilizador-12». Agora o slug sai dos dados do formulário e
 *      volta como o NOME do consultor, resolvido com a regra da página
 *      pública; slug inválido ou de quem já não vende → nada.
 *  (2) O link do microsite do backoffice (User::micrositeUrl) não excluía
 *      Inactive, e a página pública recusa-o: link partido. As duas passam
 *      pela mesma regra (User::hasLiveMicrosite).
 */
class MicrositeSimulationViewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'Consultant', 'Inactive', 'MarketingDirector'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
    }

    private function makeAgent(string $name, string $role = 'Consultant'): User
    {
        $agent = User::factory()->create(['name' => $name]);
        $agent->assignRole($role);
        if (! $agent->microsite_slug) {
            $agent->forceFill(['microsite_slug' => User::generateUniqueMicrositeSlug($agent->name, $agent->id)])->save();
        }

        return $agent->fresh();
    }

    private function staff(): User
    {
        $staff = User::factory()->create(['name' => 'Direcção de Marketing']);
        $staff->assignRole('MarketingDirector');
        $staff->forceFill(['can_access_insurance' => true])->save();

        return $staff;
    }

    private function publicSimulation(?string $consultorSlug): Simulation
    {
        $formData = [
            'numberOfInsurances' => 1,
            'birthDay1Insurance' => '1980-05-01',
            'capital' => 150000,
        ];
        if ($consultorSlug !== null) {
            $formData['consultor'] = $consultorSlug;
        }

        return Simulation::create([
            'simulation_type' => 'vp',
            'is_public' => true,
            'email' => 'visitante.microsite@exemplo.pt',
            'form_data' => $formData,
            'premium_total' => 123.45,
        ]);
    }

    /** @return array{0: array, 1: ?string} [form_data da resposta, nome do consultor] */
    private function openAsStaff(Simulation $simulation): array
    {
        $props = $this->actingAs($this->staff())
            ->get(route('simulation.view', $simulation->id))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertArrayHasKey('micrositeConsultorName', $props, 'a vista recebe sempre a prop, mesmo null');

        return [$props['simulation']['form_data'], $props['micrositeConsultorName']];
    }

    // --- (1) a vista do staff -------------------------------------------------

    public function test_a_microsite_slug_shows_as_the_consultants_name_outside_the_client_fields(): void
    {
        // Dois agentes cujos nomes e slugs só diferem no último carácter: um
        // match por prefixo ou o agente errado dá o outro nome.
        $this->makeAgent('Ana Ribeiros');
        $agent = $this->makeAgent('Ana Ribeiro');
        $this->assertSame('ana-ribeiro', $agent->microsite_slug);

        $simulation = $this->publicSimulation($agent->microsite_slug);
        [$formData, $name] = $this->openAsStaff($simulation);

        // Âncora: os campos do cliente continuam lá.
        $this->assertSame(150000, $formData['capital']);
        $this->assertSame('1980-05-01', $formData['birthDay1Insurance']);
        // O nome resolvido, do agente certo.
        $this->assertSame('Ana Ribeiro', $name);
        // O slug cru não é um campo do cliente.
        $this->assertArrayNotHasKey('consultor', $formData);
        $this->assertNotContains($agent->microsite_slug, $formData);

        // Só a resposta muda: o registo guarda o slug (é dele que a lead saiu).
        $this->assertSame('ana-ribeiro', $simulation->fresh()->form_data['consultor']);
    }

    public function test_a_simulation_without_a_slug_shows_no_consultant(): void
    {
        $this->makeAgent('Ana Ribeiro');
        [$formData, $name] = $this->openAsStaff($this->publicSimulation(null));

        $this->assertSame(150000, $formData['capital']);
        $this->assertNull($name);
    }

    public function test_an_unknown_slug_shows_nothing_not_the_raw_slug(): void
    {
        $this->makeAgent('Ana Ribeiro');
        [$formData, $name] = $this->openAsStaff($this->publicSimulation('slug-que-nao-existe'));

        $this->assertSame(150000, $formData['capital']);
        $this->assertNull($name);
        $this->assertArrayNotHasKey('consultor', $formData);
        $this->assertNotContains('slug-que-nao-existe', $formData);
    }

    public function test_the_slug_of_an_inactive_agent_shows_nothing(): void
    {
        $agent = $this->makeAgent('Rui Esteves');
        $simulation = $this->publicSimulation($agent->microsite_slug);

        [, $before] = $this->openAsStaff($simulation);
        $this->assertSame('Rui Esteves', $before, 'âncora: com o papel comercial o nome aparece');

        $agent->assignRole('Inactive');
        [$formData, $after] = $this->openAsStaff($simulation);

        $this->assertNull($after);
        $this->assertArrayNotHasKey('consultor', $formData);
    }

    // --- (2) o link do microsite ---------------------------------------------

    public function test_the_microsite_link_follows_the_public_page_rule_for_inactive_agents(): void
    {
        $agent = $this->makeAgent('Marta Lopes');
        $slug = $agent->microsite_slug;

        // Âncora: um consultor activo tem link, e o link abre.
        $this->assertSame(route('microsite.show', ['slug' => $slug]), $agent->micrositeUrl());
        $this->get($agent->micrositeUrl())->assertOk();

        // Inactive E o papel comercial (assignRole, importação): a página
        // recusa, e o link deixa de se gerar.
        $agent->assignRole('Inactive');
        $agent = $agent->fresh();
        $this->assertTrue($agent->hasRole('Consultant'), 'o papel comercial continua lá');
        $this->get('/consultor/' . $slug)->assertNotFound();
        $this->assertNull(User::findMicrositeAgent($slug));
        $this->assertFalse($agent->hasLiveMicrosite());
        $this->assertNull($agent->micrositeUrl());
    }

    public function test_an_archived_agent_has_no_microsite_link(): void
    {
        $agent = $this->makeAgent('Marta Lopes');
        $this->assertStringEndsWith('/consultor/marta-lopes', (string) $agent->micrositeUrl(), 'âncora: o link existe e termina no slug');

        $agent->syncRoles(['Inactive']);

        $this->assertNull($agent->fresh()->micrositeUrl());
    }
}
