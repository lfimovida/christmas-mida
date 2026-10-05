<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Notifications\FundingDocumentRemovedClientNotification;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Package CC — docs: avisos, counters, sync.
 *
 *  - LF-100101: deleting a VALIDATED document notifies the client to reenviar.
 *  - LF-100102: the "ainda falta validar X documentos" number is computed and
 *    exposed permanently (fundingValidationSummary()['pending']).
 *  - LF-205:    the personal-credit required-document set is Margarida's list.
 *  - LF-298:    a funding-type change keeps documents the new type still needs.
 *  - LF-299:    submitted documentation is stale after 3 months.
 */
class DocsAvisosCountersSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->creditManager = User::factory()->create(['is_interno' => true]);
        $this->creditManager->assignRole('CreditManager');
    }

    private function makeProcess(string $financingType = 'Crédito Pessoal', bool $submitted = true): Proposal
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
            'business_sector_id'   => 2,
            'proposal_status_id'   => $status->id,
            'creator_id'           => $this->creditManager->id,
            'stage'                => 'Documentos em validação',
            'priority'             => 'media',
            'docs_request_token'   => 'tok' . uniqid(),
            'docs_request_sent_at' => now()->subDays(5),
            'docs_submitted_at'    => $submitted ? now()->subDays(4) : null,
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => $financingType,
            'requested_capital' => 100000,
        ]);

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'João Silva',
            'email'               => 'joao@teste.pt',
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();

        // Since LF-100147 rgpdFullyAccepted() counts TITULARES, not consent
        // rows: a consent without account_holder_id leaves the holder
        // "pending" and resendDocsForTypeChange bails before the relink.
        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email' => 'joao@teste.pt',
            'client_name'  => 'João Silva',
            'token'        => 'rgpd' . uniqid(),
            'sent_at'      => now()->subDays(6),
            'signed_at'    => now()->subDays(6),
        ])->save();

        return $proposal->fresh();
    }

    private function submitDoc(Proposal $proposal, string $title, string $status = 'pending'): Document
    {
        $proposal->loadProposalDetails();
        $holderId = $proposal->proposalDetails->accountHolders()->value('id');
        $req = FundingRequiredDocument::where('financing_type', $proposal->proposalDetails->financing_type)
            ->where('title', $title)->firstOrFail();

        return Document::create([
            'proposal_id'                  => $proposal->id,
            'account_holder_id'            => $holderId,
            'funding_required_document_id' => $req->id,
            'name'                         => 'ficheiro.pdf',
            'path'                         => 'documents/ficheiro.pdf',
            'submitted_at'                 => now(),
            'review_status'                => $status,
            'reviewed_at'                  => $status === 'approved' ? now() : null,
        ]);
    }

    // -- LF-205 -------------------------------------------------------------

    public function test_personal_credit_required_documents_match_margaridas_list(): void
    {
        $titles = FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->orderBy('order')->pluck('title')->all();

        $this->assertSame([
            'Cartão de Cidadão',
            'Declaração de IRS + Nota de Liquidação',
            'Mapa de Responsabilidades do Banco de Portugal',
            'Recibos de vencimento',
            'Declaração de efetividade',
            'Extratos bancários',
        ], $titles);

        // The 3-month window is stated in the subtitle for both périodic docs.
        $recibos = FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->where('title', 'Recibos de vencimento')->first();
        $extratos = FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->where('title', 'Extratos bancários')->first();
        $this->assertStringContainsString('3 meses', $recibos->subtitle);
        $this->assertStringContainsString('3 meses', $extratos->subtitle);
    }

    // -- LF-100102 ----------------------------------------------------------

    public function test_validation_summary_exposes_the_pending_count(): void
    {
        $proposal = $this->makeProcess();
        $this->submitDoc($proposal, 'Recibos de vencimento', 'pending');
        $this->submitDoc($proposal, 'Extratos bancários', 'approved');

        $summary = $proposal->fresh()->fundingValidationSummary();

        $this->assertSame(2, $summary['total']);
        $this->assertSame(1, $summary['pending']);   // the copy in the box reads this
        $this->assertSame(1, $summary['approved']);
    }

    // -- LF-100101 ----------------------------------------------------------

    public function test_deleting_a_validated_document_notifies_the_client(): void
    {
        Notification::fake();

        $proposal = $this->makeProcess();
        $doc = $this->submitDoc($proposal, 'Recibos de vencimento', 'approved');

        $this->actingAs($this->creditManager)
            ->delete(route('process.delete-document', ['documentId' => $doc->id]))
            ->assertOk();

        $this->assertDatabaseMissing('documents', ['id' => $doc->id]);
        Notification::assertSentOnDemand(
            FundingDocumentRemovedClientNotification::class,
            function ($notification, $channels, $notifiable) {
                // Validation 11/09 F4: the client's page has already been submitted
                // in this scenario, so its button reads «Submeter novos documentos».
                $html = (string) $notification->toMail($notifiable)->render();
                return in_array('joao@teste.pt', (array) ($notifiable->routes['mail'] ?? []), true)
                    && str_contains($html, 'Submeter novos documentos');
            }
        );
    }

    public function test_deleting_a_non_validated_document_does_not_notify(): void
    {
        Notification::fake();

        $proposal = $this->makeProcess();
        $doc = $this->submitDoc($proposal, 'Recibos de vencimento', 'pending');

        $this->actingAs($this->creditManager)
            ->delete(route('process.delete-document', ['documentId' => $doc->id]))
            ->assertOk();

        Notification::assertNothingSent();
    }

    public function test_removal_notification_is_gated_by_the_email_setting(): void
    {
        Notification::fake();

        // Admin turned the notification type off in Definições › Emails.
        $type = EmailNotificationType::where('key', 'funding_document_removed_client')->first();
        $type->setting->update(['is_enabled' => false]);

        $proposal = $this->makeProcess();
        $doc = $this->submitDoc($proposal, 'Recibos de vencimento', 'approved');

        $this->actingAs($this->creditManager)
            ->delete(route('process.delete-document', ['documentId' => $doc->id]))
            ->assertOk();

        // Deletion still happens; the client email does not.
        $this->assertDatabaseMissing('documents', ['id' => $doc->id]);
        Notification::assertNothingSent();
    }

    // -- LF-298 -------------------------------------------------------------

    public function test_type_change_keeps_documents_the_new_type_still_requires(): void
    {
        // Start on "Financiamento a 100%": the base 6 plus AT/SS certidões.
        $proposal = $this->makeProcess('Financiamento a 100%');
        $shared = $this->submitDoc($proposal, 'Extratos bancários', 'approved');   // in both types
        $exclusive = $this->submitDoc($proposal, 'Certidão de Domicílio Fiscal – AT', 'approved'); // 100%-only

        // Staff changed the saved type to "Crédito Pessoal" and confirmed the resend.
        $proposal->proposalDetails->update(['financing_type' => 'Crédito Pessoal']);

        $this->actingAs($this->creditManager)
            ->post(route('process.docs-request.resend-type-change', ['proposalId' => $proposal->id]), [
                'old_financing_type' => 'Financiamento a 100%',
            ]);

        // Shared document survives, re-linked to the Crédito Pessoal slot.
        $newSlotId = FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->where('title', 'Extratos bancários')->value('id');
        $this->assertDatabaseHas('documents', [
            'id'                           => $shared->id,
            'funding_required_document_id' => $newSlotId,
        ]);

        // Document exclusive to the old type is discarded.
        $this->assertDatabaseMissing('documents', ['id' => $exclusive->id]);
    }

    // Validation 11/09 F1: «Crédito ao Consumo» has no list of its own and is
    // served the «Crédito Pessoal» list everywhere else — a change to it must keep
    // the documents that list still asks for, not delete every one of them.
    public function test_type_change_to_a_type_without_its_own_list_keeps_the_fallback_documents(): void
    {
        $this->assertSame(0, FundingRequiredDocument::where('financing_type', 'Crédito ao Consumo')->count());

        $proposal = $this->makeProcess('Transferência');
        $recibos = $this->submitDoc($proposal, 'Recibos de vencimento', 'approved');
        $escritura = $this->submitDoc($proposal, 'Escritura do imóvel', 'pending'); // Transferência-only

        $proposal->proposalDetails->update(['financing_type' => 'Crédito ao Consumo']);

        $this->actingAs($this->creditManager)
            ->post(route('process.docs-request.resend-type-change', ['proposalId' => $proposal->id]), [
                'old_financing_type' => 'Transferência',
            ]);

        $fallbackSlotId = FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->where('title', 'Recibos de vencimento')->value('id');
        $this->assertDatabaseHas('documents', [
            'id'                           => $recibos->id,
            'funding_required_document_id' => $fallbackSlotId,
        ]);
        $this->assertDatabaseMissing('documents', ['id' => $escritura->id]);
    }

    // Review MED-1: a closed process must NOT email the client to reenviar.
    public function test_deleting_a_validated_doc_on_a_cancelled_process_does_not_notify(): void
    {
        Notification::fake();

        $proposal = $this->makeProcess();
        $doc = $this->submitDoc($proposal, 'Recibos de vencimento', 'approved');
        $proposal->update(['stage' => 'Cancelado']);

        $this->actingAs($this->creditManager)
            ->delete(route('process.delete-document', ['documentId' => $doc->id]))
            ->assertOk();

        $this->assertDatabaseMissing('documents', ['id' => $doc->id]);
        Notification::assertNothingSent();
    }

    // Recon 10/09 HIGH-1: com a documentação já APROVADA a página pública recusa
    // reenvios, por isso o email «Reenviar documento» não pode sair.
    public function test_deleting_a_validated_doc_after_approval_does_not_notify(): void
    {
        Notification::fake();

        $proposal = $this->makeProcess();
        $doc = $this->submitDoc($proposal, 'Recibos de vencimento', 'approved');
        $proposal->update(['docs_approved_at' => now()->subDay(), 'stage' => 'Documentos Aprovados']);

        $this->actingAs($this->creditManager)
            ->delete(route('process.delete-document', ['documentId' => $doc->id]))
            ->assertOk();

        // A eliminação acontece na mesma; o email não.
        $this->assertDatabaseMissing('documents', ['id' => $doc->id]);
        Notification::assertNothingSent();
    }

    // ... e ANTES da aprovação (submetida, por validar) o aviso continua a sair.
    public function test_deleting_a_validated_doc_before_approval_still_notifies(): void
    {
        Notification::fake();

        $proposal = $this->makeProcess();
        $this->assertNull($proposal->docs_approved_at);
        $doc = $this->submitDoc($proposal, 'Recibos de vencimento', 'approved');

        $this->actingAs($this->creditManager)
            ->delete(route('process.delete-document', ['documentId' => $doc->id]))
            ->assertOk();

        Notification::assertSentOnDemand(FundingDocumentRemovedClientNotification::class);
    }

    // Review MED-3: with two titulares the removal notice must name the holder.
    public function test_removal_notice_names_the_holder_when_multi_holder(): void
    {
        Notification::fake();

        $proposal = $this->makeProcess();
        // Second holder — same category now exists twice.
        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $proposal->proposalDetails->id,
            'name'                => 'Maria Santos',
            'email'               => 'maria@teste.pt',
            'phone_number'        => '912345679',
            'first_holder'        => false,
        ])->save();

        $secondHolderId = $proposal->proposalDetails->accountHolders()
            ->where('first_holder', false)->value('id');
        $req = FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->where('title', 'Recibos de vencimento')->firstOrFail();
        $doc = Document::create([
            'proposal_id'                  => $proposal->id,
            'account_holder_id'            => $secondHolderId,
            'funding_required_document_id' => $req->id,
            'name'                         => 'ficheiro.pdf',
            'path'                         => 'documents/ficheiro.pdf',
            'submitted_at'                 => now(),
            'review_status'                => 'approved',
            'reviewed_at'                  => now(),
        ]);

        $this->actingAs($this->creditManager)
            ->delete(route('process.delete-document', ['documentId' => $doc->id]))
            ->assertOk();

        Notification::assertSentOnDemand(
            FundingDocumentRemovedClientNotification::class,
            function ($notification, $channels, $notifiable) {
                $label = $notification->toArray($notifiable)['data']['document_label'] ?? '';
                return str_contains($label, 'Maria Santos') && str_contains($label, 'Recibos de vencimento');
            }
        );
    }

    // Validation 11/09 F5: like every other client email of a credit process
    // (LF-100134), the removal notice carries the assigned Gestora de Crédito's
    // contacts in its footer, not the company's generic ones.
    public function test_removal_notice_footer_shows_the_assigned_credit_manager_contacts(): void
    {
        Notification::fake();

        $this->creditManager->forceFill(['phone_number' => '919999888'])->save();
        $proposal = $this->makeProcess();
        $proposal->forceFill(['credit_manager_id' => $this->creditManager->id])->save();
        $doc = $this->submitDoc($proposal, 'Recibos de vencimento', 'approved');

        $this->actingAs($this->creditManager)
            ->delete(route('process.delete-document', ['documentId' => $doc->id]))
            ->assertOk();

        Notification::assertSentOnDemand(
            FundingDocumentRemovedClientNotification::class,
            function ($notification, $channels, $notifiable) {
                $html = (string) $notification->toMail($notifiable)->render();
                return str_contains($html, '919999888')
                    && !str_contains($html, (string) config('mail.footer_contacts.phone'));
            }
        );
    }

    // Review MED-4: relink must respect is_per_holder across types, or the
    // document silently drops out of the validation cycle.
    public function test_type_change_relink_nulls_holder_when_the_new_slot_is_shared(): void
    {
        // Custom types: "TipoPerHolder" has the doc per-holder; "TipoShared" has
        // the same title as a shared (not-per-holder) slot.
        FundingRequiredDocument::create([
            'financing_type' => 'TipoPerHolder', 'title' => 'Documento X',
            'order' => 1, 'subtitle' => '', 'is_required' => true, 'is_per_holder' => true,
        ]);
        $sharedRow = FundingRequiredDocument::create([
            'financing_type' => 'TipoShared', 'title' => 'Documento X',
            'order' => 1, 'subtitle' => '', 'is_required' => true, 'is_per_holder' => false,
        ]);

        $proposal = $this->makeProcess('TipoPerHolder');
        $holderId = $proposal->proposalDetails->accountHolders()->value('id');
        $perHolderRow = FundingRequiredDocument::where('financing_type', 'TipoPerHolder')
            ->where('title', 'Documento X')->value('id');
        $doc = Document::create([
            'proposal_id'                  => $proposal->id,
            'account_holder_id'            => $holderId,
            'funding_required_document_id' => $perHolderRow,
            'name'                         => 'x.pdf',
            'path'                         => 'documents/x.pdf',
            'submitted_at'                 => now(),
            'review_status'                => 'approved',
            'reviewed_at'                  => now(),
        ]);

        $proposal->proposalDetails->update(['financing_type' => 'TipoShared']);

        $this->actingAs($this->creditManager)
            ->post(route('process.docs-request.resend-type-change', ['proposalId' => $proposal->id]), [
                'old_financing_type' => 'TipoPerHolder',
            ]);

        // Re-linked to the shared slot AND account_holder_id nulled, so it renders
        // under the ":null" key the new type expects.
        $this->assertDatabaseHas('documents', [
            'id'                           => $doc->id,
            'funding_required_document_id' => $sharedRow->id,
            'account_holder_id'            => null,
        ]);
    }

    // Review HIGH-3: the "Documentos" library must not surface client/process
    // documents (which the flat search would then make findable by name).
    public function test_library_documents_query_excludes_client_documents(): void
    {
        $proposal = $this->makeProcess();
        $clientDoc = $this->submitDoc($proposal, 'Recibos de vencimento', 'approved');
        // A document attached to the process with NO slot and NO holder (the
        // "Outros documentos" / CC case): only the proposal_id filter catches it.
        $attachedDoc = Document::create([
            'proposal_id' => $proposal->id,
            'name' => 'Escritura.pdf', 'path' => 'documents/escritura.pdf',
        ]);
        $libraryDoc = Document::create([
            'name' => 'Manual.pdf', 'path' => 'documents/manual.pdf',
            'size' => 10, 'url' => 'x', 'is_public' => true, 'created_by' => $this->creditManager->id,
        ]);
        // Validation 11/09 F2: a recruitment candidate's Cartão de Cidadão photo
        // and a sensitive file (e.g. a salary receipt) were still name-searchable.
        $candidate = \App\Models\AcademyCandidate::create([
            'nome_completo'    => 'Bruno Candidato',
            'email'            => 'bruno.candidato@teste.pt',
            'contacto'         => '910000001',
            'cargo_pretendido' => 'Consultor',
            'status'           => 'registered',
        ]);
        $candidateDoc = Document::create([
            'candidate_id' => $candidate->id,
            'name' => 'BRUNO FRENTE.jpg', 'path' => 'academy/candidates/bruno-frente.jpg',
        ]);
        $sensitiveDoc = Document::create([
            'name' => 'Recibo Setembro.pdf', 'path' => 'salary/recibo.pdf',
            'is_sensitive' => true, 'encrypted' => true,
        ]);

        $method = new \ReflectionMethod(\App\Http\Controllers\DocumentsController::class, 'libraryDocumentsQuery');
        $method->setAccessible(true);
        $ids = $method->invoke(null, null)->pluck('id')->all();

        $this->assertContains($libraryDoc->id, $ids);
        $this->assertNotContains($clientDoc->id, $ids, 'Client document leaked into the library listing.');
        $this->assertNotContains($attachedDoc->id, $ids, 'Process-attached document leaked into the library listing.');
        $this->assertNotContains($candidateDoc->id, $ids, 'Candidate document leaked into the library listing.');
        $this->assertNotContains($sensitiveDoc->id, $ids, 'Sensitive document leaked into the library listing.');

        // E pelo ecrã, não só pelo método: a revisão do merge train (28/09)
        // viu que reverter o index() para Document::with(...) ficava verde.
        $ceo = User::factory()->create(['is_interno' => true]);
        $ceo->assignRole('CEO');
        $listed = collect(
            $this->actingAs($ceo)->get(route('documents'))->assertOk()->viewData('page')['props']['documents']
        )->pluck('id')->all();
        $this->assertContains($libraryDoc->id, $listed, 'âncora: o documento da biblioteca aparece');
        $this->assertNotContains($clientDoc->id, $listed);
        $this->assertNotContains($candidateDoc->id, $listed);
    }

    // -- LF-299 -------------------------------------------------------------

    public function test_submitted_documentation_is_stale_after_three_months(): void
    {
        $fresh = $this->makeProcess();
        $fresh->update(['docs_approved_at' => now()->subMonth()]);
        $this->assertFalse($fresh->fresh()->fundingDocsNeedRefresh());

        $stale = $this->makeProcess();
        $stale->update(['docs_approved_at' => now()->subMonths(4)]);
        $this->assertTrue($stale->fresh()->fundingDocsNeedRefresh());

        // A closed process is never "stale" — it is not waiting on the client.
        $closed = $this->makeProcess();
        $closed->update(['docs_approved_at' => now()->subMonths(4), 'stage' => 'Escriturado']);
        $this->assertFalse($closed->fresh()->fundingDocsNeedRefresh());
    }
}
