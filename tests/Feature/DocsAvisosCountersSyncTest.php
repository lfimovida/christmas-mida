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

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'João Silva',
            'email'               => 'joao@teste.pt',
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();

        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'  => $proposal->id,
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
                return in_array('joao@teste.pt', (array) ($notifiable->routes['mail'] ?? []), true);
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

    // -- LF-299 -------------------------------------------------------------

    public function test_submitted_documentation_is_stale_after_three_months(): void
    {
        $fresh = $this->makeProcess();
        $fresh->update(['docs_approved_at' => now()->subMonth()]);
        $this->assertFalse($fresh->fresh()->fundingDocsNeedRefresh());

        $stale = $this->makeProcess();
        $stale->update(['docs_approved_at' => now()->subMonths(4)]);
        $this->assertTrue($stale->fresh()->fundingDocsNeedRefresh());
    }
}
