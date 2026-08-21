<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Fine\FineExtractionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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
        // Submitted FINEs (BankFine) live on the public disk — same as uploadFine.
        Storage::fake('public');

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

    // ---- analyzeFine ALSO submits the FINE (FINEs submetidas) ------------

    private function stubExtractionSuccess(): void
    {
        $this->mock(FineExtractionService::class, function ($mock) {
            $mock->shouldReceive('extractFromPdf')->andReturn([
                'extracted'    => ['bankName' => 'Banco Teste'],
                'confidence'   => ['bankName' => 0.9],
                'mapped'       => ['name' => 'Banco Teste'],
                'raw_response' => '{}',
            ]);
        });
    }

    public function test_analyze_fine_registers_bank_fine_on_public_disk_with_bank_linkage(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('public');
        $this->stubExtractionSuccess();

        $bank = \App\Models\BankContact::create(['bank_name' => 'Banco Teste']);

        $consultant = $this->makeUser('Consultant');
        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeCreditProposal($consultant, $gc);

        $response = $this->actingAs($gc)->post(
            route('process.analyze-fine', $proposal->id),
            [
                'fine'            => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'),
                'scenario_index'  => 0,
                'bank_name'       => 'Banco Teste',
                'bank_contact_id' => $bank->id,
            ]
        );

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
        // The submitted FINE is returned so the frontend can show it.
        $response->assertJsonPath('bank_fine.bank_contact_id', $bank->id);

        // A BankFine now exists — this is what feeds "FINEs submetidas" (bankFines).
        $fine = \App\Models\BankFine::where('proposal_id', $proposal->id)->firstOrFail();
        $this->assertSame($bank->id, $fine->bank_contact_id);
        $this->assertSame('Banco Teste', $fine->bank_name);
        $this->assertStringStartsWith('fines/' . $proposal->id, $fine->path);
        // File stored ONCE on the public disk — viewable/streamable/deletable.
        Storage::disk('public')->assertExists($fine->path);

        // The FineExtraction points at the SAME stored file (no second copy).
        $this->assertDatabaseHas('fine_extractions', [
            'proposal_id' => $proposal->id,
            'stored_path' => $fine->path,
            'status'      => 'completed',
        ]);
    }

    public function test_analyze_fine_free_text_bank_registers_fine_without_contact(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('public');
        $this->stubExtractionSuccess();

        $consultant = $this->makeUser('Consultant');
        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeCreditProposal($consultant, $gc);

        // No bank_contact_id (free-text column) — the FINE keeps the typed name.
        $this->actingAs($gc)->post(
            route('process.analyze-fine', $proposal->id),
            [
                'fine'      => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'),
                'bank_name' => 'Banco Livre',
            ]
        )->assertStatus(200);

        $this->assertDatabaseHas('bank_fines', [
            'proposal_id'     => $proposal->id,
            'bank_contact_id' => null,
            'bank_name'       => 'Banco Livre',
        ]);
    }

    public function test_analyze_fine_keeps_bank_fine_even_when_extraction_fails(): void
    {
        config(['services.fine.enabled' => true]);
        Storage::fake('public');

        // Extraction hard-fails AFTER the file is stored + submitted.
        $this->mock(FineExtractionService::class, function ($mock) {
            $mock->shouldReceive('extractFromPdf')->andThrow(new \RuntimeException('boom'));
        });

        $consultant = $this->makeUser('Consultant');
        $gc = $this->makeUser('CreditTeamManager');
        $proposal = $this->makeCreditProposal($consultant, $gc);

        $response = $this->actingAs($gc)->post(
            route('process.analyze-fine', $proposal->id),
            ['fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'), 'bank_name' => 'Banco Teste']
        );

        // Extraction error surfaced separately (422) — but the FINE is still saved.
        $response->assertStatus(422);
        $response->assertJson(['success' => false]);
        $fine = \App\Models\BankFine::where('proposal_id', $proposal->id)->firstOrFail();
        Storage::disk('public')->assertExists($fine->path);
        $this->assertDatabaseHas('fine_extractions', [
            'proposal_id' => $proposal->id,
            'status'      => 'failed',
        ]);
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
}
