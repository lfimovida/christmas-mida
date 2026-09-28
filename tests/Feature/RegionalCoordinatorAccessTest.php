<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * LF-100326 — decisão do André (24/09/2026): os Coordenadores Norte/Sul entram
 * em /processos e na Academia COMO o Coordenador.
 *
 * Cada teste corre para os dois regionais E para o Coordenador: o Coordenador
 * é a âncora — o regional tem de dar o MESMO resultado, com a mesma forma de
 * estrutura. O âmbito medido (e registado no PR):
 *   - /processos: o próprio + a SUA estrutura (supervisor_id), nunca a rede;
 *   - candidatos: lê a rede toda (como o Coordenador — VisibilityScope não
 *     governa o papel), mas só trabalha nos da sua estrutura.
 */
class RegionalCoordinatorAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
    }

    public static function coordinatorRoles(): array
    {
        return [
            'Coordenador (âncora)' => ['Coordinator'],
            'Coordenador Norte' => ['NorthCoordinator'],
            'Coordenador Sul' => ['SouthCoordinator'],
        ];
    }

    private function userWithRole(string $role, ?User $supervisor = null): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'can_access_insurance' => true,
            'supervisor_id' => $supervisor?->id,
        ]);
        $user->assignRole($role);

        return $user;
    }

    /** @return array{0: User, 1: User, 2: User} coordenador, DE da estrutura, consultor de fora */
    private function structure(string $role): array
    {
        $coordinator = $this->userWithRole($role);
        $director = $this->userWithRole('TeamDirector', $coordinator);
        $outsider = $this->userWithRole('Consultant', $this->userWithRole('TeamDirector'));

        return [$coordinator, $director, $outsider];
    }

    private function creditProcess(User $creator, string $priority): Proposal
    {
        $status = ProposalStatus::where('business_sector_id', 2)->orderBy('id')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug' => 'funding-pending-validation',
                'name' => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => $creator->id,
            'stage' => 'Documentos em validação',
            'priority' => $priority,
        ]);
    }

    private function candidateOwnedBy(User $owner, string $email): AcademyCandidate
    {
        return AcademyCandidate::create([
            'nome_completo' => 'Candidato de '.$owner->id,
            'email' => $email,
            'contacto' => '+351912345679',
            'status' => 'pending',
            'recruitment_stage' => 'novo',
            'owner_id' => $owner->id,
        ]);
    }

    /** @dataProvider coordinatorRoles */
    public function test_processes_show_own_and_structure_but_not_the_network($role): void
    {
        [$coordinator, $director, $outsider] = $this->structure($role);
        $consultant = $this->userWithRole('Consultant', $director);

        $this->creditProcess($consultant, 'baixa'); // estrutura (2 níveis abaixo)
        $this->creditProcess($coordinator, 'media'); // o próprio
        $this->creditProcess($outsider, 'alta');     // outra estrutura

        $this->withoutVite()->actingAs($coordinator)->get(route('processes'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ProcessManagement/Index')
                // Âncora: o da estrutura e o próprio contam.
                ->where('priorities.baixa', 1)
                ->where('priorities.media', 1)
                // Não é «tudo por acidente»: o da outra estrutura não conta.
                ->where('priorities.alta', 0)
                ->where('canCreateProcesso', true));
    }

    /** @dataProvider coordinatorRoles */
    public function test_academy_read_only_pages_and_candidates_open($role): void
    {
        $coordinator = $this->userWithRole($role);

        foreach (['academy.index', 'academy.trainees.index', 'academy.classes.index', 'academy.documents.index'] as $name) {
            $this->withoutVite()->actingAs($coordinator)->get(route($name))->assertOk();
        }

        $this->withoutVite()->actingAs($coordinator)->get(route('academy.candidates.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Academy/Candidates/Index')
                ->where('isReadOnly', false));
    }

    /** @dataProvider coordinatorRoles */
    public function test_candidates_read_the_network_but_work_only_in_the_structure($role): void
    {
        [$coordinator, $director, $outsider] = $this->structure($role);
        $inside = $this->candidateOwnedBy($director, 'dentro.lf100326@gmail.com');
        $outside = $this->candidateOwnedBy($outsider, 'fora.lf100326@gmail.com');

        // Leitura: a rede toda, como o Coordenador (VisibilityScope não governa o papel).
        $this->withoutVite()->actingAs($coordinator)->get(route('academy.candidates.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('candidates.total', 2));

        // Âncora: trabalha no candidato da sua estrutura.
        $this->actingAs($coordinator)
            ->post(route('academy.candidates.add-note', $inside->id), ['note' => 'Entrevista feita.'])
            ->assertSuccessful();
        $this->assertDatabaseHas('candidate_notes', ['candidate_id' => $inside->id, 'user_id' => $coordinator->id]);

        // …e não no de outra estrutura.
        $this->actingAs($coordinator)
            ->post(route('academy.candidates.add-note', $outside->id), ['note' => 'x'])
            ->assertForbidden();
    }

    public function test_equipa_stays_closed_to_the_regionals_as_to_the_coordinator(): void
    {
        // O Coordenador não entra em /equipa (StaffManagementAccess); os
        // regionais também não — a decisão foi «como o Coordenador».
        foreach (['Coordinator', 'NorthCoordinator', 'SouthCoordinator'] as $role) {
            $this->actingAs($this->userWithRole($role))->get(route('staff'))
                ->assertRedirect(route('dashboard'));
        }
        // Âncora: a mesma rota abre a quem a guarda deixa.
        $this->withoutVite()->actingAs($this->userWithRole('NationalCoordinator'))->get(route('staff'))->assertOk();
    }
}
