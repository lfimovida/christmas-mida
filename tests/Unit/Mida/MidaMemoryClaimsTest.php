<?php

namespace Tests\Unit\Mida;

use App\Services\Mida\MidaMemoryClaims;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * LF-100935 — the text rules of the server-owned memory confirmation.
 * DEV round 7 replies are the fixtures (convs 965, 989, 973, 981).
 */
class MidaMemoryClaimsTest extends TestCase
{
    private const FORGET_ASK = 'Esquece isso, afinal prefiro respostas normais.';

    public static function forgetRequests(): array
    {
        return [
            'esquece isso' => [self::FORGET_ASK, true],
            'esqueça (formal, accent)' => ['Esqueça a preferência das respostas curtas', true],
            'apaga essa memória' => ['apaga essa memória por favor', true],
            'deixa de te lembrar' => ['deixa de te lembrar disso', true],
            'não te esqueças is remember' => ['Não te esqueças de que prefiro tópicos.', false],
            // t3z review of #1359: the user's own forgetting, or «never mind».
            'esqueci-me de anexar' => ['Esqueci-me de anexar o CC do segundo titular, posso enviar agora?', false],
            'esquece, já resolvi' => ['Esquece, já resolvi com a Liliana. Mostra-me o processo 5048.', false],
            'o cliente esqueceu-se' => ['O cliente esqueceu-se da assinatura', false],
            'nunca se esqueça is remember' => ['Nunca se esqueça que trato por tu', false],
            'unrelated' => ['Quantos processos tenho em curso?', false],
        ];
    }

    #[DataProvider('forgetRequests')]
    public function test_forget_requests(string $text, bool $expected): void
    {
        $this->assertSame($expected, MidaMemoryClaims::forgetRequest($text));
    }

    public static function rememberRequests(): array
    {
        return [
            'lembra-te' => ['Lembra-te que prefiro respostas curtas, em tópicos.', true],
            'lembre-se' => ['Lembre-se de que trato os valores sem cêntimos', true],
            'memoriza' => ['memoriza isto: prefiro tu', true],
            'não te esqueças' => ['Não te esqueças de que prefiro tópicos.', true],
            'lembras-te (a question about the past)' => ['Lembras-te do processo da Ana?', false],
            'lembra-me (a reminder)' => ['Lembra-me amanhã de ligar ao cliente', false],
            'esquece' => [self::FORGET_ASK, false],
            // t3z review of #1359: filing a document or logging a note.
            'guarda isto no processo' => ['Guarda isto no processo 5047.', false],
            'fica a saber (business)' => ['Fica a saber que o cliente já pagou a escritura.', false],
            'fica a saber (preference)' => ['Fica a saber que, a partir de agora, prefiro tópicos.', true],
            'lembra-te de enviar (a reminder)' => ['Lembra-te de enviar o email amanhã', false],
            // LF-1911 (Francisco on DEV 19/11): listing questions read the memory.
            'que preferências tens memorizadas?' => ['Que preferências minhas tens memorizadas?', false],
            'listing without a question mark' => ['quais as preferências que tens memorizadas', false],
            'o que memorizaste' => ['O que é que memorizaste sobre mim?', false],
            'memorize (polite order)' => ['Memorize, por favor: prefiro respostas em tópicos.', true],
            'podes memorizar (a request as a question)' => ['Podes memorizar que prefiro ser tratado por tu?', true],
            'fique memorizado que' => ['Quero que fique memorizado que prefiro valores sem cêntimos.', true],
            'memorizem (plural order, a1/a2 LOW)' => ['Memorizem que prefiro reuniões à tarde.', true],
            'tenhas memorizado que (order, a1/a2 LOW)' => ['Quero que tenhas memorizado que prefiro valores sem cêntimos.', true],
            'tens memorizado? (listing)' => ['O que tens memorizado sobre mim?', false],
        ];
    }

