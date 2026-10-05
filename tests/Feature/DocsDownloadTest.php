<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/**
 * Bulk download of the documents selected in the credit-process panel —
 * GET /processos/{id}/docs/download-selected?ids=…
 *
 * Two regressions this guards. The endpoint used to be reachable by every role
 * on the coarse checkAccess() list — Consultant and Coordinator included — with
 * no per-process visibility check at all, so anyone on that list could ZIP any
 * client's documentation by guessing an id. And the archive was flat, which on a
 * two-holder process is unreadable: presentationFilename() is built from the
 * category, categories repeat per holder, so both holders' "Recibos de
 * vencimento.pdf" collapsed into a file and a "(2)".
 */
class DocsDownloadTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'CEO', 'CreditManager', 'Consultant',
            'TeamDirector', 'NationalCoordinator', 'OperationsDirector', 'FinancialDirector',
        ] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');
    }

    /** A two-holder funding process with no documents yet. */
    private function makeProcess(): Proposal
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

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->creditManager->id,
            'stage'              => 'Documentos Aprovados',
            'priority'           => 'media',
            'number'             => 'TST-' . uniqid(),
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        foreach ([['João Silva', true], ['Maria Santos', false]] as [$name, $first]) {
            (new AccountHolder())->forceFill([
                'funding_proposal_id' => $details->id,
                'name'                => $name,
                'email'               => strtolower(explode(' ', $name)[0]) . '@teste.pt',
                'phone_number'        => '912345678',
                'first_holder'        => $first,
            ])->save();
        }

        $proposal->setRelation('proposalDetails', $details);

        return $proposal->fresh();
    }

    private function holders(Proposal $proposal)
    {
        $proposal->loadProposalDetails();

        return $proposal->proposalDetails->accountHolders()
            ->orderByDesc('first_holder')->orderBy('id')->get();
    }

    /**
     * A document with a real file behind it. `$store = false` leaves the row
     * pointing at nothing, which is how an unreadable document is simulated.
     */
    private function makeDocument(
        Proposal $proposal,
        ?AccountHolder $holder,
        string $requiredTitle,
        bool $store = true
    ): Document {
        $req = FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->where('title', $requiredTitle)->firstOrFail();

        $path = 'proposals/' . $proposal->id . '/' . uniqid() . '.pdf';

        $document = Document::create([
            'proposal_id'                  => $proposal->id,
            'account_holder_id'            => $holder?->id,
            'funding_required_document_id' => $req->id,
            'name'                         => 'ficheiro.pdf',
            'path'                         => $path,
            'submitted_at'                 => now(),
        ]);

        if ($store) {
            // encrypted defaults to falsy here, so getDecryptedContents returns
            // the raw bytes — no need to run them through Crypt.
            Storage::disk('private')->put($path, '%PDF-1.4 ' . $document->id);
        }

        return $document->fresh();
    }

    private function url(Proposal $proposal, array $ids): string
    {
        return "/processos/{$proposal->id}/docs/download-selected?ids=" . implode(',', $ids);
    }

    /**
     * Entry names inside the returned ZIP. response()->download() answers with a
     * BinaryFileResponse, so the archive is read straight off the temp file it
     * points at — deleteFileAfterSend only fires once the response is actually
     * sent, which a test never does.
     */
    private function zipEntries($response): array
    {
        $base = $response->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $base, 'A resposta não é um ficheiro.');

        $path = $base->getFile()->getPathname();

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true, 'A resposta não é um ZIP legível.');

        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        sort($names);

        return $names;
    }

    // -- Access control ----------------------------------------------------

    /**
     * The hole this endpoint used to have: checkAccess() alone let every role on
     * its list through, with no per-process check.
     */
    public function test_a_consultant_cannot_download_another_processs_documents(): void
    {
        $proposal = $this->makeProcess();
        $holders = $this->holders($proposal);
        $doc = $this->makeDocument($proposal, $holders[0], 'Recibos de vencimento');

        $consultant = User::factory()->create(['is_interno' => false]);
        $consultant->assignRole('Consultant');

        $this->actingAs($consultant)
            ->get($this->url($proposal, [$doc->id]))
            ->assertForbidden();
    }

    public function test_credit_manager_can_download(): void
    {
        $proposal = $this->makeProcess();
        $holders = $this->holders($proposal);
        $doc = $this->makeDocument($proposal, $holders[0], 'Recibos de vencimento');

        $this->actingAs($this->creditManager)
            ->get($this->url($proposal, [$doc->id]))
            ->assertOk();
    }

    /**
     * O mesmo buraco, um degrau acima do Consultor: canViewProposalDocuments()
     * terminava em `return (bool) $user->is_interno` — um sim/não do UTILIZADOR,
     * sem qualquer relação com o processo pedido. Como downloadSelectedDocs()
     * carrega a proposta sem scope, bastava a um Diretor de Equipa marcado como
     * interno — cargo que todo o resto do ProcessManagementController confina à
     * sua equipa — trocar o id no URL para levar o dossiê completo (CC, recibos,
     * extratos) de qualquer processo.
     *
     * A recusa tem de ser um 403 claro, não um ZIP vazio.
     */
    public function test_an_internal_team_director_cannot_download_an_out_of_team_process(): void
    {
        $proposal = $this->makeProcess(); // criado pela CreditManager, fora da equipa
        $doc = $this->makeDocument($proposal, $this->holders($proposal)[0], 'Recibos de vencimento');

        $director = User::factory()->create(['is_interno' => true]);
        $director->assignRole('TeamDirector');

        $this->actingAs($director)
            ->get($this->url($proposal, [$doc->id]))
            ->assertForbidden();
    }

    /** O mesmo para um Coordenador Nacional interno sem o processo na estrutura. */
    public function test_an_internal_national_coordinator_cannot_download_an_out_of_team_process(): void
    {
        $proposal = $this->makeProcess();
        $doc = $this->makeDocument($proposal, $this->holders($proposal)[0], 'Recibos de vencimento');

        $coordinator = User::factory()->create(['is_interno' => true]);
        $coordinator->assignRole('NationalCoordinator');

        $this->actingAs($coordinator)
            ->get($this->url($proposal, [$doc->id]))
            ->assertForbidden();
    }

    /**
     * LF-100446 — por cargo, nunca pelo is_interno: o Diretor Financeiro (vê
     * todos os processos, cargo transversal da regra do CC) descarrega com a
     * caixa a 0 ou a 1; o Diretor de Operações fica de fora com a caixa a 0 ou
     * a 1 (em prod não a tem: não perde nada que tivesse).
     */
    public function test_the_financial_director_downloads_any_process_and_the_operations_director_does_not(): void
    {
        foreach ([false, true] as $interno) {
            $proposal = $this->makeProcess();
            $doc = $this->makeDocument($proposal, $this->holders($proposal)[0], 'Recibos de vencimento');

            $fd = User::factory()->create(['is_interno' => $interno]);
            $fd->assignRole('FinancialDirector');
            $this->actingAs($fd)->get($this->url($proposal, [$doc->id]))->assertOk();

            $od = User::factory()->create(['is_interno' => $interno]);
            $od->assignRole('OperationsDirector');
            $this->actingAs($od)->get($this->url($proposal, [$doc->id]))->assertForbidden();
        }
    }

    /**
     * LF-100446: nem o Diretor de Equipa interno leva o ZIP do processo da SUA
     * equipa — a rede comercial não vê a documentação do crédito (como o CC).
     */
    public function test_a_team_director_cannot_download_a_process_of_their_own_team(): void
    {
        foreach ([false, true] as $interno) {
            $director = User::factory()->create(['is_interno' => $interno]);
            $director->assignRole('TeamDirector');

            $consultant = User::factory()->create(['is_interno' => false, 'supervisor_id' => $director->id]);
            $consultant->assignRole('Consultant');

            $proposal = $this->makeProcess();
            $proposal->update(['creator_id' => $consultant->id]);
            $doc = $this->makeDocument($proposal, $this->holders($proposal)[0], 'Recibos de vencimento');

            $this->actingAs($director)
                ->get($this->url($proposal, [$doc->id]))
                ->assertForbidden();
        }
    }

    /** ids are scoped to the proposal in the URL, never trusted as given. */
    public function test_ids_from_another_process_are_ignored(): void
    {
        $proposal = $this->makeProcess();
        $other = $this->makeProcess();
        $foreign = $this->makeDocument($other, $this->holders($other)[0], 'Recibos de vencimento');

        $this->actingAs($this->creditManager)
            ->get($this->url($proposal, [$foreign->id]))
            ->assertNotFound();
    }

    // -- One file vs many --------------------------------------------------

    public function test_a_single_document_comes_down_as_itself(): void
    {
        $proposal = $this->makeProcess();
        $doc = $this->makeDocument($proposal, $this->holders($proposal)[0], 'Recibos de vencimento');

        $response = $this->actingAs($this->creditManager)->get($this->url($proposal, [$doc->id]));

        $response->assertOk();
        $this->assertStringContainsString(
            'Recibos de vencimento.pdf',
            (string) $response->headers->get('content-disposition')
        );
        $this->assertStringNotContainsString('.zip', (string) $response->headers->get('content-disposition'));
    }

    public function test_several_documents_are_grouped_in_folders_per_holder(): void
    {
        $proposal = $this->makeProcess();
        [$first, $second] = $this->holders($proposal)->all();

        $ids = [
            $this->makeDocument($proposal, $first, 'Recibos de vencimento')->id,
            $this->makeDocument($proposal, $second, 'Recibos de vencimento')->id,
            $this->makeDocument($proposal, null, 'Extratos bancários')->id,
        ];

        $response = $this->actingAs($this->creditManager)->get($this->url($proposal, $ids));
        $response->assertOk();

        // Both holders keep the same filename because the folder tells them
        // apart — that is the whole point of the folders.
        $this->assertSame([
            '1º Titular - João Silva/Recibos de vencimento.pdf',
            '2º Titular - Maria Santos/Recibos de vencimento.pdf',
            'Documentos Comuns/Extratos bancários.pdf',
        ], $this->zipEntries($response));
    }

    /**
     * The old suffix loop recomputed the base from the already-suffixed name,
     * so a third collision produced "X (2) (3).pdf".
     */
    public function test_repeated_names_inside_one_folder_are_numbered_in_sequence(): void
    {
        $proposal = $this->makeProcess();
        $first = $this->holders($proposal)[0];

        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $ids[] = $this->makeDocument($proposal, $first, 'Recibos de vencimento')->id;
        }

        $response = $this->actingAs($this->creditManager)->get($this->url($proposal, $ids));

        $this->assertSame([
            '1º Titular - João Silva/Recibos de vencimento (2).pdf',
            '1º Titular - João Silva/Recibos de vencimento (3).pdf',
            '1º Titular - João Silva/Recibos de vencimento.pdf',
        ], $this->zipEntries($response));
    }

    // -- Missing files -----------------------------------------------------

    public function test_a_document_with_no_file_is_skipped_and_the_rest_still_come(): void
    {
        $proposal = $this->makeProcess();
        $first = $this->holders($proposal)[0];

        $ids = [
            $this->makeDocument($proposal, $first, 'Recibos de vencimento')->id,
            $this->makeDocument($proposal, $first, 'Extratos bancários', store: false)->id,
        ];

        $response = $this->actingAs($this->creditManager)->get($this->url($proposal, $ids));

        $this->assertSame(
            ['1º Titular - João Silva/Recibos de vencimento.pdf'],
            $this->zipEntries($response)
        );
    }

    public function test_nothing_readable_gives_a_clear_404_instead_of_an_empty_zip(): void
    {
        $proposal = $this->makeProcess();
        $first = $this->holders($proposal)[0];

        $ids = [
            $this->makeDocument($proposal, $first, 'Recibos de vencimento', store: false)->id,
            $this->makeDocument($proposal, $first, 'Extratos bancários', store: false)->id,
        ];

        $this->actingAs($this->creditManager)
            ->get($this->url($proposal, $ids))
            ->assertNotFound();
    }

    public function test_no_ids_is_rejected(): void
    {
        $proposal = $this->makeProcess();

        $this->actingAs($this->creditManager)
            ->get("/processos/{$proposal->id}/docs/download-selected?ids=")
            ->assertStatus(400);
    }

    // -- Audit trail -------------------------------------------------------

    public function test_a_download_is_recorded_in_the_process_history(): void
    {
        $proposal = $this->makeProcess();
        $first = $this->holders($proposal)[0];

        $ids = [
            $this->makeDocument($proposal, $first, 'Recibos de vencimento')->id,
            $this->makeDocument($proposal, $first, 'Extratos bancários')->id,
        ];

        $this->actingAs($this->creditManager)->get($this->url($proposal, $ids))->assertOk();

        $row = ProposalStatusHistory::where('proposal_id', $proposal->id)
            ->where('description', 'like', '%descarregados%')
            ->latest('id')->first();

        $this->assertNotNull($row, 'Nenhuma linha de histórico foi escrita.');
        $this->assertSame($this->creditManager->id, $row->user_id);
        $this->assertStringContainsString('2 documentos descarregados', $row->description);
        $this->assertStringContainsString($this->creditManager->name, $row->description);
    }

    /** Singular, and the single-file path writes it too. */
    public function test_a_single_file_download_is_recorded_in_the_singular(): void
    {
        $proposal = $this->makeProcess();
        $doc = $this->makeDocument($proposal, $this->holders($proposal)[0], 'Recibos de vencimento');

        $this->actingAs($this->creditManager)->get($this->url($proposal, [$doc->id]))->assertOk();

        $row = ProposalStatusHistory::where('proposal_id', $proposal->id)
            ->where('description', 'like', '%descarregado%')
            ->latest('id')->first();

        $this->assertNotNull($row);
        $this->assertStringContainsString('1 documento descarregado', $row->description);
    }
}
