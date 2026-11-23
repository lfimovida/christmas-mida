<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Models\MidaMemory;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaMemoryClaims;
use App\Services\Mida\MidaMemoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

/**
 * LF-100935 (André 16/11, option a): when Mida says «vou esquecer», the server
 * really deletes the preference and confirms it from the tool result.
 *
 * DEV round 7: conv 965 answered «Vou esquecer…» with 0 tool calls and the
 * memory stayed; convs 989/973/981 ran forget but named the opposite preference.
 */
class MidaForgetForRealTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private const ASK = 'Esquece isso, afinal prefiro respostas normais.';

    private const STORED = 'Prefere respostas curtas, em tópicos.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Http::preventStrayRequests();
    }

    /** conv 965: no forget call → one more round with the keys → forget runs. */
    public function test_a_forget_claim_without_the_tool_gets_one_more_round_and_really_forgets(): void
    {
        [$user, $chat] = $this->fixture('nudge');
        $provider = $this->provider()
            ->willAnswer('Vou esquecer a preferência por respostas curtas em tópicos. A partir de agora, passo a responder normalmente.')
            ->willCallTool('forget', ['key' => 'detalhe_resposta'])
            ->willAnswer('Já esqueci a preferência de respostas detalhadas.');

        $reply = app(MidaChatService::class)->send($chat, $user, self::ASK);

        $this->assertSame(0, MidaMemory::where('user_id', $user->id)->count());
        $this->assertSame('Esqueci essa preferência.', $reply->content);
        $nudge = collect($provider->request(1)['messages'])->last(fn ($m) => $m['role'] === 'system');
        $this->assertStringContainsString('detalhe_resposta', $nudge['content']);
        $this->assertStringContainsString('forget não foi chamada', $nudge['content']);
    }

    /** Streaming: the model's «Vou esquecer…» never reaches the browser, only the server's line. */
    public function test_streaming_shows_only_the_server_confirmation(): void
    {
        [$user, $chat] = $this->fixture('stream');
        $this->provider()
            ->willAnswer('Vou esquecer a preferência por respostas curtas em tópicos.')
            ->willCallTool('forget', ['key' => 'detalhe_resposta'])
            ->willAnswer('Já esqueci a preferência de respostas detalhadas.');
        $deltas = [];

        $reply = app(MidaChatService::class)->stream($chat, $user, self::ASK, function ($event, $data) use (&$deltas) {
            if ($event === 'delta') {
                $deltas[] = $data['text'];
            }
        });

        $this->assertSame('Esqueci essa preferência.', $reply->content);
        $this->assertSame('Esqueci essa preferência.', implode('', $deltas));
        $this->assertSame(0, MidaMemory::where('user_id', $user->id)->count());
    }

    /** Still no forget after the extra round: the memory stays and the reply says so. */
    public function test_a_model_that_never_calls_forget_cannot_claim_it(): void
    {
        [$user, $chat] = $this->fixture('stubborn');
        $provider = $this->provider()
            ->alwaysAnswers('Vou esquecer a preferência por respostas curtas. A partir de agora, passo a responder normalmente.');

        $reply = app(MidaChatService::class)->send($chat, $user, self::ASK);

        $this->assertSame(1, MidaMemory::where('user_id', $user->id)->count());
        $this->assertSame(MidaMemoryClaims::FORGET_UNDONE.' A partir de agora, passo a responder normalmente.', $reply->content);
        $this->assertSame(2, $provider->turns(), 'exactly one extra round');
    }

    /** convs 989/973/981: forget ran, the model named the opposite preference. */
    public function test_the_models_wrong_description_is_replaced(): void
    {
        [$user, $chat] = $this->fixture('wrong-desc');
        $provider = $this->provider()
            ->willCallTool('forget', ['key' => 'detalhe_resposta'])
            ->willAnswer('Já esqueci a preferência de respostas detalhadas.');

        $reply = app(MidaChatService::class)->send($chat, $user, self::ASK);

        $this->assertSame(0, MidaMemory::where('user_id', $user->id)->count());
        $this->assertSame('Esqueci essa preferência.', $reply->content);
        $this->assertSame(2, $provider->turns(), 'no extra round once forget ran');
        $this->assertStringNotContainsString('em tópicos', json_encode($chat->messages()->get()->toArray(), JSON_UNESCAPED_UNICODE), 'the forgotten value is not written back');
    }

    /** Nothing stored: no extra round (nothing to forget), and no false claim. */
    public function test_nothing_stored_means_no_extra_round(): void
    {
        $user = $this->staff('CEO', 'empty-forget-real@synthetic.test');
        $this->actingAs($user);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $provider = $this->provider()->alwaysAnswers('Já esqueci essa preferência.');

        $reply = app(MidaChatService::class)->send($chat, $user, self::ASK);

        $this->assertSame(1, $provider->turns());
        $this->assertSame(MidaMemoryClaims::FORGET_NOTHING_STORED, $reply->content);
    }

    /** The «não te esqueças» remember path is untouched by the forget round. */
    public function test_remember_is_confirmed_from_the_stored_value(): void
    {
        $user = $this->staff('CEO', 'remember-real@synthetic.test');
        $this->actingAs($user);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $provider = $this->provider()
            ->willCallTool('remember', ['key' => 'detalhe_resposta', 'value' => 'Prefere respostas curtas.'])
            ->willAnswer('Memorizei que gosta de respostas longas.');

        $reply = app(MidaChatService::class)->send($chat, $user, 'Não te esqueças de que prefiro respostas curtas.');

        $this->assertSame('Prefere respostas curtas.', MidaMemory::where('user_id', $user->id)->value('value'));
        $this->assertSame('Fica memorizado: «Prefere respostas curtas».', $reply->content);
        $this->assertSame(2, $provider->turns());
    }

    /** t3z review of #1359: «Esquece, já resolvi» is «never mind», not a forget request. */
    public function test_never_mind_gets_no_extra_round_and_no_rewrite(): void
    {
        [$user, $chat] = $this->fixture('never-mind');
        $provider = $this->provider()->alwaysAnswers('Claro. O processo 5048 está em análise.');

        $reply = app(MidaChatService::class)->send($chat, $user, 'Esquece, já resolvi com a Liliana. Mostra-me o processo 5048.');

        $this->assertSame(1, $provider->turns());
        $this->assertSame('Claro. O processo 5048 está em análise.', $reply->content);
        $this->assertSame(1, MidaMemory::where('user_id', $user->id)->count());
    }

    /** t3z review of #1359: when only business tools ran, their sentences are not memory claims. */
    public function test_a_turn_where_only_business_tools_ran_is_not_rewritten(): void
    {
        [$user, $chat] = $this->fixture('business');
        $this->provider()
            ->willCallTool('get_current_user')
            ->willAnswer('Ficou registado na sua memória de trabalho do processo.');

        $reply = app(MidaChatService::class)->send($chat, $user, 'Memoriza o número do processo que estou a ver.');

        $this->assertSame('Ficou registado na sua memória de trabalho do processo.', $reply->content);
    }

    /** t3z review of #1359 LOW: a navigation on a memory turn does not flush «Vou esquecer…». */
    public function test_a_navigation_on_a_memory_turn_does_not_stream_the_planning_text(): void
    {
        // No stored preference: with one, the memory fence already held the deltas back.
        $user = $this->staff('CEO', 'nav-forget-real@synthetic.test');
        $this->actingAs($user);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $this->provider()
            ->willCallToolAfterSaying('Vou esquecer isso e abrir as comissões. ', 'navigate_platform', ['destination' => 'commissions']);
        $deltas = [];

        app(MidaChatService::class)->stream($chat, $user, 'Esquece isso e abre as comissões.', function ($event, $data) use (&$deltas) {
            if ($event === 'delta') {
                $deltas[] = $data['text'];
            }
        });

        $this->assertStringNotContainsString('Vou esquecer', implode('', $deltas));
    }

    /** t41 LOW on #1359: a channel «esquece X» costs no extra round and no «diga-me qual» (forget is not offered there). */
    public function test_a_channel_forget_gets_no_extra_round_and_points_to_the_platform(): void
    {
        [$user, $chat] = $this->fixture('channel');
        $provider = $this->provider()->alwaysAnswers('Vou esquecer a preferência por respostas curtas em tópicos.');

        $reply = app(MidaChatService::class)->send($chat, $user, self::ASK, ['channel' => 'discord']);

        $this->assertSame(1, $provider->turns());
        $this->assertSame(MidaMemoryClaims::CHANNEL_UNDONE, $reply->content);
        $this->assertSame(1, MidaMemory::where('user_id', $user->id)->count(), 'nothing was forgotten');
        $this->assertNotContains('forget', array_column(array_column($provider->request(0)['tools'], 'function'), 'name'), 'forget is not offered in a channel');
    }

    /** A channel «não te esqueças» claim is not left as «Memorizei»: it points to the platform. */
    public function test_a_channel_remember_claim_points_to_the_platform(): void
    {
        $user = $this->staff('CEO', 'channel-remember@synthetic.test');
        $this->actingAs($user);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $provider = $this->provider()->alwaysAnswers('Memorizei que prefere respostas curtas.');

        $reply = app(MidaChatService::class)->send($chat, $user, 'Não te esqueças de que prefiro respostas curtas.', ['channel' => 'discord']);

        $this->assertSame(1, $provider->turns());
        $this->assertSame(MidaMemoryClaims::CHANNEL_UNDONE, $reply->content);
        $this->assertSame(0, MidaMemory::where('user_id', $user->id)->count());
    }

    /**
     * LF-101081 F2 (DEV deepseek 18/11): remember ran and the model wrote
     * nothing; the user saw «Não consegui gerar uma resposta».
     */
    public function test_an_empty_reply_after_remember_gets_the_server_confirmation(): void
    {
        $user = $this->staff('CEO', 'remember-empty@synthetic.test');
        $this->actingAs($user);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $this->provider()
            ->willCallTool('remember', ['key' => 'tratamento', 'value' => 'Tratar por tu.'])
            ->willAnswer('');

        $deltas = [];
        $reply = app(MidaChatService::class)->stream($chat, $user, 'Lembra-te, para as próximas conversas: trata-me por tu.', function ($event, $data) use (&$deltas) {
            if ($event === 'delta') {
                $deltas[] = $data['text'];
            }
        });

        $this->assertSame('Tratar por tu.', MidaMemory::where('user_id', $user->id)->value('value'));
        $this->assertSame('Fica memorizado: «Tratar por tu».', $reply->content);
        $this->assertStringNotContainsString('Não consegui gerar', implode('', $deltas).$reply->content);
    }

    /** An empty reply with no memory tool keeps the old fallback line. */
    public function test_an_empty_reply_without_a_memory_tool_keeps_the_fallback(): void
    {
        $user = $this->staff('CEO', 'empty-plain@synthetic.test');
        $this->actingAs($user);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $this->provider()->willAnswer('');

        $reply = app(MidaChatService::class)->send($chat, $user, 'Lembra-te, para as próximas conversas: trata-me por tu.');

        $this->assertSame(0, MidaMemory::where('user_id', $user->id)->count());
        $this->assertSame('Não consegui gerar uma resposta. Tente reformular a pergunta.', $reply->content);
    }

    /**
     * LF-101081 F1 (DEV Azure and deepseek 18/11): forget deleted, a later
     * forget found nothing, and the reply said «não tinha nada guardado».
     */
    public function test_a_forget_that_deleted_is_never_reported_as_nothing_stored(): void
    {
        [$user, $chat] = $this->fixture('denial');
        $this->provider()
            ->willCallTool('forget', ['key' => 'detalhe_resposta'])
            ->willCallTool('forget', ['key' => 'tratamento'])
            ->willAnswer('Não tinha nenhuma preferência guardada sobre isso, por isso não foi necessário apagar nada. Se quiser, diga-me como prefere.');

        $reply = app(MidaChatService::class)->send($chat, $user, 'Esquece a minha preferência de respostas curtas.');

        $this->assertSame(0, MidaMemory::where('user_id', $user->id)->count());
        $this->assertSame('Esqueci essa preferência. Se quiser, diga-me como prefere.', $reply->content);
    }

    /** t44 a1 on #1527: one key deleted, a wrong key missed; the true denial stays. */
    public function test_a_partial_forget_keeps_the_denial_about_what_is_still_stored(): void
    {
        [$user, $chat] = $this->fixture('partial');
        app(MidaMemoryService::class)->remember($user, 'formato', 'Prefere tabelas.');
        $this->provider()
            ->willCallTool('forget', ['key' => 'detalhe_resposta'])
            ->willCallTool('forget', ['key' => 'formato_respostas'])
            ->willAnswer('Esqueci a preferência das respostas curtas. Não tenho nenhuma preferência guardada sobre o formato.');

        $reply = app(MidaChatService::class)->send($chat, $user, 'Esquece a minha preferência de respostas curtas e a do formato.');

        $this->assertSame(['formato'], MidaMemory::where('user_id', $user->id)->pluck('key')->all());
        $this->assertSame('Esqueci essa preferência. Não tenho nenhuma preferência guardada sobre o formato.', $reply->content);
    }

    /** t40 a2 LOW 1 / t44 a1 on #1527: remember + a business tool, empty reply → the memory line AND «não consegui responder ao resto». */
    public function test_an_empty_reply_on_a_mixed_turn_says_the_rest_went_unanswered(): void
    {
        $user = $this->staff('CEO', 'empty-mixed@synthetic.test');
        $this->actingAs($user);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $this->provider()
            ->willCallTool('remember', ['key' => 'tratamento', 'value' => 'Tratar por tu.'])
            ->willCallTool('get_current_user', [], 'call_2')
            ->willAnswer('');

        $reply = app(MidaChatService::class)->send($chat, $user, 'Lembra-te, para as próximas conversas: trata-me por tu. E quem sou eu?');

        $this->assertSame('Tratar por tu.', MidaMemory::where('user_id', $user->id)->value('value'));
        $this->assertSame('Fica memorizado: «Tratar por tu».'."\n\n".MidaChatService::REST_UNANSWERED, $reply->content);
    }

    /**
     * A1b (#979 x #1359): #979 streams text live once a tool with receipts ran. A
     * memory turn must still stay off the live stream: with no stored preference
     * (so no memory fence) and a receipts tool in the turn, the model's own «Vou
     * esquecer…» used to go out live, before the server could replace it.
     */
    public function test_a_memory_turn_with_tool_receipts_streams_no_unverified_text(): void
    {
        $user = $this->staff('CEO', 'live-forget-receipts@synthetic.test');
        $this->actingAs($user);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $this->provider()
            ->willCallTool('get_wallet_status', [], 'call_w')
            ->willAnswer('Vou esquecer essa preferência. A sua carteira está em dia.');
        $deltas = [];

        $reply = app(MidaChatService::class)->stream($chat, $user, 'Esquece isso e diz-me como está a minha carteira.', function ($event, $data) use (&$deltas) {
            if ($event === 'delta') {
                $deltas[] = $data['text'];
            }
        });

        $this->assertNotEmpty($reply->tool_calls['tool_evidence'] ?? [], 'Fixture: the turn really ran on tool receipts (the #979 live path).');
        $this->assertStringNotContainsString('Vou esquecer', implode('', $deltas), 'No unverified memory claim reaches the browser.');
        $this->assertStringNotContainsString('Vou esquecer', (string) $reply->content);
        $this->assertStringContainsString(MidaMemoryClaims::FORGET_NOTHING_STORED, (string) $reply->content);
    }

    /** Same, with a stored preference and a process in the turn (the memory fence is open then). */
    public function test_a_forget_turn_with_a_process_and_receipts_streams_only_the_server_line(): void
    {
        [$user, $chat] = $this->fixture('live-process');
        [$process] = $this->creditProcess($user, 'LF-LIVE-FORGET', 'Synthetic Forget Holder');
        $this->provider()
            ->willCallTool('get_process', ['id' => $process->id], 'call_p')
            ->willCallTool('get_wallet_status', [], 'call_w')
            ->willCallTool('forget', ['key' => 'detalhe_resposta'], 'call_f')
            ->willAnswer('Vou esquecer a preferência por respostas curtas.');
        $deltas = [];

        $reply = app(MidaChatService::class)->stream($chat, $user, self::ASK, function ($event, $data) use (&$deltas) {
            if ($event === 'delta') {
                $deltas[] = $data['text'];
            }
        });

        $this->assertSame(0, MidaMemory::where('user_id', $user->id)->count(), 'The preference is really gone.');
        $this->assertStringNotContainsString('Vou esquecer', implode('', $deltas));
        $this->assertSame('Esqueci essa preferência.', $reply->content);
        $this->assertSame('Esqueci essa preferência.', implode('', $deltas), 'Only the server line was streamed.');
    }

    /** The other side: a normal question after tools still gets the model's text, unchanged. */
    public function test_a_normal_turn_after_tools_keeps_the_models_answer(): void
    {
        $user = $this->staff('CEO', 'live-normal@synthetic.test');
        $this->actingAs($user);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $this->provider()
            ->willCallTool('get_wallet_status', [], 'call_w')
            ->willAnswer('A sua carteira está em dia.');
        $deltas = [];

        $reply = app(MidaChatService::class)->stream($chat, $user, 'Como está a minha carteira?', function ($event, $data) use (&$deltas) {
            if ($event === 'delta') {
                $deltas[] = $data['text'];
            }
        });

        $this->assertSame('A sua carteira está em dia.', $reply->content);
        $this->assertSame('A sua carteira está em dia.', implode('', $deltas));
    }

    private function fixture(string $tag): array
    {
        $user = $this->staff('CEO', $tag.'-forget-real@synthetic.test');
        $this->actingAs($user);
        app(MidaMemoryService::class)->remember($user, 'detalhe_resposta', self::STORED);

        return [$user, MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa'])];
    }

    private function provider(): MidaFakeProvider
    {
        $provider = new MidaFakeProvider;
        $this->app->instance(MidaProvider::class, $provider);

        return $provider;
    }
}
