<?php

namespace Tests\Feature\Mida;

use App\Models\GeneralSetting;
use App\Models\MidaConversation;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\Contracts\MidaStreamingProvider;
use App\Support\MidaDailyLimit;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100651 — limite diário de mensagens da Mida por pessoa.
 *
 * O que protege: quem chega ao limite recebe a mensagem em pt-PT e o fornecedor
 * de IA NÃO é chamado (nas duas rotas); a contagem recomeça à meia-noite de
 * LISBOA (não de UTC); 0 = sem limite; o CEO muda o valor nas Definições Gerais.
 * A concorrência real (processos em paralelo) está em MidaDailyLimitConcurrencyTest.
 */
class MidaDailyLimitTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MidaConversation $conversation;

    private \stdClass $calls;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Consultant', 'web');
        config()->set('services.mida.enabled', true);

        $this->user = User::factory()->create();
        $this->user->assignRole('Consultant');
        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], [
            'value' => json_encode(['Consultant']), 'type' => 'json',
        ]);
        $this->conversation = MidaConversation::create(['user_id' => $this->user->id, 'title' => 'Nova conversa']);

        $this->calls = new \stdClass;
        $this->calls->n = 0;
        $provider = new class($this->calls) implements MidaStreamingProvider
        {
            public function __construct(private \stdClass $calls) {}

            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls->n++;

                return ['content' => 'Olá.', 'tool_calls' => [], 'finish_reason' => 'stop',
                    'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
            }

            public function chatStream(array $messages, array $tools, callable $onDelta): array
            {
                $turn = $this->chat($messages, $tools);
                $onDelta($turn['content']);

                return $turn;
            }
        };
        $this->app->instance(MidaStreamingProvider::class, $provider);
        $this->app->instance(MidaProvider::class, $provider);
    }

    private function setLimit(int $limit): void
    {
        GeneralSetting::updateOrCreate(['key' => MidaDailyLimit::SETTING_KEY], ['value' => (string) $limit, 'type' => 'integer']);
    }

    private function send(string $message = 'olá')
    {
        return $this->actingAs($this->user)
            ->postJson("/web-api/mida/conversations/{$this->conversation->id}/messages", ['message' => $message]);
    }

    /** @return array<int, array{event: string, data: array|null}> */
    private function stream(string $message = 'olá'): array
    {
        $response = $this->actingAs($this->user)
            ->post("/web-api/mida/conversations/{$this->conversation->id}/messages/stream", ['message' => $message]);
        $response->assertOk();
        $events = [];
        foreach (preg_split("/\n\n+/", trim($response->streamedContent())) as $frame) {
            if (preg_match('/^event: (.+)$/m', $frame, $e) && preg_match('/^data: (.+)$/m', $frame, $d)) {
                $events[] = ['event' => trim($e[1]), 'data' => json_decode($d[1], true)];
            }
        }

        return $events;
    }

    public function test_the_migration_seeds_the_default_limit(): void
    {
        $this->assertSame(750, MidaDailyLimit::DEFAULT_LIMIT);
        $this->assertSame(MidaDailyLimit::DEFAULT_LIMIT, MidaDailyLimit::limit());
        $this->assertSame('integer', GeneralSetting::where('key', MidaDailyLimit::SETTING_KEY)->value('type'));
    }

    /**
     * Codex #933 — sem FK em mida_* (o DEV tem-nas em MyISAM): user_id é só
     * uma coluna, servida pelo índice único (user_id, usage_date).
     */
    public function test_the_usage_table_has_no_foreign_key_and_keeps_the_unique_index(): void
    {
        $schema = DB::getDatabaseName();
        $this->assertSame([], DB::table('information_schema.REFERENTIAL_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', $schema)->where('TABLE_NAME', 'mida_daily_usage')
            ->pluck('CONSTRAINT_NAME')->all());
        $unique = DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', $schema)->where('TABLE_NAME', 'mida_daily_usage')
            ->where('NON_UNIQUE', 0)->where('INDEX_NAME', '!=', 'PRIMARY')
            ->orderBy('SEQ_IN_INDEX')->pluck('COLUMN_NAME')->all();
        $this->assertSame(['user_id', 'usage_date'], $unique);
    }

    /** Sem cascata, quem apaga a conta (User::deleting) apaga os contadores dela — e só esses. */
    public function test_deleting_a_user_removes_their_counters_only(): void
    {
        $other = User::factory()->create();
        $this->assertTrue(MidaDailyLimit::consume($this->user));
        $this->assertTrue(MidaDailyLimit::consume($other));

        $this->user->delete();

        $this->assertSame(0, DB::table('mida_daily_usage')->where('user_id', $this->user->id)->count());
        $this->assertSame(1, MidaDailyLimit::usedToday($other));
    }

    /** A guarda (LF-100432) recusa primeiro: uma conta que não se apaga fica com os contadores. */
    public function test_a_refused_deletion_keeps_the_counters(): void
    {
        $this->assertTrue(MidaDailyLimit::consume($this->user));
        DB::table('supervisions')->insert([
            'user_id' => User::factory()->create()->id, 'supervisor_id' => $this->user->id,
            'start_date' => '2026-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]);

        try {
            $this->user->delete();
            $this->fail('A guarda devia ter recusado o apagamento.');
        } catch (\App\Exceptions\AccountHasRetainedRecordsException) {
        }

        $this->assertSame(1, MidaDailyLimit::usedToday($this->user));
    }

    public function test_at_the_limit_mida_answers_the_message_without_calling_the_provider(): void
    {
        $this->setLimit(2);

        $this->send()->assertOk();
        $this->send()->assertOk();
        $this->assertSame(2, $this->calls->n);

        $refused = $this->send('mais uma');
        $refused->assertStatus(429);
        $refused->assertJson(['message' => 'Atingiu o limite diário de mensagens da Mida. Volte a tentar amanhã.']);
        $this->assertSame(2, $this->calls->n, 'Recusada = o fornecedor de IA não é chamado.');
        $this->assertSame(2, MidaDailyLimit::usedToday($this->user), 'Uma recusa não gasta nada.');
        $this->assertSame(2, DB::table('mida_messages')->where('conversation_id', $this->conversation->id)
            ->where('role', 'user')->count(), 'A pergunta recusada não fica gravada.');
    }

    public function test_the_stream_route_counts_too_and_refuses_with_an_sse_error(): void
    {
        $this->setLimit(1);

        $first = $this->stream();
        $this->assertSame('done', end($first)['event']);
        $this->assertSame(1, $this->calls->n);

        $second = $this->stream();
        $this->assertCount(1, $second, 'Uma recusa é exatamente um evento error.');
        $this->assertSame('error', $second[0]['event']);
        $this->assertSame(MidaDailyLimit::MESSAGE, $second[0]['data']['message']);
        $this->assertSame(1, $this->calls->n);

        // As duas rotas partilham o mesmo contador.
        $this->send()->assertStatus(429);
        $this->assertSame(1, $this->calls->n);
    }

    public function test_the_count_resets_at_lisbon_midnight_not_utc(): void
    {
        $this->setLimit(1);

        // 10/07 23:59 em Lisboa (verão, UTC+1) = 22:59 UTC.
        $this->travelTo(CarbonImmutable::parse('2026-07-10 22:59:00', 'UTC'));
        $this->send()->assertOk();
        $this->send()->assertStatus(429);

        // 23:00:30 UTC: ainda dia 10 em UTC, já dia 11 em Lisboa — recomeça.
        $this->travelTo(CarbonImmutable::parse('2026-07-10 23:00:30', 'UTC'));
        $this->send()->assertOk();
        $this->assertSame(2, $this->calls->n);
        $this->send()->assertStatus(429);

        // Só o contador de hoje fica guardado.
        $this->assertSame(['2026-07-11'], DB::table('mida_daily_usage')->where('user_id', $this->user->id)
            ->pluck('usage_date')->map(fn ($d) => substr((string) $d, 0, 10))->all());
    }

    public function test_the_limit_is_per_person(): void
    {
        $this->setLimit(1);
        $this->send()->assertOk();
        $this->send()->assertStatus(429);

        $other = User::factory()->create();
        $other->assignRole('Consultant');
        $theirs = MidaConversation::create(['user_id' => $other->id, 'title' => 'Nova conversa']);
        $this->actingAs($other)->postJson("/web-api/mida/conversations/{$theirs->id}/messages", ['message' => 'olá'])->assertOk();
    }

    public function test_zero_means_no_limit(): void
    {
        $this->setLimit(0);
        for ($i = 0; $i < 5; $i++) {
            $this->send()->assertOk();
        }
        $this->assertSame(5, $this->calls->n);
    }

    public function test_the_ceo_changes_the_limit_in_general_settings(): void
    {
        Role::findOrCreate('CEO', 'web');
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $this->actingAs($ceo)->get(route('admin.general-settings.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('midaDailyLimit.current', 750)->where('midaDailyLimit.default', 750));

        $form = [
            'cc_upload_mandatory' => true,
            'cc_upload_mandatory_funding' => false,
            'life_quote_itp60' => true,
            'life_quote_doencas_graves' => true,
            'life_quote_update_capital' => true,
            'mida_visible_roles' => ['Consultant'],
        ];

        $this->actingAs($ceo)->put(route('admin.general-settings.update'), $form + ['mida_daily_message_limit' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, MidaDailyLimit::limit());
        $this->send()->assertOk();
        $this->send()->assertStatus(429);

        // Inválidos são recusados e não mexem no valor.
        foreach (['', '-1', 'abc', '2.5', (string) (MidaDailyLimit::MAX_LIMIT + 1)] as $bad) {
            $this->actingAs($ceo)->put(route('admin.general-settings.update'), $form + ['mida_daily_message_limit' => $bad])
                ->assertSessionHasErrors('mida_daily_message_limit');
            $this->assertSame(1, MidaDailyLimit::limit(), "«{$bad}» não pode mudar o limite");
        }

        // Um formulário sem o campo (aberto antes do deploy) não mexe no valor.
        $this->actingAs($ceo)->put(route('admin.general-settings.update'), $form)->assertSessionHasNoErrors();
        $this->assertSame(1, MidaDailyLimit::limit());

        $this->actingAs($ceo)->put(route('admin.general-settings.update'), $form + ['mida_daily_message_limit' => '0'])
            ->assertSessionHasNoErrors();
        $this->assertSame(0, MidaDailyLimit::limit());
        $this->send()->assertOk();
    }

    /**
     * Codex #933 — o pedido é integralmente válido (o mesmo que o CEO grava a
     * seguir): sem isso, a validação recusava-o e o teste passava mesmo sem
     * controlo de acesso. O `role:` (App\Http\Middleware\RoleMiddleware) dá 403
     * a JSON e, a um formulário, volta à homepage com o erro: as duas formas,
     * nas duas rotas (PUT e POST), e o valor não muda.
     */
    public function test_a_non_admin_is_refused_with_a_valid_form_and_the_limit_stays(): void
    {
        $this->setLimit(40);
        $form = [
            'cc_upload_mandatory' => true,
            'cc_upload_mandatory_funding' => false,
            'life_quote_itp60' => true,
            'life_quote_doencas_graves' => true,
            'life_quote_update_capital' => true,
            'mida_visible_roles' => ['Consultant'],
            'mida_daily_message_limit' => '0',
        ];

        $url = route('admin.general-settings.update');
        $this->actingAs($this->user)->putJson($url, $form)->assertForbidden();
        $this->actingAs($this->user)->postJson($url, $form)->assertForbidden();
        foreach (['put', 'post'] as $method) {
            $this->actingAs($this->user)->{$method}($url, $form)
                ->assertRedirect(route('homepage'))->assertSessionHas('error', 'Não tem permissão para aceder a esta página.');
        }
        $this->assertSame(40, MidaDailyLimit::limit());

        Role::findOrCreate('CEO', 'web');
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $this->actingAs($ceo)->put(route('admin.general-settings.update'), $form)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(0, MidaDailyLimit::limit());
    }
}
