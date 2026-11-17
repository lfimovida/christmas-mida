<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\MidaDigest\MidaDigestService;
use App\Services\Reminders\AtRiskPolicyService;
use App\Support\ProcessManagementAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100264 — a equipa de um Diretor de Equipa, para VER, é a estrutura toda;
 * para EDITAR, continuam a ser os diretos.
 *
 * Decisão do André (20/10/2026). Até aqui getTeamMembers() dava ao DE só os
 * diretos, e os contadores do separador Equipa contavam a subárvore: o
 * «Mais >>» abria uma lista mais curta do que o cartão (56 contra 27).
 *
 * A mudança passa por UMA função, User::getTeamViewScope(), e só nos sítios
 * que leem (a tabela VER/EDITAR está no PR). Cada teste abaixo fixa um sítio:
 * o DE vê o C2 (dois níveis abaixo, debaixo do C1) — e um alheio continua de
 * fora, para o teste não passar com o âmbito apagado. Os testes de EDITAR
 * fixam o outro lado: o mesmo DE continua a levar 403 a mexer no C2.
 *
 * Fora daqui, pelos fixtures que já lá estão: o separador Equipa
 * (TeamDashboardNumbersTest, TeamDashboardPendingDrilldownTest — a âncora
 * cartão = lista), o Imobiliário (RealEstateProcessVisibilityTest) e a Mida
 * (MidaToolScopingTest).
 */
class TeamDirectorViewScopeTest extends TestCase
{
    use RefreshDatabase;

    private const OPEN_STAGE = 'Documentos Aprovados';

    private User $de;
    /** Diretamente abaixo do DE. */
    private User $c1;
    /** Abaixo do C1 — dois níveis abaixo do DE. */
    private User $c2;
    /** Sem ligação ao DE: nunca pode aparecer. */
    private User $stranger;