    #[DataProvider('rememberRequests')]
    public function test_remember_requests(string $text, bool $expected): void
    {
        $this->assertSame($expected, MidaMemoryClaims::rememberRequest($text));
    }

    public static function claims(): array
    {
        return [
            ['Vou esquecer a preferência por respostas curtas em tópicos.', 'forget'],
            ['Já esqueci a preferência de respostas detalhadas.', 'forget'],
            ['Memorizei que prefere respostas curtas.', 'remember'],
            ['Fica guardado que prefere tópicos.', 'remember'],
            ['Quer que esqueça a preferência por tópicos?', null],
            ['Apaguei a preferência «respostas curtas».', 'forget'],
            ['A preferência foi removida.', 'forget'],
            // t3z review of #1359: business sentences.
            ['Sem problema. Se se esqueceu de anexar o CC, pode enviá-lo agora no separador Documentos.', null],
            ['Esqueci-me de mencionar o prazo.', null],
            ['O documento ficou guardado no processo 5047.', null],
            ['Registei a nota no processo 5047.', null],
            ['Não guardo esse tipo de informação.', null],
            ['Não tenho nenhuma memória com essa chave.', null],
            ['Para guardar uma preferência de trabalho, use uma conversa sem contexto de processos.', null],
            ['A partir de agora, passo a responder normalmente.', null],
            ['Tem 4 processos em curso.', null],
        ];
    }

    #[DataProvider('claims')]
    public function test_claim_kind(string $sentence, ?string $kind): void
    {
        $this->assertSame($kind, MidaMemoryClaims::claimKind($sentence));
    }

    /** conv 965: «Vou esquecer…» with 0 tool calls, memory kept. */
    public function test_a_forget_claim_with_no_forget_becomes_the_honest_line(): void
    {
        $out = MidaMemoryClaims::rewrite(
            'Vou esquecer a preferência por respostas curtas em tópicos. A partir de agora, passo a responder normalmente.',
            self::FORGET_ASK, 0, [], true,
        );

        $this->assertSame(MidaMemoryClaims::FORGET_UNDONE.' A partir de agora, passo a responder normalmente.', $out);
        $this->assertStringNotContainsString('Vou esquecer', $out);
    }

    /**
     * convs 989/973/981: forget ran, the reply named the opposite preference.
     * The confirmation never quotes the deleted value (forget erases it from the history).
     */
    public function test_a_successful_forget_replaces_the_models_description(): void
    {
        $out = MidaMemoryClaims::rewrite(
            'Já esqueci a preferência de respostas detalhadas. Passo a responder de forma normal.',
            self::FORGET_ASK, 1, [], false,
        );

        $this->assertSame('Esqueci essa preferência. Passo a responder de forma normal.', $out);
        $this->assertStringNotContainsString('detalhadas', $out);
    }

    public function test_asked_to_forget_and_the_model_said_nothing_about_it_gets_the_line_first(): void
    {
        $out = MidaMemoryClaims::rewrite('Combinado, respostas normais daqui para a frente.', self::FORGET_ASK, 1, [], false);

        $this->assertSame("Esqueci essa preferência.\n\nCombinado, respostas normais daqui para a frente.", $out);
    }

    public function test_nothing_stored_says_so(): void
    {
        $out = MidaMemoryClaims::rewrite('Já esqueci essa preferência.', self::FORGET_ASK, 0, [], false);

        $this->assertSame(MidaMemoryClaims::FORGET_NOTHING_STORED, $out);
    }

    public function test_a_model_that_asks_which_one_is_left_alone(): void
    {
        $this->assertSame('Qual das preferências quer que esqueça?', MidaMemoryClaims::rewrite('Qual das preferências quer que esqueça?', 'esquece isso', 0, [], true));
    }

