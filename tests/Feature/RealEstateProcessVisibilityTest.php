<?php

namespace Tests\Feature;

use App\Models\RealEstateProcess;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-1166 — quem vê o quê (decisão 06/09, igual ao crédito): consultor só os
 * seus; DE/DDJ/Coordenador a estrutura; CEO/Direção e Gestor(a) de
 * Imobiliário tudo; sem papel no módulo → 403.
 */
class RealEstateProcessVisibilityTest extends TestCase
{
    use RefreshDatabase;
    use MakesRealEstateProcesses;

    private User $ddj;
    private User $de1;
    private User $de2;
    private User $c1;
    private User $c2;
    private User $c3;
    private RealEstateProcess $p1;
    private RealEstateProcess $p2;
    private RealEstateProcess $p3;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();

        $this->ddj = $this->userWithRole('JuniorDistrictDirector');
        $this->de1 = $this->userWithRole('TeamDirector', $this->ddj);
        $this->de2 = $this->userWithRole('TeamDirector');
        $this->c1 = $this->userWithRole('Consultant', $this->de1);
        $this->c2 = $this->userWithRole('Consultant', $this->de1);
        $this->c3 = $this->userWithRole('Consultant', $this->de2);

        $this->p1 = $this->makeProcess($this->c1, ['owner_name' => 'Dono Um']);
        $this->p2 = $this->makeProcess($this->c2, ['owner_name' => 'Dono Dois']);
        $this->p3 = $this->makeProcess($this->c3, ['owner_name' => 'Dono Três']);
    }

    private function novoCountFor(User $user): int
    {
        $count = null;
        $this->actingAs($user)->get(route('real-estate.processes'))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$count) {
                $page->component('RealEstateProcesses/Index');
                $count = collect($page->toArray()['props']['stages'])->firstWhere('label', 'Novo')['count'];
            });

        return (int) $count;
    }

    private function listOwnersFor(User $user): array
    {
        $owners = [];
        $this->actingAs($user)->get(route('real-estate.process.stage', ['stage' => 'Novo']))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$owners) {
                $page->component('RealEstateProcesses/List');
                $owners = collect($page->toArray()['props']['processes'])->pluck('ownerName')->sort()->values()->all();
            });

        return $owners;
    }

    public function test_a_consultant_sees_only_his_own_processes(): void
    {
        $this->assertSame(1, $this->novoCountFor($this->c1));
        $this->assertSame(['Dono Um'], $this->listOwnersFor($this->c1));

        $this->actingAs($this->c1)->get(route('real-estate.process.detail', ['id' => $this->p1->id]))->assertOk();
        $this->actingAs($this->c1)->get(route('real-estate.process.detail', ['id' => $this->p2->id]))->assertNotFound();
        $this->actingAs($this->c1)->patch(route('real-estate.process.update-priority', ['id' => $this->p2->id]), ['priority' => 'alta'])
            ->assertNotFound();
    }

    public function test_a_real_estate_agent_is_treated_like_a_consultant(): void
    {
        $agent = $this->userWithRole('RealEstateAgent', $this->de1);
        $own = $this->makeProcess($agent, ['owner_name' => 'Dono Agente']);

        $this->assertSame(['Dono Agente'], $this->listOwnersFor($agent));
        $this->actingAs($agent)->get(route('real-estate.process.detail', ['id' => $this->p1->id]))->assertNotFound();
        $this->actingAs($agent)->get(route('real-estate.process.detail', ['id' => $own->id]))->assertOk();
    }

    public function test_structure_roles_see_their_structure(): void
    {
        $this->assertSame(2, $this->novoCountFor($this->de1));
        $this->assertSame(['Dono Dois', 'Dono Um'], $this->listOwnersFor($this->de1));
        $this->actingAs($this->de1)->get(route('real-estate.process.detail', ['id' => $this->p3->id]))->assertNotFound();

        // O DDJ vê a estrutura inteira (DE + consultores).
        $this->assertSame(2, $this->novoCountFor($this->ddj));

        $this->assertSame(['Dono Três'], $this->listOwnersFor($this->de2));
    }

    /**
     * LF-100264 — RealEstateProcess::scopeVisibleTo: para ver, a estrutura de
     * um Diretor de Equipa é toda a que está abaixo dele (decisão do André,
     * 20/10). Um consultor debaixo do C1 entra nas listas e no detalhe do DE1;
     * mexer-lhe continua a ser só dos diretos (canEdit, getTeamMembers).
     */
    public function test_a_team_director_sees_his_second_level_but_edits_only_his_directs(): void
    {
        $deep = $this->userWithRole('Consultant', $this->c1);
        $p4 = $this->makeProcess($deep, ['owner_name' => 'Dono Fundo']);

        $this->assertSame(['Dono Dois', 'Dono Fundo', 'Dono Um'], $this->listOwnersFor($this->de1));
        $this->actingAs($this->de1)->get(route('real-estate.process.detail', ['id' => $p4->id]))->assertOk();
        // O alheio continua de fora.
        $this->actingAs($this->de1)->get(route('real-estate.process.detail', ['id' => $this->p3->id]))->assertNotFound();

        // EDITAR: encontra-o (ver), mas recusa (editar).
        $this->actingAs($this->de1)->patchJson(route('real-estate.process.update-priority', ['id' => $p4->id]), ['priority' => 'alta'])
            ->assertForbidden();
        $this->actingAs($this->de1)->patchJson(route('real-estate.process.update-priority', ['id' => $this->p1->id]), ['priority' => 'alta'])
            ->assertOk();
    }

    /**
     * LF-100264 — RealEstateProcessController::assignableUsers: criar um
     * processo em nome de alguém é EDITAR — só os diretos, nunca o 2.º nível.
     */
    public function test_a_team_director_creates_on_behalf_of_his_directs_only(): void
    {
        $deep = $this->userWithRole('Consultant', $this->c1);

        $this->actingAs($this->de1)->get(route('real-estate.process.create'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where(
                'users',
                fn ($users) => collect($users)->pluck('id')->sort()->values()->all()
                    === collect([$this->c1->id, $this->c2->id])->sort()->values()->all()
            ));
        $this->assertNotNull($deep->id);
    }

    /** LF-100264 — RealEstateProcessController::canBrowseConsultant: navegar é ver. */
    public function test_a_team_director_can_browse_his_second_level_consultant(): void
    {
        $deep = $this->userWithRole('Consultant', $this->c1);
        $this->makeProcess($deep, ['owner_name' => 'Dono Fundo']);

        $this->actingAs($this->de1)->get(route('real-estate.process.consultant', ['userId' => $deep->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('processes', fn ($list) => count($list) === 1));
        $this->actingAs($this->de1)->get(route('real-estate.process.consultant', ['userId' => $this->c3->id]))->assertNotFound();
    }

    public function test_management_and_the_real_estate_manager_see_everything(): void
    {
        foreach (['RealEstateManager', 'CEO', 'OperationsDirector', 'FinancialDirector'] as $role) {
            $user = $this->userWithRole($role);
            $this->assertSame(3, $this->novoCountFor($user), $role);
            $this->actingAs($user)->get(route('real-estate.process.detail', ['id' => $this->p3->id]))->assertOk();
        }
    }

    public function test_users_without_a_role_in_the_module_get_403(): void
    {
        $noRole = User::factory()->create();
        $this->actingAs($noRole)->get(route('real-estate.processes'))->assertForbidden();
        $this->actingAs($noRole)->get(route('real-estate.process.detail', ['id' => $this->p1->id]))->assertForbidden();

        foreach (['Trainee', 'Trainer', 'MarketingDirector', 'AcademyDirector', 'CreditManager'] as $role) {
            $this->actingAs($this->userWithRole($role))->get(route('real-estate.processes'))->assertForbidden();
        }
    }

    public function test_the_consultant_grouping_is_hidden_from_consultants_and_scoped_for_directors(): void
    {
        $this->actingAs($this->c1)->get(route('real-estate.processes'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('showConsultants', false)->where('consultants', []));

        $this->actingAs($this->de1)->get(route('real-estate.processes'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('showConsultants', true)
                ->where('consultants', fn ($list) => collect($list)->pluck('id')->sort()->values()->all() === [$this->c1->id, $this->c2->id]));

        $this->actingAs($this->c1)->get(route('real-estate.process.consultant', ['userId' => $this->c1->id]))->assertForbidden();
        $this->actingAs($this->de1)->get(route('real-estate.process.consultant', ['userId' => $this->c1->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('processes', fn ($list) => count($list) === 1));
    }

    public function test_structure_roles_cannot_browse_consultants_outside_their_structure(): void
    {
        // Nem o nome de um utilizador alheio sai pela rota do consultor.
        $this->actingAs($this->de1)->get(route('real-estate.process.consultant', ['userId' => $this->c3->id]))->assertNotFound();
        $this->actingAs($this->de1)->get(route('real-estate.process.stage', ['stage' => 'Novo', 'consultant_id' => $this->c3->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('activeFilters.consultant', null));

        $this->actingAs($this->userWithRole('RealEstateManager'))->get(route('real-estate.process.consultant', ['userId' => $this->c3->id]))->assertOk();
    }

    public function test_view_only_roles_get_no_drag_and_drop(): void
    {
        $this->actingAs($this->userWithRole('OperationsDirector'))->get(route('real-estate.process.stage', ['stage' => 'Novo']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canUseDragAndDrop', false));
        $this->actingAs($this->c1)->get(route('real-estate.process.stage', ['stage' => 'Novo']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canUseDragAndDrop', true));
    }

    public function test_search_filters_by_owner_number_and_property(): void
    {
        $manager = $this->userWithRole('RealEstateManager');

        $this->actingAs($manager)->get(route('real-estate.process.search', ['search' => 'Dois']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('processes', fn ($list) => collect($list)->pluck('ownerName')->all() === ['Dono Dois']));

        $this->actingAs($manager)->get(route('real-estate.process.search', ['search' => $this->p3->number]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('processes', fn ($list) => collect($list)->pluck('ownerName')->all() === ['Dono Três']));
    }
}
