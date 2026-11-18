<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\Contracts\MidaStreamingProvider;
use App\Services\Mida\MidaChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaRoundTwoChatTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Http::preventStrayRequests();
    }

    public function test_public_deltas_are_emitted_during_provider_generation(): void
    {
        $user = $this->staff('CEO', 'live@synthetic.test');
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $provider = new class implements MidaStreamingProvider
        {
            public bool $generating = false;

            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                return ['content' => 'Olá mundo', 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
            }

            public function chatStream(array $messages, array $tools, callable $onDelta): array
            {
                $this->generating = true;
                $onDelta('Olá ');
                $onDelta('mundo');
                $this->generating = false;

                return $this->chat($messages, $tools);
            }
        };
        $this->app->instance(MidaProvider::class, $provider);
        $deltas = [];
        $answer = app(MidaChatService::class)->stream($chat, $user, 'Olá', function ($event, $data) use ($provider, &$deltas): void {
            if ($event === 'delta') {
                $this->assertTrue($provider->generating, 'Delta was buffered until provider returned.');
                $deltas[] = $data['text'];
            }
        });
        $this->assertSame(['Olá ', 'mundo'], $deltas);
        $this->assertSame('Olá mundo', $answer->content);
    }

    public static function listSizes(): array
    {
        return [[1], [10], [20], [51]];
    }

    #[DataProvider('listSizes')]
    public function test_lists_and_generic_follow_ups_have_bounded_provider_calls(int $size): void
    {
        $user = $this->staff('CEO', 'list@synthetic.test');
        for ($i = 1; $i <= $size; $i++) {
            $this->creditProcess($user, 'LF-LIST-'.$i, 'Synthetic Holder '.$i);
        }
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $provider = new class implements MidaProvider
        {
            public int $calls = 0;

            public array $inputs = [];

            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                $this->inputs[] = $messages;
                if (++$this->calls === 1) {
                    return ['content' => '', 'tool_calls' => [
                        ['id' => 'list', 'name' => 'list_processes', 'arguments' => '{"limit":50}'],
                        ['id' => 'repeat-list', 'name' => 'list_processes', 'arguments' => '{"limit":50}'],
                    ], 'finish_reason' => 'tool_calls', 'total_tokens' => 1];
                }

                return ['content' => 'Pode criar uma lead na plataforma.', 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
            }
        };
        $this->app->instance(MidaProvider::class, $provider);
        $answer = app(MidaChatService::class)->send($chat, $user, 'Quantos processos tenho?');
        $this->assertSame(1, $provider->calls);
        $this->assertStringContainsString((string) $size, $answer->content);
        $this->assertSame(min(50, $size), DB::table('mida_message_proposals')->where('mida_message_id', $answer->id)->count());
        $this->assertSame(min(50, $size) + 1, DB::table('mida_message_fragments')->where('message_id', $answer->id)->count());
        $follow = app(MidaChatService::class)->send($chat, $user, 'Como crio uma lead?');
        $this->assertSame(2, $provider->calls);
        $this->assertSame('Pode criar uma lead na plataforma.', $follow->content);
        $this->assertStringNotContainsString('LF-LIST-', json_encode($provider->inputs[1]));

        $removed = DB::table('mida_message_proposals')->where('mida_message_id', $answer->id)->orderBy('proposal_id')->value('proposal_id');
        $removedNumber = DB::table('proposals')->where('id', $removed)->value('number');
        $preserved = DB::table('mida_message_proposals')->where('mida_message_id', $answer->id)->where('proposal_id', '!=', $removed)->value('proposal_id');
        $preservedNumber = $preserved ? DB::table('proposals')->where('id', $preserved)->value('number') : null;
        app(\App\Services\Mida\MidaFragmentStore::class)->purge((int) $removed);
        $remaining = $answer->fresh()->content;
        $this->assertStringNotContainsString($removedNumber.' —', $remaining);
        // LF-101078: singular for one process, never «1 processos».
        $this->assertStringContainsString($size === 1 ? 'Foi encontrado 1 processo' : 'Foram encontrados '.$size.' processos', $remaining);
        $this->assertStringNotContainsString(' 1 processos', $remaining);
        if ($preservedNumber) {
            $this->assertStringContainsString($preservedNumber.' —', $remaining);
        }
        $this->assertSame('Pode criar uma lead na plataforma.', $follow->fresh()->content);
    }

    /**
     * LF-100884 — DEV 15/11 (TeamDirector, NationalCoordinator): a process list
     * with no match ended the turn with nothing to show, and the person read
     * «Não consegui gerar uma resposta». With no row there is no server-owned
     * presentation: the model gets the empty result and answers.
     */
    public function test_an_empty_process_list_lets_the_model_answer(): void
    {
        $user = $this->staff('CEO', 'empty-list@synthetic.test');
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $provider = new class implements MidaProvider
        {
            public int $calls = 0;

            public array $inputs = [];

            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                $this->inputs[] = $messages;
                if (++$this->calls === 1) {
                    return ['content' => '', 'tool_calls' => [
                        ['id' => 'list', 'name' => 'list_processes', 'arguments' => '{"stage":"Análise Bancária"}'],
                    ], 'finish_reason' => 'tool_calls', 'total_tokens' => 1];
                }

                return ['content' => 'Não encontrei processos em análise no banco.', 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
            }
        };
        $this->app->instance(MidaProvider::class, $provider);

        $answer = app(MidaChatService::class)->send($chat, $user, 'Que processos estão em análise no banco?');

        $this->assertSame(2, $provider->calls);
        $this->assertSame('Não encontrei processos em análise no banco.', $answer->content);
        $this->assertStringContainsString('total_matching', json_encode($provider->inputs[1]));
        $this->assertSame(0, DB::table('mida_message_proposals')->where('mida_message_id', $answer->id)->count());
    }

    public function test_stream_stops_after_conversation_is_deleted_between_deltas(): void
    {
        $user = $this->staff('CEO', 'cancel@synthetic.test');
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $provider = new class implements MidaStreamingProvider
        {
            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                throw new \LogicException('Streaming only.');
            }

            public function chatStream(array $messages, array $tools, callable $onDelta): array
            {
                $onDelta('Primeiro');
                $onDelta('LATE_PRIVATE');

                return ['content' => 'LATE_PRIVATE', 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
            }
        };
        $this->app->instance(MidaProvider::class, $provider);
        $deltas = [];
        try {
            app(MidaChatService::class)->stream($chat, $user, 'Olá', function ($event, $data) use (&$deltas, $chat): void {
                if ($event === 'delta') {
                    $deltas[] = $data['text'];
                    app(\App\Services\Mida\MidaFragmentStore::class)->deleteConversation($chat);
                }
            });
            $this->fail('Deleted conversation must stop the stream.');
        } catch (\App\Services\Mida\MidaProviderException $exception) {
            $this->assertSame('A conversa já não está disponível.', $exception->getMessage());
        }
        $this->assertSame(['Primeiro'], $deltas);
        $this->assertDatabaseMissing('mida_messages', ['conversation_id' => $chat->id]);
    }
}
