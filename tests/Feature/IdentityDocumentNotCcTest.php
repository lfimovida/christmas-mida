<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * LF-1104 — a página do cliente aceita o documento de identificação que o
 * titular tem (passaporte, título de residência, outro), e não só o Cartão de
 * Cidadão.
 *
 * O tipo vem do titular (account_holders.identity_document_type, escolhido no
 * wizard). CC → frente e verso; os outros → um documento único. A validação do
 * servidor (submissão, aprovação, lembretes, ciclo de validação) segue o mesmo
 * tipo, e um processo misto (1.º titular com CC, 2.º com passaporte) funciona.
 */
class IdentityDocumentNotCcTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Mail::fake();
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->creditManager = User::factory()->create(['is_interno' => true]);
        $this->creditManager->assignRole('CreditManager');
    }

    // ——— Fixtures ———

    /** Um processo com dois titulares: o 1.º com $firstType, o 2.º com $secondType. */
    private function makeProcess(?string $firstType = 'cc', ?string $secondType = 'passport', bool $signed = true): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id'   => 2,
            'proposal_status_id'   => $status->id,
            'creator_id'           => $this->creditManager->id,
            'stage'                => 'Documentos requisitados',
            'priority'             => 'media',
            'number'               => 'TST-' . uniqid(),
            'docs_request_token'   => Str::random(64),
            'docs_request_sent_at' => now()->subDay(),
        ]);
        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        foreach ([['João Silva', 'joao@teste.pt', true, $firstType], ['John Smith', 'john@teste.pt', false, $secondType]] as [$name, $email, $first, $type]) {
            $holder = new AccountHolder();
            $holder->forceFill([
                'funding_proposal_id'    => $details->id,
                'name'                   => $name,
                'email'                  => $email,
                'phone_number'           => '912345678',
                'first_holder'           => $first,
                'identity_document_type' => $type,
            ])->save();
            (new ProposalRgpdConsent())->forceFill([
                'proposal_id'       => $proposal->id,
                'account_holder_id' => $holder->id,
                'client_email'      => $email,
                'client_name'       => $name,
                'token'             => Str::random(48),
                'sent_at'           => now()->subDays(2),
                'signed_at'         => $signed ? now()->subDay() : null,
            ])->save();
        }

        return $proposal->fresh();
    }

    private function holders(Proposal $proposal)
    {
        $proposal->loadProposalDetails();

        return $proposal->proposalDetails->accountHolders()->orderByDesc('first_holder')->orderBy('id')->get();
    }

    private function ccSlot(): FundingRequiredDocument
    {
        return FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')->ccSlot()->firstOrFail();
    }

    private function upload(Proposal $proposal, AccountHolder $holder, ?string $side, string $name = 'doc.pdf')
    {
        return $this->post(route('public.docs.upload', ['token' => $proposal->docs_request_token]), array_filter([
            'required_document_id' => $this->ccSlot()->id,
            'account_holder_id'    => $holder->id,
            'cc_side'              => $side,
            'file'                 => UploadedFile::fake()->create($name, 10, 'application/pdf'),
        ]));
    }

    /** Um documento de identificação dado na criação (como o DocumentStorageService o grava). */
    private function identityOnFile(Proposal $proposal, AccountHolder $holder, string $type, string $side): Document
    {
        $doc = new Document();
        $doc->forceFill([
            'name'                   => "{$type}_{$side}.pdf",
            'path'                   => 'proposals/' . $proposal->id . '/id_' . uniqid() . '.pdf',
            'size'                   => 10,
            'proposal_id'            => $proposal->id,
            'account_holder_id'      => $holder->id,
            'document_type'          => 'cc',
            'identity_document_type' => $type,
            'document_side'          => $side,
            'cc_side'                => $side === 'single' ? null : $side,
            'is_sensitive'           => true,
            'encrypted'              => true,
            'created_by'             => $this->creditManager->id,
        ]);
        $doc->save();

        return $doc;
    }

    // ——— A página ———

    public function test_the_page_draws_front_and_back_for_the_cc_holder_and_one_passport_target_for_the_other(): void
    {
        $proposal = $this->makeProcess('cc', 'passport');
        [$first, $second] = $this->holders($proposal);

        $this->get(route('public.docs.show', ['token' => $proposal->docs_request_token]))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($first, $second) {
                $page->component('Public/DocumentsRequest');
                $identity = collect($page->toArray()['props']['requiredDocuments'])->firstWhere('is_cc', true);
                $this->assertSame('Documento de identificação', $identity['title'], 'com um passaporte a secção não se chama «Cartão de Cidadão»');
                $slots = collect($identity['slots'])->keyBy('holder_id');
                $this->assertSame('cc', $slots[$first->id]['identity_type']);
                $this->assertSame('passport', $slots[$second->id]['identity_type']);
                $this->assertSame('Passaporte', $slots[$second->id]['identity_label']);
            });
    }

    public function test_a_process_with_only_cc_holders_keeps_the_cc_title(): void
    {
        $proposal = $this->makeProcess('cc', null);

        $this->get(route('public.docs.show', ['token' => $proposal->docs_request_token]))
            ->assertInertia(function (AssertableInertia $page) {
                $identity = collect($page->toArray()['props']['requiredDocuments'])->firstWhere('is_cc', true);
                $this->assertSame(FundingRequiredDocument::CC_TITLE, $identity['title']);
                $this->assertSame(['cc', 'cc'], collect($identity['slots'])->pluck('identity_type')->all(), 'sem tipo = CC');
            });
    }

    // ——— Upload e submissão ———

    public function test_a_mixed_process_submits_with_the_cc_by_sides_and_a_single_passport(): void
    {
        $proposal = $this->makeProcess('cc', 'passport');
        [$first, $second] = $this->holders($proposal);

        $this->upload($proposal, $first, 'front')->assertSessionHasNoErrors();
        $this->upload($proposal, $first, 'back')->assertSessionHasNoErrors();
        $this->assertFalse($proposal->fresh()->ccRequirementMet(), 'falta o passaporte do 2.º titular');

        // O cliente não manda lado; mesmo que mande, um passaporte não tem lados.
        $this->upload($proposal, $second, 'front', 'passaporte.pdf')->assertSessionHasNoErrors();

        $passport = Document::where('account_holder_id', $second->id)->firstOrFail();
        $this->assertSame('passport', $passport->identity_document_type, 'gravado com o tipo: nunca é lido como CC');
        $this->assertNull($passport->document_side);
        $this->assertTrue((bool) $passport->encrypted, 'mesmo fluxo encriptado');
        $this->assertTrue((bool) $passport->is_sensitive);
        $this->assertSame('Passaporte', $passport->fieldLabel());
        $this->assertNull(Document::where('account_holder_id', $first->id)->first()->identity_document_type, 'o CC fica como sempre');

        $this->assertTrue($proposal->fresh()->ccRequirementMet());

        $this->post(route('public.docs.submit', ['token' => $proposal->docs_request_token]))
            ->assertSessionDoesntHaveErrors('submit');
        $this->assertNotNull($proposal->fresh()->docs_submitted_at);
    }

    public function test_a_passport_holder_without_the_passport_cannot_submit_and_is_told_why(): void
    {
        $proposal = $this->makeProcess('passport', 'titulo_residencia');
        [$first] = $this->holders($proposal);

        $this->upload($proposal, $first, null)->assertSessionHasNoErrors();
        $this->assertFalse($proposal->fresh()->ccRequirementMet(), 'falta o título de residência do 2.º titular');

        $response = $this->post(route('public.docs.submit', ['token' => $proposal->docs_request_token]));
        $response->assertSessionHasErrors('submit');
        $this->assertStringContainsString('documento de identificação', session('errors')->first('submit'));
        $this->assertNull($proposal->fresh()->docs_submitted_at);
    }

    public function test_a_document_of_another_type_than_the_holders_does_not_count(): void
    {
        // Registado com CC, tem só um passaporte em arquivo: o CC continua em falta.
        $proposal = $this->makeProcess('cc', 'cc');
        [$first, $second] = $this->holders($proposal);
        $this->identityOnFile($proposal, $first, 'cc', 'front');
        $this->identityOnFile($proposal, $first, 'cc', 'back');
        $this->identityOnFile($proposal, $second, 'passport', 'single');

        $this->assertFalse($proposal->fresh()->ccRequirementMet());
    }

    public function test_a_complete_cc_still_counts_for_a_passport_holder(): void
    {
        // Antes da LF-1104 a página obrigava a um CC: quem já o carregou não fica bloqueado.
        $proposal = $this->makeProcess('cc', 'passport');
        [$first, $second] = $this->holders($proposal);
        foreach ([$first, $second] as $holder) {
            $this->identityOnFile($proposal, $holder, 'cc', 'front');
            $this->identityOnFile($proposal, $holder, 'cc', 'back');
        }

        $this->assertTrue($proposal->fresh()->ccRequirementMet());
    }

    public function test_the_passport_given_at_creation_fills_the_slot_and_is_validated(): void
    {
        $proposal = $this->makeProcess('cc', 'passport');
        [$first, $second] = $this->holders($proposal);
        $this->identityOnFile($proposal, $first, 'cc', 'front');
        $this->identityOnFile($proposal, $first, 'cc', 'back');
        $passport = $this->identityOnFile($proposal, $second, 'passport', 'single');

        $fresh = $proposal->fresh();
        $this->assertTrue($fresh->ccRequirementMet());

        // A página mostra-o no campo do passaporte.
        $this->get(route('public.docs.show', ['token' => $proposal->docs_request_token]))
            ->assertInertia(function (AssertableInertia $page) use ($second, $passport) {
                $identity = collect($page->toArray()['props']['requiredDocuments'])->firstWhere('is_cc', true);
                $slot = collect($identity['slots'])->firstWhere('holder_id', $second->id);
                $this->assertSame([$passport->id], collect($slot['uploaded'])->pluck('id')->all());
            });

        // Não aparece como em falta nos lembretes.
        $missing = collect($fresh->fundingMissingDocumentSlots(false))
            ->where('required_document_id', $this->ccSlot()->id);
        $this->assertCount(0, $missing);

        // E entra no ciclo de validação: sem veredicto, a documentação não se aprova.
        $summary = $fresh->fundingValidationSummary();
        $this->assertSame(3, $summary['total'], 'frente e verso do CC + o passaporte');
    }

    public function test_the_reminder_asks_the_passport_holder_for_the_passport(): void
    {
        $proposal = $this->makeProcess('cc', 'passport');
        [, $second] = $this->holders($proposal);

        $slot = collect($proposal->fresh()->fundingMissingDocumentSlots(false))
            ->where('required_document_id', $this->ccSlot()->id)
            ->firstWhere('account_holder_id', $second->id);
        $this->assertSame('Passaporte', $slot['title']);
    }

    // ——— As guardas de sempre ———

    public function test_a_passport_upload_still_waits_for_the_rgpd_signature(): void
    {
        $proposal = $this->makeProcess('passport', 'passport', signed: false);
        [$first] = $this->holders($proposal);

        $this->upload($proposal, $first, null)->assertSessionHasErrors('file');
        $this->assertSame(0, Document::where('proposal_id', $proposal->id)->count());
    }

    public function test_the_staff_panel_validates_the_passport_of_a_passport_holder(): void
    {
        $proposal = $this->makeProcess('cc', 'passport');
        [$first, $second] = $this->holders($proposal);
        $archived = $this->identityOnFile($proposal, $first, 'passport', 'single');
        $requested = $this->identityOnFile($proposal, $second, 'passport', 'single');

        $response = $this->actingAs($this->creditManager)->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();
        $flags = [];
        foreach ($response->viewData('page')['props']['proposal']['fundingProposal']['accountHolders'] ?? [] as $h) {
            foreach ($h['required_documents'] ?? [] as $row) {
                if ($row['is_cc_slot'] ?? false) {
                    foreach ($row['files'] as $f) {
                        $flags[$f['id']] = (bool) ($f['identity_only'] ?? false);
                    }
                }
            }
        }

        // 1.º titular registado com CC: o passaporte é só arquivo.
        // 2.º titular registado com passaporte: é o documento pedido.
        $this->assertSame([$archived->id => true, $requested->id => false], $flags);
    }

    /**
     * LF-1650: na lista de validação da equipa a categoria da identificação diz
     * o tipo do titular — o passaporte não está sob «Cartão de Cidadão».
     */
    public function test_the_team_validation_category_names_the_holders_identity_document(): void
    {
        $proposal = $this->makeProcess('cc', 'passport');
        [$first, $second] = $this->holders($proposal);
        $this->identityOnFile($proposal, $first, 'cc', 'front');
        $this->identityOnFile($proposal, $second, 'passport', 'single');

        $response = $this->actingAs($this->creditManager)->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();
        $titles = [];
        foreach ($response->viewData('page')['props']['proposal']['fundingProposal']['accountHolders'] ?? [] as $h) {
            foreach ($h['required_documents'] ?? [] as $row) {
                if ($row['is_cc_slot'] ?? false) {
                    $titles[$h['id']] = $row['title'];
                }
            }
        }

        $this->assertSame(FundingRequiredDocument::CC_TITLE, $titles[$first->id]);
        $this->assertSame('Passaporte', $titles[$second->id]);
    }

    /**
     * Revisão do #811: o passaporte carregado e ainda por submeter não aparece
     * à equipa (staging), e depois de submetido diz «Passaporte», não «Cartão
     * de Cidadão».
     */
    public function test_an_unsubmitted_passport_is_hidden_from_staff_and_labelled_by_its_type_once_submitted(): void
    {
        $proposal = $this->makeProcess('cc', 'passport');
        [$first, $second] = $this->holders($proposal);
        $this->identityOnFile($proposal, $first, 'cc', 'front');
        $this->identityOnFile($proposal, $first, 'cc', 'back');
        $this->upload($proposal, $second, null, 'passaporte.pdf')->assertSessionHasNoErrors();
        $passport = Document::where('account_holder_id', $second->id)->firstOrFail();
        // A página de revisão lista os estados do setor pelo slug «fundings».
        \App\Models\BusinessSector::whereKey(2)->update(['slug' => 'fundings']);

        $staffIds = function () use ($proposal, $second) {
            $cc = collect($this->actingAs($this->creditManager)->get("/processos/detalhe/{$proposal->id}")
                ->assertOk()->viewData('page')['props']['ccDocuments'] ?? [])->firstWhere('titular_id', $second->id);
            $review = collect($this->actingAs($this->creditManager)->get(route('proposal.review-funding-specific', $proposal->id))->assertOk()
                ->viewData('page')['props']['ccDocuments'] ?? [])->firstWhere('titular_id', $second->id);

            return [collect($cc['documents'] ?? [])->keyBy('id')->all(), collect($review['documents'] ?? [])->pluck('id')->all()];
        };

        [$detail, $review] = $staffIds();
        $this->assertArrayNotHasKey($passport->id, $detail, 'por submeter: a equipa não o vê');
        $this->assertNotContains($passport->id, $review);

        $this->post(route('public.docs.submit', ['token' => $proposal->docs_request_token]))->assertSessionDoesntHaveErrors('submit');

        [$detail] = $staffIds();
        $this->assertArrayHasKey($passport->id, $detail, 'submetido: aparece');
        $this->assertSame('Passaporte (enviado pelo cliente)', $detail[$passport->id]['label']);
    }
}
