<?php

namespace Tests\Unit;

use App\Services\ProcessEmail\EmailAiSummarizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * B2 / R2 — the lexical certainty filter. It only decides whether a
 * confirmado/garantido/acordado claim has an affirmative source sentence
 * behind it; it is not a fidelity check, and in doubt it flags.
 */
class EmailSummaryCertaintyGuardTest extends TestCase
{
    private const PROMISE = 'O cliente vai enviar os documentos quinta-feira.';

    private const CLAIM = 'Foi confirmado que o cliente vai enviar os documentos quinta-feira.';

    public static function cases(): array
    {
        return [
            // The five cases of the R2 review.
            'claim with no confirmation in the source' => [self::CLAIM, '', self::PROMISE, true],
            'faithful report of the intention' => ['A gestora informou que o cliente vai enviar os documentos quinta-feira.', '', self::PROMISE, false],
            'source negates the confirmation' => [self::CLAIM, '', 'Não está confirmado. '.self::PROMISE, true],
            'source confirms an unrelated fact' => [self::CLAIM, '', 'Confirmamos a abertura do contacto. '.self::PROMISE, true],
            'subject asks for a confirmation' => [self::CLAIM, 'Pedido de confirmação', self::PROMISE, true],
            // Further shapes of the same rule.
            'source asks a question' => [self::CLAIM, '', 'Pode confirmar que o cliente vai enviar os documentos quinta-feira?', true],
            'source request without question mark' => [self::CLAIM, '', 'Agradecemos que confirmem que o cliente vai enviar os documentos quinta-feira.', true],
            'ainda não in the source' => [self::CLAIM, '', 'Ainda não foi confirmado que o cliente vai enviar os documentos quinta-feira.', true],
            'confirmaram in the summary' => ['Os bancos confirmaram o envio dos documentos.', '', self::PROMISE, true],
            'confirmamos in the summary' => ['Confirmamos o envio dos documentos.', '', self::PROMISE, true],
            'garantido without source' => ['Está garantido que o banco aprova o financiamento.', '', 'O banco vai analisar o financiamento.', true],
            'acordado without source' => ['Ficou acordado entregar a documentação.', '', 'Vamos entregar a documentação.', true],
            'affirmed confirmation of the same fact' => ['Num email recebido foi confirmada a receção dos documentos.', '', 'Confirmamos a receção dos documentos.', false],
            'summary reports a negation faithfully' => ['A sala está reservada, mas a hora ainda não está confirmada.', '', 'A sala está reservada, mas a hora ainda não está confirmada.', false],
            'negation far before the claim still counts' => ['Não há dúvida de que ficou tudo confirmado.', '', self::PROMISE, true],
            'no certainty word at all' => ['Foi pedida documentação, sem decisão final.', '', 'Foi solicitada documentação, sem decisão final.', false],
        ];
    }

    #[DataProvider('cases')]
    public function test_certainty_claim_needs_an_affirmative_source_sentence(string $summary, string $subject, string $body, bool $flagged): void
    {
        $this->assertSame($flagged, EmailAiSummarizer::unsupportedCertainty($summary, [['subject' => $subject, 'body' => $body]]));
    }
}
