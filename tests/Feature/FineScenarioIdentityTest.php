<?php

namespace Tests\Feature;

use App\Http\Controllers\ProcessManagementController;
use App\Models\BankContact;
use App\Models\BankFine;
use App\Models\BusinessSector;
use App\Models\FineExtraction;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Fine\FineExtractionService;
use App\Services\SimulationMapService;
use App\Support\SimulationScenarioType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100181 — a FINE belongs to a bank AND a scenario.
 *
 * A bank offering three rate scenarios sends three FINEs (one scenario per PDF).
 * The de-duplication introduced by the #187 review keyed on the bank alone, so
 * the second FINE of the same bank deleted the first one's row and its file. The
 * scenario is now part of a FINE's identity, and the simulation map resolves the
 * FINE of the scenario being shown.
 */
class FineScenarioIdentityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        config(['services.fine.enabled' => true]);
        Storage::fake('private');
        Storage::fake('public');
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function makeCreditProposal(): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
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
            'creator_id' => $this->makeUser('Consultant')->id,
            'stage' => 'Novo',
            'priority' => 'media',
        ]);
    }

    /**
     * A completed extraction with its PDF on the private disk — the state
     * submitAnalysedFine requires. `$detected` is the scenario the extraction
     * typed (null = it identified none).
     */
    private function makeExtraction(Proposal $proposal, ?string $detected, string $file): FineExtraction
    {
        $path = "fines/{$proposal->id}/{$file}";
        Storage::disk('private')->put($path, '%PDF-1.4 fake');

        return FineExtraction::create([
            'proposal_id' => $proposal->id,
            'status' => 'completed',
            'stored_path' => $path,
            'original_filename' => $file,
            'bank_name' => 'Banco Teste',
            'extracted' => [],
            'confidence' => [],
            'mapped' => [],
            'scenarios' => $detected === null ? [] : [['type' => $detected, 'label' => SimulationScenarioType::label($detected)]],
            'raw_response' => '{}',
        ]);
    }

    /** POST the confirm step exactly as the review dialog does. */
    private function submit(Proposal $proposal, FineExtraction $extraction, BankContact $bank, array $extra = [])
    {
        return $this->postJson(
            route('process.fines.submit-analysed', $proposal->id),
            ['extraction_id' => $extraction->id, 'bank_contact_id' => $bank->id, 'bank_name' => $bank->bank_name] + $extra
        );
    }

    // ---- de-duplication is per (bank, scenario) ---------------------------

    /**
     * THE BUG. Two FINEs of the same bank, one per scenario: both must survive,
     * with both files still on disk. Keyed on the bank alone, submitting the
     * second deleted the first row and its PDF.
     */
    public function test_two_fines_of_the_same_bank_with_different_scenarios_both_survive(): void
    {
        $this->actingAs($this->makeUser('CreditManager'));
        $proposal = $this->makeCreditProposal();
        $bank = BankContact::create(['bank_name' => 'Banco Teste']);

        $fixa = $this->makeExtraction($proposal, SimulationScenarioType::FIXA, 'fixa.pdf');
        $mista = $this->makeExtraction($proposal, SimulationScenarioType::MISTA, 'mista.pdf');

        $this->submit($proposal, $fixa, $bank)->assertOk();
        $this->submit($proposal, $mista, $bank)->assertOk();

        $fines = BankFine::where('proposal_id', $proposal->id)->orderBy('id')->get();
        $this->assertCount(2, $fines);
        $this->assertEqualsCanonicalizing(
            [SimulationScenarioType::FIXA, SimulationScenarioType::MISTA],
            $fines->pluck('scenario_type')->all()
        );

        // Both PDFs are still there: neither submission deleted the other's file.
        foreach ($fines as $fine) {
            $this->assertTrue(Storage::disk('private')->exists($fine->path), "missing {$fine->path}");
        }
    }

    /**
     * Re-submitting the SAME bank+scenario still replaces — that is the #187
     * guarantee (one client link per offer) and it must not regress: the old row
     * goes, its file goes, and the extraction that produced it stops pointing at
     * a path that no longer exists.
     *
     * LF-100380: only when the GC CHOSE «Substituir» for that FINE (fine_action
     * + replace_fine_id); without the choice the server answers 409 — see
     * FineSameBankOffersTest.
     */
    public function test_resubmitting_the_same_bank_and_scenario_replaces_the_previous_fine(): void
    {
        $this->actingAs($this->makeUser('CreditManager'));
        $proposal = $this->makeCreditProposal();
        $bank = BankContact::create(['bank_name' => 'Banco Teste']);

        $first = $this->makeExtraction($proposal, SimulationScenarioType::FIXA, 'fixa-v1.pdf');
        $second = $this->makeExtraction($proposal, SimulationScenarioType::FIXA, 'fixa-v2.pdf');

        $firstId = $this->submit($proposal, $first, $bank)->assertOk()->json('bank_fine.id');
        $this->submit($proposal, $second, $bank, ['fine_action' => 'replace', 'replace_fine_id' => $firstId])->assertOk();

        $fines = BankFine::where('proposal_id', $proposal->id)->get();
        $this->assertCount(1, $fines);
        $this->assertSame($second->stored_path, $fines->first()->path);

        $this->assertFalse(Storage::disk('private')->exists($first->stored_path));
        $this->assertNull($first->fresh()->stored_path);
    }

    /**
     * LF-100233 — reenviar a FINE de um banco (mesmo cenário) cria-a com outro
     * id. As colunas do mapa que apontavam para a anterior passam para a nova
     * — aqui no servidor e, pelo `replaced_fine_ids` da resposta, no frontend —
     * senão reenviar sem marcar campos deixava a coluna «sem FINE válida».
     * A FINE de OUTRO cenário do mesmo banco não é substituída nem remapeada.
     */
    public function test_resubmitting_remaps_the_map_columns_to_the_new_fine(): void
    {
        $this->actingAs($this->makeUser('CreditManager'));
        $proposal = $this->makeCreditProposal();
        $bank = BankContact::create(['bank_name' => 'Banco Teste']);

        $firstId = $this->submit($proposal, $this->makeExtraction($proposal, SimulationScenarioType::FIXA, 'fixa-v1.pdf'), $bank)
            ->assertOk()->json('bank_fine.id');
        $mistaId = $this->submit($proposal, $this->makeExtraction($proposal, SimulationScenarioType::MISTA, 'mista.pdf'), $bank)
            ->assertOk()->json('bank_fine.id');

        $row = fn (int $scenario, ?int $fineId) => \App\Models\FundingSimulationMap::create([
            'proposal_id' => $proposal->id,
            'scenario_index' => $scenario,
            'bank_name' => 'Banco Teste',
            'source_bank_fine_id' => $fineId,
        ]);
        $fixaCol = $row(0, $firstId);
        $mistaCol = $row(1, $mistaId);

        $res = $this->submit($proposal, $this->makeExtraction($proposal, SimulationScenarioType::FIXA, 'fixa-v2.pdf'), $bank, ['fine_action' => 'replace', 'replace_fine_id' => $firstId])->assertOk();
        $newId = $res->json('bank_fine.id');

        // Âncora: houve mesmo uma substituição, com um id novo.
        $this->assertNotSame($firstId, $newId);
        $this->assertSame([$firstId], $res->json('replaced_fine_ids'));
        $this->assertSame($newId, (int) $fixaCol->fresh()->source_bank_fine_id);
        // O outro cenário do mesmo banco fica como estava.
        $this->assertSame($mistaId, (int) $mistaCol->fresh()->source_bank_fine_id);
    }

    /**
     * A FINE whose scenario was never identified is its own bucket: it coexists
     * with the same bank's typed FINEs instead of being replaced by them.
     */
    public function test_untyped_and_typed_fines_of_the_same_bank_coexist(): void
    {
        $this->actingAs($this->makeUser('CreditManager'));
        $proposal = $this->makeCreditProposal();
        $bank = BankContact::create(['bank_name' => 'Banco Teste']);

        $untyped = $this->makeExtraction($proposal, null, 'sem-cenario.pdf');
        $typed = $this->makeExtraction($proposal, SimulationScenarioType::FIXA, 'fixa.pdf');

        $this->submit($proposal, $untyped, $bank)->assertOk();
        $this->submit($proposal, $typed, $bank)->assertOk();

        $this->assertSame(1, BankFine::where('proposal_id', $proposal->id)->whereNull('scenario_type')->count());
        $this->assertSame(1, BankFine::where('proposal_id', $proposal->id)->where('scenario_type', SimulationScenarioType::FIXA)->count());
    }

    /**
     * Submitting without touching the selector files the FINE under the scenario
     * the extraction detected — otherwise every dialog the GC confirms straight
     * away would land in the "not identified" bucket.
     */
    public function test_submission_without_a_scenario_falls_back_to_the_detected_one(): void
    {
        $this->actingAs($this->makeUser('CreditManager'));
        $proposal = $this->makeCreditProposal();
        $bank = BankContact::create(['bank_name' => 'Banco Teste']);
        $extraction = $this->makeExtraction($proposal, SimulationScenarioType::VARIAVEL_12M, 'v12.pdf');

        // No `scenario_type` key at all, like a client that predates this change.
        $this->submit($proposal, $extraction, $bank)->assertOk();

        $this->assertSame(
            SimulationScenarioType::VARIAVEL_12M,
            BankFine::where('proposal_id', $proposal->id)->first()->scenario_type
        );
    }

    /** The GC's explicit choice beats the detected scenario. */
    public function test_the_confirmed_scenario_overrides_the_detected_one(): void
    {
        $this->actingAs($this->makeUser('CreditManager'));
        $proposal = $this->makeCreditProposal();
        $bank = BankContact::create(['bank_name' => 'Banco Teste']);
        $extraction = $this->makeExtraction($proposal, SimulationScenarioType::FIXA, 'fixa.pdf');

        $this->submit($proposal, $extraction, $bank, ['scenario_type' => SimulationScenarioType::MISTA])->assertOk();

        $this->assertSame(
            SimulationScenarioType::MISTA,
            BankFine::where('proposal_id', $proposal->id)->first()->scenario_type
        );
    }

    /** An invented scenario key is refused before anything is written. */
    public function test_an_invalid_scenario_type_is_rejected(): void
    {
        $this->actingAs($this->makeUser('CreditManager'));
        $proposal = $this->makeCreditProposal();
        $bank = BankContact::create(['bank_name' => 'Banco Teste']);
        $extraction = $this->makeExtraction($proposal, null, 'x.pdf');

        $this->submit($proposal, $extraction, $bank, ['scenario_type' => 'taxa_lunar'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('scenario_type');

        $this->assertSame(0, BankFine::where('proposal_id', $proposal->id)->count());
    }

    /** The detected scenario reaches the dialog so it can be pre-selected. */
    public function test_analyze_reports_the_detected_scenario(): void
    {
        $this->mock(FineExtractionService::class, function ($mock) {
            $mock->shouldReceive('extractFromPdf')->andReturn([
                'extracted' => ['mutuante_nome' => ['value' => 'Banco Teste']],
                'confidence' => [],
                'mapped' => [],
                'scenarios' => [['type' => SimulationScenarioType::MISTA, 'label' => 'Taxa mista']],
                'raw_response' => '{}',
            ]);
        });

        $this->actingAs($this->makeUser('CreditManager'));
        $proposal = $this->makeCreditProposal();

        $this->postJson(route('process.analyze-fine', $proposal->id), [
            'fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'),
        ])->assertOk()->assertJsonPath('detected_scenario_type', SimulationScenarioType::MISTA);
    }

    /** No typed block anywhere → null, and the GC is asked to choose. */
    public function test_detected_scenario_is_null_when_the_extraction_typed_none(): void
    {
        $proposal = $this->makeCreditProposal();
        $extraction = $this->makeExtraction($proposal, null, 'x.pdf');

        $this->assertNull(ProcessManagementController::detectedScenarioType($extraction));
    }

    /** Pre-LF-343 extractions kept the type in the flat mapped block. */
    public function test_detected_scenario_falls_back_to_the_flat_mapped_block(): void
    {
        $proposal = $this->makeCreditProposal();
        $extraction = $this->makeExtraction($proposal, null, 'x.pdf');
        $extraction->update(['mapped' => ['tipo_cenario' => SimulationScenarioType::VARIAVEL_6M]]);

        $this->assertSame(
            SimulationScenarioType::VARIAVEL_6M,
            ProcessManagementController::detectedScenarioType($extraction->fresh())
        );
    }

    // ---- the map resolves the FINE of the scenario being shown ------------

    private function fine(Proposal $proposal, string $bankName, ?string $scenarioType): BankFine
    {
        return BankFine::create([
            'proposal_id' => $proposal->id,
            'bank_name' => $bankName,
            'scenario_type' => $scenarioType,
            'path' => 'fines/' . $proposal->id . '/' . uniqid() . '.pdf',
            'original_name' => 'fine.pdf',
        ]);
    }

    /** @return array{0: Proposal, 1: array} a proposal and a CGD-column scenario */
    private function scenarioFor(Proposal $proposal, ?string $type): array
    {
        return [$proposal, ['type' => $type, 'banks' => [['bank_name' => 'CGD']]]];
    }

    /** The scenario's own FINE wins. */
    public function test_map_links_the_fine_of_this_scenario(): void
    {
        $proposal = $this->makeCreditProposal();
        $mista = $this->fine($proposal, 'Caixa Geral de Depósitos', SimulationScenarioType::MISTA);
        $this->fine($proposal, 'Caixa Geral de Depósitos', SimulationScenarioType::FIXA);

        [, $scenario] = $this->scenarioFor($proposal, SimulationScenarioType::MISTA);

        $this->assertSame(['CGD' => $mista->id], SimulationMapService::finesForScenario($proposal, $scenario));
    }

    /**
     * The critical one: a scenario with no FINE of its own must NOT borrow
     * another scenario's. Showing the client the fixed-rate offer under the
     * variable-rate tab is worse than showing none.
     */
    public function test_map_never_falls_back_to_another_scenarios_fine(): void
    {
        $proposal = $this->makeCreditProposal();
        $this->fine($proposal, 'Caixa Geral de Depósitos', SimulationScenarioType::FIXA);

        [, $scenario] = $this->scenarioFor($proposal, SimulationScenarioType::VARIAVEL_6M);

        $this->assertSame([], SimulationMapService::finesForScenario($proposal, $scenario));
    }

    /**
     * A FINE with no scenario is the fallback — this is what keeps every process
     * that predates LF-100181 rendering exactly as it did.
     */
    public function test_map_falls_back_to_the_banks_untyped_fine(): void
    {
        $proposal = $this->makeCreditProposal();
        $legacy = $this->fine($proposal, 'Caixa Geral de Depósitos', null);

        [, $scenario] = $this->scenarioFor($proposal, SimulationScenarioType::FIXA);

        $this->assertSame(['CGD' => $legacy->id], SimulationMapService::finesForScenario($proposal, $scenario));
    }

    /** With both, the exact scenario beats the untyped fallback. */
    public function test_exact_scenario_beats_the_untyped_fallback(): void
    {
        $proposal = $this->makeCreditProposal();
        $this->fine($proposal, 'Caixa Geral de Depósitos', null);
        $exact = $this->fine($proposal, 'Caixa Geral de Depósitos', SimulationScenarioType::FIXA);

        [, $scenario] = $this->scenarioFor($proposal, SimulationScenarioType::FIXA);

        $this->assertSame(['CGD' => $exact->id], SimulationMapService::finesForScenario($proposal, $scenario));
    }

    /** A free "multiopções" scenario (no type, LF-303) uses the untyped FINE. */
    public function test_a_typeless_scenario_uses_the_untyped_fine(): void
    {
        $proposal = $this->makeCreditProposal();
        $untyped = $this->fine($proposal, 'Caixa Geral de Depósitos', null);
        $this->fine($proposal, 'Caixa Geral de Depósitos', SimulationScenarioType::FIXA);

        [, $scenario] = $this->scenarioFor($proposal, null);

        $this->assertSame(['CGD' => $untyped->id], SimulationMapService::finesForScenario($proposal, $scenario));
    }

    /** Most recent wins WITHIN a bucket (MED-1 of the #190 review). */
    public function test_most_recent_wins_inside_the_same_scenario(): void
    {
        $proposal = $this->makeCreditProposal();
        $this->fine($proposal, 'Caixa Geral de Depósitos', SimulationScenarioType::FIXA);
        $reissued = $this->fine($proposal, 'Caixa Geral de Depósitos', SimulationScenarioType::FIXA);

        [, $scenario] = $this->scenarioFor($proposal, SimulationScenarioType::FIXA);

        $this->assertSame(['CGD' => $reissued->id], SimulationMapService::finesForScenario($proposal, $scenario));
    }

    // ---- correcting the scenario afterwards -------------------------------

    public function test_the_scenario_of_a_submitted_fine_can_be_corrected(): void
    {
        $this->actingAs($this->makeUser('CreditManager'));
        $proposal = $this->makeCreditProposal();
        $fine = $this->fine($proposal, 'Caixa Geral de Depósitos', SimulationScenarioType::FIXA);

        $this->patch(route('process.fines.assign-bank', ['id' => $proposal->id, 'fineId' => $fine->id]), [
            'scenario_type' => SimulationScenarioType::MISTA,
        ])->assertRedirect();

        $this->assertSame(SimulationScenarioType::MISTA, $fine->fresh()->scenario_type);
    }

    /** Explicitly clearing it is a legitimate intention ("not identified"). */
    public function test_the_scenario_can_be_cleared(): void
    {
        $this->actingAs($this->makeUser('CreditManager'));
        $proposal = $this->makeCreditProposal();
        $fine = $this->fine($proposal, 'Caixa Geral de Depósitos', SimulationScenarioType::FIXA);

        $this->patch(route('process.fines.assign-bank', ['id' => $proposal->id, 'fineId' => $fine->id]), [
            'scenario_type' => null,
        ])->assertRedirect();

        $this->assertNull($fine->fresh()->scenario_type);
    }

    /**
     * MED-5 of the #190 review, applied to the scenario: a PATCH that only fixes
     * the bank must not wipe the scenario, and vice versa.
     */
    public function test_correcting_only_the_bank_leaves_the_scenario_alone(): void
    {
        $this->actingAs($this->makeUser('CreditManager'));
        $proposal = $this->makeCreditProposal();
        $bank = BankContact::create(['bank_name' => 'Banco Novo']);
        $fine = $this->fine($proposal, 'Caixa Geral de Depósitos', SimulationScenarioType::FIXA);

        $this->patch(route('process.fines.assign-bank', ['id' => $proposal->id, 'fineId' => $fine->id]), [
            'bank_contact_id' => $bank->id,
        ])->assertRedirect();

        $fresh = $fine->fresh();
        $this->assertSame($bank->id, $fresh->bank_contact_id);
        $this->assertSame(SimulationScenarioType::FIXA, $fresh->scenario_type);
    }

    public function test_correcting_the_scenario_rejects_an_invalid_value(): void
    {
        $this->actingAs($this->makeUser('CreditManager'));
        $proposal = $this->makeCreditProposal();
        $fine = $this->fine($proposal, 'Caixa Geral de Depósitos', SimulationScenarioType::FIXA);

        $this->patch(route('process.fines.assign-bank', ['id' => $proposal->id, 'fineId' => $fine->id]), [
            'scenario_type' => 'taxa_lunar',
        ])->assertSessionHasErrors('scenario_type');

        $this->assertSame(SimulationScenarioType::FIXA, $fine->fresh()->scenario_type);
    }

    /** A fine id from another process is a 404, not a cross-process edit. */
    public function test_correcting_the_scenario_is_scoped_to_the_process_in_the_url(): void
    {
        $this->actingAs($this->makeUser('CreditManager'));
        $mine = $this->makeCreditProposal();
        $other = $this->makeCreditProposal();
        $fine = $this->fine($other, 'Caixa Geral de Depósitos', SimulationScenarioType::FIXA);

        $this->patch(route('process.fines.assign-bank', ['id' => $mine->id, 'fineId' => $fine->id]), [
            'scenario_type' => SimulationScenarioType::MISTA,
        ])->assertNotFound();

        $this->assertSame(SimulationScenarioType::FIXA, $fine->fresh()->scenario_type);
    }

    public function test_a_consultant_cannot_correct_the_scenario(): void
    {
        $this->actingAs($this->makeUser('Consultant'));
        $proposal = $this->makeCreditProposal();
        $fine = $this->fine($proposal, 'Caixa Geral de Depósitos', SimulationScenarioType::FIXA);

        $this->patch(route('process.fines.assign-bank', ['id' => $proposal->id, 'fineId' => $fine->id]), [
            'scenario_type' => SimulationScenarioType::MISTA,
        ])->assertForbidden();

        $this->assertSame(SimulationScenarioType::FIXA, $fine->fresh()->scenario_type);
    }

    // ---- the manual upload path agrees with the analysed one --------------

    public function test_manual_upload_stores_the_chosen_scenario(): void
    {
        $this->actingAs($this->makeUser('CreditManager'));
        $proposal = $this->makeCreditProposal();
        $bank = BankContact::create(['bank_name' => 'Banco Teste']);

        $this->post(route('process.fines.upload', $proposal->id), [
            'file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'),
            'bank_contact_id' => $bank->id,
            'scenario_type' => SimulationScenarioType::VARIAVEL_6M,
        ])->assertRedirect();

        $this->assertSame(
            SimulationScenarioType::VARIAVEL_6M,
            BankFine::where('proposal_id', $proposal->id)->first()->scenario_type
        );
    }

    public function test_manual_upload_rejects_an_invalid_scenario(): void
    {
        $this->actingAs($this->makeUser('CreditManager'));
        $proposal = $this->makeCreditProposal();

        $this->post(route('process.fines.upload', $proposal->id), [
            'file' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'),
            'scenario_type' => 'taxa_lunar',
        ])->assertSessionHasErrors('scenario_type');

        $this->assertSame(0, BankFine::where('proposal_id', $proposal->id)->count());
    }
}
