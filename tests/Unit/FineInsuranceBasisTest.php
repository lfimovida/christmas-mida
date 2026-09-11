<?php

namespace Tests\Unit;

use App\Services\Fine\FineExtractionService;
use App\Services\Fine\FineFieldMapper;
use App\Services\Mida\Contracts\MidaProvider;
use PHPUnit\Framework\TestCase;

/**
 * Revisão M-4 (LF-100211) — a base do seguro multirriscos. O prompt contradizia-
 * -se (a lista de campos pedia «valor MENSAL», o parágrafo pedia o valor do
 * documento + basis, e o esqueleto não tinha basis), e o mapper só olhava para
 * um «anual» exato: um prémio anual sem base entrava no mapa como mensal com
 * confiança 1,0, e um valor já dividido marcado «anual» era dividido outra vez.
 */
class FineInsuranceBasisTest extends TestCase
{
    private function normalize(array $entry): array
    {
        return (new FineFieldMapper())->normalize(['seguro_multirriscos' => $entry]);
    }

    public function test_a_missing_basis_is_not_converted_and_goes_to_review(): void
    {
        $result = $this->normalize(['value' => 354.14, 'confidence' => 1]);

        $this->assertSame(354.14, $result['extracted']['seguro_multirriscos']['value']);
        $this->assertLessThanOrEqual(0.5, $result['confidence']['seguro_multirriscos']);
        $this->assertLessThanOrEqual(0.5, $result['mapped']['multirriscos']['confidence'], 'o «Rever» acende no diálogo');
    }

    public function test_a_monthly_value_tagged_annual_is_not_divided_twice(): void
    {
        $result = $this->normalize(['value' => 29.51, 'confidence' => 1, 'basis' => 'anual']);

        $this->assertSame(29.51, $result['extracted']['seguro_multirriscos']['value']);
        $this->assertSame('29,51€', $result['mapped']['multirriscos']['value']);
        $this->assertLessThanOrEqual(0.5, $result['confidence']['seguro_multirriscos']);
    }

    public function test_an_annual_premium_tagged_annual_is_divided_once_at_full_confidence(): void
    {
        $result = $this->normalize(['value' => 354.14, 'confidence' => 1, 'basis' => 'anual']);

        $this->assertSame(29.51, $result['extracted']['seguro_multirriscos']['value']);
        $this->assertSame(1.0, $result['confidence']['seguro_multirriscos']);
    }

    public function test_a_monthly_basis_keeps_its_confidence(): void
    {
        $result = $this->normalize(['value' => 29.51, 'confidence' => 0.9, 'basis' => 'mensal']);

        $this->assertSame(29.51, $result['extracted']['seguro_multirriscos']['value']);
        $this->assertSame(0.9, $result['confidence']['seguro_multirriscos']);
    }

    public function test_the_prompt_asks_for_the_document_value_and_basis_everywhere(): void
    {
        $provider = new class implements MidaProvider {
            public function chat(array $messages, array $tools = []): array
            {
                return [];
            }

            public function name(): string
            {
                return 'none';
            }
        };
        $prompt = (new \ReflectionMethod(FineExtractionService::class, 'systemPrompt'))
            ->invoke(new FineExtractionService($provider, new FineFieldMapper()));

        $this->assertStringNotContainsString('valor MENSAL', $prompt);
        $this->assertStringContainsString('"seguro_multirriscos": { "value": ..., "confidence": ..., "basis": "anual" }', $prompt);
        $this->assertStringContainsString('TAL' . "\n" . '  COMO está no documento, sempre com a chave "basis"', $prompt);
        $this->assertStringContainsString('NÃO dividas por 12', $prompt);
    }
}
