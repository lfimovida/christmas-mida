<?php

namespace Tests\Feature;

use App\Http\Controllers\CreditSimulatorController;
use App\Models\CreditSimulationLead;
use App\Models\MarketingConsent;
use App\Models\User;
use App\Notifications\MarketingConsentConfirmationNotification;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-264 (A4) — o consentimento de marketing dado no simulador vai para o
 * registo canónico `marketing_consents`, o mesmo que o fluxo de retirada de
 * consentimento (#209) consulta.
 *
 * ORDEM DE MERGE: cumprida. O #195 (que cria a tabela) entrou em `main` a
 * 01/09, e o #209 (que traz o modelo e os seus eventos de duplo opt-in) logo a
 * seguir. Esta classe deixou por isso de montar a tabela e o modelo à mão:
 * corre contra a migração e contra `App\Models\MarketingConsent` verdadeiros,
 * que é exatamente o teste de integração que a versão anterior anunciava para
 * quando os dois aterrassem.
 *
 * Antes desta mudança a classe largava `marketing_consents` no `tearDown` para
 * a tabela não sobreviver à classe. Isso era correto enquanto a tabela só
 * existia aqui; com a migração do #195 em `main` passou a apagar uma tabela de
 * que o resto da suite precisa, e derrubava seis testes de três classes que
 * nada têm que ver com o simulador (IdentityDocumentVisibilityTest,
 * DocsFlowPackageBTest, EmailSendResultTest).
 *
 * H-D — o que estes testes provam continua a ser o mesmo: a escrita passa pelo
 * MODELO e não pelo query builder. Com `DB::table()->insert()` os eventos do
 * #209 não disparavam e a linha nascia sem token de confirmação, sem token de
 * cancelamento de subscrição e com `confirmed_at` a NULL para sempre —
 * permanentemente inativa, exatamente o contrário do que o A4 quer.
 */
class CreditSimulatorMarketingConsentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        // Opção A (01/09) — o público sai desligado de origem; estes testes
        // exercem as rotas públicas, por isso liga-se o interruptor via a linha
        // de settings (dentro da transação do teste, logo revertida no fim).
        \App\Models\CreditSimulatorSetting::updateOrCreate(
            ['key' => 'simulador_publico_ativo'],
            ['value' => true]
        );

        // O evento `created` do modelo pede o email de confirmação através das
        // Definições de Email, e o tipo `marketing_consent_confirmation` vive no
        // seeder, não numa migração. Sem ele o envio não encontra definição
        // nenhuma e sai um aviso — que é ruído, não o defeito que estes testes
        // procuram.
        $this->seed(EmailNotificationTypesSeeder::class);

        // LF-1131 — publicStore() now also fires the `new_credit_simulation_lead`
        // notice, whose recipients are the CEO and CreditManager ROLES. Several
        // tests below assert the happy path emits neither warnings nor errors,
        // and without this fixture it emitted both:
        //
        //   - with the roles MISSING, the Spatie scope the service uses
        //     (`User::role([...])`) THROWS RoleDoesNotExist; the service
        //     swallows it and writes a Log::error;
        //   - with the roles present but NOBODY holding them, it writes
        //     "No recipients found" as a Log::warning.
        //
        // A real recipient, not just the role name, is what production actually
        // looks like — and it is the scenario these tests mean to describe: an
        // ordinary submission with nothing broken.
        //
        // The underlying fragility is the service's, not this test's: a public
        // submission should not log an error because a role was renamed. That
        // is [[LF-100169]] — the same trap CreditSimulationLeadController
        // documents in assignableUsers(), where it uses whereHas instead.
        foreach (['CEO', 'CreditManager'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        User::factory()->create()->assignRole('CEO');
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

    /**
     * LF-100171 — o fluxo público em dois passos: a simulação (só inputs, sem
     * lead) e o passo opcional de contacto, que é o que grava a lead. O payload
     * leva as duas metades; cada rota valida a sua e ignora a outra. Devolve a
     * resposta do passo de contacto, que é onde a lead (e o consentimento)
     * nascem.
     */
    private function submitPublic(array $payload)
    {
        $this->post(route('credit-simulator.public.store'), $payload);

        return $this->post(route('credit-simulator.public.contact'), $payload + ['request_call' => true]);
    }

    public function test_an_opt_in_is_written_to_the_canonical_register(): void
    {
        $this->mockInsurer();

        $this->submitPublic($this->payload([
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

        $this->submitPublic($this->payload([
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
        // LF-100171 — a caixa de marketing vive agora na página de RESULTADOS
        // (passo opcional de contacto), não no formulário da simulação.
        $this->mockInsurer();
        $this->post(route('credit-simulator.public.store'), $this->payload());

        $this->get(route('credit-simulator.public.results'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Public/SimularCreditoResultados')
                ->where('marketingConsentText', CreditSimulatorController::MARKETING_CONSENT_TEXT)
            );

        $this->submitPublic($this->payload(['marketing_consent' => true]));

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
            $this->submitPublic($this->payload([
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

        $this->submitPublic($this->payload(['marketing_consent' => true]));
        $this->submitPublic($this->payload(['marketing_consent' => false]));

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

        $this->submitPublic($this->payload(['marketing_consent' => true]));

        $row = DB::table('marketing_consents')->first();

        $this->assertNotNull($row->token, 'sem token de confirmação a pessoa nunca poderia confirmar');
        $this->assertNotNull($row->unsubscribe_token, 'sem token de cancelamento não há como responder a uma remoção');
        $this->assertSame(64, strlen($row->token));
        $this->assertNull($row->confirmed_at, 'o duplo opt-in confirma-se pelo email, não à nascença');

        $consent = MarketingConsent::firstOrFail();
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

        Notification::fake();
        Log::spy();

        $this->submitPublic($this->payload(['marketing_consent' => true]));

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

        Notification::fake();

        $this->submitPublic($this->payload(['marketing_consent' => true]));

        Notification::assertSentOnDemand(
            MarketingConsentConfirmationNotification::class,
            fn ($notification, $channels, $notifiable) => in_array(
                'maria@example.com',
                (array) ($notifiable->routes['mail'] ?? [])
            )
        );

        $this->assertNotNull(DB::table('marketing_consents')->value('confirmation_sent_at'));
    }

    /** Uma RECUSA não gera tokens nem email — é só lista de supressão. */
    public function test_a_decline_gets_no_tokens_and_no_email(): void
    {
        $this->mockInsurer();

        Notification::fake();

        $this->submitPublic($this->payload(['marketing_consent' => false]));

        $row = DB::table('marketing_consents')->first();

        $this->assertNull($row->token);
        $this->assertNull($row->unsubscribe_token);

        // O que este teste prova é que uma RECUSA não pede confirmação nenhuma.
        // `assertNothingSent()` dizia mais do que isso: desde a LF-1131 a mesma
        // submissão dispara também o aviso INTERNO de lead nova, que é outra
        // coisa e sai na mesma — a captura da lead não depende da resposta ao
        // marketing. Afirmar a ausência do email que interessa mantém o teste
        // honesto sem o pôr a guardar um comportamento que não é o dele.
        Notification::assertSentOnDemandTimes(MarketingConsentConfirmationNotification::class, 0);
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

        $this->submitPublic($this->payload(['marketing_consent' => true]));

        $this->assertSame('simulator', DB::table('marketing_consents')->value('source'));
        $this->assertSame(
            MarketingConsent::SOURCE_SIMULATOR,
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

        $this->submitPublic($this->payload(['marketing_consent' => true]));

        $stored = DB::table('marketing_consents')->value('consent_text');

        $this->assertSame(CreditSimulatorController::MARKETING_CONSENT_TEXT, $stored);
        $this->assertNotSame(MarketingConsent::CONSENT_TEXT, $stored);
    }

    /**
     * A dedupe do M-7 protegia o lead e deixava o registo de consentimentos de
     * fora: três submissões iguais davam UM lead e TRÊS linhas aqui, todas a
     * dizer o mesmo, todas a aparecer no ecrã de Consentimentos de Marketing.
     */
    public function test_repeat_submissions_do_not_duplicate_the_consent_row(): void
    {
        $this->mockInsurer();
        Notification::fake();

        for ($i = 0; $i < 3; $i++) {
            $this->submitPublic($this->payload(['marketing_consent' => true]));
        }

        $this->assertSame(1, CreditSimulationLead::count(), 'a dedupe do lead não pode ter mudado');
        $this->assertSame(1, MarketingConsent::count(), 'a mesma resposta não é um novo consentimento');
    }

    /**
     * Mas uma resposta DIFERENTE é um novo ato, e leva linha nova de propósito:
     * só a criação dispara o `creating` do #209, e sem ela um opt-in ficava sem
     * token de confirmação — inconfirmável, que é exatamente o que o A4 evita.
     */
    public function test_changing_the_answer_writes_a_new_row_so_the_tokens_are_minted(): void
    {
        $this->mockInsurer();
        Notification::fake();

        $this->submitPublic($this->payload(['marketing_consent' => false]));
        $this->submitPublic($this->payload(['marketing_consent' => true]));

        $this->assertSame(1, CreditSimulationLead::count());
        $this->assertSame(2, MarketingConsent::count());

        $latest = MarketingConsent::latest('id')->firstOrFail();
        $this->assertTrue((bool) $latest->consented);
        $this->assertNotNull($latest->token, 'o opt-in tem de nascer confirmável');
        $this->assertNotNull($latest->unsubscribe_token);
    }
}
