<?php

namespace Tests\Feature;

use App\Models\FundingRequiredDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
