<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\FundingDocumentRequestService;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LF-1101 (revisão adversarial) — os pedidos «Outros documentos» são do
 * PROCESSO, não do tipo de financiamento. As leituras que comparam os slots com
 * a lista do tipo (o aviso de reparação do LF-100475, a re-ligação da mudança
 * de tipo e a do updateFundingDetails, a reparação) não os podem ver como «de
 * outra lista»: antes o aviso aparecia sem razão, a reparação reabria uma
 * documentação aprovada, a mudança de tipo APAGAVA o ficheiro do cliente e a
 * gravação do tipo desligava-o do pedido.
 */
class FundingExtraDocumentTypeIndependenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Storage::fake('private');
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        foreach (['funding_documents_request', 'funding_stage_changed'] as $key) {
            $type = EmailNotificationType::where('key', $key)->first();
            if ($type) {
                EmailNotificationSetting::updateOrCreate(
                    ['email_notification_type_id' => $type->id],
                    ['is_enabled' => true, 'channel' => 'both', 'recipient_type' => 'user_related', 'user_related_field' => 'form_email']
                );
            }
        }
    }

    /** @return array{0: Proposal, 1: User} um processo «Nova Aquisição» com a GC atribuída */
    private function makeProcess(string $stage, bool $approved = true): array
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2])->save();
        }
        $gc = tap(User::factory()->create(['is_interno' => true]))->assignRole('CreditTeamManager');

        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $status->id,
            'creator_id' => $gc->id, 'stage' => $stage,
            'priority' => 'media', 'number' => 'TST-' . uniqid(),
        ]);
        $proposal->forceFill([
            'assigned_id'          => $gc->id,
            'docs_request_token'   => Str::random(64),
            'docs_request_sent_at' => '2026-09-01 10:00:00',
            'docs_submitted_at'    => $approved ? now() : null,
            'docs_approved_at'     => $approved ? now() : null,
        ])->save();
        $details = FundingProposal::create([
            'proposal_id' => $proposal->id, 'financing_type' => 'Nova Aquisição', 'requested_capital' => 100000,
        ]);
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id, 'name' => 'Joana Martins',
            'email' => 'joana@teste.pt', 'phone_number' => '912345678', 'nif' => '245678913',
            'first_holder' => true,
        ]);
        $holder->save();
        ProposalRgpdConsent::create([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
            'client_name' => $holder->name, 'client_email' => $holder->email,
            'sent_at' => now(), 'signed_at' => now(),
        ]);

        return [$proposal->fresh(), $gc];
    }

    private function attachTypeDocs(Proposal $proposal, string $type, array $titles): void
    {
        $holderId = $proposal->proposalDetails()->first()->accountHolders()->first()->id;
        foreach ($titles as $title) {
            $row = FundingRequiredDocument::forType($type)->where('title', $title)->firstOrFail();
            Document::create([
                'proposal_id'                  => $proposal->id,
                'account_holder_id'            => $row->is_per_holder ? $holderId : null,
                'funding_required_document_id' => $row->id,
                'name'                         => $title . '.pdf',
                'path'                         => 'documents/lf1101-' . $row->id . '.pdf',
                'submitted_at'                 => now(),
            ]);
        }
    }

    /** Um pedido «Outros documentos» deste processo com o ficheiro do cliente. */
    private function extraWithFile(Proposal $proposal, User $gc, bool $submitted = true): Document
    {
        $extra = FundingRequiredDocument::create([
            'financing_type' => FundingRequiredDocument::EXTRA_LIST_TYPE,
            'kind'           => FundingRequiredDocument::KIND_EXTRA,
            'proposal_id'    => $proposal->id,
            'created_by'     => $gc->id,
            'title'          => 'Contrato de trabalho',
            'order'          => 1,
            'is_required'    => false,
            'is_per_holder'  => false,
        ]);

        return Document::create([
            'proposal_id'                  => $proposal->id,
            'funding_required_document_id' => $extra->id,
            'name'                         => 'contrato.pdf',
            'path'                         => 'documents/lf1101-extra-' . $extra->id . '.pdf',
            'submitted_at'                 => $submitted ? now() : null,
        ]);
    }

    public function test_an_extra_request_does_not_raise_the_type_mismatch_banner(): void
    {
        [$proposal, $gc] = $this->makeProcess('Simulação banco');
        $this->attachTypeDocs($proposal, 'Nova Aquisição', ['Cartão de Cidadão', 'Extratos bancários']);
        $this->extraWithFile($proposal, $gc);

        $this->assertNull(FundingDocumentRequestService::mismatchedSlotType($proposal->fresh()));
        $this->actingAs($gc)->get("/processos/detalhe/{$proposal->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('proposal.docsRequest.slots_type_mismatch', null)
                ->where('proposal.docsRequest.can_repair_slots', false));
    }

    public function test_resend_and_return_does_not_reopen_an_approved_documentation_because_of_an_extra(): void
    {
        [$proposal, $gc] = $this->makeProcess('Simulação banco');
        $this->attachTypeDocs($proposal, 'Nova Aquisição', ['Cartão de Cidadão', 'Extratos bancários']);
        $doc = $this->extraWithFile($proposal, $gc);
        $submitted = (string) $proposal->fresh()->docs_submitted_at;
        $approved = (string) $proposal->fresh()->docs_approved_at;

        // Sem desencontro não há reparação: o pedido é recusado e nada muda.
        $this->actingAs($gc)->post(
            route('process.docs-request.resend', ['proposalId' => $proposal->id]),
            ['return_to_docs_requested' => true]
        )->assertSessionHasErrors('docs_resend');

        $fresh = $proposal->fresh();
        $this->assertSame($submitted, (string) $fresh->docs_submitted_at);
        $this->assertSame($approved, (string) $fresh->docs_approved_at);
        $this->assertSame('Simulação banco', $fresh->stage);
        $this->assertSame($doc->funding_required_document_id, $doc->fresh()->funding_required_document_id);
    }

    public function test_the_real_repair_keeps_the_extra_file_on_its_request(): void
    {
        [$proposal, $gc] = $this->makeProcess('Simulação banco');
        // O meio-estado: documentos na lista da «Transferência», tipo «Nova Aquisição».
        $this->attachTypeDocs($proposal, 'Transferência', ['Cartão de Cidadão', 'Extratos bancários']);
        $doc = $this->extraWithFile($proposal, $gc);
        $this->assertSame('Transferência', FundingDocumentRequestService::mismatchedSlotType($proposal->fresh()));

        $this->actingAs($gc)->post(
            route('process.docs-request.resend', ['proposalId' => $proposal->id]),
            ['return_to_docs_requested' => true]
        )->assertSessionHasNoErrors();

        $this->assertNull(FundingDocumentRequestService::mismatchedSlotType($proposal->fresh()));
        $this->assertSame($doc->funding_required_document_id, $doc->fresh()->funding_required_document_id, 'o pedido do processo não é de tipo nenhum');
    }

    public function test_a_type_change_keeps_the_extra_file_and_its_link(): void
    {
        [$proposal, $gc] = $this->makeProcess('Simulação banco');
        $this->attachTypeDocs($proposal, 'Nova Aquisição', ['Cartão de Cidadão', 'Extratos bancários']);
        $doc = $this->extraWithFile($proposal, $gc);

        $this->actingAs($gc)->withHeader('X-Inertia', 'true')
            ->patch(route('process.update-funding-details', ['id' => $proposal->id]), [
                'financing_type' => 'Transferência', 'notes' => null, 'log_type_change' => false,
            ])->assertSessionHasNoErrors();
        $this->actingAs($gc)->post(
            route('process.docs-request.resend-type-change', ['proposalId' => $proposal->id]),
            ['old_financing_type' => 'Nova Aquisição']
        )->assertSessionHasNoErrors();

        $this->assertNotNull($doc->fresh(), 'a mudança de tipo não apaga o ficheiro do cliente');
        $this->assertSame($doc->funding_required_document_id, $doc->fresh()->funding_required_document_id);
        $this->assertNull(FundingDocumentRequestService::mismatchedSlotType($proposal->fresh()));
    }

    public function test_saving_a_new_type_before_submission_keeps_the_extra_linked(): void
    {
        [$proposal, $gc] = $this->makeProcess('Documentos requisitados', approved: false);
        $this->attachTypeDocs($proposal, 'Nova Aquisição', ['Extratos bancários']);
        $doc = $this->extraWithFile($proposal, $gc, submitted: false);

        $this->actingAs($gc)->withHeader('X-Inertia', 'true')
            ->patch(route('process.update-funding-details', ['id' => $proposal->id]), [
                'financing_type' => 'Crédito Pessoal', 'notes' => null, 'log_type_change' => false,
            ])->assertSessionHasNoErrors();

        $this->assertSame('Crédito Pessoal', $proposal->fresh()->proposalDetails()->first()->financing_type);
        $this->assertSame($doc->funding_required_document_id, $doc->fresh()->funding_required_document_id);
    }

    public function test_staff_cannot_file_into_another_process_extra_request(): void
    {
        [$proposal, $gc] = $this->makeProcess('Documentos requisitados', approved: false);
        [$other] = $this->makeProcess('Documentos requisitados', approved: false);
        $foreign = $this->extraWithFile($other, $gc)->funding_required_document_id;

        $this->actingAs($gc)->post(route('process.upload-document', ['proposalId' => $proposal->id]), [
            'file'                         => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'),
            'funding_required_document_id' => $foreign,
        ])->assertSessionHasErrors('funding_required_document_id');

        $this->assertFalse(Document::where('proposal_id', $proposal->id)->where('funding_required_document_id', $foreign)->exists());
    }
}
