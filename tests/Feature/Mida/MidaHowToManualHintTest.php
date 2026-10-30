<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaSystemPrompt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-1553 (validação do #793) — «como faço para ver os meus processos?», a
 * frase do próprio card, nunca chamava search_user_manual: sem artigo, sem
 * «Quer que lhe mostre?». A regra está no prompt; o turno leva também um
 * lembrete do servidor quando a mensagem tem a forma de «como usar». As
 * perguntas sobre os próprios dados («quantos processos tenho?») não levam.
 */
class MidaHowToManualHintTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Http::preventStrayRequests();
    }

    public static function howTo(): array
    {
        return [
            ['como faço para ver os meus processos?'],
            ['Como posso criar uma lead?'],
            ['onde vejo as minhas comissões?'],
            ['Onde está o manual?'],
            ['Olá Mida, como funciona a gestão de crédito?'],
            ['onde encontro os documentos do cliente?'],
        ];
    }

    public static function notHowTo(): array
    {
        return [
            ['quantos processos tenho?'],
            ['como faço para saber quantos processos tenho?'],
            ['qual é o estado do processo LFS.10.004?'],
            ['abre os processos'],
            [''],
        ];
    }

    #[DataProvider('howTo')]
    public function test_how_to_questions_get_the_manual_hint(string $text): void
    {
        $this->assertSame(MidaSystemPrompt::HOW_TO_HINT, MidaSystemPrompt::howToHint($text));
    }

    #[DataProvider('notHowTo')]
    public function test_data_questions_do_not(string $text): void
    {
        $this->assertNull(MidaSystemPrompt::howToHint($text));
    }

    /** O que o fornecedor recebe no 1.º pedido do turno. */
    private function firstCallMessages(string $text): array
    {
        $user = $this->staff('CEO', 'howto@synthetic.test');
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

                return ['content' => 'Veja o manual.', 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
            }
        };
        $this->app->instance(MidaProvider::class, $provider);
        app(MidaChatService::class)->send($chat, $user, $text);

        return $provider->inputs[0];
    }

    public function test_the_turn_carries_the_hint_and_the_prompt_carries_the_rule(): void
    {
        $messages = $this->firstCallMessages('como faço para ver os meus processos?');

        $this->assertStringContainsString('chame search_user_manual PRIMEIRO', $messages[0]['content'], 'a regra no prompt de sistema');
        $last = end($messages);
        $this->assertSame(['role' => 'system', 'content' => MidaSystemPrompt::HOW_TO_HINT], $last, 'o lembrete do turno, depois da pergunta');
    }

    public function test_a_data_question_turn_carries_no_hint(): void
    {
        $messages = $this->firstCallMessages('quantos processos tenho?');

        $this->assertNotContains(MidaSystemPrompt::HOW_TO_HINT, array_column($messages, 'content'));
    }
}
