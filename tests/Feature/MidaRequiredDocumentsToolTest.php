<?php

namespace Tests\Feature;

use App\Models\FundingRequiredDocument;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use App\Support\FundingDocumentsMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-101033: list_required_documents answers «que documentos entrega o cliente?»
 * with the list the portal really asks for, by the same rule as the request
 * (FundingDocumentsMode). Before it Mida only described the flow (8/8 roles in
 * the 16/11 evaluation, question docs_credit).
 */
class MidaRequiredDocumentsToolTest extends TestCase
{
    use RefreshDatabase;

    private User $cm;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('CreditManager', 'web');
        $this->cm = User::factory()->create();
        $this->cm->assignRole('CreditManager');

        FundingRequiredDocument::query()->delete();
        $this->doc('Crédito Pessoal', 'Recibos de vencimento', 1);
        $this->doc('Crédito Pessoal', 'Extratos bancários', 2);
        $this->doc('Nova Aquisição', 'Declaração de IRS', 1);
        $this->doc('Nova Aquisição', 'Comprovativo de morada', 2, required: false);
        $this->doc('Financiamento a 100%', 'Certidão de Não Dívida', 1);
        FundingRequiredDocument::create([
            'financing_type' => FundingRequiredDocument::PROPERTY_LIST_TYPE,
            'kind' => FundingRequiredDocument::KIND_PROPERTY,
            'title' => 'Caderneta Predial', 'subtitle' => 'Portal das Finanças.',
            'is_per_holder' => false, 'is_required' => true, 'order' => 1,
        ]);
    }

    private function doc(string $type, string $title, int $order, bool $required = true): void
    {
        FundingRequiredDocument::create([
            'financing_type' => $type, 'title' => $title, 'subtitle' => 's',
            'is_per_holder' => true, 'is_required' => $required, 'order' => $order,
        ]);
    }

    private function run_(array $args): array
    {
        $result = app(MidaToolRegistry::class)->execute('list_required_documents', $args, $this->cm);

        return [$result['ok'], json_decode($result['content'], true)];
    }

    public function test_own_list_plus_the_separate_property_request(): void
    {
        [$ok, $data] = $this->run_(['financing_type' => 'Nova Aquisição']);

        $this->assertTrue($ok);
        $this->assertSame(['Declaração de IRS', 'Comprovativo de morada'], array_column($data['documents'], 'title'));
        // What the portal shows per document: per holder or once, mandatory or optional.
        $this->assertSame([true, true], array_column($data['documents'], 'per_holder'));
        $this->assertSame([true, false], array_column($data['documents'], 'required'));
        $this->assertSame(['Caderneta Predial'], array_column($data['property_documents'], 'title'));
        $this->assertSame([false], array_column($data['property_documents'], 'per_holder'));
        $this->assertStringContainsString('Não acrescente documentos', $data['note']);
    }

    public function test_fallback_type_gets_the_credito_pessoal_list_and_no_property_documents(): void
    {
        // «Crédito ao Consumo» defaults to the «Crédito Pessoal» list and has no property.
        [$ok, $data] = $this->run_(['financing_type' => 'Crédito ao Consumo']);

        $this->assertTrue($ok);
        $this->assertSame(['Recibos de vencimento', 'Extratos bancários'], array_column($data['documents'], 'title'));
        $this->assertStringContainsString('Crédito Pessoal', $data['source']);
        $this->assertArrayNotHasKey('property_documents', $data);
    }

    public function test_a_paused_type_says_nothing_is_requested(): void
    {
        FundingDocumentsMode::setMode('Financiamento a 100%', FundingDocumentsMode::PAUSED);

        [$ok, $data] = $this->run_(['financing_type' => 'Financiamento a 100%']);

        $this->assertTrue($ok);
        $this->assertSame([], $data['documents']);
        $this->assertStringContainsString('não é pedido nenhum documento', $data['source']);        // The property request is refused too while paused (PropertyDocumentRequestService::requestRefusal).
        $this->assertTrue(\App\Support\FinancingType::involvesProperty('Financiamento a 100%'));
        $this->assertArrayNotHasKey('property_documents', $data);
    }

    public function test_without_a_type_it_returns_the_types_to_ask_which(): void
    {
        [$ok, $data] = $this->run_([]);

        $this->assertTrue($ok);
        $this->assertContains('Nova Aquisição', array_column($data['financing_types'], 'financing_type'));
        $this->assertArrayNotHasKey('documents', $data);
    }

    public function test_an_unknown_type_is_refused(): void
    {
        [$ok] = $this->run_(['financing_type' => 'Hipoteca inventada']);

        $this->assertFalse($ok);
    }

    public function test_a_trainee_cannot_run_it(): void
    {
        Role::findOrCreate('Trainee', 'web');
        $trainee = User::factory()->create();
        $trainee->assignRole('Trainee');

        $result = app(MidaToolRegistry::class)->execute('list_required_documents', ['financing_type' => 'Nova Aquisição'], $trainee);

        $this->assertFalse($result['ok']);
    }
}
