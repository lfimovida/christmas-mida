<?php

namespace Tests\Feature;

use App\Http\Controllers\CreditSimulatorController;
use App\Models\CreditSimulationLead;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\Fixtures\MarketingConsentDouble;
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
 * pertence ao #195; as colunas espelham a UNIÃO das duas migrações desses
 * ramos — 2026_08_23_090000_create_marketing_consents_table (#195) e
 * 2026_08_23_100000_add_double_optin_to_marketing_consents (#209) — que é a
 * forma que a tabela terá depois de os dois mergarem, pela ordem que os
 * próprios PRs fixam.
 *
 * H-D — e o MODELO é o do #209 (Tests\Fixtures\MarketingConsentDouble,
 * aliasado para App\Models\MarketingConsent enquanto o verdadeiro não
 * existir). É esse duplo que torna o defeito visível: escrevendo pelo query
 * builder, como se fazia, os eventos do #209 não disparavam e a linha nascia
 * sem token de confirmação, sem token de cancelamento de subscrição e com
 * `confirmed_at` a NULL para sempre — permanentemente inativa, exatamente o
 * contrário do que o A4 quer.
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

        // Quando o #195/#209 aterrarem, a classe verdadeira existe e é ELA que
        // corre — o alias é ignorado e estes testes passam a ser um teste de
        // integração real, sem uma linha de alteração.
        if (! class_exists(\App\Models\MarketingConsent::class)) {
            class_alias(MarketingConsentDouble::class, \App\Models\MarketingConsent::class);
        }

        MarketingConsentDouble::$confirmationsSent = [];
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
            // #209 — duplo opt-in.
            $table->string('token', 64)->nullable()->unique();
            $table->string('unsubscribe_token', 64)->nullable()->unique();
            $table->timestamp('confirmed_at')->nullable();
            $table->string('confirmed_ip', 45)->nullable();
            $table->string('confirmed_user_agent', 512)->nullable();
            $table->timestamp('confirmation_sent_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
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

    // =================================================== LF-1131 (transições)

    /**
     * O registo é de TRANSIÇÕES, não de submissões.
     *
     * Dentro da janela de dedupe é a mesma pessoa a corrigir a simulação (o
     * lead é reaproveitado). Se cada carregar no botão escrevesse uma linha,
     * cinco correções em meia hora davam 1 lead e 5 linhas idênticas — e quem
     * responde a um pedido de cancelamento tinha de as ler todas para
     * descobrir que dizem o mesmo.
     */
    public function test_resubmitting_within_the_dedupe_window_does_not_duplicate_the_consent_row(): void
    {
        $this->mockInsurer();

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('credit-simulator.public.store'), $this->payload([
                'marketing_consent' => true,
                // O que muda entre submissões é a simulação, não a pessoa.
                'term_years' => 25 + $i,
            ]))->assertRedirect(route('credit-simulator.public.results'));
        }

        $this->assertSame(1, CreditSimulationLead::count(), 'o dedupe do lead deixou de funcionar');
        $this->assertSame(1, DB::table('marketing_consents')->count());
    }

    /**
     * O contraponto: a RETIRADA dentro da mesma janela é um estado novo e tem
     * de ficar gravada — é ela que faz o registo valer como lista de
     * supressão. Uma dedupe que engolisse isto seria pior do que o ruído.
     */
    public function test_changing_the_consent_within_the_window_is_recorded_as_a_new_state(): void
    {
        $this->mockInsurer();

        $this->post(route('credit-simulator.public.store'), $this->payload(['marketing_consent' => true]));
        $this->post(route('credit-simulator.public.store'), $this->payload(['marketing_consent' => false]));

        $this->assertSame(1, CreditSimulationLead::count());

        $rows = DB::table('marketing_consents')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(1, (int) $rows[0]->consented);
        $this->assertSame(0, (int) $rows[1]->consented);
        $this->assertNull($rows[1]->consented_at);
    }

    // =========================================================== H-D

    /**
     * A prova do H-D: a linha sai com os DOIS tokens e à espera de
     * confirmação. Um `DB::table()->insert()` — o que existia aqui — não
     * dispara os eventos do modelo, e a linha nascia sem token nenhum e com
     * `confirmed_at` a NULL para sempre: permanentemente inativa e sem sequer
     * um token de cancelamento de subscrição para responder a um pedido de
     * remoção. O A4 queria o oposto.
     */
    public function test_an_opt_in_comes_out_with_tokens_and_pending_confirmation(): void
    {
        $this->mockInsurer();

        $this->post(route('credit-simulator.public.store'), $this->payload(['marketing_consent' => true]));

        $row = DB::table('marketing_consents')->first();

        $this->assertNotNull($row->token, 'sem token de confirmação a pessoa nunca poderia confirmar');
        $this->assertNotNull($row->unsubscribe_token, 'sem token de cancelamento não há como responder a uma remoção');
        $this->assertSame(64, strlen($row->token));
        $this->assertNull($row->confirmed_at, 'o duplo opt-in confirma-se pelo email, não à nascença');

        $consent = MarketingConsentDouble::firstOrFail();
        $this->assertTrue($consent->isPending());
        $this->assertFalse($consent->isActive());
    }

    /**
     * O caminho normal é o do MODELO, não o de recurso. Com a classe presente
     * não se toca no query builder — e portanto não sai o aviso que o caminho
     * de recurso emite (ver CreditSimulatorConsentFallbackTest). Isto é o que
     * separa as duas metades do H-D: a rede de segurança só se arma quando a
     * classe falta.
     */
    public function test_the_model_path_does_not_fall_back(): void
    {
        $this->mockInsurer();

        Log::spy();

        $this->post(route('credit-simulator.public.store'), $this->payload(['marketing_consent' => true]));

        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('error');

        // E os tokens vieram dos eventos do modelo, como sempre.
        $row = DB::table('marketing_consents')->first();
        $this->assertNotEmpty($row->token);
        $this->assertNotEmpty($row->unsubscribe_token);
    }

    /** E o email de confirmação chega mesmo a ser pedido (evento `created`). */
    public function test_an_opt_in_triggers_the_confirmation_email(): void
    {
        $this->mockInsurer();

        $this->post(route('credit-simulator.public.store'), $this->payload(['marketing_consent' => true]));

        $this->assertSame(1, MarketingConsentDouble::$confirmationsSent['maria@example.com'] ?? 0);
        $this->assertNotNull(DB::table('marketing_consents')->value('confirmation_sent_at'));
    }

    /** Uma RECUSA não gera tokens nem email — é só lista de supressão. */
    public function test_a_decline_gets_no_tokens_and_no_email(): void
    {
        $this->mockInsurer();

        $this->post(route('credit-simulator.public.store'), $this->payload(['marketing_consent' => false]));

        $row = DB::table('marketing_consents')->first();

        $this->assertNull($row->token);
        $this->assertNull($row->unsubscribe_token);
        $this->assertSame([], MarketingConsentDouble::$confirmationsSent);
    }

    /**
     * A `source` é a que o registo canónico conhece
     * (`MarketingConsent::SOURCE_SIMULATOR`). Escrevíamos 'credit_simulator',
     * que não é nenhum dos valores do #195 — as linhas do simulador ficavam
     * fora de todos os filtros por origem do backoffice de consentimentos.
     */
    public function test_the_source_matches_the_canonical_register(): void
    {
        $this->mockInsurer();

        $this->post(route('credit-simulator.public.store'), $this->payload(['marketing_consent' => true]));

        $this->assertSame('simulator', DB::table('marketing_consents')->value('source'));
        $this->assertSame(
            MarketingConsentDouble::SOURCE_SIMULATOR,
            DB::table('marketing_consents')->value('source')
        );
    }

    /**
     * E o que NÃO se perdeu ao passar do query builder para o modelo: a
     * redação gravada continua a ser a desta página, e não a redação genérica
     * que `MarketingConsent::record()` grava (é `record()` que não aceita a
     * redação como argumento — por isso instanciamos o modelo).
     */
    public function test_going_through_the_model_keeps_our_own_wording(): void
    {
        $this->mockInsurer();

        $this->post(route('credit-simulator.public.store'), $this->payload(['marketing_consent' => true]));

        $stored = DB::table('marketing_consents')->value('consent_text');

        $this->assertSame(CreditSimulatorController::MARKETING_CONSENT_TEXT, $stored);
        $this->assertNotSame(MarketingConsentDouble::CONSENT_TEXT, $stored);
    }
}
