<?php

namespace Tests\Feature\Mida;

use App\Models\Lead;
use App\Models\MidaConversation;
use App\Models\MidaMessage;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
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
 *  • o servidor recusa só a repetição exata da ação anterior (mesma
 *    ferramenta, mesmo alvo, sem pedido de reabrir nem valor novo), e o ciclo
 *    segue para a ferramenta de consulta.
 */
class MidaNoRepeatActionTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private const OPEN_FORM = 'Abre-me o formulário de nova lead já preenchido com Rui Sintético, 912345678, rui@cliente.test';

    private const COUNT_QUESTION = 'Quantos processos de crédito tenho na etapa Banco Selecionado? É só uma consulta.';

    private const FORM_OPEN = ['path' => '/leads', 'record' => null, 'open_form' => 'lead_create'];

    private const FORM_CLOSED = ['path' => '/leads', 'record' => null];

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

    /**
     * Por omissão a pessoa está em /leads com o formulário «Nova lead» aberto
     * (o estado logo a seguir ao open_page); os casos de «saiu / fechou»
     * passam o seu contexto.
     */
    private function send(User $user, MidaFakeProvider $provider, MidaConversation $conversation, string $text, ?array $page = self::FORM_OPEN): MidaMessage
    {
        $this->app->instance(MidaProvider::class, $provider);
        $this->actingAs($user);

        return app(MidaChatService::class)->send($conversation->fresh(), $user, $text, ['shown_message_id' => null, 'voice' => false, 'page' => $page]);
    }

    private function conversation(User $user): MidaConversation
    {
        return MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
    }

    /** A marca sem o args_hash, depois de verificar que é um HMAC-SHA256 em hex. */
    private function marker(array $done): array
    {
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $done['args_hash'] ?? '');
        unset($done['args_hash']);

        return $done;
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
        $this->assertStringContainsString('já foi feita na mensagem anterior', $refusal[0]['error']);
        $this->assertStringNotContainsString('Rui', $refusal[0]['error']);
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
        $this->assertSame(['tool' => 'open_page', 'target' => 'form:lead_create', 'label' => 'o formulário «Nova lead»', 'confirmation' => true], $this->marker($row->tool_calls['action_done']));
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
        $this->assertSame(['tool' => 'open_page', 'target' => 'record:process', 'label' => 'o processo', 'confirmation' => true], $this->marker($row->tool_calls['action_done']));
        $this->assertStringNotContainsString('LFS.10.971', json_encode($row->tool_calls, JSON_UNESCAPED_UNICODE));
    }

    public function test_an_explicit_command_is_marked_and_replayed_as_done(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-command@synthetic.test');
        $conversation = $this->conversation($ceo);
        $provider = (new MidaFakeProvider)->alwaysAnswers('Não tem notificações por ler.');

        $first = $this->send($ceo, $provider, $conversation, 'abre o calendário');
        $this->assertSame('A abrir o calendário…', $first->content);
        $this->assertSame(['tool' => 'navigate_platform', 'target' => 'destination:calendar', 'label' => 'o calendário', 'confirmation' => true], $this->marker(MidaMessage::findOrFail($first->id)->tool_calls['action_done']));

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
        $provider = (new MidaFakeProvider)->willAnswer('Não tem notificações por ler.');

        $this->send($ceo, $provider, $conversation, 'Quantas notificações tenho por ler?');

        $history = $this->history($provider, 0);
        $this->assertSame('A abrir o calendário…', $history[1]['content']);
        $this->assertStringNotContainsString('[Ação concluída', json_encode($history, JSON_UNESCAPED_UNICODE));
    }

    // ---------------------------------------------- d) a guarda do servidor

    /** Abre o formulário no 1.º turno e devolve a conversa. */
    private function formOpened(User $ceo, MidaFakeProvider $provider): MidaConversation
    {
        $conversation = $this->conversation($ceo);
        $provider->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL]);
        $this->assertNotNull($this->send($ceo, $provider, $conversation, self::OPEN_FORM)->navigation);

        return $conversation;
    }

    public function test_ok_thanks_after_the_form_opened_does_not_open_it_again(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-thanks@synthetic.test');
        $provider = new MidaFakeProvider;
        $conversation = $this->formOpened($ceo, $provider);
        $provider->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL], 'call_2')
            ->alwaysAnswers('De nada!');

        $answer = $this->send($ceo, $provider, $conversation, 'ok obrigado');

        $this->assertNull($answer->navigation);
        $this->assertSame('De nada!', $answer->content);
    }

    public function test_a_correction_with_a_new_phone_reopens_the_form(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-fix@synthetic.test');
        $provider = new MidaFakeProvider;
        $conversation = $this->formOpened($ceo, $provider);
        $prefill = ['phone' => '913333333'] + self::PREFILL;
        $provider->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => $prefill], 'call_2');

        $answer = $this->send($ceo, $provider, $conversation, 'Muda o telefone para 913 333 333');

        $this->assertSame('913333333', $answer->navigation['prefill']['values']['phone']);
    }

    public function test_an_explicit_reopen_is_allowed(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-again@synthetic.test');
        $provider = new MidaFakeProvider;
        $conversation = $this->formOpened($ceo, $provider);
        $provider->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL], 'call_2');

        $answer = $this->send($ceo, $provider, $conversation, 'Fechei sem querer, abre outra vez o formulário');

        $this->assertSame('A abrir o formulário «Nova lead»…', $answer->content);
        $this->assertNotNull($answer->navigation);
    }

    public function test_a_different_target_right_after_an_action_is_allowed(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-other@synthetic.test');
        [$process] = $this->creditProcess($ceo, 'LFS.10.972');
        $provider = new MidaFakeProvider;
        $conversation = $this->formOpened($ceo, $provider);

        $provider->willCallTool('navigate_platform', ['destination' => 'calendar'], 'call_2');
        $calendar = $this->send($ceo, $provider, $conversation, 'agora leva-me ao calendário');
        $this->assertSame('/calendario', $calendar->navigation['url']);

        $provider->willCallTool('open_page', ['record_type' => 'process', 'record_id' => $process->id], 'call_3');
        $record = $this->send($ceo, $provider, $conversation, 'processo '.$process->id);
        $this->assertSame('A abrir o processo «LFS.10.972»…', $record->content);
    }

    public function test_a_slot_answer_to_midas_question_opens_the_form(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-slot@synthetic.test');
        $conversation = $this->conversation($ceo);
        // O 1.º turno abriu o formulário só com o nome e a Mida pediu o telefone;
        // a resposta muda os argumentos, por isso reabre.
        $provider = (new MidaFakeProvider)
            ->willCallToolAfterSaying('Qual é o telefone do Rui?', 'open_page', ['form' => 'lead_create', 'prefill' => ['name' => 'Rui Sintético']])
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => ['name' => 'Rui Sintético', 'phone' => '912345678']], 'call_2');

        $first = $this->send($ceo, $provider, $conversation, 'Prepara-me uma lead para o Rui Sintético');
        $this->assertNotNull($first->navigation);
        $answer = $this->send($ceo, $provider, $conversation, 'O telefone é 912345678');

        $this->assertSame(['name' => 'Rui Sintético', 'phone' => '912345678'], $answer->navigation['prefill']['values']);
    }

    public function test_a_second_repeat_in_the_same_turn_ends_with_a_server_sentence(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-twice@synthetic.test');
        $provider = new MidaFakeProvider;
        $conversation = $this->formOpened($ceo, $provider);
        $logged = [];
        \Illuminate\Support\Facades\Log::spy();
        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical'] as $level) {
            \Illuminate\Support\Facades\Log::shouldReceive($level)->andReturnUsing(function ($message, $context = []) use (&$logged) {
                $logged[] = ['message' => $message, 'context' => $context];
            });
        }
        $provider->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL], 'call_2')
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL], 'call_3')
            ->alwaysAnswers('NUNCA_CHAMADO');

        $answer = $this->send($ceo, $provider, $conversation, self::COUNT_QUESTION);

        $this->assertSame('O formulário «Nova lead» já está aberto. Em que posso ajudar?', $answer->content);
        $this->assertNull($answer->navigation);
        $this->assertSame(3, $provider->turns(), 'um turno no 1.º pedido, dois no 2.º: sem gastar as iterações');
        $turns = array_values(array_filter($logged, fn ($l) => $l['message'] === 'Mida turn telemetry'));
        $last = end($turns)['context'];
        $this->assertSame(['repeat_action', 'repeat_action'], array_column($last['tool_calls'], 'refused'));
        $this->assertStringNotContainsString('Rui', json_encode($last, JSON_UNESCAPED_UNICODE));
    }

    public function test_a_different_record_of_the_same_type_is_allowed(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-records@synthetic.test');
        [$first] = $this->creditProcess($ceo, 'LFS.10.973');
        [$second] = $this->creditProcess($ceo, 'LFS.10.974', 'Rita Matos', '245678921');
        $conversation = $this->conversation($ceo);
        $provider = (new MidaFakeProvider)
            ->willCallTool('open_page', ['record_type' => 'process', 'record_id' => $first->id])
            ->willCallTool('open_page', ['record_type' => 'process', 'record_id' => $second->id], 'call_2');

        $this->send($ceo, $provider, $conversation, 'processo '.$first->id);
        $answer = $this->send($ceo, $provider, $conversation, 'e o LFS.10.974?');

        $this->assertSame('A abrir o processo «LFS.10.974»…', $answer->content);
    }

    public function test_a_different_month_is_allowed_and_the_same_one_refused_with_a_plural_sentence(): void
    {
        $ceo = $this->staff('Consultant', 'norepeat-month@synthetic.test');
        $conversation = $this->conversation($ceo);
        $provider = (new MidaFakeProvider)
            ->willCallTool('navigate_platform', ['destination' => 'monthly_receipts', 'month' => 11, 'year' => 2026])
            ->willCallTool('navigate_platform', ['destination' => 'monthly_receipts', 'month' => 10, 'year' => 2026], 'call_2')
            ->willCallTool('navigate_platform', ['destination' => 'monthly_receipts', 'month' => 10, 'year' => 2026], 'call_3')
            ->willCallTool('navigate_platform', ['destination' => 'monthly_receipts', 'month' => '10', 'year' => 2026], 'call_4');

        $this->assertNotNull($this->send($ceo, $provider, $conversation, 'Quero ver o meu recibo de novembro')->navigation);
        $october = $this->send($ceo, $provider, $conversation, 'E o de outubro?');
        $this->assertStringContainsString('month=10', $october->navigation['url']);

        // «Ver todos os meses»: /comissoes sem filtro — o recibo de outubro já não está no ecrã.
        $provider->willCallTool('navigate_platform', ['destination' => 'monthly_receipts', 'month' => 10, 'year' => 2026], 'call_all');
        $all = $this->send($ceo, $provider, $conversation, 'Mostra-me só o recibo de outubro', ['path' => '/comissoes']);
        $this->assertStringContainsString('month=10', $all->navigation['url']);

        $again = $this->send($ceo, $provider, $conversation, 'E quanto recebi nesse mês?', ['path' => '/comissoes', 'query' => ['month' => 10, 'year' => 2026]]);
        $this->assertNull($again->navigation);
        $this->assertSame('Os recibos do mês já estão abertos. Em que posso ajudar?', $again->content);
    }

    public function test_corrections_that_change_the_arguments_reopen_the_form(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-corrections@synthetic.test');
        $provider = new MidaFakeProvider;
        $conversation = $this->formOpened($ceo, $provider);
        $withoutEmail = self::PREFILL;
        unset($withoutEmail['email']);
        $renamed = ['name' => 'Rui Sousa'] + $withoutEmail;
        $provider->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => $withoutEmail], 'call_2')
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => $renamed], 'call_3');

        $removed = $this->send($ceo, $provider, $conversation, 'Tira o email, ele não tem.');
        $this->assertSame($withoutEmail, $removed->navigation['prefill']['values']);
        $changed = $this->send($ceo, $provider, $conversation, 'o apelido é Sousa');
        $this->assertSame('Rui Sousa', $changed->navigation['prefill']['values']['name']);
    }

    public function test_the_same_phone_in_another_format_is_still_a_repeat(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-phone@synthetic.test');
        $provider = new MidaFakeProvider;
        $conversation = $this->formOpened($ceo, $provider);
        $provider->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => ['phone' => '+351 912.345-678', 'name' => ' Rui  Sintético '] + self::PREFILL], 'call_2')
            ->alwaysAnswers('Está tudo no formulário.');

        $answer = $this->send($ceo, $provider, $conversation, 'Está bem assim?');

        $this->assertNull($answer->navigation);
    }

    public function test_questions_that_only_look_like_requests_are_refused(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-show@synthetic.test');
        $provider = new MidaFakeProvider;
        $conversation = $this->conversation($ceo);
        $prefill = ['interest' => 'seguro'] + self::PREFILL;
        $provider->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => $prefill]);
        $this->assertSame('seguro', $this->send($ceo, $provider, $conversation, self::OPEN_FORM.', interesse seguro')->navigation['prefill']['values']['interest']);

        foreach (['Mostra-me quantos processos tenho na etapa Banco Selecionado', 'quantos processos de seguro tenho?', 'Vamos ver: quantos processos tenho?'] as $i => $text) {
            $provider->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => $prefill], 'call_r'.$i)
                ->willAnswer('Tem 0.');
            $this->assertNull($this->send($ceo, $provider, $conversation, $text)->navigation, $text);
        }
    }

    public function test_a_repeat_two_turns_later_after_a_refused_turn_is_still_refused(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-n2@synthetic.test');
        $provider = new MidaFakeProvider;
        $conversation = $this->formOpened($ceo, $provider);
        $provider->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL], 'call_2')
            ->willAnswer('Não tem processos nessa etapa.')
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL], 'call_3')
            ->willAnswer('Não tem notificações por ler.');

        $this->assertNull($this->send($ceo, $provider, $conversation, self::COUNT_QUESTION)->navigation);
        $later = $this->send($ceo, $provider, $conversation, 'E notificações por ler?');

        $this->assertNull($later->navigation);
        $this->assertSame('Não tem notificações por ler.', $later->content);
    }

    public function test_a_withdrawal_removes_the_fingerprint_of_an_opened_process(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-rgpd@synthetic.test');
        [$process, , $consent] = $this->creditProcess($ceo, 'LFS.10.975');
        $provider = (new MidaFakeProvider)->willCallTool('open_page', ['record_type' => 'process', 'record_id' => $process->id]);
        $answer = $this->send($ceo, $provider, $this->conversation($ceo), 'Abre-me o processo da Joana Martins');
        $this->assertArrayHasKey('args_hash', MidaMessage::findOrFail($answer->id)->tool_calls['action_done']);

        $this->assertSame(\App\Services\RgpdConsentWithdrawalService::RESULT_OK,
            \App\Services\RgpdConsentWithdrawalService::withdraw($consent, '245678913', \Illuminate\Http\Request::create('/', 'POST')));
        $this->assertSame('fragments', DB::table('mida_messages')->where('id', $answer->id)->value('content_format'));

        $meta = json_decode((string) DB::table('mida_messages')->where('id', $answer->id)->value('tool_calls'), true) ?? [];
        $this->assertArrayNotHasKey('args_hash', $meta['action_done'] ?? []);
    }

    /**
     * L1 (revisão t44, corrigido 17/11): a retirada que tira os recibos de uma
     * lead de uma resposta em fragmentos tira também a impressão da ação dessa
     * resposta (o HMAC do prefill pode levar o nome e o telefone da lead). A
     * marca fica, sem valores.
     */
    public function test_a_lead_purge_removes_the_fingerprint_of_a_fragment_answer(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-l1@synthetic.test');
        $conversation = $this->conversation($ceo);
        $receipt = \Illuminate\Support\Facades\Crypt::encryptString(json_encode(['lead_ids' => [4242]]));
        $done = ['tool' => 'open_page', 'target' => 'form:lead_create', 'label' => 'o formulário «Nova lead»', 'confirmation' => true, 'args_hash' => str_repeat('a', 64)];
        $id = DB::table('mida_messages')->insertGetId(['conversation_id' => $conversation->id, 'role' => 'assistant', 'content' => null,
            'content_format' => 'fragments', 'tokens_used' => 0, 'created_at' => now(), 'updated_at' => now(),
            'tool_calls' => json_encode(['tool_evidence' => [$receipt], 'tool_lead_ids' => [4242], 'action_done' => $done])]);

        app(\App\Services\Mida\MidaFragmentStore::class)->purgeLeadEvidence([$id], [4242]);

        $meta = json_decode((string) DB::table('mida_messages')->where('id', $id)->value('tool_calls'), true);
        $this->assertSame([], $meta['tool_evidence']);
        unset($done['args_hash']);
        $this->assertSame($done, $meta['action_done']);
    }

    // ------------------------- o alvo ainda está à frente da pessoa? (round 4)

    public function test_going_back_to_a_page_the_user_left_is_allowed_and_staying_is_refused(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-back@synthetic.test');
        $conversation = $this->conversation($ceo);
        $calendar = ['destination' => 'calendar'];
        $provider = (new MidaFakeProvider)
            ->willCallTool('navigate_platform', $calendar)
            ->willAnswer('Não tem notificações por ler.')
            ->willCallTool('navigate_platform', $calendar, 'call_2')
            ->willCallTool('navigate_platform', $calendar, 'call_3')
            ->willCallTool('navigate_platform', $calendar, 'call_4')
            ->willCallTool('navigate_platform', $calendar, 'call_5');

        $this->assertNotNull($this->send($ceo, $provider, $conversation, 'leva-me ao calendário', self::FORM_CLOSED)->navigation);
        $this->send($ceo, $provider, $conversation, 'quantas notificações tenho?', ['path' => '/calendario']);
        // Agora está em /leads: voltar ao calendário passa, sem lista de verbos.
        $this->assertNotNull($this->send($ceo, $provider, $conversation, 'leva-me outra vez ao calendário', self::FORM_CLOSED)->navigation);
        $this->assertNotNull($this->send($ceo, $provider, $conversation, 'quero ir ao calendário', self::FORM_CLOSED)->navigation);
        // Ainda no calendário: o mesmo pedido é repetição.
        $provider->alwaysAnswers('Já está no calendário.');
        $this->assertNull($this->send($ceo, $provider, $conversation, 'leva-me ao calendário', ['path' => '/calendario'])->navigation);
    }

    public function test_a_filtered_page_is_not_the_page_mida_opened(): void
    {
        $ceo = $this->staff('Consultant', 'norepeat-filtered@synthetic.test');
        $conversation = $this->conversation($ceo);
        $documents = ['destination' => 'documents'];
        $provider = (new MidaFakeProvider)
            ->willCallTool('navigate_platform', $documents)
            ->willCallTool('navigate_platform', $documents, 'call_2')
            ->willCallTool('navigate_platform', $documents, 'call_3')
            ->alwaysAnswers('Já está nos documentos.');

        $this->assertNotNull($this->send($ceo, $provider, $conversation, 'leva-me aos documentos', self::FORM_CLOSED)->navigation);
        // Filtrou a página (pesquisa): «mostra-me todos» volta à página sem filtro.
        $this->assertNotNull($this->send($ceo, $provider, $conversation, 'mostra-me todos os documentos', ['path' => '/documentos', 'other_query' => true])->navigation);
        // Sem filtro, a mesma chamada é repetição.
        $this->assertNull($this->send($ceo, $provider, $conversation, 'mostra-me todos os documentos', ['path' => '/documentos'])->navigation);
    }

    public function test_a_closed_form_reopens_without_a_reopen_verb(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-closed@synthetic.test');
        $provider = new MidaFakeProvider;
        $conversation = $this->formOpened($ceo, $provider);
        $provider->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL], 'call_2')
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL], 'call_3');

        $this->assertNotNull($this->send($ceo, $provider, $conversation, 'Fechei sem querer, mostra outra vez', self::FORM_CLOSED)->navigation);
        $this->assertNotNull($this->send($ceo, $provider, $conversation, 'volta ao formulário', self::FORM_CLOSED)->navigation);
    }

    public function test_an_unknown_page_context_fails_open(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-unknown@synthetic.test');
        $provider = new MidaFakeProvider;
        $conversation = $this->formOpened($ceo, $provider);
        $provider->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL], 'call_2')
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL], 'call_3');

        $this->assertNotNull($this->send($ceo, $provider, $conversation, self::COUNT_QUESTION, null)->navigation, 'sem contexto de página');
        $this->assertNotNull($this->send($ceo, $provider, $conversation, self::COUNT_QUESTION, ['path' => '/leads', 'open_form' => 'formulario_inventado'])->navigation, 'formulário fora do catálogo');
    }

    public function test_case_accents_country_codes_and_other_numbers_are_real_differences(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-canon@synthetic.test');
        $conversation = $this->conversation($ceo);
        $base = ['name' => 'Maria Conceicao', 'phone' => '+351 912 345 678', 'notes' => 'NIF 245678913'];
        $provider = (new MidaFakeProvider)
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => $base])
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => ['name' => 'Maria Conceição'] + $base], 'call_2')
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => ['name' => 'Maria Conceição', 'phone' => '+34 912 345 678'] + $base], 'call_3')
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => ['name' => 'Maria Conceição', 'phone' => '+34 912 345 678', 'notes' => 'NIF 145678913'] + $base], 'call_4')
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => ['name' => ' Maria  Conceição ', 'phone' => '+34 912 345 678', 'notes' => 'NIF 145678913'] + $base], 'call_5')
            ->alwaysAnswers('Está aberto.');

        $this->assertNotNull($this->send($ceo, $provider, $conversation, 'Prepara a lead da Maria')->navigation);
        $this->assertSame('Maria Conceição', $this->send($ceo, $provider, $conversation, 'É Conceição, com cedilha e til')->navigation['prefill']['values']['name']);
        $this->assertSame('+34 912 345 678', $this->send($ceo, $provider, $conversation, 'O indicativo é de Espanha')->navigation['prefill']['values']['phone']);
        $this->assertNotNull($this->send($ceo, $provider, $conversation, 'O NIF começa por 1')->navigation);
        // Só espaços a mais: a mesma chamada, com o formulário aberto → recusada.
        $this->assertNull($this->send($ceo, $provider, $conversation, 'Está certo?')->navigation);
    }

    public function test_the_user_row_never_carries_the_action_marker(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-userrow@synthetic.test');
        $provider = (new MidaFakeProvider)->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL]);
        $answer = $this->send($ceo, $provider, $this->conversation($ceo), self::OPEN_FORM, self::FORM_CLOSED);

        $user = MidaMessage::where('conversation_id', $answer->conversation_id)->where('role', 'user')->sole();
        $this->assertArrayNotHasKey('action_done', (array) $user->tool_calls);
    }

    public function test_a_new_action_retires_the_older_fingerprints(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-retire@synthetic.test');
        $provider = new MidaFakeProvider;
        $conversation = $this->formOpened($ceo, $provider);
        $first = MidaMessage::where('conversation_id', $conversation->id)->where('role', 'assistant')->sole();
        $this->assertArrayHasKey('args_hash', $first->tool_calls['action_done']);

        $provider->willCallTool('navigate_platform', ['destination' => 'calendar'], 'call_2');
        $this->send($ceo, $provider, $conversation, 'agora leva-me ao calendário');

        $this->assertArrayNotHasKey('args_hash', $first->fresh()->tool_calls['action_done']);
        $this->assertSame('form:lead_create', $first->fresh()->tool_calls['action_done']['target'], 'a marca fica');
    }

    /**
     * Revisão independente F1: a retirada RGPD que termina enquanto uma ação nova
     * retira as impressões antigas nunca é desfeita. Com ler-e-regravar, a cópia
     * lida antes da retirada repunha o recibo do list_leads e o tool_lead_ids da
     * lead retirada. O gancho põe a retirada logo a seguir a essa leitura; sem
     * leitura (instrução atómica) não dispara, e a retirada corre no fim.
     */
    public function test_a_withdrawal_during_the_fingerprint_retirement_is_never_undone(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-f1@synthetic.test');
        [$process, , $consent] = $this->creditProcess($ceo, 'LFS.10.976');
        Lead::create(['source' => 'manual', 'name' => 'Lead Retirada Sintética', 'interest' => 'financiamento', 'proposal_id' => $process->id]);
        $provider = (new MidaFakeProvider)->willCallTool('list_leads', ['limit' => 10], 'r1')
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL], 'r2');
        $conversation = $this->conversation($ceo);
        $answer = $this->send($ceo, $provider, $conversation, 'Lista as minhas leads e abre o formulário de nova lead com Rui Sintético, 912345678, rui@cliente.test');
        $meta = fn () => json_decode((string) DB::table('mida_messages')->where('id', $answer->id)->value('tool_calls'), true) ?? [];
        $this->assertNotSame([], $meta()['tool_lead_ids'] ?? [], 'o cenário precisa de um recibo da lead');
        $this->assertArrayHasKey('args_hash', $meta()['action_done']);

        $withdraw = fn () => \App\Services\RgpdConsentWithdrawalService::withdraw($consent, '245678913', \Illuminate\Http\Request::create('/', 'POST'));
        $fired = false;
        MidaMessage::retrieved(function (MidaMessage $row) use (&$fired, $answer, $withdraw) {
            if (! $fired && $row->id === $answer->id
                && in_array('retireOlderFingerprints', array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40), 'function'), true)) {
                $fired = true;
                $withdraw();
            }
        });
        $provider->willCallTool('navigate_platform', ['destination' => 'calendar'], 'call_2');
        $this->send($ceo, $provider, $conversation, 'agora leva-me ao calendário');
        if (! $fired) {
            $withdraw();
        }

        $after = $meta();
        $this->assertSame([], $after['tool_lead_ids'] ?? [], 'a lead retirada não volta aos metadados');
        $this->assertSame([], $after['tool_evidence'] ?? [], 'o recibo apagado não volta');
        $this->assertArrayNotHasKey('args_hash', $after['action_done']);
    }

    /** C1: a retirada das impressões só tira o args_hash; o resto dos metadados fica igual. */
    public function test_retiring_a_fingerprint_removes_only_the_args_hash(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-only-hash@synthetic.test');
        $provider = new MidaFakeProvider;
        $conversation = $this->formOpened($ceo, $provider);
        $first = MidaMessage::where('conversation_id', $conversation->id)->where('role', 'assistant')->sole();
        $before = $first->tool_calls;
        unset($before['action_done']['args_hash']);

        $provider->willCallTool('navigate_platform', ['destination' => 'calendar'], 'call_2');
        $this->send($ceo, $provider, $conversation, 'agora leva-me ao calendário');

        $this->assertEquals($before, $first->fresh()->tool_calls);
    }

    // ------------------------------------------- pelo HTTP (MidaController)

    /** O mesmo widget, pela rota: o controlador tem de deixar passar as chaves da página. */
    private function httpReady(User $user, MidaFakeProvider $provider): MidaConversation
    {
        config(['services.mida.enabled' => true]);
        \App\Models\GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], ['value' => json_encode(['CEO', 'Consultant']), 'type' => 'json']);
        $this->app->instance(MidaProvider::class, $provider);
        $this->app->instance(\App\Services\Mida\Contracts\MidaStreamingProvider::class, $provider);

        return $this->conversation($user);
    }

    private function postMessage(User $user, MidaConversation $conversation, string $text, ?array $page): array
    {
        return $this->actingAs($user)->postJson("/web-api/mida/conversations/{$conversation->id}/messages",
            ['message' => $text, 'page' => $page])->assertOk()->json('message');
    }

    public function test_through_http_the_open_form_reaches_the_guard(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-http@synthetic.test');
        $provider = (new MidaFakeProvider)
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL])
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL], 'call_2')
            ->alwaysAnswers('Não tem processos nessa etapa.');
        $conversation = $this->httpReady($ceo, $provider);

        $this->assertNotNull($this->postMessage($ceo, $conversation, self::OPEN_FORM, self::FORM_CLOSED)['navigation']);
        $second = $this->postMessage($ceo, $conversation, self::COUNT_QUESTION, self::FORM_OPEN);

        $this->assertNull($second['navigation']);
        $this->assertSame('Não tem processos nessa etapa.', $second['content']);
        $this->assertStringContainsString('já foi feita na mensagem anterior', $provider->toolResults(2)[0]['error'], 'a ferramenta não correu outra vez');
    }

    public function test_through_http_a_closed_form_and_a_filtered_page_are_allowed(): void
    {
        $ceo = $this->staff('Consultant', 'norepeat-http-allow@synthetic.test');
        $provider = (new MidaFakeProvider)
            ->willCallTool('navigate_platform', ['destination' => 'documents'])
            ->willCallTool('navigate_platform', ['destination' => 'documents'], 'call_2')
            ->willCallTool('navigate_platform', ['destination' => 'documents'], 'call_3')
            ->willAnswer('Já está nos documentos.')
            ->willCallTool('navigate_platform', ['destination' => 'monthly_receipts', 'month' => 10, 'year' => 2026], 'call_4')
            ->willCallTool('navigate_platform', ['destination' => 'monthly_receipts', 'month' => 10, 'year' => 2026], 'call_5')
            ->willAnswer('Já está no recibo de outubro.');
        $conversation = $this->httpReady($ceo, $provider);

        $this->assertNotNull($this->postMessage($ceo, $conversation, 'leva-me aos documentos', null)['navigation']);
        $this->assertNotNull($this->postMessage($ceo, $conversation, 'mostra-me todos os documentos', ['path' => '/documentos', 'other_query' => true])['navigation'], 'página filtrada');
        $this->assertNull($this->postMessage($ceo, $conversation, 'mostra-me todos os documentos', ['path' => '/documentos'])['navigation'], 'sem filtro: repetição');
        $this->assertNotNull($this->postMessage($ceo, $conversation, 'o recibo de outubro', ['path' => '/documentos'])['navigation']);
        $this->assertNull($this->postMessage($ceo, $conversation, 'e quanto foi?', ['path' => '/comissoes', 'query' => ['month' => 10, 'year' => 2026]])['navigation'], 'o mesmo mês no ecrã');
    }

    public function test_through_http_malformed_page_keys_never_cost_the_message(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-http-bad@synthetic.test');
        $provider = (new MidaFakeProvider)
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL]);
        $conversation = $this->httpReady($ceo, $provider);
        $this->assertNotNull($this->postMessage($ceo, $conversation, self::OPEN_FORM, self::FORM_CLOSED)['navigation']);

        foreach ([
            ['path' => '/leads', 'other_query' => 'true', 'query' => ['month' => 10.5, 'year' => 'x'], 'open_form' => 123],
            ['path' => '/leads', 'other_query' => null, 'query' => 'month=10', 'open_form' => str_repeat('a', 41)],
        ] as $i => $page) {
            $provider->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL], 'call_bad'.$i);
            $answer = $this->postMessage($ceo, $conversation, self::COUNT_QUESTION, $page);
            // Respondida (200), e sem formulário aberto válido a guarda falha aberta.
            $this->assertNotNull($answer['navigation'], json_encode($page));
        }
    }

    public function test_through_http_the_open_record_reaches_the_page_context(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-http-record@synthetic.test');
        [$process] = $this->creditProcess($ceo, 'LFS.10.976');
        $provider = (new MidaFakeProvider)->willAnswer('Está na etapa inicial.');
        $conversation = $this->httpReady($ceo, $provider);

        // A forma que o pageContext.js manda.
        $this->postMessage($ceo, $conversation, 'Em que etapa está?', ['path' => '/processos/detalhe/LFS.10.976', 'record' => ['type' => 'process', 'id' => $process->id]]);

        $system = implode("\n", array_map(fn ($m) => (string) $m['content'], $provider->messagesWithRole('system')));
        $this->assertStringContainsString('o processo de crédito «LFS.10.976» (id '.$process->id.')', $system);
    }

    public function test_through_the_stream_route_the_page_keys_reach_the_guard(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-sse@synthetic.test');
        $provider = (new MidaFakeProvider)
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL])
            ->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL], 'call_2')
            ->alwaysAnswers('Não tem processos nessa etapa.');
        $conversation = $this->httpReady($ceo, $provider);
        $this->assertNotNull($this->postMessage($ceo, $conversation, self::OPEN_FORM, self::FORM_CLOSED)['navigation']);

        $response = $this->actingAs($ceo)->post("/web-api/mida/conversations/{$conversation->id}/messages/stream",
            ['message' => self::COUNT_QUESTION, 'page' => self::FORM_OPEN]);
        $response->assertOk();
        $done = null;
        foreach (preg_split("/\n\n+/", trim($response->streamedContent())) as $frame) {
            if (preg_match('/^event: done$/m', $frame) && preg_match('/^data: (.+)$/m', $frame, $d)) {
                $done = json_decode($d[1], true);
            }
        }

        $this->assertNotNull($done, 'o stream terminou com done');
        $this->assertNull($done['navigation'] ?? null);
        $this->assertSame('Não tem processos nessa etapa.', $done['content']);
    }

    // ------------------------------------- a) os outros caminhos da marca

    public function test_a_page_the_server_opened_for_a_claim_is_marked_and_the_model_text_kept(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-claim@synthetic.test');
        $conversation = $this->conversation($ceo);
        $provider = (new MidaFakeProvider)
            ->willAnswer("Claro, já trato disso.\n\nA abrir as comissões…")
            ->willAnswer('Não tem notificações por ler.');

        $first = $this->send($ceo, $provider, $conversation, 'quero ver as comissões deste ano');
        $this->assertStringStartsWith('/comissoes', $first->navigation['url']);
        $this->assertSame(['tool' => 'navigate_platform', 'target' => 'destination:commissions', 'label' => 'as comissões', 'confirmation' => false],
            $this->marker(MidaMessage::findOrFail($first->id)->tool_calls['action_done']));

        $this->send($ceo, $provider, $conversation, 'Quantas notificações tenho por ler?');
        $assistant = array_values(array_filter($this->history($provider, 1), fn ($m) => $m['role'] === 'assistant'));
        // O texto do modelo nunca é cortado: só sai a confirmação que o servidor gerou.
        $this->assertSame("[Ação concluída num pedido anterior: abri as comissões. Já está feito; não repetir.]\n\nClaro, já trato disso.\n\nA abrir as comissões…", $assistant[0]['content']);
    }

    public function test_a_navigation_turn_with_recalled_memory_is_marked_too(): void
    {
        $ceo = $this->staff('CEO', 'norepeat-memory@synthetic.test');
        app(\App\Services\Mida\MidaMemoryService::class)->remember($ceo, 'style', 'Respostas curtas.');
        $provider = (new MidaFakeProvider)->willCallTool('open_page', ['form' => 'lead_create', 'prefill' => self::PREFILL]);

        $answer = $this->send($ceo, $provider, $this->conversation($ceo), self::OPEN_FORM);

        $row = MidaMessage::findOrFail($answer->id);
        $this->assertNotEmpty($row->tool_calls['memory_versions'], 'a resposta passou pelo legacyTurn (memória recordada)');
        $this->assertSame('form:lead_create', $row->tool_calls['action_done']['target']);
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