    private InsuranceType $type;
    private PolicyStatus $active;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'CEO'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);

        $this->type = InsuranceType::forceCreate([
            'business_sector_id' => 1, 'name' => 'Vida Teste', 'slug' => 'vida-teste', 'rv_code' => 'VT',
        ]);
        $this->active = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);
        PolicyStatus::firstWhere('slug', 'cancelled')
            ?? PolicyStatus::forceCreate(['name' => 'Cancelada', 'slug' => 'cancelled']);

        foreach ([
            [1, 'insurance-approved', 'Aprovada'],
            [1, 'insurance-pending-validation', 'Pendente de Validação'],
            [1, 'insurance-refused', 'Recusada'],
            [2, 'funding-pending-validation', 'Pendente de Validação'],
        ] as [$sector, $slug, $name]) {
            if (! ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill(['slug' => $slug, 'name' => $name, 'business_sector_id' => $sector])->save();
            }
        }

        // is_interno: a documentação de seguros só abre a internos (LF-253).
        $this->de = $this->person('Diretora de Equipa', 'TeamDirector', null, ['is_interno' => true]);
        $this->c1 = $this->person('Consultor Direto', 'Consultant', $this->de);
        $this->c2 = $this->person('Consultora de Segundo Nível', 'Consultant', $this->c1);
        $this->stranger = $this->person('Consultor Alheio', 'Consultant');
    }

    private function person(string $name, string $role, ?User $supervisor = null, array $extra = []): User
    {
        $user = User::factory()->create($extra + [
            'name' => $name,
            'can_access_insurance' => true,
            'supervisor_id' => $supervisor?->id,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function day(): string
    {
        return now()->startOfMonth()->addDays(2)->toDateString();
    }

    private function year(): array
    {
        return ['start_date' => now()->startOfYear()->toDateString(), 'end_date' => now()->endOfYear()->toDateString()];
    }

    private function policy(User $owner): Policy
    {
        static $n = 0;

        return Policy::create([
            'number' => '64/' . str_pad((string) ++$n, 6, '0', STR_PAD_LEFT),
            'start_date' => $this->day(),
            'cancel_date' => null,
            'is_reactivated' => false,
            'base_api' => 100,
            'complementary_api' => 0,
            'holder_name' => 'Tomador Teste',
            'taxpayer_number' => '249876543',
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => $this->active->id,
            'user_id' => $owner->id,
        ]);
    }

    private function insuranceProposal(User $creator, bool $withDetails = false): Proposal
    {
        $proposal = Proposal::factory()->insurance()->create([
            'creator_id' => $creator->id,
            'assigned_id' => null,
            'proposal_status_id' => ProposalStatus::where('slug', 'insurance-pending-validation')->value('id'),
            'created_at' => $this->day(),
        ]);

        if ($withDetails) {
            $splitting = \App\Models\PaymentSplitting::firstWhere('name', 'Anual')
                ?? \App\Models\PaymentSplitting::forceCreate(['name' => 'Anual', 'order' => 1]);

            \App\Models\InsuranceProposal::forceCreate([
                'proposal_id' => $proposal->id,
                'insurance_type_id' => $this->type->id,
                'policyholder_first_insured' => false,
                'iban' => 'PT50000000000000000000000',
                'payment_splitting_id' => $splitting->id,
            ]);
        }

        return $proposal;
    }

    private function creditProcess(User $owner): Proposal
    {
        return Proposal::factory()->credit()->stage(self::OPEN_STAGE)->create([
            'creator_id' => $owner->id,
            'assigned_id' => null,
        ]);
    }

    private function props(User $viewer, string $route, array $query = []): array
    {
        $payload = [];

        $this->actingAs($viewer)->get(route($route, $query))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$payload) {
                $payload = $page->toArray()['props'];
            });

        return $payload;
    }

    private function ids($rows, string $key = 'id'): array
    {
        return collect($rows)->pluck($key)->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
    }

    // ------------------------------------------------------------------
    // A função
    // ------------------------------------------------------------------

    public function test_the_view_scope_is_the_whole_structure_and_the_edit_team_stays_the_directs(): void
    {
        $this->assertSame([$this->c1->id, $this->c2->id], $this->ids($this->de->getTeamViewScope()));
        $this->assertSame([$this->c1->id], $this->ids($this->de->getTeamMembers()), 'getTeamMembers() não pode alargar');
    }

    public function test_a_ddj_is_unchanged(): void
    {
        $ddj = $this->person('DDJ', 'JuniorDistrictDirector');
        $de = $this->person('DE do DDJ', 'TeamDirector', $ddj);
        $this->person('Consultor do DE do DDJ', 'Consultant', $de);

        $this->assertSame($this->ids($ddj->getTeamMembers()), $this->ids($ddj->getTeamViewScope()));
        $this->assertCount(2, $ddj->getTeamViewScope());
    }

    /**
     * getAllSubordinates() passou a servir o DE para ver, por isso ganhou a
     * guarda de ciclo que o card pedia: sem ela, um supervisor_id = id
     * esgotava a memória do pedido.
     */
    public function test_the_subtree_walk_survives_a_supervisor_cycle(): void
    {
        // O único ciclo que um observador alcança: supervisionar-se a si próprio
        // (um ciclo abaixo dele desliga-o da sua árvore — ver
        // TeamDashboardNumbersTest::test_a_self_supervising_viewer_…).
        $this->de->forceFill(['supervisor_id' => $this->de->id])->save();

        $ids = $this->ids($this->de->fresh()->getTeamViewScope());

        $this->assertSame([$this->c1->id, $this->c2->id], $ids);
        $this->assertNotContains($this->de->id, $ids);
    }

    // ------------------------------------------------------------------
    // VER — um teste por sítio
    // ------------------------------------------------------------------

    /** ProposalsController::reviewProposals — o filtro de consultor (:219). */
    public function test_the_review_user_filter_offers_the_second_level(): void
    {
        $users = $this->ids($this->props($this->de, 'proposal.review', $this->year())['users']);

        $this->assertContains($this->c2->id, $users);
        $this->assertNotContains($this->stranger->id, $users);
    }

    /** ProposalsController::reviewProposals — a lista de propostas (:311). */
    public function test_the_review_list_shows_the_second_levels_proposals(): void
    {
        $fromC2 = $this->insuranceProposal($this->c2);
        $fromStranger = $this->insuranceProposal($this->stranger);

        $listed = $this->ids($this->props($this->de, 'proposal.review', $this->year())['proposals']);

        $this->assertContains($fromC2->id, $listed);
        $this->assertNotContains($fromStranger->id, $listed);
    }

    /** ProposalsController::reviewProposals — a lista de apólices (:464). */
    public function test_the_policies_list_shows_the_second_levels_policies(): void
    {
        $this->policy($this->c2);
        $this->policy($this->stranger);

        $owners = $this->ids($this->props($this->de, 'proposal.review', $this->year() + ['view' => 'policies'])['policies'], 'user_id');

        $this->assertContains($this->c2->id, $owners);
        $this->assertNotContains($this->stranger->id, $owners);
    }

    /** ProposalsController::reviewInsuranceProposal — o detalhe da proposta (:964). */
    public function test_the_proposal_detail_opens_for_the_second_level(): void
    {
        $fromC2 = $this->insuranceProposal($this->c2, true);
        $fromStranger = $this->insuranceProposal($this->stranger, true);

        $this->actingAs($this->de)->get(route('proposal.review-insurance-specific', ['id' => $fromC2->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('proposal.id', $fromC2->id)->etc());
        $this->actingAs($this->de)->get(route('proposal.review-insurance-specific', ['id' => $fromStranger->id]))
            ->assertForbidden();
    }

    /** ProposalsController::reviewPolicy — o detalhe da apólice (:2655). */
    public function test_the_policy_detail_opens_for_the_second_level(): void
    {
        $ofC2 = $this->policy($this->c2);
        $ofStranger = $this->policy($this->stranger);

        $this->actingAs($this->de)->get(route('proposal.review-policy', ['id' => $ofC2->id]))->assertOk();
        $this->actingAs($this->de)->get(route('proposal.review-policy', ['id' => $ofStranger->id]))->assertForbidden();
    }

    /** DocumentsController::userCanSeeProposal — ver um documento de proposta (:273). */
    public function test_a_document_of_a_second_level_proposal_opens(): void
    {
        Storage::fake('private');

        $make = function (User $owner): Document {
            $document = Document::create([
                'name' => 'recibo.pdf',
                'path' => 'documents/recibo-' . $owner->id . '.pdf',
                'size' => 1024,
                'url' => null,
                'proposal_id' => $this->insuranceProposal($owner)->id,
            ]);
            Storage::disk('private')->put($document->path, '%PDF-1.4 fake');

            return $document;
        };

        $ofC2 = $make($this->c2);
        $ofStranger = $make($this->stranger);

        $this->actingAs($this->de)->get(route('documents.view', $ofC2->id))->assertOk();
        $this->actingAs($this->de)->get(route('documents.view', $ofStranger->id))->assertForbidden();
    }

    /** ProcessManagementAccess::proposalsQuery / scopePersonIds — /processos (:95). */
    public function test_the_credit_board_reaches_the_second_level(): void
    {
        $ofC2 = $this->creditProcess($this->c2);
        $ofStranger = $this->creditProcess($this->stranger);

        $scoped = $this->ids(ProcessManagementAccess::proposalsQuery($this->de)->get());
        $this->assertContains($ofC2->id, $scoped);
        $this->assertNotContains($ofStranger->id, $scoped);

        $listed = $this->ids($this->props($this->de, 'process.stage', ['stage' => self::OPEN_STAGE])['proposals'] ?? []);
        $this->assertContains($ofC2->id, $listed);
        $this->assertNotContains($ofStranger->id, $listed);
    }

    /** ProcessManagementController::showByIssuer — a lista de um emissor (:3013). */
    public function test_the_issuer_list_of_the_second_level_opens(): void
    {
        $this->creditProcess($this->c2);

        $this->actingAs($this->de)->get(route('process.issuer', ['issuerId' => $this->c2->id]))->assertOk();
        $this->actingAs($this->de)->get(route('process.issuer', ['issuerId' => $this->stranger->id]))->assertForbidden();
    }

    /**
     * ProcessManagementController::activeListFilters — a etiqueta lê os ids que
     * a consulta usou (a 2.ª instância do card).
     */
    public function test_the_credit_chip_is_built_from_the_ids_the_query_used(): void
    {
        $this->creditProcess($this->c1);
        $this->creditProcess($this->c2);

        // O «Mais >>» do separador Equipa: os contados e a raiz do carrossel.
        $team = $this->props($this->de, 'process.stage', [
            'stage' => self::OPEN_STAGE,
            'consultant_ids' => implode(',', [$this->c1->id, $this->c2->id]),
            'team_roots' => (string) $this->c1->id,
        ])['activeFilters']['team'];

        $this->assertSame('1 consultor', $team['label']);
        $this->assertSame('Inclui a respetiva equipa.', $team['note']);

        // Um id fora do âmbito do papel não entra na lista — e a etiqueta já
        // não o anuncia (antes contava-o: eram os ids PEDIDOS).
        $team = $this->props($this->de, 'process.stage', [
            'stage' => self::OPEN_STAGE,
            'consultant_ids' => implode(',', [$this->c1->id, $this->stranger->id]),
            'team_roots' => implode(',', [$this->c1->id, $this->stranger->id]),
        ])['activeFilters']['team'];

        $this->assertSame('1 consultor', $team['label']);
        $this->assertSame([$this->c1->name], $team['names']);
    }

    /**
     * activeListFilters — nenhum dos consultant_ids pedidos está no âmbito: a
     * lista vem vazia mas o estreitamento continua aplicado, por isso o chip
     * (e o seu ✕) tem de aparecer.
     */
    public function test_the_credit_chip_stays_when_no_requested_consultant_is_in_scope(): void
    {
        $this->creditProcess($this->c1);

        $props = $this->props($this->de, 'process.stage', [
            'stage' => self::OPEN_STAGE,
            'consultant_ids' => (string) $this->stranger->id,
            'team_roots' => (string) $this->stranger->id,
        ]);

        $this->assertSame([], $props['proposals'] ?? []);
        $this->assertSame('0 consultores', $props['activeFilters']['team']['label'] ?? null);
    }

    /** User::canViewUserPerformance — a análise de performance de alguém (:689). */
    public function test_the_performance_analysis_of_the_second_level_opens(): void
    {
        $this->assertTrue($this->de->canViewUserPerformance($this->c2->id));
        $this->assertFalse($this->de->canViewUserPerformance($this->stranger->id));
    }

    /** AtRiskPolicyService::scopeFor — Cobranças e Apólices em Risco (:187). */
    public function test_the_at_risk_scope_reaches_the_second_level(): void
    {
        [$scope, $canSeeAll, $showOwner] = AtRiskPolicyService::scopeFor($this->de);

        $this->assertFalse($canSeeAll);
        $this->assertTrue($showOwner);
        $this->assertContains($this->c2->id, $scope);
        $this->assertContains($this->de->id, $scope);
        $this->assertNotContains($this->stranger->id, $scope);
    }

    /** MidaDigestService::visibleProposalsQuery — o resumo da Mida (:318). */
    public function test_the_mida_digest_reaches_the_second_levels_processes(): void
    {
        $ofC2 = $this->creditProcess($this->c2);
        $ofStranger = $this->creditProcess($this->stranger);

        $method = new \ReflectionMethod(MidaDigestService::class, 'visibleProposalsQuery');
        $method->setAccessible(true);
        $ids = $this->ids($method->invoke(app(MidaDigestService::class), $this->de)->get());

        $this->assertContains($ofC2->id, $ids);
        $this->assertNotContains($ofStranger->id, $ids);
    }

    // ------------------------------------------------------------------
    // EDITAR — continua nos diretos
    // ------------------------------------------------------------------

    /** StaffController::assertCanManageRoleFor (:148) — mudar o cargo. */
    public function test_the_role_of_the_second_level_still_cannot_be_changed(): void
    {
        $entry = [
            'role_name' => 'Consultant',
            'start_date' => now()->subMonths(6)->toDateString(),
            'end_date' => now()->subMonths(5)->toDateString(),
        ];

        $this->actingAs($this->de)
            ->post(route('staff.role-history.store', $this->c2->id), $entry)
            ->assertForbidden();

        // Âncora: o direto continua a poder ser gerido.
        $this->actingAs($this->de)
            ->post(route('staff.role-history.store', $this->c1->id), $entry)
            ->assertRedirect();
    }

    /**
     * StaffController::assertTeamDirectorReachesTarget (:169) — sítio ambíguo
     * (abrir a ficha = gravá-la, por desenho), deixado como estava.
     */
    public function test_the_staff_record_of_the_second_level_still_does_not_open(): void
    {
        $this->actingAs($this->de)->get(route('staff.edit', $this->c2->id))->assertForbidden();
    }

    /**
     * ProposalsController::updateAssignment + o botão do detalhe
     * (ProcessAssignmentService::canReassignProposal). Reatribuir é EDITAR:
     * o DE abre a proposta do C2 (ver) mas não a move. Antes a PATCH só
     * verificava o cargo e o destinatário, para qualquer proposta.
     */
    public function test_a_second_level_proposal_cannot_be_reassigned(): void
    {
        Mail::fake();
        Notification::fake();

        $fromC1 = $this->insuranceProposal($this->c1, true);
        $fromC2 = $this->insuranceProposal($this->c2, true);

        // O botão: escondido no 2.º nível, presente no direto.
        $this->actingAs($this->de)->get(route('proposal.review-insurance-specific', ['id' => $fromC2->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canReassign', false)->etc());
        $this->actingAs($this->de)->get(route('proposal.review-insurance-specific', ['id' => $fromC1->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canReassign', true)->etc());

        // A escrita: o mesmo destinatário válido (o direto), recusado no 2.º nível.
        $this->actingAs($this->de)
            ->patchJson(route('proposals.update-assignment', $fromC2->id), ['assigned_id' => $this->c1->id])
            ->assertForbidden();
        $this->assertNull($fromC2->fresh()->assigned_id);

        // E um alheio, que antes passava.
        $fromStranger = $this->insuranceProposal($this->stranger);
        $this->actingAs($this->de)
            ->patchJson(route('proposals.update-assignment', $fromStranger->id), ['assigned_id' => $this->c1->id])
            ->assertForbidden();

        // Âncora: a proposta do direto continua a mudar de mãos.
        $this->actingAs($this->de)
            ->patchJson(route('proposals.update-assignment', $fromC1->id), ['assigned_id' => $this->de->id])
            ->assertOk();
        $this->assertSame($this->de->id, (int) $fromC1->fresh()->assigned_id);
    }

    /**
     * StaffController::canEditRoleOf (o canEditRole da ficha, :1071 no main).
     * A ficha de um 2.º nível nem abre (:169), por isso a regra fixa-se no
     * método: só os diretos.
     */
    public function test_the_role_switch_of_the_staff_record_is_for_the_directs_only(): void
    {
        $this->actingAs($this->de);
        $method = new \ReflectionMethod(\App\Http\Controllers\StaffController::class, 'canEditRoleOf');
        $method->setAccessible(true);
        $controller = app(\App\Http\Controllers\StaffController::class);

        $this->assertTrue($method->invoke($controller, $this->de, $this->c1));
        $this->assertFalse($method->invoke($controller, $this->de, $this->c2));
    }

    /** ProcessManagementController::canEditProposal (:416) — mexer num processo. */
    public function test_a_second_level_process_is_visible_but_not_editable(): void
    {
        $ofC1 = $this->creditProcess($this->c1);
        $ofC2 = $this->creditProcess($this->c2);

        $this->actingAs($this->de)
            ->patchJson(route('process.update-priority', $ofC2->id), ['priority' => 'alta'])
            ->assertForbidden();
        $this->assertNotSame('alta', $ofC2->fresh()->priority);

        $this->actingAs($this->de)
            ->patchJson(route('process.update-priority', $ofC1->id), ['priority' => 'alta'])
            ->assertOk();
    }
}
