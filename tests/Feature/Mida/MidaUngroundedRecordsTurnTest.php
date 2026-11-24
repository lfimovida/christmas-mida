<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaUngroundedRecords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;
use Tests\Unit\Mida\MidaUngroundedRecordsTest;

/**
 * LF-101157 — DEV 24/11 (conversation 5257): «Que propostas de seguro estão em
 * curso?» → 8 invented proposals from one model call, no tool. The server gives
 * the model one more round, then replaces a list it still never consulted.
 */
class MidaUngroundedRecordsTurnTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private const ASK = 'Que propostas de seguro estão em curso?';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Http::preventStrayRequests();
    }

    public function test_an_invented_list_gets_one_more_round_and_the_lookup_answer_is_kept(): void
    {
        [$user, $chat] = $this->fixture('retry');
        $provider = $this->provider()
            ->willAnswer(MidaUngroundedRecordsTest::DEV_ANSWER)
            ->willCallTool('get_current_user')
            ->willAnswer('Consultei a plataforma: não encontrei propostas de seguro em curso.');

        $reply = app(MidaChatService::class)->send($chat, $user, self::ASK);

        $this->assertSame('Consultei a plataforma: não encontrei propostas de seguro em curso.', $reply->content);
        $this->assertSame(3, $provider->turns());
        $second = json_encode($provider->request(1)['messages'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString(MidaUngroundedRecords::NUDGE, $second);
        $this->assertStringNotContainsString('Ana Silva', $second, 'the invented rows are never fed back to the model');
    }

    public function test_a_model_that_keeps_inventing_gets_the_honest_line(): void
    {
        [$user, $chat] = $this->fixture('stubborn');
        $provider = $this->provider()->alwaysAnswers(MidaUngroundedRecordsTest::DEV_ANSWER);

        $reply = app(MidaChatService::class)->send($chat, $user, self::ASK);

        $this->assertSame(MidaUngroundedRecords::HONEST, $reply->content);
        $this->assertSame(2, $provider->turns(), 'exactly one extra round');
        $this->assertStringNotContainsString('Ana Silva', json_encode($chat->messages()->get()->toArray(), JSON_UNESCAPED_UNICODE), 'nothing invented is stored');
    }

    /** Message 12492, the turn before: «23 leads novas» from one call, no tool; DEV had 0. */
    public function test_an_invented_count_gets_one_more_round(): void
    {
        [$user, $chat] = $this->fixture('count');
        $provider = $this->provider()
            ->willAnswer('Desde segunda-feira, entraram 23 leads novas, segundo o relatório do funil de leads.')
            ->willCallTool('get_current_user')
            ->willAnswer('Não consegui confirmar quantas leads entraram esta semana; veja no ecrã de Leads.');

        $reply = app(MidaChatService::class)->send($chat, $user, 'Quantas leads novas entraram esta semana?');

        $this->assertSame('Não consegui confirmar quantas leads entraram esta semana; veja no ecrã de Leads.', $reply->content);
        $this->assertStringNotContainsString('23 leads', json_encode($provider->request(1)['messages'], JSON_UNESCAPED_UNICODE));
    }

    public function test_streaming_ends_with_the_honest_line(): void
    {
        [$user, $chat] = $this->fixture('stream');
        $this->provider()->alwaysAnswers(MidaUngroundedRecordsTest::DEV_ANSWER);

        $reply = app(MidaChatService::class)->stream($chat, $user, self::ASK, function () {});

        // The widget replaces the streamed text with done.content (MidaController), which is this.
        $this->assertSame(MidaUngroundedRecords::HONEST, $reply->fresh()->content);
    }

    /** LF-101161 spec (1): hands-free voice spoke the first invented rows before the swap. */
    public function test_a_streamed_invented_table_emits_no_delta_before_the_honest_line(): void
    {
        [$user, $chat] = $this->fixture('held');
        $this->provider()->alwaysAnswers(MidaUngroundedRecordsTest::DEV_ANSWER);
        $deltas = [];

        app(MidaChatService::class)->stream($chat, $user, self::ASK, function (string $event, array $data) use (&$deltas) {
            if ($event === 'delta') {
                $deltas[] = (string) ($data['text'] ?? '');
            }
        });

        $this->assertSame([MidaUngroundedRecords::HONEST], $deltas);
    }

    public function test_plain_prose_still_streams_live(): void
    {
        [$user, $chat] = $this->fixture('prose');
        $prose = 'Uma proposta passa por validação, elementos e aceitação antes de ser emitida.';
        $this->provider()->alwaysAnswers($prose);
        $deltas = [];

        app(MidaChatService::class)->stream($chat, $user, 'Como funciona uma proposta?', function (string $event, array $data) use (&$deltas) {
            if ($event === 'delta') {
                $deltas[] = (string) ($data['text'] ?? '');
            }
        });

        $this->assertSame([$prose], $deltas);
    }

    public function test_a_relisted_table_is_released_once_it_passes(): void
    {
        [$user, $chat] = $this->fixture('release');
        $chat->messages()->create(['role' => 'user', 'content' => self::ASK, 'tool_calls' => ['memory_ids' => [], 'memory_versions' => []]]);
        $chat->messages()->create(['role' => 'assistant', 'content' => MidaUngroundedRecordsTest::DEV_ANSWER, 'tokens_used' => 1,
            'tool_calls' => ['memory_ids' => [], 'memory_versions' => [], 'untrusted_content' => false]]);
        $this->provider()->alwaysAnswers(MidaUngroundedRecordsTest::DEV_ANSWER);
        $deltas = [];

        app(MidaChatService::class)->stream($chat, $user, 'Repete a tabela, por favor.', function (string $event, array $data) use (&$deltas) {
            if ($event === 'delta') {
                $deltas[] = (string) ($data['text'] ?? '');
            }
        });

        $this->assertSame([MidaUngroundedRecordsTest::DEV_ANSWER], $deltas);
    }

    /** LF-101161 spec (2): «opens the leads page» used to switch the guard off. */
    public function test_a_page_tool_does_not_ground_an_invented_count(): void
    {
        [$user, $chat] = $this->fixture('pagetool');
        $provider = $this->provider()
            ->willCallTool('open_page', ['target' => 'no-such-page'])
            ->willAnswer('Abri a página. Desde segunda-feira, entraram 23 leads novas.')
            ->willCallTool('get_current_user', [], 'call_2')
            ->willAnswer('Não consegui confirmar quantas leads entraram; veja no ecrã de Leads.');

        $reply = app(MidaChatService::class)->send($chat, $user, 'Quantas leads novas entraram esta semana?');

        $this->assertSame('Não consegui confirmar quantas leads entraram; veja no ecrã de Leads.', $reply->content);
        $this->assertStringContainsString(MidaUngroundedRecords::NUDGE, json_encode($provider->request(2)['messages'], JSON_UNESCAPED_UNICODE));
    }

    public function test_a_follow_up_that_relists_the_previous_answer_is_untouched(): void
    {
        [$user, $chat] = $this->fixture('followup');
        $chat->messages()->create(['role' => 'user', 'content' => self::ASK, 'tool_calls' => ['memory_ids' => [], 'memory_versions' => []]]);
        $chat->messages()->create(['role' => 'assistant', 'content' => MidaUngroundedRecordsTest::DEV_ANSWER, 'tokens_used' => 1,
            'tool_calls' => ['memory_ids' => [], 'memory_versions' => [], 'untrusted_content' => false]]);
        $provider = $this->provider()->alwaysAnswers(MidaUngroundedRecordsTest::DEV_ANSWER);

        $reply = app(MidaChatService::class)->send($chat, $user, 'Repete a tabela, por favor.');

        $this->assertSame(1, $provider->turns());
        $this->assertSame(rtrim(MidaUngroundedRecordsTest::DEV_ANSWER), $reply->content);
    }

    public function test_how_to_steps_need_no_extra_round(): void
    {
        [$user, $chat] = $this->fixture('howto');
        $steps = "Para criar uma proposta:\n1. Abra Propostas no menu.\n2. Clique em «Nova proposta».";
        $provider = $this->provider()->alwaysAnswers($steps);

        $reply = app(MidaChatService::class)->send($chat, $user, 'Como crio uma proposta?');

        $this->assertSame(1, $provider->turns());
        $this->assertSame($steps, $reply->content);
    }

    private function fixture(string $tag): array
    {
        $user = $this->staff('CEO', $tag.'-ungrounded@synthetic.test');
        $this->actingAs($user);

        return [$user, MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa'])];
    }

    private function provider(): MidaFakeProvider
    {
        $provider = new MidaFakeProvider;
        $this->app->instance(MidaProvider::class, $provider);

        return $provider;
    }
}
