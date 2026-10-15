<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1495 — the funding proposal review sent each identity document with only
 * id, name, size and cc_side. CCDocumentDisplay reads identity_document_type
 * and document_side to lay the section out, so a stored passport arrived as a
 * Cartão de Cidadão: «Cartão de Cidadão - Documento Sensível», front and back
 * «Não carregado», and the passport parked in an extra box. The insurance
 * review already sends these fields; the funding one now matches it.
 */
class FundingReviewIdentityDocumentTypeTest extends TestCase
{
    use RefreshDatabase;

    private function fundingProposalWithHolder(): array
    {
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);

        $status = new ProposalStatus();
        $status->forceFill([
            'slug'               => 'funding-pending-validation',
            'name'               => 'Pendente de Validação',
            'business_sector_id' => 2,
        ])->save();

        $proposal = new Proposal();
        $proposal->forceFill([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => User::factory()->create()->id,
            'number'             => 'LF-1495-' . uniqid(),
        ])->save();

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Nova Aquisição',
            'requested_capital' => 150000,
        ]);

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Titular Passaporte',
            'email'               => 'titular@teste.pt',
            'phone_number'        => '910000001',
            'first_holder'        => true,
        ])->save();

        return [$proposal->fresh(), $holder->fresh()];
    }

    private function identityDocument(Proposal $proposal, AccountHolder $holder, array $attributes): Document
    {
        return Document::create(array_merge([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'document_type'     => 'cc',
            'is_sensitive'      => true,
            'name'              => 'documento.pdf',
            'size'              => 1024,
            'path'              => 'proposals/' . $proposal->id . '/doc.pdf',
        ], $attributes));
    }

    private function reviewAsCreditManager(Proposal $proposal)
    {
        Role::findOrCreate('CreditManager', 'web');
        $user = User::factory()->create();
        $user->assignRole('CreditManager');

        return $this->actingAs($user)->get(route('proposal.review-funding-specific', ['id' => $proposal->id]));
    }

    public function test_a_stored_passport_reaches_the_review_as_a_single_passport_document(): void
    {
        [$proposal, $holder] = $this->fundingProposalWithHolder();
        $passport = $this->identityDocument($proposal, $holder, [
            'name'                   => 'PASSAPORTE.pdf',
            'identity_document_type' => 'passport',
            'document_side'          => 'single',
        ]);

        $this->reviewAsCreditManager($proposal)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Proposal/ReviewFundingProposal')
                ->where('ccDocuments.0.documents.0.id', $passport->id)
                ->where('ccDocuments.0.documents.0.identity_document_type', 'passport')
                ->where('ccDocuments.0.documents.0.document_side', 'single')
                ->where('ccDocuments.0.documents.0.view_url', route('documents.cc.view', $passport->id))
                ->where('ccDocuments.0.documents.0.download_url', route('documents.cc.download', $passport->id))
            );
    }

    // Deleting the last identity document used to drop the holder from
    // ccDocuments: the section vanished and nothing could be uploaded again.
    public function test_a_holder_without_documents_stays_in_the_review_with_the_type_chosen_for_them(): void
    {
        [$proposal, $holder] = $this->fundingProposalWithHolder();
        $holder->forceFill(['identity_document_type' => 'passport'])->save();

        $this->reviewAsCreditManager($proposal)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('ccDocuments', 1)
                ->where('ccDocuments.0.titular_id', $holder->id)
                ->where('ccDocuments.0.titular_type', 'account_holder')
                ->where('ccDocuments.0.identity_document_type', 'passport')
                ->has('ccDocuments.0.documents', 0)
            );
    }

    public function test_a_legacy_cartao_de_cidadao_keeps_its_sides(): void
    {
        [$proposal, $holder] = $this->fundingProposalWithHolder();
        // Written before identity_document_type / document_side existed.
        $this->identityDocument($proposal, $holder, ['name' => 'frente.pdf', 'cc_side' => 'front']);
        $this->identityDocument($proposal, $holder, ['name' => 'verso.pdf', 'cc_side' => 'back']);

        $this->reviewAsCreditManager($proposal)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('ccDocuments.0.documents.0.identity_document_type', 'cc')
                ->where('ccDocuments.0.documents.0.document_side', 'front')
                ->where('ccDocuments.0.documents.1.identity_document_type', 'cc')
                ->where('ccDocuments.0.documents.1.document_side', 'back')
            );
    }
}
