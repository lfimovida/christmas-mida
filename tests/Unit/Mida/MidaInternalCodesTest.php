<?php

namespace Tests\Unit\Mida;

use App\Services\Mida\MidaInternalCodes;
use PHPUnit\Framework\TestCase;

/** DEV 29/10: a user read «no_corpus» in a Mida answer about required documents. */
class MidaInternalCodesTest extends TestCase
{
    public function test_snake_case_status_codes_become_pt_pt_words(): void
    {
        $this->assertSame(
            'A fonte interna está sem conteúdo indexado e o DRE sem resultados relevantes.',
            MidaInternalCodes::humanize('A fonte interna está no_corpus e o DRE no_matches.'),
        );
        $this->assertSame('Estado: sem conteúdo indexado.', MidaInternalCodes::humanize('Estado: `no_corpus`.'));
        $this->assertSame('(sem conteúdo indexado)', MidaInternalCodes::humanize('(status: no_corpus)'));
        $this->assertSame('O estado da fonte direta é indisponível.', MidaInternalCodes::humanize('O direct_source_status é "unavailable".'));
    }

    public function test_english_codes_are_replaced_only_in_code_form(): void
    {
        $this->assertSame('A fonte está desativada.', MidaInternalCodes::humanize('A fonte está `disabled`.'));
        $this->assertSame('Pesquisa com erro.', MidaInternalCodes::humanize('Pesquisa status: failed.'));
        // Prose and URLs keep their words.
        $this->assertSame('O processo failed? Ready, success.', MidaInternalCodes::humanize('O processo failed? Ready, success.'));
        $this->assertSame('Veja https://example.test/no_corpus/x', MidaInternalCodes::humanize('Veja https://example.test/no_corpus/x'));
        $this->assertSame('', MidaInternalCodes::humanize(''));
    }
}
