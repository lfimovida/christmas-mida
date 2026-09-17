<?php

namespace Tests\Feature;

use App\Models\CreditSimulationLead;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * LF-264 (H-D, segunda metade) — a JANELA em que a tabela
 * `marketing_consents` existe e a classe `App\Models\MarketingConsent` não.
 *
 * É estreita e é real: a tabela chega numa migração (#195, e o #209 acrescenta
 * as colunas do duplo opt-in) e a classe chega no código (#209). Em produção as
 * migrações são aplicadas à mão, e o #209 está muito atrás do main enquanto o
 * #240 está a par dele — ou seja, a migração pode perfeitamente chegar a uma
 * máquina antes do modelo. Enquanto durar essa janela, o simulador grava a
 * linha pelo query builder, sem os eventos do #209.
 *
 * O que estes testes fixam é que essa linha nasce REPARÁVEL e não morta:
 * com os dois tokens que o `creating` do #209 lhe poria — portanto confirmável
 * e, o que pesa mais, cancelável — e com um aviso que diz o que fazer. Só o
 * email de confirmação se perde, e esse recupera-se com
 * `marketing:backfill-consent-tokens --send`.
 *
 * O caminho normal (classe presente, eventos a disparar) está em
 * CreditSimulatorMarketingConsentTest; o caminho "nem tabela há" está em
 * CreditSimulatorTest.
 *
 * ORDEM DOS FICHEIROS. `class_alias()` é irreversível dentro de um processo, e
 * CreditSimulatorMarketingConsentTest aliasa o duplo para
 * `App\Models\MarketingConsent`. Este ficheiro tem de correr ANTES dele — e por
 * isso chama-se assim ("Consent" < "Marketing" na ordem por que o PHPUnit
 * percorre o diretório). Se algum dia deixar de correr antes, os testes desta
 * classe não passam a mentir em silêncio: `requireModelAbsent()` distingue "a
 * classe verdadeira aterrou" (a janela fechou-se — salta) de "foi o alias de um
 * teste anterior" (falha, alto e bom som).
 */
class CreditSimulatorConsentFallbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        Schema::dropIfExists('marketing_consents');
        $this->restoreTestTransaction();
    }

    protected function tearDown(): void
    {
        // Primeiro reverter os dados do teste, só depois mexer no esquema: em
        // MySQL/MariaDB o DDL faz COMMIT implícito e um DROP antes do rollback
        // fixaria as linhas do teste.
        $pdo = DB::getPdo();
        if ($pdo && $pdo->inTransaction()) {
            $pdo->rollBack();
        }

        // E REPOR a tabela canónica. Esta classe monta versões próprias de
        // `marketing_consents` para encenar a janela "tabela sem modelo", mas
        // desde que o #195 aterrou em `main` a tabela vem da migração e o resto
        // da suite conta com ela: deixá-la largada apagava-a para todos os
        // testes que corressem a seguir no mesmo processo, e derrubava seis
        // testes de três classes alheias ao simulador (IdentityDocumentVisibility,
        // DocsFlowPackageB, EmailSendResult). Repõe-se pelas PRÓPRIAS migrações,
        // para não haver uma terceira cópia do esquema a divergir.
        $this->restoreCanonicalRegisterTable();
        $this->restoreTestTransaction();

        parent::tearDown();
    }

    /**
     * A tabela na forma que as migrações do #195 + #209 lhe dão — a mesma que o
     * RefreshDatabase deixaria se esta classe não lhe tivesse tocado.
     */
    private function restoreCanonicalRegisterTable(): void
    {
        Schema::dropIfExists('marketing_consents');

        foreach ([
            '2026_08_23_090000_create_marketing_consents_table.php',
            '2026_08_23_100000_add_double_optin_to_marketing_consents.php',
        ] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
    }

    private function restoreTestTransaction(): void
    {
        $pdo = DB::getPdo();
        if (! $pdo->inTransaction()) {
            $pdo->beginTransaction();
        }
    }

    /**
     * A janela só se pode encenar enquanto a classe não existir. Se existir,
     * distinguimos as duas razões possíveis — só uma delas é legítima.
     */
    private function requireModelAbsent(): void
    {
        if (! class_exists(\App\Models\MarketingConsent::class)) {
            return;
        }

        $resolved = (new \ReflectionClass(\App\Models\MarketingConsent::class))->getName();

        if ($resolved !== \App\Models\MarketingConsent::class) {
            $this->fail(
                'A classe App\Models\MarketingConsent está aliasada para '.$resolved.', o que só acontece se '
                .'CreditSimulatorMarketingConsentTest tiver corrido primeiro. Esta classe TEM de correr antes '
                .'dela (o class_alias não se desfaz dentro do mesmo processo) — ver o docblock desta classe.'
            );
        }

        $this->markTestSkipped(
            'O modelo verdadeiro (#209) já está publicado: a janela "tabela sem classe" deixou de existir '
            .'e o caminho de recurso é inalcançável.'
        );
    }

    /**
     * A tabela como o #195+#209 a deixam (`$withDoubleOptin = true`) ou como o
     * #195 sozinho a deixa (`false`) — sem as colunas do duplo opt-in, que só o
     * #209 acrescenta. É sempre a PRIMEIRA coisa do teste, antes de haver
     * dados, pela razão do tearDown.
     */
    private function registerTable(bool $withDoubleOptin = true): void
    {
        $pdo = DB::getPdo();
        if ($pdo && $pdo->inTransaction()) {
            $pdo->rollBack();
        }

        Schema::dropIfExists('marketing_consents');

        Schema::create('marketing_consents', function ($table) use ($withDoubleOptin) {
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

            if ($withDoubleOptin) {
                $table->string('token', 64)->nullable()->unique();
                $table->string('unsubscribe_token', 64)->nullable()->unique();
                $table->timestamp('confirmed_at')->nullable();
                $table->string('confirmed_ip', 45)->nullable();
                $table->string('confirmed_user_agent', 512)->nullable();
                $table->timestamp('confirmation_sent_at')->nullable();
                $table->timestamp('withdrawn_at')->nullable();
            }

            $table->timestamps();
        });

        $this->restoreTestTransaction();

        // Opção A (01/09) — o simulador público sai desligado de origem; estes
        // testes exercem as rotas públicas, por isso liga-se o interruptor via
        // a linha de settings. Tem de ser AQUI e não no setUp(): o rollback no
        // topo deste método reverteria uma escrita feita antes dele.
        \App\Models\CreditSimulatorSetting::updateOrCreate(
            ['key' => 'simulador_publico_ativo'],
            ['value' => true]
        );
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

    // ================================================== a janela perigosa

    /**
     * A PROVA. Tabela presente, classe ausente, submissão pública com opt-in:
     * a linha sai com os dois tokens, tal como sairia pelo modelo. Antes desta
     * correção saía sem nenhum — não confirmável, não cancelável, inerte para
     * sempre, com um `Log::info` como única pista.
     */
    public function test_the_fallback_mints_the_tokens_the_model_would_have(): void
    {
        $this->requireModelAbsent();
        $this->registerTable();
        $this->mockInsurer();

        $this->submitPublic($this->payload([
            'marketing_consent' => true,
        ]))->assertRedirect(route('credit-simulator.public.results'));

        $row = DB::table('marketing_consents')->first();

        $this->assertNotNull($row, 'a linha tem de ser gravada mesmo sem o modelo');
        $this->assertNotEmpty($row->token, 'sem token de confirmação a pessoa nunca poderia confirmar');
        $this->assertNotEmpty($row->unsubscribe_token, 'sem token de cancelamento não há resposta a um pedido de remoção');
        $this->assertSame(64, strlen($row->token), 'a forma do token tem de ser a do #209 (Str::random(64))');
        $this->assertSame(64, strlen($row->unsubscribe_token));
        $this->assertNotSame(
            $row->token,
            $row->unsubscribe_token,
            'os dois tokens são de propósito único: seguir o link de confirmação não pode gastar o de cancelamento'
        );
        $this->assertNull($row->confirmed_at, 'o duplo opt-in confirma-se pelo email, não à nascença');

        // E o resto do registo continua correto.
        $lead = CreditSimulationLead::firstOrFail();
        $this->assertSame('maria@example.com', $row->email);
        $this->assertSame('simulator', $row->source);
        $this->assertSame($lead->id, (int) $row->consentable_id);
    }

    /**
     * O aviso deixou de ser um `info` que ninguém procura: é `warning` e diz o
     * que está mal e o que fazer a seguir. Uma rede de segurança que ninguém
     * lê não é uma rede de segurança.
     */
    public function test_the_fallback_logs_an_actionable_warning(): void
    {
        $this->requireModelAbsent();
        $this->registerTable();
        $this->mockInsurer();

        Log::spy();

        $this->submitPublic($this->payload([
            'marketing_consent' => true,
        ]));

        Log::shouldHaveReceived('warning')
            ->withArgs(function ($message, $context = []) {
                return str_contains($message, 'App\Models\MarketingConsent')
                    && str_contains($message, 'marketing:backfill-consent-tokens')
                    && is_array($context)
                    && ($context['tokens_gerados'] ?? null) === ['token', 'unsubscribe_token'];
            })
            ->once();

        Log::shouldNotHaveReceived('error');
    }

    /**
     * Uma recusa continua sem tokens, como no `booted()` do #209: não há nada a
     * confirmar nem a cancelar, a linha vale como lista de supressão.
     */
    public function test_a_decline_gets_no_tokens_in_the_fallback_either(): void
    {
        $this->requireModelAbsent();
        $this->registerTable();
        $this->mockInsurer();

        $this->submitPublic($this->payload([
            'marketing_consent' => false,
        ]))->assertRedirect(route('credit-simulator.public.results'));

        $row = DB::table('marketing_consents')->first();

        $this->assertNotNull($row, 'as recusas também ficam registadas');
        $this->assertSame(0, (int) $row->consented);
        $this->assertNull($row->token);
        $this->assertNull($row->unsubscribe_token);
    }

    /**
     * A forma intermédia: o #195 sozinho cria a tabela SEM as colunas do duplo
     * opt-in. Aí não há tokens para gerar — mas a linha grava-se na mesma
     * (perder o consentimento seria pior) e o aviso nomeia o que falta, para o
     * comando de reparação a completar quando o #209 acrescentar as colunas.
     */
    public function test_the_fallback_still_records_when_the_double_optin_columns_are_missing(): void
    {
        $this->requireModelAbsent();
        $this->registerTable(withDoubleOptin: false);
        $this->mockInsurer();

        Log::spy();

        $this->submitPublic($this->payload([
            'marketing_consent' => true,
        ]))->assertRedirect(route('credit-simulator.public.results'));

        $this->assertSame(1, DB::table('marketing_consents')->count(), 'a linha não se perde por faltarem colunas');

        Log::shouldHaveReceived('warning')
            ->withArgs(function ($message, $context = []) {
                return ($context['tokens_gerados'] ?? null) === []
                    && ($context['colunas_em_falta'] ?? null) === ['token', 'unsubscribe_token'];
            })
            ->once();

        // E nada rebentou: sem exceção, não há `error`.
        Log::shouldNotHaveReceived('error');
    }

    // ============================== o comando de reparação (independente)

    /**
     * O comando fecha as duas origens de linhas sem tokens: a janela acima e a
     * forma intermédia da tabela. Aqui simula-se a segunda — linhas já lá,
     * colunas acabadas de aparecer.
     */
    public function test_the_backfill_command_completes_rows_written_without_tokens(): void
    {
        $this->registerTable();

        $id = DB::table('marketing_consents')->insertGetId($this->rawRow(['consented' => 1]));

        $this->artisan('marketing:backfill-consent-tokens')->assertSuccessful();

        $row = DB::table('marketing_consents')->where('id', $id)->first();

        $this->assertNotEmpty($row->token);
        $this->assertNotEmpty($row->unsubscribe_token);
        $this->assertSame(64, strlen($row->token));
        $this->assertNotSame($row->token, $row->unsubscribe_token);
    }

    /** O alcance: recusas, confirmados e cancelados ficam como estão. */
    public function test_the_backfill_command_only_touches_pending_opt_ins(): void
    {
        $this->registerTable();

        $decline = DB::table('marketing_consents')->insertGetId($this->rawRow([
            'consented' => 0,
            'consented_at' => null,
            'email' => 'recusa@example.com',
        ]));
        $confirmed = DB::table('marketing_consents')->insertGetId($this->rawRow([
            'consented' => 1,
            'confirmed_at' => now(),
            'email' => 'confirmado@example.com',
        ]));
        $withdrawn = DB::table('marketing_consents')->insertGetId($this->rawRow([
            'consented' => 1,
            'withdrawn_at' => now(),
            'email' => 'cancelado@example.com',
        ]));

        $this->artisan('marketing:backfill-consent-tokens')->assertSuccessful();

        foreach ([$decline, $confirmed, $withdrawn] as $id) {
            $row = DB::table('marketing_consents')->where('id', $id)->first();
            $this->assertNull($row->token, 'a linha #'.$id.' não devia ter sido tocada');
            $this->assertNull($row->unsubscribe_token);
        }
    }

    /** Um token já existente nunca é reescrito. */
    public function test_the_backfill_command_never_overwrites_an_existing_token(): void
    {
        $this->registerTable();

        $existing = str_repeat('a', 64);
        $id = DB::table('marketing_consents')->insertGetId($this->rawRow([
            'consented' => 1,
            'token' => $existing,
        ]));

        $this->artisan('marketing:backfill-consent-tokens')->assertSuccessful();

        $row = DB::table('marketing_consents')->where('id', $id)->first();

        $this->assertSame($existing, $row->token, 'o token de confirmação já emitido tem de sobreviver');
        $this->assertNotEmpty($row->unsubscribe_token, 'o que faltava é que devia ter sido gerado');
    }

    /** `--dry-run` não escreve nada. */
    public function test_the_backfill_command_dry_run_writes_nothing(): void
    {
        $this->registerTable();

        $id = DB::table('marketing_consents')->insertGetId($this->rawRow(['consented' => 1]));

        $this->artisan('marketing:backfill-consent-tokens', ['--dry-run' => true])->assertSuccessful();

        $this->assertNull(DB::table('marketing_consents')->where('id', $id)->value('token'));
    }

    /** Sem tabela o comando explica-se em vez de rebentar. */
    public function test_the_backfill_command_survives_a_missing_register(): void
    {
        $this->artisan('marketing:backfill-consent-tokens')->assertSuccessful();
    }

    /** Sem as colunas do duplo opt-in não há nada a fazer — e diz-se porquê. */
    public function test_the_backfill_command_reports_a_register_without_the_double_optin_columns(): void
    {
        $this->registerTable(withDoubleOptin: false);

        $this->artisan('marketing:backfill-consent-tokens')->assertFailed();
    }

    private function rawRow(array $overrides = []): array
    {
        return array_merge([
            'email' => 'maria@example.com',
            'name' => 'Maria Exemplo',
            'source' => 'simulator',
            'consented' => 1,
            'consented_at' => now(),
            'consent_text' => 'texto',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides);
    }
}