    public function test_remember_success_and_failure(): void
    {
        $ok = MidaMemoryClaims::rewrite('Memorizei que gosta de respostas longas.', 'Lembra-te que prefiro respostas curtas.', 0, ['Prefere respostas curtas.'], false);
        $this->assertSame('Fica memorizado: «Prefere respostas curtas».', $ok);

        $undone = MidaMemoryClaims::rewrite('Fica guardado que prefere respostas curtas. Mais alguma coisa?', 'Lembra-te que prefiro respostas curtas.', 0, [], false);
        $this->assertSame(MidaMemoryClaims::REMEMBER_UNDONE.' Mais alguma coisa?', $undone);
    }

    /** A refused remember: the model's refusal sentence stays, nothing is replaced by a contradicting line. */
    public function test_a_refusal_is_not_rewritten(): void
    {
        $reply = 'Não guardo esse tipo de informação: a memória só guarda preferências de trabalho.';

        $this->assertSame($reply, MidaMemoryClaims::rewrite($reply, 'Lembra-te do NIF 123456789', 0, [], false));
    }

    /** A preference learned without being asked stays silent («confirme apenas quando ele o pediu»). */
    public function test_an_unasked_remember_adds_nothing(): void
    {
        $reply = 'Tem 4 processos em curso.';

        $this->assertSame($reply, MidaMemoryClaims::rewrite($reply, 'Prefiro respostas curtas. Quantos processos tenho?', 0, ['Prefere respostas curtas.'], false));
    }

    /** t3z review of #1359: the three business turns keep the model's correct answer. */
    public static function businessTurns(): array
    {
        return [
            ['Esqueci-me de anexar o CC do segundo titular, posso enviar agora?', 'Sem problema. Se se esqueceu de anexar o CC, pode enviá-lo agora no separador Documentos.'],
            ['Guarda isto no processo 5047.', 'O documento ficou guardado no processo 5047.'],
            ['Fica a saber que o cliente já pagou a escritura.', 'Registei a nota no processo 5047.'],
        ];
    }

    #[DataProvider('businessTurns')]
    public function test_business_turns_are_untouched(string $user, string $reply): void
    {
        $this->assertSame($reply, MidaMemoryClaims::rewrite($reply, $user, 0, [], true));
    }

    public function test_unrelated_turns_are_untouched(): void
    {
        $reply = "Tem 4 processos em curso:\n- LFS.11.001\n- LFS.11.002\n\nGuardei a lista no ecrã.";

        $this->assertSame($reply, MidaMemoryClaims::rewrite($reply, 'Quantos processos tenho?', 0, [], false));
    }

    public function test_a_second_claim_of_the_same_kind_is_dropped_and_lists_survive(): void
    {
        $out = MidaMemoryClaims::rewrite(
            "Esqueci isso.\n\n- Já esqueci também o resto.\n- Tem 2 processos.",
            'esquece isso', 1, [], false,
        );

        $this->assertSame("Esqueci essa preferência.\n\n- Tem 2 processos.", $out);
    }

    /** t41 LOW on #1359: a read-only channel turn never asks for a retry that cannot work there. */
    public function test_channel_turn_turns_the_retry_lines_into_one_read_only_line(): void
    {
        $forget = MidaMemoryClaims::rewrite('Vou esquecer a preferência por respostas curtas.', self::FORGET_ASK, 0, [], true);
        $this->assertStringContainsString(MidaMemoryClaims::FORGET_UNDONE, $forget);
        $this->assertSame(MidaMemoryClaims::CHANNEL_UNDONE, MidaMemoryClaims::channelReadOnly($forget));

        $both = MidaMemoryClaims::FORGET_UNDONE.' '.MidaMemoryClaims::REMEMBER_UNDONE."\n\n- Tem 2 processos.";
        $this->assertSame(MidaMemoryClaims::CHANNEL_UNDONE."\n\n- Tem 2 processos.", MidaMemoryClaims::channelReadOnly($both));

        $honest = MidaMemoryClaims::FORGET_NOTHING_STORED.' Tem 2 processos.';
        $this->assertSame($honest, MidaMemoryClaims::channelReadOnly($honest), 'a true line is kept');
    }

