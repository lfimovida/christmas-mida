<?php

namespace Tests\Unit;

use App\Services\Fine\FineTextLayer;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\FineSyntheticText;

/**
 * LF-100447 — o texto de uma FINE só segue para o modelo se se ler. Uma FINE do
 * novobanco impressa pelo PDFCreator/Ghostscript (fontes Type 3 sem ToUnicode)
 * dava ao pdftotext letras trocadas, não vazio; o modelo recebia lixo e a GC
 * via «Este PDF não parece uma FINE».
 */
class FineTextLayerTest extends TestCase
{
    public function test_a_readable_fine_is_usable(): void
    {
        $result = FineTextLayer::assess(FineSyntheticText::readable(20));

        $this->assertTrue($result['usable']);
        $this->assertSame('ok', $result['reason']);
        $this->assertSame(20, $result['pages']);
        $this->assertGreaterThanOrEqual(0.2, $result['common_share']);
    }

    /** O mesmo texto com as letras trocadas, por várias cifras diferentes. */
    public function test_a_scrambled_fine_is_not_usable_whatever_the_cipher(): void
    {
        // Âncora: o texto de partida é usável — a cifra é que o estraga.
        $this->assertTrue(FineTextLayer::assess(FineSyntheticText::readable(20))['usable']);

        foreach (range(1, 50) as $seed) {
            $result = FineTextLayer::assess(FineSyntheticText::scrambled(20, $seed));

            $this->assertSame('not_language', $result['reason'], "cifra {$seed}");
            $this->assertFalse($result['usable'], "cifra {$seed}");
            $this->assertGreaterThan(1000, $result['words'], 'o lixo tem muitas palavras: não é a guarda do vazio');
        }
    }

    /** O exemplo do PDF real: palavras que existem como letras, não como língua. */
    public function test_the_reported_garbage_sample_is_not_usable(): void
    {
        $garbage = str_repeat("HIHI jccklmcmm tpIu ZhcQ wwpe lpcxi yvcq ndoqe\n", 30) . "\x0C";

        $this->assertSame('not_language', FineTextLayer::assess($garbage)['reason']);
    }

    public function test_empty_or_form_feed_only_text_is_not_usable(): void
    {
        $this->assertSame('no_words', FineTextLayer::assess('')['reason']);
        $this->assertSame('no_words', FineTextLayer::assess("\x0C\x0C\x0C")['reason']);
        // Só números (um digitalizado com o número de página por OCR).
        $this->assertSame('no_words', FineTextLayer::assess("1\x0C2\x0C3\x0C")['reason']);
    }

    /** Um digitalizado cujo único texto é o rodapé de cada página. */
    public function test_pages_with_only_a_footer_are_not_usable(): void
    {
        $text = '';
        foreach (range(1, 20) as $page) {
            $text .= "Banco Exemplo — Página {$page} de 20\n\x0C";
        }

        $result = FineTextLayer::assess($text);

        $this->assertSame('sparse_pages', $result['reason']);
        $this->assertFalse($result['usable']);
        // Âncora: o mesmo rodapé numa FINE com texto a sério é usável.
        $this->assertTrue(FineTextLayer::assess(FineSyntheticText::readable(20) . $text)['usable']);
    }

    /** Uma FINE só de quadros (pouca prosa) passa pelas palavras de FINE. */
    public function test_a_table_heavy_fine_with_fine_words_is_usable(): void
    {
        $row = "Montante 150000,00 EUR TAN 3,250 TAEG 3,612 Euribor 6M Spread 1,000 Prestação 652,10 Indexante Mutuante Banco Exemplo Lisboa Agência Central Habitação Própria Permanente\n";
        $text = str_repeat($row, 5) . "\x0C";

        $result = FineTextLayer::assess($text);

        $this->assertLessThan(0.2, $result['common_share'], 'sem prosa: a regra da língua sozinha recusava-o');
        $this->assertTrue($result['usable']);
        $this->assertSame('ok', $result['reason']);
    }

    /** Pouco texto para se julgar: segue pelo texto, como antes do LF-100447. */
    public function test_a_short_text_is_not_judged(): void
    {
        $this->assertTrue(FineTextLayer::assess('Contrato de arrendamento — Cláusula 1.ª')['usable']);
        $this->assertTrue(FineTextLayer::assess('HIHI jccklmcmm tpIu')['usable']);
    }
}
