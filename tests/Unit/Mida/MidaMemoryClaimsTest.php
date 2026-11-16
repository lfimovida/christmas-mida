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
            self::FORGET_ASK, [], [], true,
        );

        $this->assertSame(MidaMemoryClaims::FORGET_UNDONE.' A partir de agora, passo a responder normalmente.', $out);
        $this->assertStringNotContainsString('Vou esquecer', $out);
    }

    /** convs 989/973/981: forget ran, the reply named the opposite preference. */
    public function test_a_successful_forget_is_confirmed_with_the_deleted_value(): void
    {
        $out = MidaMemoryClaims::rewrite(
            'Já esqueci a preferência de respostas detalhadas. Passo a responder de forma normal.',
            self::FORGET_ASK, ['Prefere respostas curtas, em tópicos.'], [], false,
        );

        $this->assertSame('Esqueci a preferência «Prefere respostas curtas, em tópicos». Passo a responder de forma normal.', $out);
        $this->assertStringNotContainsString('detalhadas', $out);
    }

    public function test_asked_to_forget_and_the_model_said_nothing_about_it_gets_the_line_first(): void
    {
        $out = MidaMemoryClaims::rewrite('Combinado, respostas normais daqui para a frente.', self::FORGET_ASK, ['Prefere respostas curtas.'], [], false);

        $this->assertSame("Esqueci a preferência «Prefere respostas curtas».\n\nCombinado, respostas normais daqui para a frente.", $out);
    }

    public function test_nothing_stored_says_so(): void
    {
        $out = MidaMemoryClaims::rewrite('Já esqueci essa preferência.', self::FORGET_ASK, [], [], false);

        $this->assertSame(MidaMemoryClaims::FORGET_NOTHING_STORED, $out);
    }

    public function test_a_model_that_asks_which_one_is_left_alone(): void
    {
        $this->assertSame('Qual das preferências quer que esqueça?', MidaMemoryClaims::rewrite('Qual das preferências quer que esqueça?', 'esquece isso', [], [], true));
    }

    public function test_remember_success_and_failure(): void
    {
        $ok = MidaMemoryClaims::rewrite('Memorizei que gosta de respostas longas.', 'Lembra-te que prefiro respostas curtas.', [], ['Prefere respostas curtas.'], false);
        $this->assertSame('Fica memorizado: «Prefere respostas curtas».', $ok);

        $undone = MidaMemoryClaims::rewrite('Fica guardado que prefere respostas curtas. Mais alguma coisa?', 'Lembra-te que prefiro respostas curtas.', [], [], false);
        $this->assertSame(MidaMemoryClaims::REMEMBER_UNDONE.' Mais alguma coisa?', $undone);
    }

    /** A refused remember: the model's refusal sentence stays, nothing is replaced by a contradicting line. */
    public function test_a_refusal_is_not_rewritten(): void
    {
        $reply = 'Não guardo esse tipo de informação: a memória só guarda preferências de trabalho.';

        $this->assertSame($reply, MidaMemoryClaims::rewrite($reply, 'Lembra-te do NIF 123456789', [], [], false));
    }

    /** A preference learned without being asked stays silent («confirme apenas quando ele o pediu»). */
    public function test_an_unasked_remember_adds_nothing(): void
    {
        $reply = 'Tem 4 processos em curso.';

        $this->assertSame($reply, MidaMemoryClaims::rewrite($reply, 'Prefiro respostas curtas. Quantos processos tenho?', [], ['Prefere respostas curtas.'], false));
    }

    public function test_unrelated_turns_are_untouched(): void
    {
        $reply = "Tem 4 processos em curso:\n- LFS.11.001\n- LFS.11.002\n\nGuardei a lista no ecrã.";

        $this->assertSame($reply, MidaMemoryClaims::rewrite($reply, 'Quantos processos tenho?', [], [], false));
    }

    public function test_a_second_claim_of_the_same_kind_is_dropped_and_lists_survive(): void
    {
        $out = MidaMemoryClaims::rewrite(
            "Esqueci isso.\n\n- Esqueci também o resto.\n- Tem 2 processos.",
            'esquece isso', ['Prefere tópicos.'], [], false,
        );

        $this->assertSame("Esqueci a preferência «Prefere tópicos».\n\n- Tem 2 processos.", $out);
    }
}
