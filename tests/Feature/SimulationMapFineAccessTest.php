<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Fine\FineExtractionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Scoped access of the Gestor(a) de Crédito (CreditTeamManager) to the Mapa de
 * Simulações (updateSimulationMap), the FINE auto-analysis (analyzeFine) and
 * the FINE upload/delete (uploadFine/deleteFine).
 *
 * Rule under test: CreditManager/CEO act globally; a CreditTeamManager acts
 * ONLY on processes within her scope (assigned to her via credit_manager_id,
 * created by her, or assigned_id) — never on another team's process. A
 * Consultant is denied outright.
 */
class SimulationMapFineAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        return $user;
    }

    private function makeCreditProposal(User $creator, ?User $gc = null): Proposal
    {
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
            'credit_manager_id'  => $gc?->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
        ]);
    }

    private function simMapPayload(): array
    {
        return [
            'banks' => [
                [
                    'name'     => 'Banco Teste',
                    'expenses' => ['valorCredito' => '100000', 'prestacao' => '450'],
                    'rates'    => ['spread' => '1.1', 'taeg' => '3.2'],
                ],
            ],
        ];
    }

    // ---- Simulation map (updateSimulationMap) ----------------------------

    public function test_in_scope_gc_can_fill_simulation_map(): void
    {
        $consultant = $this->makeUser('Consultant');
        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeCreditProposal($consultant, $gc); // credit_manager_id = gc

        $response = $this->actingAs($gc)
            ->patch(route('process.update-simulation-map', $proposal->id), $this->simMapPayload());

        // Non-Inertia request returns JSON 200 on success (302 for Inertia).
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
        $this->assertDatabaseHas('funding_simulation_maps', [
            'proposal_id' => $proposal->id,
            'bank_name'   => 'Banco Teste',
        ]);
    }

    public function test_out_of_scope_gc_cannot_fill_simulation_map(): void
    {
        $consultant = $this->makeUser('Consultant');
        $ownerGc = $this->makeUser('CreditTeamManager');
        $otherGc = $this->makeUser('CreditTeamManager'); // different team, not assigned
        $proposal = $this->makeCreditProposal($consultant, $ownerGc);

        $this->actingAs($otherGc)
            ->patch(route('process.update-simulation-map', $proposal->id), $this->simMapPayload())
            ->assertStatus(403);
    }

    public function test_consultant_cannot_fill_simulation_map(): void
    {
        $consultant = $this->makeUser('Consultant');
        $proposal = $this->makeCreditProposal($consultant); // his own process

        $this->actingAs($consultant)
            ->patch(route('process.update-simulation-map', $proposal->id), $this->simMapPayload())
            ->assertStatus(403);
    }

    // ---- FINE auto-analysis (analyzeFine) --------------------------------

    public function test_in_scope_gc_can_analyze_fine(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('private');

        // Stub the extraction service so no external AI/PDF pipeline runs.
        $this->mock(FineExtractionService::class, function ($mock) {
            $mock->shouldReceive('extractFromPdf')->andReturn([
                'extracted'    => ['bankName' => 'Banco Teste'],
                'confidence'   => ['bankName' => 0.9],
                'mapped'       => ['name' => 'Banco Teste'],
                'raw_response' => '{}',
            ]);
        });

        $consultant = $this->makeUser('Consultant');
        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeCreditProposal($consultant, $gc);

        $response = $this->actingAs($gc)->post(
            route('process.analyze-fine', $proposal->id),
            ['fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        );

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_out_of_scope_gc_cannot_analyze_fine(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('private');

        $consultant = $this->makeUser('Consultant');
        $ownerGc = $this->makeUser('CreditTeamManager');
        $otherGc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeCreditProposal($consultant, $ownerGc);

        $this->actingAs($otherGc)->post(
            route('process.analyze-fine', $proposal->id),
            ['fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        )->assertStatus(403);
    }

    public function test_consultant_cannot_analyze_fine(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('private');

        $consultant = $this->makeUser('Consultant');
        $proposal = $this->makeCreditProposal($consultant);

        $this->actingAs($consultant)->post(
            route('process.analyze-fine', $proposal->id),
            ['fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        )->assertStatus(403);
    }

    // ---- FINE upload / delete (uploadFine / deleteFine) ------------------

    public function test_in_scope_gc_can_upload_fine(): void
    {
        Storage::fake('public');

        $consultant = $this->makeUser('Consultant');
        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeCreditProposal($consultant, $gc);

        $this->actingAs($gc)->post(
            route('process.fines.upload', $proposal->id),
            ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        )->assertStatus(302);

        $this->assertDatabaseHas('bank_fines', ['proposal_id' => $proposal->id]);
    }

    public function test_out_of_scope_gc_cannot_upload_fine(): void
    {
        Storage::fake('public');

        $consultant = $this->makeUser('Consultant');
        $ownerGc = $this->makeUser('CreditTeamManager');
        $otherGc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeCreditProposal($consultant, $ownerGc);

        $this->actingAs($otherGc)->post(
            route('process.fines.upload', $proposal->id),
            ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        )->assertStatus(403);

        $this->assertDatabaseMissing('bank_fines', ['proposal_id' => $proposal->id]);
    }

    public function test_out_of_scope_gc_cannot_delete_fine(): void
    {
        Storage::fake('public');

        $consultant = $this->makeUser('Consultant');
        $ownerGc = $this->makeUser('CreditTeamManager');
        $otherGc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeCreditProposal($consultant, $ownerGc);

        // Owner GC uploads a FINE first.
        $this->actingAs($ownerGc)->post(
            route('process.fines.upload', $proposal->id),
            ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        )->assertStatus(302);

        $fine = \App\Models\BankFine::where('proposal_id', $proposal->id)->firstOrFail();

        // Out-of-scope GC may not delete it.
        $this->actingAs($otherGc)
            ->delete(route('process.fines.delete', $fine->id))
            ->assertStatus(403);

        $this->assertDatabaseHas('bank_fines', ['id' => $fine->id]);

        // The owner GC can.
        $this->actingAs($ownerGc)
            ->delete(route('process.fines.delete', $fine->id))
            ->assertStatus(302);

        $this->assertDatabaseMissing('bank_fines', ['id' => $fine->id]);
    }

    // ---- Client report (saveClientReport) --------------------------------

    /**
     * The worst of the family: the role gate alone let a Gestora de Crédito
     * EMAIL the client report of any process in the system — including another
     * team's client, whose name and figures she has no business touching.
     */
    public function test_out_of_scope_gc_cannot_send_the_client_report(): void
    {
        Mail::fake();

        $otherGc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'), $this->makeUser('CreditTeamManager'));

        $this->actingAs($otherGc)->post(
            route('process.client-report.save', $proposal->id),
            ['body' => 'Olá', 'action' => 'send']
        )->assertStatus(403);

        // Nothing written and, above all, nothing sent to the client.
        $this->assertDatabaseMissing('proposal_client_reports', ['proposal_id' => $proposal->id]);
        Mail::assertNothingSent();
    }

    public function test_out_of_scope_gc_cannot_even_draft_the_client_report(): void
    {
        $otherGc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'), $this->makeUser('CreditTeamManager'));

        $this->actingAs($otherGc)->post(
            route('process.client-report.save', $proposal->id),
            ['body' => 'Olá', 'action' => 'draft']
        )->assertStatus(403);

        $this->assertDatabaseMissing('proposal_client_reports', ['proposal_id' => $proposal->id]);
    }

    public function test_in_scope_gc_can_draft_the_client_report(): void
    {
        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'), $gc);

        $this->actingAs($gc)->post(
            route('process.client-report.save', $proposal->id),
            ['body' => 'Olá', 'action' => 'draft']
        )->assertStatus(302);

        $this->assertDatabaseHas('proposal_client_reports', ['proposal_id' => $proposal->id]);
    }

    public function test_credit_manager_can_still_draft_any_client_report(): void
    {
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'), $this->makeUser('CreditTeamManager'));

        $this->actingAs($this->makeUser('CreditManager'))->post(
            route('process.client-report.save', $proposal->id),
            ['body' => 'Olá', 'action' => 'draft']
        )->assertStatus(302);

        $this->assertDatabaseHas('proposal_client_reports', ['proposal_id' => $proposal->id]);
    }

    // ---- the scope check must not depend on role ORDER -------------------

    /**
     * The guard used to read getRoleNames()->first(), which returns whichever
     * of the user's roles has the lowest role id — an artefact of the order the
     * roles were SEEDED, not a fact about this user. It happens to land on the
     * right answer for a plain GC today, but a security decision should not
     * rest on it. hasRole() makes the restriction order-independent.
     */
    public function test_a_gc_who_also_holds_another_role_is_still_scoped(): void
    {
        $gc = User::factory()->create();
        $gc->assignRole('Consultant');
        $gc->assignRole('CreditTeamManager');

        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'), $this->makeUser('CreditTeamManager'));

        $this->actingAs($gc)->post(
            route('process.fines.upload', $proposal->id),
            ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        )->assertStatus(403);

        $this->actingAs($gc)->post(
            route('process.client-report.save', $proposal->id),
            ['body' => 'Olá', 'action' => 'draft']
        )->assertStatus(403);
    }

    /**
     * The other side of the same coin: making the restriction order-independent
     * must not lock out someone who legitimately manages every process. A CEO
     * who also carries the GC role keeps global access.
     */
    public function test_a_ceo_who_also_holds_the_gc_role_keeps_global_access(): void
    {
        $ceoGc = User::factory()->create();
        $ceoGc->assignRole('CEO');
        $ceoGc->assignRole('CreditTeamManager');

        // Somebody else's process entirely.
        $proposal = $this->makeCreditProposal($this->makeUser('Consultant'), $this->makeUser('CreditTeamManager'));

        $this->actingAs($ceoGc)->post(
            route('process.fines.upload', $proposal->id),
            ['file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')]
        )->assertStatus(302);

        $this->actingAs($ceoGc)->post(
            route('process.client-report.save', $proposal->id),
            ['body' => 'Olá', 'action' => 'draft']
        )->assertStatus(302);
    }
}
