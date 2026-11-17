<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Identification collected at process creation, on the process detail page.
 *
 * The regression: a passport or título de residência uploaded for a holder was
 * invisible on the whole page — the identification panel filtered the identity
 * documents down to identity_document_type = 'cc', the "nothing ever vanishes"
 * fallback skips document_type = 'cc' (which every identity document carries),
 * and the slot list only holds documents with a funding_required_document_id.
 * Three paths, none of them showed it. The panel offered "Carregar" as if the
 * file had never been sent, inviting a duplicate.
 *
 * The rule it must not break, deliberate and documented in
 * Proposal::fundingDocumentSlotStates: a document of another type than the
 * holder's does NOT satisfy the one the client is still asked for (a passport
 * of a holder registered with a CC). It is shown, not validated.
 *
 * LF-1104 changed what "the holder's type" means: a holder registered with a
 * passport (account_holders.identity_document_type) is asked for the passport,
 * and his passport satisfies the request and enters the validation cycle.
 */
class IdentityDocumentVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        // The detail page resolves role names while building its payload, so the
        // real role set has to exist — enumerating them here only kept failing on
        // the next one.
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');
    }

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
            'stage'              => 'RGPD enviado',
            'priority'           => 'media',
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        $proposal->setRelation('proposalDetails', $details);

        return $proposal->fresh();
    }

    private function makeHolder(Proposal $proposal, string $name, string $identityType): AccountHolder
    {
        $proposal->loadProposalDetails();

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id'    => $proposal->proposalDetails->id,
            'name'                   => $name,
            'email'                  => strtolower(explode(' ', $name)[0]) . '@teste.pt',
            'phone_number'           => '912345678',
            'first_holder'           => $identityType === 'passport',
            'identity_document_type' => $identityType,
        ])->save();

        return $holder->fresh();
    }

    /** Identification as DocumentStorageService stores it: private, encrypted, document_type 'cc'. */
    private function makeIdentityDocument(
        Proposal $proposal,
        AccountHolder $holder,
        string $identityType,
        string $side
    ): Document {
        $doc = new Document();
        $doc->forceFill([
            'proposal_id'            => $proposal->id,
            'account_holder_id'      => $holder->id,
            'name'                   => $identityType . '.pdf',
            'path'                   => 'identity/' . uniqid() . '.pdf',
            // Always 'cc' whatever the real type — kept for backward compatibility,
            // which is exactly why it cannot be used to tell the types apart.
            'document_type'          => 'cc',
            'identity_document_type' => $identityType,
            'document_side'          => $side,
            'is_sensitive'           => true,
            'encrypted'              => true,
        ])->save();

        return $doc->fresh();
    }

    /** The Cartão de Cidadão checklist row for a holder, as the panel receives it. */
    private function identityRowFor(Proposal $proposal, AccountHolder $holder): ?array
    {
        $response = $this->actingAs($this->creditManager)
            ->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();

        $holders = $response->viewData('page')['props']['proposal']['fundingProposal']['accountHolders'] ?? [];
        foreach ($holders as $h) {
            if (($h['id'] ?? null) !== $holder->id) {
                continue;
            }
            foreach ($h['required_documents'] ?? [] as $row) {
                if ($row['is_cc_slot'] ?? false) { // LF-1650: the title now names the holder's document type
                    return $row;
                }
            }
        }

        return null;
    }

    public function test_a_passport_is_visible_on_the_process_detail(): void
    {
        $proposal = $this->makeProcess();
        $holder = $this->makeHolder($proposal, 'João Silva', 'passport');
        $doc = $this->makeIdentityDocument($proposal, $holder, 'passport', 'single');

        $row = $this->identityRowFor($proposal, $holder);

        $this->assertNotNull($row, 'A categoria de identificação não chegou ao painel.');
        $this->assertSame([$doc->id], array_column($row['files'], 'id'));
        $this->assertSame('passport', $row['files'][0]['identity_document_type']);
        $this->assertSame('single', $row['files'][0]['document_side']);
    }

    public function test_a_titulo_de_residencia_is_visible_too(): void
    {
        $proposal = $this->makeProcess();
        $holder = $this->makeHolder($proposal, 'Ana Costa', 'titulo_residencia');
        $doc = $this->makeIdentityDocument($proposal, $holder, 'titulo_residencia', 'single');

        $row = $this->identityRowFor($proposal, $holder);

        $this->assertSame([$doc->id], array_column($row['files'], 'id'));
    }

    /**
     * The rule that must survive the fix: showing it is not accepting it. A
     * holder registered with a CC is still asked for the Cartão de Cidadão.
     */
    public function test_a_passport_does_not_satisfy_the_cartao_de_cidadao(): void
    {
        $proposal = $this->makeProcess();
        $holder = $this->makeHolder($proposal, 'João Silva', 'cc');
        $this->makeIdentityDocument($proposal, $holder, 'passport', 'single');

        $row = $this->identityRowFor($proposal, $holder);

        $this->assertTrue($row['files'][0]['identity_only'], 'O passaporte devia estar marcado como identificação em arquivo.');
        $this->assertFalse($row['satisfied'], 'Um passaporte não pode dar a categoria do CC por preenchida.');
        $this->assertSame('nao_submetido', $row['category_status']);

        // And the client is still chased for the CC.
        $proposal->loadProposalDetails();
        $labels = array_column($proposal->fundingMissingDocumentSlots(false), 'label');
        $this->assertContains('Cartão de Cidadão', $labels);
    }

    /** LF-1104: a holder registered with a passport is asked for the passport. */
    public function test_the_passport_of_a_passport_holder_satisfies_the_slot(): void
    {
        $proposal = $this->makeProcess();
        $holder = $this->makeHolder($proposal, 'João Silva', 'passport');
        $this->makeIdentityDocument($proposal, $holder, 'passport', 'single');

        $row = $this->identityRowFor($proposal, $holder);

        $this->assertFalse((bool) $row['files'][0]['identity_only'], 'é o documento pedido, não arquivo');
        $this->assertTrue($row['satisfied']);

        $proposal->loadProposalDetails();
        $labels = array_column($proposal->fundingMissingDocumentSlots(false), 'label');
        $this->assertNotContains('Cartão de Cidadão', $labels);
        $this->assertNotContains('Passaporte', $labels);
    }

    /** A Cartão de Cidadão keeps satisfying it, exactly as before. */
    public function test_a_cartao_de_cidadao_still_satisfies_the_slot(): void
    {
        $proposal = $this->makeProcess();
        $holder = $this->makeHolder($proposal, 'Maria Santos', 'cc');
        $this->makeIdentityDocument($proposal, $holder, 'cc', 'front');
        $this->makeIdentityDocument($proposal, $holder, 'cc', 'back');

        $row = $this->identityRowFor($proposal, $holder);

        $this->assertCount(2, $row['files']);
        $this->assertFalse((bool) $row['files'][0]['identity_only']);
        $this->assertTrue($row['satisfied']);

        $proposal->loadProposalDetails();
        $labels = array_column($proposal->fundingMissingDocumentSlots(false), 'label');
        $this->assertNotContains('Cartão de Cidadão', $labels);
    }

    /** Nor may it enter the validation cycle — a verdict on it would mean nothing. */
    public function test_a_passport_stays_out_of_the_validation_cycle(): void
    {
        $proposal = $this->makeProcess();
        $holder = $this->makeHolder($proposal, 'João Silva', 'cc');
        $doc = $this->makeIdentityDocument($proposal, $holder, 'passport', 'single');

        $proposal->forceFill(['docs_submitted_at' => now(), 'stage' => 'Documentos em validação'])->save();
        $proposal = $proposal->fresh();
        $proposal->loadProposalDetails();

        $summary = $proposal->fundingValidationSummary();

        $this->assertSame(0, $summary['total'], 'o passaporte de um titular com CC não entra no ciclo');
        $this->assertNull($summary['ready'], 'Um processo com só um passaporte não tem ciclo para fechar.');
    }

    /** LF-1104: the passport of a passport holder IS the requested document, and is validated. */
    public function test_the_passport_of_a_passport_holder_enters_the_validation_cycle(): void
    {
        $proposal = $this->makeProcess();
        $holder = $this->makeHolder($proposal, 'João Silva', 'passport');
        $this->makeIdentityDocument($proposal, $holder, 'passport', 'single');

        $proposal->forceFill(['docs_submitted_at' => now(), 'stage' => 'Documentos em validação'])->save();
        $proposal = $proposal->fresh();
        $proposal->loadProposalDetails();

        $summary = $proposal->fundingValidationSummary();

        $this->assertSame(1, $summary['total']);
        $this->assertSame(1, $summary['pending'], 'sem veredicto, à espera da gestora');
    }
    /**
     * LF-100415 (seguimento): o pedido do CC reconhece-se pela chave
     * (funding_required_documents.kind) e não pelo título. Depois de a L&F o
     * renomear em admin, o painel do processo continua a receber a linha do
     * CC marcada (is_cc_slot) e com a identificação dada na criação, e a página
     * pública do cliente continua a tratá-la como o CC (is_cc).
     */
    public function test_a_renamed_cc_request_is_still_the_cc_on_the_panel_and_on_the_public_page(): void
    {
        $slot = \App\Models\FundingRequiredDocument::forType('Crédito Pessoal')->ccSlot()->firstOrFail();
        $slot->update(['title' => 'Documento de identificação (frente e verso)']);

        $proposal = $this->makeProcess();
        $holder = $this->makeHolder($proposal, 'João Silva', 'cc');
        $doc = $this->makeIdentityDocument($proposal, $holder, 'cc', 'front');

        $response = $this->actingAs($this->creditManager)->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();
        $rows = [];
        foreach ($response->viewData('page')['props']['proposal']['fundingProposal']['accountHolders'] ?? [] as $h) {
            if (($h['id'] ?? null) === $holder->id) {
                $rows = $h['required_documents'] ?? [];
            }
        }
        $ccRows = array_values(array_filter($rows, fn ($r) => ($r['is_cc_slot'] ?? null) === true));
        $this->assertCount(1, $ccRows, 'uma e só uma linha do CC');
        $this->assertSame('Documento de identificação (frente e verso)', $ccRows[0]['title']);
        $this->assertSame([$doc->id], array_column($ccRows[0]['files'], 'id'), 'a identificação da criação continua na linha do CC');
        $this->assertGreaterThan(1, count($rows), 'âncora: há outras linhas');
        foreach ($rows as $r) {
            if ($r['required_document_id'] !== $slot->id) {
                $this->assertFalse($r['is_cc_slot'], "{$r['title']} não é o CC");
            }
        }

        // A página pública do cliente.
        \Illuminate\Support\Facades\DB::table('proposals')->where('id', $proposal->id)->update([
            'docs_request_token' => 'tok-cc-renomeado', 'rgpd_consent_flow_exempt' => true, 'stage' => 'Documentos requisitados',
        ]);
        $public = $this->get(route('public.docs.show', 'tok-cc-renomeado'));
        $public->assertOk();
        $required = collect($public->viewData('page')['props']['requiredDocuments']);
        $this->assertTrue($required->firstWhere('id', $slot->id)['is_cc']);
        $this->assertSame(1, $required->where('is_cc', true)->count());
    }
    /**
     * Revisão H: quem só pode submeter (o Consultor, LF-253) recebe linhas-
     * andaime, e o Detail.jsx tira-lhes o CC por is_cc_slot. Sem a marca nessas
     * linhas o Consultor via o CC em «Outros Documentos» e carregava-o sem lado.
     */
    public function test_submit_only_scaffold_rows_carry_the_cc_flag(): void
    {
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');
        $proposal = $this->makeProcess();
        $proposal->forceFill(['creator_id' => $consultant->id])->save();
        $holder = $this->makeHolder($proposal, 'João Silva', 'cc');

        $response = $this->actingAs($consultant)->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();
        $rows = [];
        foreach ($response->viewData('page')['props']['proposal']['fundingProposal']['accountHolders'] ?? [] as $h) {
            if (($h['id'] ?? null) === $holder->id) {
                $rows = $h['required_documents'] ?? [];
            }
        }

        // Âncora: o Consultor recebe as linhas (andaime) do seu processo.
        $this->assertGreaterThan(1, count($rows));
        $flags = array_column($rows, 'is_cc_slot', 'title');
        $this->assertCount(count($rows), $flags, 'todas as linhas trazem a marca');
        $this->assertSame([\App\Models\FundingRequiredDocument::CC_TITLE], array_keys(array_filter($flags)));
    }
}
