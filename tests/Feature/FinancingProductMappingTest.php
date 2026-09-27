<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Support\BankEligibility;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-1142 — o mapeamento dos dois produtos, nos dois sentidos.
 *
 * O #209 pôs no site «Crédito ao Consumo (Novo Banco)» e deu-lhe um conjunto
 * próprio de documentos; o André corrigiu a 03/09/2026: o produto do Novo Banco
 * é o **Crédito Pessoal** e o **Crédito ao Consumo** é o produto **empresarial**.
 *
 * Este teste é a rede que impede a troca de voltar. Falha nos dois sentidos com
 * o mapeamento do #209: o antigo restringia o Crédito ao Consumo (aqui tem de
 * chegar a todos os bancos) e dava-lhe os 6 documentos (aqui tem de cair no
 * fallback).
 */
class FinancingProductMappingTest extends TestCase
{
    use RefreshDatabase;

    // ---- produto → restrição de banco ----

    public function test_personal_credit_is_the_novo_banco_product(): void
    {
        $this->assertSame('Novo Banco', BankEligibility::exclusiveBankFor('Crédito Pessoal'));

        $this->assertTrue(BankEligibility::allows('Crédito Pessoal', 'NOVOBANCO'));

        foreach (['CGD', 'BPI', 'Santander Totta', 'UCI', 'Crédito Agrícola', 'Bankinter'] as $bank) {
            $this->assertFalse(
                BankEligibility::allows('Crédito Pessoal', $bank),
                "O Crédito Pessoal não pode chegar ao {$bank}."
            );
        }
    }

    public function test_consumer_credit_is_the_business_product_and_has_no_exclusive_bank(): void
    {
        $this->assertNull(BankEligibility::exclusiveBankFor('Crédito ao Consumo'));

        foreach (['CGD', 'BPI', 'Santander Totta', 'NOVOBANCO'] as $bank) {
            $this->assertTrue(
                BankEligibility::allows('Crédito ao Consumo', $bank),
                "O Crédito ao Consumo (empresarial) tem de poder chegar ao {$bank}."
            );
        }
    }

    // ---- produto → conjunto de documentos ----

    public function test_the_six_document_set_belongs_to_the_novo_banco_product(): void
    {
        // As linhas por tipo vivem no seeder (nenhuma migração as cria); é ele
        // que decide qual produto tem conjunto próprio.
        $this->seed(FundingRequiredDocumentsSeeder::class);

        $docs = FundingRequiredDocument::forType('Crédito Pessoal')->get();

        $this->assertCount(6, $docs, 'O produto do Novo Banco tem o conjunto próprio de 6 documentos.');
        $this->assertTrue($docs->contains('title', 'Cartão de Cidadão'));
        $this->assertTrue($docs->contains('title', 'Mapa de Responsabilidades do Banco de Portugal'));

        // E o produto empresarial NÃO tem conjunto próprio — cai no fallback
        // genérico, com um TODO para a L&F definir a sua lista.
        $this->assertCount(0, FundingRequiredDocument::forType('Crédito ao Consumo')->get());
    }

    // ---- a migração de dados ----

    /**
     * Os processos criados sob o rótulo trocado passam a «Crédito Pessoal» sem
     * perder um único documento submetido: o ponteiro do documento segue para a
     * linha equivalente (mesmo título) do produto certo.
     */
    public function test_the_migration_corrects_old_processes_without_touching_their_documents(): void
    {
        $this->seed(FundingRequiredDocumentsSeeder::class);

        // Repõe o estado que o #209 deixava em base de dados: um processo do
        // tipo antigo, com uma linha de documento requerido própria (a que a
        // migração 2026_08_23_100100 criou) e um documento já submetido a
        // apontar-lhe.
        $oldRequired = FundingRequiredDocument::create([
            'financing_type' => 'Crédito ao Consumo',
            'title'          => 'Cartão de Cidadão',
            'subtitle'       => 'Atualizado e legível.',
            'order'          => 1,
            'is_required'    => true,
            'is_per_holder'  => true,
        ]);

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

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
            'creator_id'         => User::factory()->create()->id,
            'stage'              => 'Em Análise',
            'priority'           => 'media',
        ]);

        FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'requested_capital' => 12000,
            'financing_type'    => 'Crédito ao Consumo',
        ]);

        $document = Document::create([
            'proposal_id'                  => $proposal->id,
            'name'                         => 'cc-cliente.pdf',
            'path'                         => 'documents/cc-cliente.pdf',
            'url'                          => 'documents/cc-cliente.pdf',
            'size'                         => 1024,
            'funding_required_document_id' => $oldRequired->id,
            'submitted_at'                 => now(),
        ]);

        $this->runSwapMigration();

        // O tipo do processo está corrigido…
        $this->assertSame(
            'Crédito Pessoal',
            $proposal->fresh()->proposalDetails->financing_type
        );

        // …o documento continua lá, com o mesmo ficheiro e a mesma submissão…
        $document->refresh();
        $this->assertSame('documents/cc-cliente.pdf', $document->path);
        $this->assertSame(1024, (int) $document->size);
        $this->assertNotNull($document->submitted_at);

        // …e passou a apontar à linha equivalente do produto certo.
        $newRequired = FundingRequiredDocument::find($document->funding_required_document_id);
        $this->assertSame('Crédito Pessoal', $newRequired->financing_type);
        $this->assertSame('Cartão de Cidadão', $newRequired->title);

        // A linha do tipo antigo, já sem quem a referencie, desapareceu.
        $this->assertNull(FundingRequiredDocument::find($oldRequired->id));

        // Correr outra vez não muda mais nada (idempotente).
        $this->runSwapMigration();

        $this->assertSame($newRequired->id, $document->fresh()->funding_required_document_id);
        $this->assertSame(0, FundingProposal::where('financing_type', 'Crédito ao Consumo')->count());
    }

    private function runSwapMigration(): void
    {
        $migration = require database_path('migrations/2026_09_03_150000_swap_credito_pessoal_and_credito_ao_consumo.php');
        $migration->up();
    }
}