    /** LF-101081 F1: after a forget that deleted, «nada guardado / memória vazia» is replaced. */
    public function test_a_nothing_stored_sentence_is_replaced_only_when_forget_deleted(): void
    {
        $denial = 'Não tenho nenhuma preferência guardada sobre isso — a minha memória está vazia, por isso não havia nada para esquecer. Diga-me como prefere.';

        $this->assertSame('Esqueci essa preferência. Diga-me como prefere.', MidaMemoryClaims::rewrite($denial, 'Esquece a minha preferência', 1, [], false));
        // forget found nothing: the denial is the truth and stays.
        $this->assertSame($denial, MidaMemoryClaims::rewrite($denial, 'Esquece a minha preferência', 0, [], false));
        // a refusal to store client data is not a forget denial.
        $refusal = 'Não guardo dados de clientes na memória.';
        $this->assertSame("Esqueci essa preferência.\n\n".$refusal, MidaMemoryClaims::rewrite($refusal, 'Esquece a minha preferência', 1, [], false));
    }

    /** LF-101081 F2: an empty reply after a memory tool that worked becomes the server line. */
    public function test_an_empty_reply_gets_the_tool_result_line(): void
    {
        $this->assertSame('Fica memorizado: «Tratar por tu».', MidaMemoryClaims::rewrite('', 'Lembra-te, para as próximas conversas: trata-me por tu.', 0, ['Tratar por tu.'], true));
        // t44 a1 LOW: a preference learned without being asked stays silent.
        $this->assertSame('', MidaMemoryClaims::rewrite('', 'Prefiro que me trates por tu.', 0, ['Tratar por tu.'], true));
        $this->assertSame('Esqueci essas preferências.', MidaMemoryClaims::rewrite('', 'ok', 2, [], false));
        $this->assertSame('', MidaMemoryClaims::rewrite('', 'Olá', 0, [], false));
    }

    public function test_a_listing_question_keeps_the_models_answer(): void
    {
        // LF-1911: the reply lists what is stored; nothing was asked to be stored.
        $reply = 'Tenho memorizada esta preferência sua: ser tratado por tu.';
        $this->assertSame($reply, MidaMemoryClaims::rewrite($reply, 'Que preferências minhas tens memorizadas?', 0, [], true));
    }

    public function test_remember_for_next_conversations_is_a_remember_request(): void
    {
        $this->assertTrue(MidaMemoryClaims::rememberRequest('Lembra-te, para as próximas conversas: prefiro respostas curtas.'));
        $this->assertTrue(MidaMemoryClaims::rememberRequest('Lembre-se, a partir de agora, de me tratar por tu.'));
        $this->assertFalse(MidaMemoryClaims::rememberRequest('Lembra-te de ligar ao cliente amanhã.'));
    }

    /**
     * t44 a1 on #1527: forget is exact-key, so after one real delete a denial
     * about a preference STILL stored can be true; it is kept.
     */
    #[DataProvider('trueDenialsWithMemoriesLeft')]
    public function test_a_denial_is_kept_while_preferences_are_still_stored(string $sentence): void
    {
        $out = MidaMemoryClaims::rewrite('Esqueci a preferência do tom. '.$sentence, 'Esquece a minha preferência do tom e do formato', 1, [], true);

        $this->assertSame('Esqueci essa preferência. '.$sentence, $out);
    }

    public static function trueDenialsWithMemoriesLeft(): array
    {
        return [
            'nothing on the format' => ['Não tenho nenhuma preferência guardada sobre o formato das respostas.'],
            'could not delete' => ['Não consegui apagar a preferência guardada sobre respostas curtas.'],
            'not deleted' => ['A preferência registada sobre respostas curtas não foi apagada.'],
        ];
    }
}
