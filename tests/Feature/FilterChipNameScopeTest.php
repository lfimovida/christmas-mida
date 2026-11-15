<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100290 — the «A mostrar apenas …» chip resolved the `consultant_id` from
 * the URL with a bare User::find(), never asked against the viewer's scope. A
 * Diretor de Equipa opening `/processos?consultant_id=<someone from another
 * team>` read that person's name over a board at 0: the processes did not leak,
 * the name did — and with sequential ids the chip was an oracle of the
 * company's staff list.
 *
 * The rule pinned here: a name is resolved only for someone the viewer's scope
 * reaches, and an id outside it gets exactly the response a non-existent id
 * gets. Same on `proposal.review`, which names its narrowing through the same
 * label service.
 */
class FilterChipNameScopeTest extends TestCase
{
    use RefreshDatabase;

    private const MISSING_ID = 987654;

    private User $de;
    private User $consultantA;
    private User $consultantB;
    private User $outsider;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Consultant', 'TeamDirector', 'CreditManager', 'CreditTeamManager'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);

        foreach ([
            [1, 'insurance-pending-validation', 'Pendente de Validação'],
            [2, 'funding-pending-validation', 'Pendente de Validação'],
        ] as [$sector, $slug, $name]) {
            if (! ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill([
                    'slug' => $slug,
                    'name' => $name,
                    'business_sector_id' => $sector,
                ])->save();
            }
        }

        $this->de = $this->person('Diretora de Equipa', 'TeamDirector');
        $this->consultantA = $this->person('Consultor A', 'Consultant', $this->de);
        $this->consultantB = $this->person('Consultora B', 'Consultant', $this->de);
        $this->outsider = $this->person('Consultor Sem Chefia', 'Consultant');

        Proposal::factory()->credit()->stage('Documentos Aprovados')->create(['creator_id' => $this->outsider->id]);
    }

    private function person(string $name, string $role, ?User $supervisor = null): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'can_access_insurance' => true,
            'supervisor_id' => $supervisor?->id,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function props(User $viewer, string $route, array $query = []): array
    {
        $payload = [];

        $this->actingAs($viewer)->get(route($route, $query))
            ->assertInertia(function (Assert $page) use (&$payload) {
                $payload = $page->toArray()['props'];
            });

        return $payload;
    }

    private function boardFilters(User $viewer, array $query): array
    {
        return $this->props($viewer, 'processes', $query)['activeFilters'];
    }

    public function test_a_team_director_gets_no_name_for_someone_from_another_team(): void
    {
        $outside = $this->boardFilters($this->de, ['consultant_id' => $this->outsider->id]);
        $missing = $this->boardFilters($this->de, ['consultant_id' => self::MISSING_ID]);

        $this->assertNull($outside['consultant'], 'o nome de quem a diretora não vê não pode chegar ao chip');
        $this->assertSame($missing, $outside, 'um id de fora tem de responder como um id que não existe');
    }

    public function test_a_team_director_still_sees_the_chip_for_her_own_consultant(): void
    {
        $filters = $this->boardFilters($this->de, ['consultant_id' => $this->consultantA->id]);

        $this->assertSame(
            ['id' => $this->consultantA->id, 'name' => 'Consultor A'],
            $filters['consultant'],
            'o estreitamento real tem de continuar visível'
        );
    }

    public function test_a_team_label_names_only_the_people_in_scope(): void
    {
        $filters = $this->boardFilters($this->de, [
            'consultant_ids' => implode(',', [$this->consultantA->id, $this->consultantB->id, $this->outsider->id]),
        ]);

        $this->assertSame(['Consultor A', 'Consultora B'], $filters['team']['names']);
        $this->assertStringStartsWith('2 ', $filters['team']['label']);

        $onlyOutside = $this->boardFilters($this->de, ['consultant_ids' => (string) $this->outsider->id]);
        // LF-100264 (#652): a lista vem vazia mas estreitada, por isso o chip
        // fica (com o ✕), sem nomear ninguém de fora do âmbito.
        $this->assertSame('0 consultores', $onlyOutside['team']['label']);
        $this->assertSame([], $onlyOutside['team']['names']);
    }

    public function test_a_role_that_sees_every_process_still_resolves_anyone(): void
    {
        $manager = $this->person('Super Gestora', 'CreditManager');

        $filters = $this->boardFilters($manager, ['consultant_id' => $this->outsider->id]);

        $this->assertSame('Consultor Sem Chefia', $filters['consultant']['name'] ?? null);
    }

    public function test_a_credit_team_manager_resolves_only_people_on_her_processes(): void
    {
        $gc = $this->person('Gestora de Crédito', 'CreditTeamManager');
        Proposal::factory()->credit()->stage('Documentos Aprovados')->create([
            'creator_id' => $this->consultantA->id,
            'credit_manager_id' => $gc->id,
        ]);

        $this->assertSame('Consultor A', $this->boardFilters($gc, ['consultant_id' => $this->consultantA->id])['consultant']['name'] ?? null);
        $this->assertNull($this->boardFilters($gc, ['consultant_id' => $this->outsider->id])['consultant']);
    }

    public function test_review_proposals_gives_a_consultant_no_name_for_someone_else(): void
    {
        $outside = $this->props($this->consultantA, 'proposal.review', ['user_ids' => (string) $this->outsider->id]);
        $missing = $this->props($this->consultantA, 'proposal.review', ['user_ids' => (string) self::MISSING_ID]);

        $this->assertNull($outside['teamFilter'], 'um consultor não resolve o nome de outra pessoa');
        $this->assertSame($missing['teamFilter'], $outside['teamFilter']);
        $this->assertSame($missing['selectedUserIds'], $outside['selectedUserIds']);
    }

    public function test_review_proposals_team_director_names_her_team_but_not_outsiders(): void
    {
        $outside = $this->props($this->de, 'proposal.review', ['user_ids' => (string) $this->outsider->id]);
        $this->assertNull($outside['teamFilter']);

        $inside = $this->props($this->de, 'proposal.review', ['user_ids' => (string) $this->consultantA->id]);
        $this->assertSame(['Consultor A'], $inside['teamFilter']['names'] ?? null);
    }
}
