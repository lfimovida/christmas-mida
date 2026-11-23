<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaRealtimeSession;
use App\Services\Mida\MidaSystemPrompt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-1953 (André 23/11) — data first, short answers, shorter by voice.
 * The model's choice itself is pinned by the eval cases
 * policies.insurance_proposals_* (MidaEvalCases, live: mida:eval).
 */
class MidaDataFirstShortAnswersTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Http::preventStrayRequests();
    }

    /** What the provider receives on the turn's first call. */
    private function firstCallMessages(string $text, array $client = []): array
    {
        $user = $this->staff('CEO', 'datafirst'.uniqid().'@synthetic.test');
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $provider = new class implements MidaProvider
        {
            public array $inputs = [];

            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                $this->inputs[] = $messages;

                return ['content' => 'Tem 3 propostas pendentes.', 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
            }
        };
        $this->app->instance(MidaProvider::class, $provider);
        app(MidaChatService::class)->send($chat, $user, $text, $client);

        return $provider->inputs[0];
    }

    public function test_the_system_prompt_carries_data_first_and_brevity_for_every_role(): void
    {
        foreach (['CEO', 'Consultant', 'TeamDirector', 'Trainee'] as $i => $role) {
            $prompt = MidaSystemPrompt::build($this->staff($role, "p{$i}@synthetic.test"), []);
            $this->assertStringContainsString(MidaSystemPrompt::DATA_FIRST_RULE, $prompt, $role);
            $this->assertStringContainsString(MidaSystemPrompt::BREVITY_RULE, $prompt, $role);
            $this->assertStringNotContainsString('Seja conciso', $prompt, "{$role}: the vague closing line is replaced by the measurable rule");
        }
    }

    public function test_the_data_rule_comes_before_the_manual_rule(): void
    {
        $prompt = MidaSystemPrompt::build($this->staff('CEO', 'order@synthetic.test'), []);
        $this->assertLessThan(strpos($prompt, 'MANUAL DO UTILIZADOR:'), strpos($prompt, MidaSystemPrompt::DATA_FIRST_RULE));
    }

    public function test_franciscos_request_gets_no_manual_hint(): void
    {
        config(['guided_tours.enabled' => true]);
        foreach (['as propostas que estamos a emitir', 'a propostas que estamos a emitir', 'quantas propostas tenho pendentes?'] as $text) {
            $this->assertNull(MidaSystemPrompt::howToHint($text), $text);
        }
    }

    public function test_a_spoken_widget_turn_carries_the_voice_note_and_a_typed_one_does_not(): void
    {
        $spoken = $this->firstCallMessages('quantas propostas tenho pendentes?', ['voice' => true]);
        $this->assertContains(MidaChatService::VOICE_TURN_NOTE, array_column($spoken, 'content'));

        $typed = $this->firstCallMessages('quantas propostas tenho pendentes?');
        $this->assertNotContains(MidaChatService::VOICE_TURN_NOTE, array_column($typed, 'content'));
    }

    public function test_a_meeting_turn_keeps_its_own_note_only(): void
    {
        $messages = $this->firstCallMessages('quantas propostas tenho pendentes?', ['voice' => true, 'meeting' => true]);
        $this->assertNotContains(MidaChatService::VOICE_TURN_NOTE, array_column($messages, 'content'));
    }

    public function test_realtime_voice_instructions_carry_the_voice_brevity_rule(): void
    {
        $instructions = app(MidaRealtimeSession::class)->instructions($this->staff('CEO', 'rt@synthetic.test'));
        $this->assertStringContainsString(MidaRealtimeSession::VOICE_BREVITY_RULE, $instructions);
        $this->assertStringContainsString(MidaSystemPrompt::BREVITY_RULE, $instructions, 'the shared prompt rule too');
    }

    /**
     * LF-1953 (Francisco on #1643): the 2-sentence voice limit never cuts the
     * write protocol's warning, and warnings/counts/sources/«não encontrei»
     * do not count against the typed limit.
     */
    public function test_brevity_never_cuts_a_write_warning(): void
    {
        foreach ([MidaChatService::VOICE_TURN_NOTE, MidaRealtimeSession::VOICE_BREVITY_RULE] as $rule) {
            $this->assertStringContainsString('«atenção» ou «efeitos»', $rule);
            $this->assertStringContainsString('lê-se sempre por inteiro', $rule);
        }
        foreach (['fontes', '«atenção»', 'totais', '«não encontrei»'] as $carved) {
            $this->assertStringContainsString($carved, MidaSystemPrompt::BREVITY_RULE);
        }
    }
}
