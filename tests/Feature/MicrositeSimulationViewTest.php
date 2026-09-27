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
 *      Revisão do #403: a vista é um registo interno, por isso o nome fica
 *      depois de o consultor sair da venda, com «(já não é consultor)».
 *  (2) O link do microsite do backoffice (User::micrositeUrl) não excluía
 *      Inactive, e a página pública recusa-o: link partido. As duas passam
 *      pela mesma regra (User::hasLiveMicrosite). O Perfil (revisão do #403)
 *      recebe o link do mesmo helper em vez de o construir a partir do slug.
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

    /** @return array{0: array, 1: ?string, 2: bool} [form_data da resposta, nome do consultor, microsite vivo] */
    private function openAsStaff(Simulation $simulation): array
    {
        $props = $this->actingAs($this->staff())
            ->get(route('simulation.view', $simulation->id))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertArrayHasKey('micrositeConsultorName', $props, 'a vista recebe sempre a prop, mesmo null');
        $this->assertArrayHasKey('micrositeConsultorActive', $props);

        return [$props['simulation']['form_data'], $props['micrositeConsultorName'], $props['micrositeConsultorActive']];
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
        [$formData, $name, $active] = $this->openAsStaff($simulation);

        // Âncora: os campos do cliente continuam lá.
        $this->assertSame(150000, $formData['capital']);
        $this->assertSame('1980-05-01', $formData['birthDay1Insurance']);
        // O nome resolvido, do agente certo, com o microsite vivo.
        $this->assertSame('Ana Ribeiro', $name);
        $this->assertTrue($active);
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

    /**
     * Revisão do #403 (decisão do orquestrador): a vista do staff é registo
     * interno — quem pediu a simulação foi aquele consultor. Depois de ele sair
     * da venda (Inactive ou back-office) o nome fica, marcado como «já não é
     * consultor»; a página pública e as leads continuam a recusá-lo.
     */
    public function test_the_slug_of_an_agent_who_left_sales_keeps_the_historical_name(): void
    {
        $this->makeAgent('Rui Estevez');
        $agent = $this->makeAgent('Rui Esteves');
        $simulation = $this->publicSimulation($agent->microsite_slug);

        [, $before, $activeBefore] = $this->openAsStaff($simulation);
        $this->assertSame('Rui Esteves', $before, 'âncora: com o papel comercial o nome aparece');
        $this->assertTrue($activeBefore);

        // Inactive E o papel comercial.
        $agent->assignRole('Inactive');
        [$formData, $after, $activeAfter] = $this->openAsStaff($simulation);
        $this->assertSame('Rui Esteves', $after, 'o nome histórico fica');
        $this->assertFalse($activeAfter, 'marcado como já não consultor');
        $this->assertArrayNotHasKey('consultor', $formData);
        $this->assertNull(User::findMicrositeAgent($agent->microsite_slug), 'a regra pública continua a recusá-lo');

        // Arquivado de vez (syncRoles) e passado para o back-office: igual.
        foreach ([['Inactive'], ['MarketingDirector']] as $roles) {
            $agent->syncRoles($roles);
            [, $name, $active] = $this->openAsStaff($simulation);
            $this->assertSame('Rui Esteves', $name, implode(',', $roles));
            $this->assertFalse($active, implode(',', $roles));
        }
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

    // --- (3) o link do Perfil -------------------------------------------------

    private function profileMicrositeUrl(User $user): ?string
    {
        $props = $this->actingAs($user)->get('/perfil')->assertOk()->viewData('page')['props'];
        $this->assertArrayHasKey('micrositeUrl', $props, 'o Perfil recebe sempre a prop, mesmo null');

        return $props['micrositeUrl'];
    }

    public function test_the_profile_link_comes_from_the_helper_and_disappears_when_leaving_sales(): void
    {
        $agent = $this->makeAgent('Sara Pinto');
        $slug = $agent->microsite_slug;

        // Âncora: um consultor activo vê o link, e o link abre.
        $url = $this->profileMicrositeUrl($agent);
        $this->assertSame(route('microsite.show', ['slug' => $slug]), $url);
        $this->get($url)->assertOk();

        // Passado para o back-office com o slug antigo: sem link (a página dá 404).
        $agent->syncRoles(['MarketingDirector']);
        $agent = $agent->fresh();
        $this->assertSame($slug, $agent->microsite_slug, 'o slug antigo continua na BD');
        $this->get('/consultor/' . $slug)->assertNotFound();
        $this->assertNull($this->profileMicrositeUrl($agent));
    }

    public function test_the_profile_of_an_inactive_consultant_has_no_link(): void
    {
        $agent = $this->makeAgent('Sara Pintos');
        $this->assertStringEndsWith('/consultor/sara-pintos', (string) $this->profileMicrositeUrl($agent), 'âncora');

        // LF-100349 — um Inactive já não abre o Perfil (EnsureUserIsActive o
        // desliga em qualquer rota web); a regra que alimenta a prop continua
        // a ser o helper, que dá null.
        $agent->assignRole('Inactive');
        $this->assertNull($agent->fresh()->micrositeUrl());
        $this->actingAs($agent->fresh())->get('/perfil')->assertRedirect(route('login'));
        $this->assertGuest();
    }
}
