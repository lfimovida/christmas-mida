<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\User;
use App\Support\ReviewProposalsAccess;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1503 (ticket TK-3, André 22/10) — o Coordenador Nacional volta a ter
 * «Rever Propostas», com a rede toda.
 *
 * Depois de emitir, CCUpload.jsx mandava toda a gente para /proposta/revisao;
 * ao Nacional (tirado de ReviewProposalsAccess a 24/09, 3d690f25c) isso dava um
 * 404. Aqui: o Nacional entra e vê a rede (também quem não está na sua
 * subárvore), quem continua fora leva 404, e o destino depois de emitir abre a
 * cada papel que consegue emitir.
 *
 * NOTA: precisa de MySQL (as migrações são MySQL-only).
 */
class NationalCoordinatorReviewProposalsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
    }

    private function userWithRole(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes + ['email_verified_at' => now(), 'can_access_insurance' => true]);
        $user->assignRole($role);

        return $user;
    }

    /** @return list<int> os ids das propostas que a lista entrega a este utilizador */
    private function proposalIdsFor(User $viewer): array
    {
        $ids = null;
        $this->actingAs($viewer)->get(route('proposal.review', [
            'start_date' => now()->subYear()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
        ]))
            ->assertOk()
            ->assertInertia(function ($page) use (&$ids) {
                $ids = collect($page->toArray()['props']['proposals'])->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            });

        return $ids;
    }

    public function test_the_national_coordinator_opens_the_list_and_reads_the_whole_network(): void
    {
        $nc = $this->userWithRole('NationalCoordinator');
        // Ninguém está debaixo do Nacional: a rede toda não é a subárvore dele.
        $inside = $this->userWithRole('Consultant', ['supervisor_id' => $nc->id]);
        $outside = $this->userWithRole('Consultant');
        $ceo = $this->userWithRole('CEO');

        $mine = Proposal::factory()->insurance()->create(['creator_id' => $inside->id]);
        $theirs = Proposal::factory()->insurance()->create(['creator_id' => $outside->id]);
        $ceoOwn = Proposal::factory()->insurance()->create(['creator_id' => $ceo->id]);

        $this->assertTrue(ReviewProposalsAccess::allows($nc));

        $seen = $this->proposalIdsFor($nc);
        $this->assertContains($mine->id, $seen);
        $this->assertContains($theirs->id, $seen, 'o Nacional lê a rede toda, não só a sua subárvore');
        // A produção pessoal do CEO fica fora para os coordenadores (ProductionScope, LF-100341).
        $this->assertNotContains($ceoOwn->id, $seen);

        // Âncoras: o CEO vê as três, o consultor só a sua.
        $this->assertSame([$mine->id, $theirs->id, $ceoOwn->id], $this->proposalIdsFor($ceo));
        $this->assertSame([$theirs->id], $this->proposalIdsFor($outside));
    }

    /** @return array<string, array{string}> */
    public static function rolesStillRefused(): array
    {
        return [
            'Diretor de Operações' => ['OperationsDirector'],
            'SuperAdmin' => ['SuperAdmin'],
        ];
    }

    /** @dataProvider rolesStillRefused */
    public function test_a_role_still_outside_the_list_still_gets_404(string $role): void
    {
        $this->actingAs($this->userWithRole('NationalCoordinator'))->get(route('proposal.review'))->assertOk();

        $user = $this->userWithRole($role);
        $this->assertFalse(ReviewProposalsAccess::allows($user));
        $this->actingAs($user)->get(route('proposal.review'))->assertNotFound();
    }

    public function test_a_credit_only_national_coordinator_is_still_refused(): void
    {
        $user = $this->userWithRole('NationalCoordinator', ['can_access_insurance' => false]);

        $this->assertFalse(ReviewProposalsAccess::allows($user));
        $this->actingAs($user)->get(route('proposal.review'))->assertNotFound();
    }

    /**
     * Depois de emitir, CCUpload.jsx vai para afterIssueRouteName(routeAccess)
     * (resources/js/Utils/afterIssue.js): «Rever Propostas» quando
     * routeAccess.reviewProposals é true, senão a página inicial. O lado JS
     * está em tests/js/afterIssueRedirect.test.mjs; aqui, para cada papel que
     * consegue começar uma emissão, o destino que essa regra escolhe abre-lhe
     * com 200.
     */
    public function test_the_post_issue_destination_opens_for_every_role_that_can_issue(): void
    {
        $issuers = 0;
        $toList = 0;
        $toHome = 0;
        $failures = [];
        $sawNationalCoordinator = false;

        foreach (Role::pluck('name') as $role) {
            $user = $this->userWithRole($role);

            if ($this->actingAs($user)->get(route('proposal.business-sector'))->status() !== 200) {
                continue;
            }
            $issuers++;

            $access = null;
            $home = $this->actingAs($user)->get(route('homepage'));
            if ($home->status() !== 200) {
                $failures[] = "{$role}: emite, mas a página inicial devolve {$home->status()}";
                continue;
            }
            $home->assertInertia(function ($page) use (&$access) {
                $access = $page->toArray()['props']['routeAccess'] ?? null;
            });

            // Espelho de afterIssueRouteName() — ver o teste JS.
            $target = ($access['reviewProposals'] ?? null) === true ? 'proposal.review' : 'homepage';
            $target === 'proposal.review' ? $toList++ : $toHome++;

            $status = $this->actingAs($user)->get(route($target))->status();
            if ($status !== 200) {
                $failures[] = "{$role}: depois de emitir vai para {$target}, que devolve {$status}";
            }

            if ($role === 'NationalCoordinator') {
                $sawNationalCoordinator = true;
                $this->assertSame('proposal.review', $target, 'o Nacional volta a «Rever Propostas» depois de emitir');
            }
        }

        $this->assertSame([], $failures);
        $this->assertTrue($sawNationalCoordinator, 'o Coordenador Nacional deixou de conseguir emitir: o teste não o cobre');
        // Âncoras: o percurso viu os dois destinos, e o Nacional emite.
        $this->assertGreaterThan(0, $toList);
        $this->assertGreaterThan(0, $toHome, 'nenhum papel caiu na página inicial: a regra do fallback não foi exercida');
        $this->assertGreaterThan(2, $issuers);
    }
}
