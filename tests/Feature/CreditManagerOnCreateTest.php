<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use App\Services\ProcessAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-148 — which Gestor(a) de Crédito a credit process starts with.
 *
 * Only someone who is herself a credit manager keeps the process she creates.
 * Everyone else creates it unassigned, so that assigning stays a deliberate act
 * by the CEO, the Super Gestor(a) or the DDJ of the structure — and unassigned
 * processes surface in the "Por atribuir" queue instead of silently landing on
 * somebody's desk.
 */
class CreditManagerOnCreateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'CEO',
            'CreditManager',
            'CreditTeamManager',
            'JuniorDistrictDirector',
            'TeamDirector',
            'Consultant',
        ] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_gestora_de_credito_keeps_her_own_process(): void
    {
        $gc = $this->makeUser('CreditTeamManager');

        $this->assertSame($gc->id, ProcessAssignmentService::creditManagerOnCreate($gc));
    }

    public function test_super_gestora_keeps_her_own_process(): void
    {
        $superGc = $this->makeUser('CreditManager');

        $this->assertSame($superGc->id, ProcessAssignmentService::creditManagerOnCreate($superGc));
    }

    /**
     * The roles that may assign a GC afterwards do NOT get one on creation —
     * assigning is the deliberate act, creating is not.
     */
    public function test_other_roles_create_without_a_gestora(): void
    {
        foreach (['CEO', 'JuniorDistrictDirector', 'TeamDirector', 'Consultant'] as $role) {
            $user = $this->makeUser($role);

            $this->assertNull(
                ProcessAssignmentService::creditManagerOnCreate($user),
                "{$role} should not become the Gestor(a) de Crédito on creation"
            );
        }
    }

    /**
     * Both creation flows resolve the creator first (the agent picked in
     * "Associar Agente" when there is one), so a CEO creating on behalf of a GC
     * hands her the process — creator, responsible and GC stay consistent.
     */
    public function test_resolved_creator_wins_over_who_submitted(): void
    {
        $this->makeUser('CEO');
        $gc = $this->makeUser('CreditTeamManager');

        $this->assertSame($gc->id, ProcessAssignmentService::creditManagerOnCreate($gc));
    }

    /**
     * creditManagerOnCreate() is creator-driven, and a website submission has no
     * creator — so this path yields nothing. What the process actually starts
     * with comes from creditManagerForWebsiteSubmission(), below.
     */
    public function test_creator_less_submission_resolves_no_gestora_from_the_creator(): void
    {
        $this->assertNull(ProcessAssignmentService::creditManagerOnCreate(null));
    }

    // ----- public website form (client rule, 2026-07-29) -----

    /**
     * Every lead arriving through the public form belongs to the Super
     * Gestor(a); she reassigns by hand when a process needs a different GC.
     */
    public function test_website_submission_goes_to_the_super_gestora(): void
    {
        $superGc = $this->makeUser('CreditManager');

        $this->assertSame($superGc->id, ProcessAssignmentService::creditManagerForWebsiteSubmission());
    }

    /**
     * With the role unseeded or held by more than one user the Super Gestor(a)
     * cannot be told apart, so the process stays unassigned and the caller
     * sends gc_process_unassigned instead of guessing a desk.
     */
    public function test_website_submission_stays_unassigned_when_super_gestora_is_ambiguous(): void
    {
        $this->assertNull(ProcessAssignmentService::creditManagerForWebsiteSubmission());

        $this->makeUser('CreditManager');
        $this->makeUser('CreditManager');

        $this->assertNull(ProcessAssignmentService::creditManagerForWebsiteSubmission());
    }

    // ----- default Gestor(a) de Crédito field (registos internos) -----

    public function test_consultant_with_default_gc_creates_assigned(): void
    {
        $gc = $this->makeUser('CreditTeamManager');
        $consultant = $this->makeUser('Consultant');
        $consultant->update(['default_credit_manager_id' => $gc->id]);

        $this->assertSame($gc->id, ProcessAssignmentService::creditManagerOnCreate($consultant->fresh()));
    }

    /**
     * The default is re-validated at use time: pointing at someone who is not
     * (or no longer) a credit manager falls back to unassigned, never to a
     * wrong desk.
     */
    public function test_default_pointing_at_non_gc_is_ignored(): void
    {
        $notGc = $this->makeUser('Consultant');
        $consultant = $this->makeUser('Consultant');
        $consultant->update(['default_credit_manager_id' => $notGc->id]);

        $this->assertNull(ProcessAssignmentService::creditManagerOnCreate($consultant->fresh()));
    }

    /**
     * Self-keep wins over the default: a Gestor(a) de Crédito always keeps the
     * process she creates, even if her own profile points somewhere else.
     */
    public function test_gc_creator_keeps_herself_even_with_default_set(): void
    {
        $otherGc = $this->makeUser('CreditTeamManager');
        $gc = $this->makeUser('CreditTeamManager');
        $gc->update(['default_credit_manager_id' => $otherGc->id]);

        $this->assertSame($gc->id, ProcessAssignmentService::creditManagerOnCreate($gc->fresh()));
    }

    public function test_default_assignment_writes_parseable_audit_row(): void
    {
        $gc = $this->makeUser('CreditTeamManager');
        $consultant = $this->makeUser('Consultant');

        $proposal = $this->makeCreditProposal($consultant, $gc->id);

        ProcessAssignmentService::recordDefaultGcAssignment($proposal, 'Cliente Teste');

        // Must keep the exact prefix gcAssignmentHistory filters on, and the
        // «de … para …» shape its regex parses.
        $row = ProposalStatusHistory::where('proposal_id', $proposal->id)
            ->where('description', 'like', 'Gestor(a) de Crédito alterada de %')
            ->first();

        $this->assertNotNull($row, 'Auto-assignment must land in the GC card history');
        $this->assertMatchesRegularExpression('/de «(.*?)» para «(.*?)»/u', $row->description);
        $this->assertStringContainsString($gc->name, $row->description);
    }

    public function test_self_kept_process_writes_no_audit_row(): void
    {
        $gc = $this->makeUser('CreditTeamManager');

        $proposal = $this->makeCreditProposal($gc, $gc->id);

        ProcessAssignmentService::recordDefaultGcAssignment($proposal, 'Cliente Teste');

        $this->assertSame(0, ProposalStatusHistory::where('proposal_id', $proposal->id)
            ->where('description', 'like', 'Gestor(a) de Crédito alterada de %')
            ->count());
    }

    private function makeCreditProposal(User $creator, ?int $creditManagerId = null): Proposal
    {
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'credit_manager_id'  => $creditManagerId,
            'stage'              => 'Novo',
            'priority'           => 'media',
        ]);
    }
}
