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
            // F3 (revisão do #793): mais verbos, um prefixo curto, frases longas.
            ['Como mudo a voz da MIDA?'],
            ['Preciso de ajuda: como altero a voz da MIDA?'],
            ['como configuro as notificações por email?'],
            ['Como ativo a leitura em voz alta?'],
            ['como desativo os avisos do calendário?'],
            ['Bom dia! Estou a tentar organizar a minha semana e queria perceber melhor a plataforma, porque mudei de equipa há pouco tempo e '
                .'ainda não conheço bem os ecrãs que a minha função tem. Com isto tudo, como faço para marcar uma reunião no calendário com a '
                .'minha equipa e convidar as pessoas certas sem ter de escrever os emails um a um?'],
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
            // F2 (revisão do #793): processos, produtos e dados próprios ficam
            // para as ferramentas de processos, dos produtos e de dados.
            ['Onde está o processo 123?'],
            ['onde está o LFS.10.123?'],
            ['como vejo a proposta nº 5011?'],
            ['onde está o processo #5011?'],
            ['Como funciona o seguro de saúde?'],
            ['como funciona a cobertura da apólice de vida?'],
            ['onde vejo as condições do produto vida habitação?'],
            ['como funciona o crédito habitação para jovens?'],
            ['como uso o simulador de crédito?'],
            ['onde vejo quais os meus processos atrasados?'],
            ['como vejo o estado do meu pedido?'],
        ];
    }

    #[DataProvider('howTo')]
    public function test_how_to_questions_get_the_manual_hint(string $text): void
    {
        config(['guided_tours.enabled' => true]);
        $this->assertSame(MidaSystemPrompt::HOW_TO_HINT, MidaSystemPrompt::howToHint($text));
    }

    #[DataProvider('notHowTo')]
    public function test_data_questions_do_not(string $text): void
    {
        config(['guided_tours.enabled' => true]);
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
        config(['guided_tours.enabled' => true]);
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

    /**
     * F1 (revisão do #793): com GUIDED_TOURS_ENABLED desligado, o que vai ao
     * fornecedor é o de main — [system, user], sem lembrete e sem a regra nova.
     * A regra entra no prompt como um bloco único (MANUAL_HOW_TO_RULE): tirá-lo
     * do prompt ligado dá exatamente o prompt desligado.
     */
    public function test_flag_off_the_provider_payload_is_mains(): void
    {
        $this->assertFalse((bool) config('guided_tours.enabled'), 'premissa: desligado por omissão');
        $this->assertNull(MidaSystemPrompt::howToHint('como faço para ver os meus processos?'));

        $off = $this->firstCallMessages('como faço para ver os meus processos?');
        $this->assertSame(['system', 'user'], array_column($off, 'role'), 'system→user, como em main');
        $this->assertSame('como faço para ver os meus processos?', $off[1]['content']);
        $this->assertStringNotContainsString('PRIMEIRO', $off[0]['content']);
        // A frase de main, tal e qual, continua lá.
        $this->assertStringContainsString('citando o artigo do manual (título). Não confunda com as condições dos produtos de seguro', $off[0]['content']);
    }

    public function test_the_rule_is_one_block_the_flag_adds(): void
    {
        $user = $this->staff('CEO', 'rule@synthetic.test');
        $off = MidaSystemPrompt::build($user, []);
        config(['guided_tours.enabled' => true]);
        $on = MidaSystemPrompt::build($user, []);

        $this->assertStringContainsString(MidaSystemPrompt::MANUAL_HOW_TO_RULE, $on);
        $this->assertSame($off, str_replace(MidaSystemPrompt::MANUAL_HOW_TO_RULE, '', $on));
    }
}
