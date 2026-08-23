<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Package FF — LF-267: consumer credit (Novo Banco) is offered on the public
 * financing form. Proves the new financing type passes validation where an
 * unknown one does not, and that the page markup surfaces the Novo Banco option.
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
        // (The full store flow needs seeded proposal statuses; here we only assert
        // the new enum value clears validation — LF-267's actual change.)
        $this->post(route('financiamento.store'), [
            'requested_capital' => 10000,
            'financing_type' => 'Crédito ao Consumo',
            'client_name' => 'Ana',
            'client_email' => 'ana@example.com',
            'client_phone' => '910000000',
        ])->assertSessionDoesntHaveErrors('financing_type');
    }

    public function test_financiamento_page_offers_novo_banco_consumer_credit(): void
    {
        $jsx = file_get_contents(resource_path('js/Pages/Financiamento.jsx'));

        $this->assertStringContainsString('Crédito ao Consumo', $jsx);
        $this->assertStringContainsString('Novo Banco', $jsx);
    }
}
