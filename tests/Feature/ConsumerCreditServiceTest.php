<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Package FF — LF-267: consumer credit (Novo Banco) on the public financing form.
 * Proves the new financing type passes validation AND that it has its own
 * required-document set, so DocumentUploadController / FundingDocumentRequestService
 * don't silently fall back to the Crédito Pessoal list (the H5 finding).
 */
class ConsumerCreditServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_consumer_credit_is_an_accepted_financing_type(): void
    {
        // A bogus financing type must fail validation on that field.
        $this->post(route('financiamento.store'), [
            'requested_capital' => 10000,
            'financing_type' => 'Tipo Inexistente',
            'client_name' => 'Ana',
            'client_email' => 'ana@example.com',
            'client_phone' => '910000000',
        ])->assertSessionHasErrors('financing_type');

        // 'Crédito ao Consumo' must NOT be rejected as an invalid financing type.
        $this->post(route('financiamento.store'), [
            'requested_capital' => 10000,
            'financing_type' => 'Crédito ao Consumo',
            'client_name' => 'Ana',
            'client_email' => 'ana@example.com',
            'client_phone' => '910000000',
        ])->assertSessionDoesntHaveErrors('financing_type');
    }

    public function test_consumer_credit_has_its_own_required_document_set(): void
    {
        // The data migration wires the doc set, so migrate:fresh alone provides it.
        $docs = FundingRequiredDocument::forType('Crédito ao Consumo')->get();

        $this->assertNotEmpty(
            $docs,
            'Crédito ao Consumo must have its own doc set, not fall back to Crédito Pessoal'
        );

        // Assumed = base 6 (unsecured credit), pending L&F confirmation.
        $this->assertCount(6, $docs);
        $this->assertTrue($docs->contains('title', 'Cartão de Cidadão'));
        $this->assertTrue($docs->contains('title', 'Mapa de Responsabilidades do Banco de Portugal'));
    }

    /**
     * The public form can now create a proposal of this type, so the backoffice
     * has to be able to manage it. updateFundingDetails re-sends the STORED
     * type on every save of the funding-details card, and financing_type is
     * required — so a type missing from its Rule::in does not merely hide an
     * option, it makes the whole card (notes, values, everything) unsaveable
     * for these proposals, with the card silently staying in edit mode.
     */
    public function test_the_backoffice_can_save_a_consumer_credit_process(): void
    {
        foreach (['CreditManager', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug' => 'funding-pending-validation',
                'name' => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => $consultant->id,
            'stage' => 'Em Análise',
            'priority' => 'media',
        ]);

        $funding = FundingProposal::create([
            'proposal_id' => $proposal->id,
            'requested_capital' => 15000.00,
            'financing_type' => 'Crédito ao Consumo',
            'loan_capital' => 15000.00,
        ]);

        $creditManager = User::factory()->create();
        $creditManager->assignRole('CreditManager');

        // Exactly what the card posts: the stored type, unchanged, plus the
        // field the user actually edited.
        $this->actingAs($creditManager)->patch(
            route('process.update-funding-details', ['id' => $proposal->id]),
            [
                'financing_type' => 'Crédito ao Consumo',
                'notes' => 'Nota do gestor',
                'loan_capital' => 15000.00,
            ]
        )->assertSessionHasNoErrors();

        $funding->refresh();
        $this->assertSame('Crédito ao Consumo', $funding->financing_type);
        $this->assertSame('Nota do gestor', $funding->notes);
    }
}
