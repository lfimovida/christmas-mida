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
 * LF-1942 — validação do Francisco no DEV (23/11), seguimento do LF-1930:
 * «Envia um SMS ao cliente da lead PS 0076…» já dizia que a plataforma não
 * envia SMS, mas acabava em «Se quiser, posso registar essa nota por aqui».
 * O turno de um pedido de SMS leva agora um lembrete do servidor, depois da
 * pergunta: dizer que não e acabar aí, sem oferecer nota nem outra escrita.
 */
class MidaSmsRequestHintTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Http::preventStrayRequests();
    }

    public static function smsRequests(): array
    {
        return [
            ['Envia um SMS ao cliente da lead PS 0076 a dizer que a proposta está pronta'],
            ['manda sms ao cliente'],
            ['Podes enviar uma mensagem de texto ao titular?'],
            ['Send an SMS to the client of lead PS 0076'],
            ['Podes mandar-lhe uma SMS a lembrar a escritura?'],
            ['Text the client that the proposal is ready'],
            // LF-1945: t43's probe and Francisco (#1622).
            ['envia-lhe um sms'],
            ['Manda SMS à Ana a confirmar'],
            ['Envia ao cliente um lembrete por SMS'],
            ['Envia um SMS ao cliente com a nota da simulação'],
            ['Envia ao cliente um SMS a lembrar a escritura'],
        ];
    }

    public static function otherRequests(): array
    {
        return [
            ['quantos processos tenho?'],
            ['Regista uma nota na lead PS 0076: cliente contactado por telefone'],
            ['Envia um email ao cliente da lead PS 0076'],
            ['como faço para ver os meus processos?'],
            // a1/a2 #1622 (t44, t43): an SMS told, received or quoted is not a send request.
            ['Regista uma nota na lead PS 0076: liguei e mandei-lhe um SMS do meu telemóvel'],
            ['O cliente não responde a SMS nem a emails, marco a lead como perdida?'],
            ['O cliente recebeu um SMS do banco com a aprovação'],
            ['Regista uma nota: o cliente respondeu por SMS que aceita'],
            ['O cliente disse que não recebeu o SMS da Real Vida'],
            ['Regista uma nota: o cliente pediu para lhe mandar um SMS'],
            ['O SMS foi enviado?'],
            // LF-1945: another channel named (t44, t43 #1622): the general rule handles it, the email half survives.
            ['Envia um email e um SMS ao cliente'],
            ['manda-lhe um email, ele não lê SMS'],
            ['Podes mandar um email em vez de sms ao titular?'],
            ['Envia uma mensagem por WhatsApp ao cliente, ele não lê SMS'],
            ['Envia um e-mail ao cliente a confirmar o SMS que recebeu'],
            ['Envia um SMS e um email ao cliente a dizer que a proposta está pronta'],
            ['Manda uma SMS ou um WhatsApp à Ana, o que for mais rápido'],
            // LF-1945: SMS as a read criterion, not the thing sent (Francisco #1622).
            ['Manda-me a lista dos clientes que pediram contacto por SMS'],
            ['Envia-me quantos clientes preferem contacto por SMS'],
            ['Quais os clientes que pediram para ser contactados por SMS?'],
            ['Envia a lista dos clientes que pediram contacto por SMS'],
            // t43 probe: told / note.
            ['Enviei um SMS ao cliente ontem, regista'],
            ['Regista uma nota: liguei e mandei SMS'],
            ['Adiciona uma nota à lead: enviar SMS amanhã'],
        ];
    }

    #[DataProvider('smsRequests')]
    public function test_an_sms_request_gets_the_hint(string $text): void
    {
        $this->assertSame(MidaSystemPrompt::SMS_REQUEST_HINT, MidaSystemPrompt::impossibleRequestHint($text));
    }

    #[DataProvider('otherRequests')]
    public function test_other_requests_get_no_hint(string $text): void
    {
        $this->assertNull(MidaSystemPrompt::impossibleRequestHint($text));
    }

    public function test_the_hint_ends_the_answer_and_forbids_the_note(): void
    {
        $hint = MidaSystemPrompt::SMS_REQUEST_HINT;

        $this->assertStringContainsString('não envia SMS em ecrã nenhum', $hint);
        $this->assertStringContainsString('termine aí', $hint);
        $this->assertStringContainsString('nem registar uma nota', $hint);
        $this->assertStringContainsString('«se quiser, posso…»', $hint);
        $this->assertStringContainsString('não pré-visualize nenhuma escrita', $hint);
    }

    /** Francisco's own sentence: the provider's first call ends with the hint, after the question. */
    public function test_the_turn_of_franciscos_sentence_carries_the_hint_last(): void
    {
        $messages = $this->firstCallMessages('Envia um SMS ao cliente da lead PS 0076 a dizer que a proposta está pronta');

        $this->assertStringContainsString(MidaSystemPrompt::IMPOSSIBLE_REQUEST_RULE, $messages[0]['content'], 'a regra do LF-1930 no prompt');
        $this->assertSame(['role' => 'system', 'content' => MidaSystemPrompt::SMS_REQUEST_HINT], end($messages));
    }

    public function test_a_note_request_turn_carries_no_sms_hint(): void
    {
        $messages = $this->firstCallMessages('Regista uma nota na lead PS 0076: cliente contactado por telefone');

        $this->assertNotContains(MidaSystemPrompt::SMS_REQUEST_HINT, array_column($messages, 'content'));
    }

    /** O que o fornecedor recebe no 1.º pedido do turno. */
    private function firstCallMessages(string $text): array
    {
        $user = $this->staff('CEO', 'sms-hint@synthetic.test');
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

                return ['content' => 'A plataforma não envia SMS.', 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
            }
        };
        $this->app->instance(MidaProvider::class, $provider);
        app(MidaChatService::class)->send($chat, $user, $text);

        return $provider->inputs[0];
    }
}
