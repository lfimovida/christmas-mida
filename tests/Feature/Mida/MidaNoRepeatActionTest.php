<?php

namespace Tests\Feature\Mida;

use App\Models\Lead;
use App\Models\MidaConversation;
use App\Models\MidaMessage;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaNavigation;
use App\Services\Mida\MidaPageContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

/**
 * LF-100712 — a Mida repetia a última ação (abria outra vez o formulário «Nova
 * lead») quando a pergunta seguinte era só uma consulta (DEV, conversa 443).
 *
 * Três camadas, cada uma presa aqui:
 *  • o turno de ação guarda uma marca (ferramenta + rótulo, nunca valores) e o
 *    histórico repõe-no como ação concluída, não como «A abrir…» solto;
 *  • o prompt e o bloco da página deixam de mandar abrir sem pedido atual;
 *  • o servidor recusa open_page/navigate_platform numa mensagem que não pede
 *    para abrir nada, e o ciclo segue para a ferramenta de consulta.
 */
class MidaNoRepeatActionTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private const OPEN_FORM = 'Abre-me o formulário de nova lead já preenchido com Rui Sintético, 912345678, rui@cliente.test';

    private const COUNT_QUESTION = 'Quantos processos de crédito tenho na etapa Banco Selecionado? É só uma consulta.';

    private const PREFILL = ['name' => 'Rui Sintético', 'phone' => '912345678', 'email' => 'rui@cliente.test'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['process_email.enabled' => false, 'services.mida.platform_actions_enabled' => true]);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
    }

    private function send(User $user, MidaFakeProvider $provider, MidaConversation $conversation, string $text): MidaMessage
    {
        $this->app->instance(MidaProvider::class, $provider);
        $this->actingAs($user);

        return app(MidaChatService::class)->send($conversation->fresh(), $user, $text, ['shown_message_id' => null, 'voice' => false, 'page' => ['path' => '/leads']]);
    }

    private function conversation(User $user): MidaConversation
    {
        return MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
    }

    /** As mensagens de histórico (user/assistant) enviadas num turno do fornecedor. */
    private function history(MidaFakeProvider $provider, int $turn): array
    {
        return array_values(array_filter($provider->request($turn)['messages'], fn ($m) => in_array($m['role'] ?? null, ['user', 'assistant'], true) && ! isset($m['tool_calls'])));
    }

    // ------------------------------------------------- a) marca + histórico

    public function test_the_conversation_443_scenario_never_opens_the_form_again(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-443@synthetic.test');
        $conversation = $this->conversation($ceo);
        $provider = (new MidaFakeProvider)
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL])
            // 2.º turno: o modelo fraco repete o open_page; o servidor recusa e
            // a chamada seguinte (a contagem) corre.
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL], 'call_2')
            ->willCallTool('get_process_pipeline_counts', [], 'call_3')
            ->alwaysAnswers('Não tem processos nessa etapa.');

        $first = $this->send($ceo, $provider, $conversation, self::OPEN_FORM);
        $this->assertSame('A abrir o formulário «Nova lead»…', $first->content, 'o que o utilizador vê não muda');
        $this->assertNotNull($first->navigation);

        $second = $this->send($ceo, $provider, $conversation, self::COUNT_QUESTION);

        $this->assertNull($second->navigation, 'a pergunta de contagem não abre nada');
        $this->assertStringNotContainsString('A abrir', (string) $second->content);
        $refusal = $provider->toolResults(2);
        $this->assertCount(1, $refusal);
        $this->assertStringContainsString('não pediu para abrir nenhuma página nesta mensagem', $refusal[0]['error']);
        $this->assertSame(0, Lead::count());

        // O histórico do 2.º turno: a ação marcada como concluída, sem o «A abrir…» solto.
        $assistant = array_values(array_filter($this->history($provider, 1), fn ($m) => $m['role'] === 'assistant'));
        $this->assertCount(1, $assistant);
        $this->assertStringContainsString('[Ação concluída num pedido anterior: abri o formulário «Nova lead» para o utilizador rever. Já está feito; não repetir.]', $assistant[0]['content']);
        $this->assertStringNotContainsString('A abrir', $assistant[0]['content']);
    }

    public function test_the_count_tool_runs_after_the_refused_open_page(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-count@synthetic.test');
        $conversation = $this->conversation($ceo);
        $provider = (new MidaFakeProvider)
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL])
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL], 'call_2')
            ->willCallTool('get_process_pipeline_counts', [], 'call_3')
            ->alwaysAnswers('Não tem processos nessa etapa.');
        $this->send($ceo, $provider, $conversation, self::OPEN_FORM);

        $answer = $this->send($ceo, $provider, $conversation, self::COUNT_QUESTION);

        // Turno 3 do fornecedor (0-based): já leva o resultado da contagem, que não é a recusa.
        $results = $provider->toolResults(3);
        $this->assertCount(2, $results, 'a recusa do open_page e o resultado da contagem');
        $this->assertArrayHasKey('error', $results[0]);
        $this->assertFalse(isset($results[1]['error']) && str_contains((string) $results[1]['error'], 'não pediu para abrir'));
        $this->assertNull($answer->navigation);
    }

    public function test_the_marker_holds_the_label_and_never_the_prefilled_values(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-values@synthetic.test');
        $provider = (new MidaFakeProvider)->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL]);

        $answer = $this->send($ceo, $provider, $this->conversation($ceo), self::OPEN_FORM);

        $row = MidaMessage::findOrFail($answer->id);
        $this->assertSame(['tool' => 'open_page', 'label' => 'o formulário «Nova lead»'], $row->tool_calls['action_done']);
        $stored = (string) DB::table('mida_messages')->where('id', $answer->id)->value('tool_calls');
        foreach (self::PREFILL as $value) {
            $this->assertStringNotContainsString($value, $stored);
            $this->assertStringNotContainsString(json_encode($value), $stored);
        }
    }

    public function test_an_opened_record_is_marked_without_its_reference(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-record@synthetic.test');
        [$process] = $this->creditProcess($ceo, 'LFS.10.971');
        $provider = (new MidaFakeProvider)->willCallTool('open_page', ['record_type' => 'process', 'record_id' => $process->id]);

        $answer = $this->send($ceo, $provider, $this->conversation($ceo), 'Abre-me o processo da Joana Martins');

        $this->assertSame('A abrir o processo «LFS.10.971»…', $answer->content);
        $row = MidaMessage::findOrFail($answer->id);
        $this->assertSame(['tool' => 'open_page', 'label' => 'o processo'], $row->tool_calls['action_done']);
        $this->assertStringNotContainsString('LFS.10.971', json_encode($row->tool_calls, JSON_UNESCAPED_UNICODE));
    }

    public function test_an_explicit_command_is_marked_and_replayed_as_done(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-command@synthetic.test');
        $conversation = $this->conversation($ceo);
        $provider = (new MidaFakeProvider)->alwaysAnswers('Tem 3 notificações.');

        $first = $this->send($ceo, $provider, $conversation, 'abre o calendário');
        $this->assertSame('A abrir o calendário…', $first->content);
        $this->assertSame(['tool' => 'navigate_platform', 'label' => 'o calendário'], MidaMessage::findOrFail($first->id)->tool_calls['action_done']);

        $this->send($ceo, $provider, $conversation, 'Quantas notificações tenho por ler?');
        $assistant = array_values(array_filter($this->history($provider, 0), fn ($m) => $m['role'] === 'assistant'));
        $this->assertSame(['[Ação concluída num pedido anterior: abri o calendário. Já está feito; não repetir.]'], array_column($assistant, 'content'));
    }

    public function test_an_old_row_without_the_marker_is_replayed_as_before(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-legacy@synthetic.test');
        $conversation = $this->conversation($ceo);
        $meta = ['memory_ids' => [], 'memory_versions' => [], 'untrusted_content' => false];
        $conversation->messages()->create(['role' => 'user', 'content' => 'abre o calendário', 'tool_calls' => $meta]);
        $conversation->messages()->create(['role' => 'assistant', 'content' => 'A abrir o calendário…', 'tokens_used' => 0, 'tool_calls' => $meta]);
        $provider = (new MidaFakeProvider)->willAnswer('Tem 3 notificações.');

        $this->send($ceo, $provider, $conversation, 'Quantas notificações tenho por ler?');

        $history = $this->history($provider, 0);
        $this->assertSame('A abrir o calendário…', $history[1]['content']);
        $this->assertStringNotContainsString('[Ação concluída', json_encode($history, JSON_UNESCAPED_UNICODE));
    }

    // ---------------------------------------------- d) a guarda do servidor

    public function test_the_guard_lets_the_legitimate_requests_through(): void
    {
        $navigation = app(MidaNavigation::class);
        $form = ['form' => 'lead_create'];
        foreach ([
            self::OPEN_FORM,
            'Prepara-me uma lead para o Rui, rui@cliente.test',
            'Nova lead: Rui Sintético, 912345678',
            'sim, abre',
            'sim',
            'Pode ser.',
            'ok, por favor',
            'Mostra-me a ficha da lead',
        ] as $text) {
            $this->assertTrue($navigation->actionAsked('open_page', $form, $text), $text);
        }
        foreach ([
            ['leva-me aos processos', 'processes'],
            ['Podes levar-me até aos documentos?', 'documents'],
            ['Quero ver o meu recibo de setembro de 2026', 'monthly_receipts'],
            ['quero saber o total do meu recibo', 'monthly_receipts'],
            ['as minhas comissões de outubro', 'commissions'],
            ['leva-me lá', 'calendar'],
            ['sim, vamos', 'calendar'],
        ] as [$text, $destination]) {
            $this->assertTrue($navigation->actionAsked('navigate_platform', ['destination' => $destination], $text), $text);
        }
    }

    public function test_the_guard_refuses_a_question_that_asks_to_open_nothing(): void
    {
        $navigation = app(MidaNavigation::class);
        foreach ([
            self::COUNT_QUESTION,
            'Quanto é isso?',
            'Qual é o estado da lead do Rui?',
            'E quantas leads novas tenho esta semana?',
        ] as $text) {
            $this->assertFalse($navigation->actionAsked('open_page', ['form' => 'lead_create'], $text), $text);
            $this->assertFalse($navigation->actionAsked('navigate_platform', ['destination' => 'processes'], $text), $text);
        }
    }

    public function test_a_short_yes_to_midas_own_offer_still_opens_the_form(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-yes@synthetic.test');
        $conversation = $this->conversation($ceo);
        $provider = (new MidaFakeProvider)
            ->willAnswer('Quer que abra o formulário «Nova lead» já preenchido com o Rui?')
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL]);

        $this->send($ceo, $provider, $conversation, 'Tenho um cliente novo, o Rui Sintético, 912345678');
        $answer = $this->send($ceo, $provider, $conversation, 'sim, abre');

        $this->assertSame('A abrir o formulário «Nova lead»…', $answer->content);
        $this->assertSame(self::PREFILL, $answer->navigation['prefill']['values']);
    }

    // ------------------------------------------------ b/c) prompt e página

    public function test_the_page_block_offers_open_page_only_for_a_current_request(): void
    {
        $block = MidaPageContext::promptBlock(['route' => 'leads.index', 'record' => null]);

        $this->assertStringContainsString('- O utilizador está na página «o Centro de Leads».', $block);
        $this->assertStringContainsString('só se o pedido atual pedir um formulário', $block);
        $this->assertStringContainsString('numa pergunta ou consulta responda sem abrir nada', $block);
        $this->assertStringNotContainsString('ao detalhe de um registo use open_page', $block);
    }

    public function test_page_names_follow_the_catalogue_style(): void
    {
        $this->assertSame('o Centro de Leads', MidaPageContext::pageName('leads.index'));
        $this->assertSame('os processos de crédito', MidaPageContext::pageName('processes'));
        $this->assertSame('o calendário', MidaPageContext::pageName('calendar'));
        $this->assertNull(MidaPageContext::pageName('nao.existe'));
    }
}
