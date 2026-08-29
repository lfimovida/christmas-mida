<?php

namespace Tests\Feature;

use App\Http\Controllers\CreditSimulatorController;
use App\Models\CreditSimulationLead;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * LF-264 (A4) — o consentimento de marketing dado no simulador vai para o
 * registo canónico `marketing_consents`, o mesmo que o fluxo de retirada de
 * consentimento (#209) consulta.
 *
 * ORDEM DE MERGE: #195 (que cria a tabela) antes de #240.
 *
 * Esta classe cobre o estado "tabela presente". O estado "tabela ausente" —
 * que é o que se vê se a ordem falhar — está em CreditSimulatorTest, onde a
 * tabela naturalmente não existe.
 *
 * A tabela é criada aqui em vez de vir de uma migração porque a migração
 * pertence ao #195; as colunas espelham
 * database/migrations/2026_08_23_090000_create_marketing_consents_table.php
 * desse ramo.
 */
class CreditSimulatorMarketingConsentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        // Ordem deliberada. Em MySQL/MariaDB o DDL faz COMMIT implícito, o que
        // fecha a transação que o RefreshDatabase acabou de abrir — e o Laravel,
        // ao dar por ela no fim do teste, marca a base como "por migrar" e
        // corre um `migrate:fresh` completo antes do teste seguinte (ver
        // RefreshDatabase::beginDatabaseTransaction). Fazendo o DDL AQUI, antes
        // de existir qualquer dado, e reabrindo a transação a seguir, o teste
        // continua a ser revertido normalmente e a suite não paga migrações
        // extra.
        Schema::dropIfExists('marketing_consents');
        $this->createRegisterTable();
        $this->restoreTestTransaction();
    }

    protected function tearDown(): void
    {
        // Pela mesma razão, ao contrário: primeiro revertemos os dados do
        // teste, só depois largamos a tabela (senão o COMMIT implícito do DROP
        // fixava-os), e reabrimos uma transação vazia para o RefreshDatabase
        // encontrar o que espera. A tabela não pode sobreviver à classe: os
        // testes do caminho "sem registo" contam com a ausência dela.
        $pdo = DB::getPdo();
        if ($pdo && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Schema::dropIfExists('marketing_consents');
        $this->restoreTestTransaction();

        parent::tearDown();
    }

    private function restoreTestTransaction(): void
    {
        $pdo = DB::getPdo();
        if (! $pdo->inTransaction()) {
            // PDO diretamente (e não DB::beginTransaction()) porque o contador
            // de transações do Laravel continua a marcar 1: um beginTransaction
            // do Laravel criaria um SAVEPOINT em vez de uma transação real, e o
            // rollback do RefreshDatabase não teria nada para reverter.
            $pdo->beginTransaction();
        }
    }

    private function createRegisterTable(): void
    {
        Schema::create('marketing_consents', function ($table) {
            $table->id();
            $table->string('email')->index();
            $table->string('name')->nullable();
            $table->string('source', 50)->index();
            $table->boolean('consented')->default(false);
            $table->timestamp('consented_at')->nullable();
            $table->text('consent_text');
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->nullableMorphs('consentable');
            $table->timestamps();
        });
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'client_name' => 'Maria Exemplo',
            'client_email' => 'Maria@Example.com',
            'client_phone' => '912345678',
            'data_consent' => true,
            'privacy_consent' => true,
            'marketing_consent' => false,
            'loan_amount' => 180000,
            'acquisition_value' => 200000,
            'term_years' => 30,
            'birth_date_1' => '1990-05-10',
            'birth_date_2' => null,
        ], $overrides);
    }

    private function mockInsurer(): void
    {
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) {
            $mock->shouldReceive('quoteMonthly')
                ->andReturn(['monthly' => 23.45, 'annual' => 281.40, 'raw' => []]);
        });
    }

    public function test_an_opt_in_is_written_to_the_canonical_register(): void
    {
        $this->mockInsurer();

        $this->post(route('credit-simulator.public.store'), $this->payload([
            'marketing_consent' => true,
        ]))->assertRedirect(route('credit-simulator.public.results'));

        $lead = CreditSimulationLead::firstOrFail();
        $row = DB::table('marketing_consents')->first();

        $this->assertNotNull($row, 'o consentimento não chegou ao registo canónico');
        $this->assertSame('maria@example.com', $row->email);
        $this->assertSame('Maria Exemplo', $row->name);
        $this->assertSame(CreditSimulatorController::MARKETING_CONSENT_SOURCE, $row->source);
        $this->assertSame(1, (int) $row->consented);
        $this->assertNotNull($row->consented_at);
        // A prova: a redação GRAVADA é a redação MOSTRADA.
        $this->assertSame(CreditSimulatorController::MARKETING_CONSENT_TEXT, $row->consent_text);
        $this->assertNotNull($row->ip_address);
        $this->assertSame(CreditSimulationLead::class, $row->consentable_type);
        $this->assertSame($lead->id, (int) $row->consentable_id);
    }

    public function test_a_decline_is_recorded_too_so_it_works_as_a_suppression_list(): void
    {
        $this->mockInsurer();

        $this->post(route('credit-simulator.public.store'), $this->payload([
            'marketing_consent' => false,
        ]))->assertRedirect(route('credit-simulator.public.results'));

        $row = DB::table('marketing_consents')->first();

        $this->assertNotNull($row, 'as recusas também têm de ficar registadas');
        $this->assertSame(0, (int) $row->consented);
        $this->assertNull($row->consented_at);
        $this->assertSame(CreditSimulatorController::MARKETING_CONSENT_TEXT, $row->consent_text);
    }

    public function test_the_stored_wording_is_the_one_the_page_renders(): void
    {
        $this->get(route('credit-simulator.public'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Public/SimularCredito')
                ->where('marketingConsentText', CreditSimulatorController::MARKETING_CONSENT_TEXT)
            );

        $this->mockInsurer();
        $this->post(route('credit-simulator.public.store'), $this->payload(['marketing_consent' => true]));

        $this->assertSame(
            CreditSimulatorController::MARKETING_CONSENT_TEXT,
            DB::table('marketing_consents')->value('consent_text')
        );
    }
}
