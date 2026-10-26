<?php

namespace Tests\Feature;

use App\Services\Fine\FineExtractionService;
use App\Services\Fine\FineFieldMapper;
use App\Services\Mida\Contracts\MidaProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * LF-100211 (M1 + O1) — o que o modelo devolveu, ou pode devolver, que não é um
 * único objeto JSON válido.
 *
 *  - M1 (stress test 10/09, 2/2): duas FINEs de bancos diferentes no mesmo PDF →
 *    `{…},\n{…}`; o recurso guloso `/\{.*\}/s` apanhava os dois e a análise
 *    falhava com o genérico «não devolveu um resultado válido».
 *  - O1 (sondas offline de 10/09): 8 formas plausíveis falhavam — `/ 12`,
 *    `* 12`, parênteses, `2,955` sem aspas, vírgula final, `//`, NaN, `€` sem
 *    aspas (e `200.000,00` sem aspas). O próprio prompt pedia a divisão por 12.
 */
class FineExtractionJsonShapesTest extends TestCase
{
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->cleanup) as $path) {
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }
        parent::tearDown();
    }

    private function stubPdf(string $text = 'FINE — Ficha de Informação Normalizada Europeia'): string
    {
        $dir = sys_get_temp_dir() . '/fine-shapes-' . uniqid();
        mkdir($dir, 0700, true);
        $stub = $dir . '/pdftotext';
        file_put_contents($stub, "#!/bin/bash\necho " . escapeshellarg($text) . "\n");
        chmod($stub, 0755);
        config(['services.fine.pdftotext_bin' => $stub]);
        $pdf = $dir . '/input.pdf';
        file_put_contents($pdf, '%PDF-1.4 dummy');
        $this->cleanup = array_merge($this->cleanup, [$dir, $stub, $pdf]);

        return $pdf;
    }

    private function extract(string $reply): array
    {
        $provider = new class($reply) implements MidaProvider {
            public function __construct(private string $reply) {}

            public function chat(array $messages, array $tools = []): array
            {
                return ['content' => $this->reply, 'tool_calls' => [], 'finish_reason' => 'stop', 'prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];
            }

            public function name(): string
            {
                return 'fake';
            }
        };

        return (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($this->stubPdf());
    }

    public static function malformedShapes(): array
    {
        return [
            'division annual/12' => ['"seguro_multirriscos":{"value": 354.14 / 12, "confidence":0.9, "basis":"mensal"}', 'seguro_multirriscos', 29.51],
            'multiplication' => ['"prazo_meses":{"value": 30 * 12, "confidence":0.9}', 'prazo_meses', 360],
            'sum with parentheses' => ['"impostos_escritura":{"value": (3542.02 + 2000), "confidence":0.9}', 'impostos_escritura', 5542.02],
            'unquoted PT decimal' => ['"tan":{"value": 2,955, "confidence":0.9}', 'tan', 2.955],
            'unquoted PT thousands' => ['"montante_credito":{"value": 200.000,00, "confidence":0.9}', 'montante_credito', 200000.0],
            'trailing comma' => ['"tan":{"value": 2.955, "confidence":0.9,}', 'tan', 2.955],
            'line comment' => ['"tan":{"value": 2.955, "confidence":0.9} // TAN inicial' . "\n", 'tan', 2.955],
            'euro sign unquoted' => ['"prestacao":{"value": 836.53€, "confidence":0.9}', 'prestacao', 836.53],
            'NaN' => ['"prestacao":{"value": NaN, "confidence":0}', 'prestacao', null],
        ];
    }

    #[DataProvider('malformedShapes')]
    public function test_a_malformed_value_is_repaired_or_nulled_never_a_failure(string $fragment, string $field, int|float|null $expected): void
    {
        // O montante vai antes do fragmento: a chave repetida (caso dos milhares)
        // fica com o valor do fragmento.
        $reply = '{"fields":{"mutuante_nome":{"value":"Banco Exemplo","confidence":1},"cenarios":[{"tipo_cenario":{"value":"mista","confidence":1},'
            . '"montante_credito":{"value":150000,"confidence":1},' . $fragment . '}]}}';

        $result = $this->extract($reply);
        $value = $result['scenarios'][0]['extracted'][$field]['value'];

        if ($field === 'seguro_multirriscos') {
            $this->assertSame('29,51€', $result['scenarios'][0]['mapped']['multirriscos']['value']);
        }

        if ($expected === null) {
            $this->assertNull($value);
        } else {
            // 354.14 / 12 = 29.511667: o valor extraído guarda a conta, a
            // célula do mapa arredonda aos cêntimos (29,51€).
            $this->assertEqualsWithDelta($expected, $value, 0.005, "{$field} lido de: {$fragment}");
        }
    }

    public function test_arithmetic_of_literals_is_resolved_for_all_four_operators(): void
    {
        $this->assertSame('{"a": { "value": 29.511667 }}', FineExtractionService::resolveArithmeticValues('{"a": { "value": 354.14 / 12 }}'));
        $this->assertSame('{"a": {"value":29.511667,"b":1}}', FineExtractionService::resolveArithmeticValues('{"a": {"value":354.14/12,"b":1}}'));
        $this->assertSame('{"a": { "value": 360 }}', FineExtractionService::resolveArithmeticValues('{"a": { "value": 30 * 12 }}'));
        $this->assertSame('{"a": { "value": 5542.02 }}', FineExtractionService::resolveArithmeticValues('{"a": { "value": (3542.02 + 2000) }}'));
        $this->assertSame('{"a": { "value": 1 / 0 }}', FineExtractionService::resolveArithmeticValues('{"a": { "value": 1 / 0 }}'), 'divisão por zero fica por resolver');
        $this->assertSame('{"a": { "value": 12 }}', FineExtractionService::resolveArithmeticValues('{"a": { "value": 12 }}'), 'um número sozinho não é tocado');
    }

    private function fine(string $bank, string $type, float $tan): string
    {
        return '{"fields":{"mutuante_nome":{"value":"' . $bank . '","confidence":1},"cenarios":[{"tipo_cenario":{"value":"' . $type . '","confidence":1},'
            . '"montante_credito":{"value":150000,"confidence":1},"tan":{"value":' . $tan . ',"confidence":1}}]}}';
    }

    public function test_two_objects_from_the_same_bank_are_merged_into_one_fine(): void
    {
        $result = $this->extract($this->fine('Caixa Geral de Depósitos, S.A.', 'mista', 2.8) . ",\n" . $this->fine('CGD', 'variavel_6m', 3.1));

        $this->assertCount(2, $result['scenarios']);
        $this->assertSame(['mista', 'variavel_6m'], array_column($result['scenarios'], 'type'));
        $this->assertSame('Caixa Geral de Depósitos, S.A.', $result['extracted']['mutuante_nome']['value']);
    }

    public function test_a_list_and_a_fines_wrapper_are_read_as_several_fines(): void
    {
        $list = $this->extract('[' . $this->fine('BPI', 'mista', 2.8) . ', ' . $this->fine('Banco BPI, S.A.', 'fixa', 3.4) . ']');
        $this->assertCount(2, $list['scenarios']);

        $wrapped = $this->extract('{"fines": [' . $this->fine('BPI', 'mista', 2.8) . ', ' . $this->fine('BPI', 'variavel_12m', 3.0) . ']}');
        $this->assertCount(2, $wrapped['scenarios']);
    }

    public function test_two_objects_from_different_banks_fail_with_a_message_that_says_what_to_do(): void
    {
        try {
            $this->extract("Aqui estão as FINEs:\n" . $this->fine('Caixa Geral de Depósitos', 'mista', 2.8) . ",\n" . $this->fine('Banco BPI, S.A.', 'mista', 2.9));
            $this->fail('FINEs de bancos diferentes no mesmo PDF têm de falhar');
        } catch (RuntimeException $e) {
            $this->assertSame(FineExtractionService::MULTIPLE_BANKS_MESSAGE, $e->getMessage());
        }
    }

    /** Revisão L-1: «.5 + .25» dava 30 (spread 30%, confiança 1,0). */
    public function test_a_leading_dot_decimal_is_never_evaluated(): void
    {
        $this->assertSame('{"a": { "value": .5 + .25 }}', FineExtractionService::resolveArithmeticValues('{"a": { "value": .5 + .25 }}'));

        try {
            $this->extract('{"fields":{"mutuante_nome":{"value":"CGD","confidence":1},"cenarios":[{"tipo_cenario":{"value":"mista","confidence":1},"montante_credito":{"value":150000,"confidence":1},"spread":{"value": .5 + .25, "confidence":1}}]}}');
            $this->fail('«.5 + .25» não pode virar 30');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('não devolveu um resultado válido', $e->getMessage());
        }
    }

    /** Revisão L-4: o mesmo banco desconhecido escrito de duas maneiras é UM banco. */
    public function test_the_same_unknown_bank_spelled_two_ways_is_one_bank(): void
    {
        $result = $this->extract($this->fine('Banco Exemplo', 'mista', 2.8) . ",\n" . $this->fine('Banco Exemplo Atlântico, S.A.', 'fixa', 3.4));
        $this->assertCount(2, $result['scenarios']);

        foreach ([['Banco Exemplo', 'Banco Horizonte'], ['Caixa Geral de Depósitos', 'Crédito Agrícola']] as [$a, $b]) {
            try {
                $this->extract($this->fine($a, 'mista', 2.8) . ",\n" . $this->fine($b, 'fixa', 3.4));
                $this->fail("{$a} e {$b} são bancos diferentes");
            } catch (RuntimeException $e) {
                $this->assertSame(FineExtractionService::MULTIPLE_BANKS_MESSAGE, $e->getMessage());
            }
        }
    }

    /** Revisão L-5: um documento sem mutuante junta-se, mas vai para «Rever». */
    public function test_a_fine_without_mutuante_is_merged_but_sent_to_review(): void
    {
        $nameless = '{"fields":{"mutuante_nome":{"value":null,"confidence":0},"cenarios":[{"tipo_cenario":{"value":"fixa","confidence":1},"montante_credito":{"value":150000,"confidence":1},"tan":{"value":3.4,"confidence":1}}]}}';
        $result = $this->extract($this->fine('CGD', 'mista', 2.8) . ",\n" . $nameless);

        $this->assertCount(2, $result['scenarios']);
        $byType = array_column($result['scenarios'], null, 'type');
        $this->assertSame(1.0, $byType['mista']['confidence']['tan']);
        $this->assertLessThanOrEqual(0.5, $byType['fixa']['confidence']['tan']);
        $this->assertLessThanOrEqual(0.5, $byType['fixa']['confidence']['montante_credito']);
    }

    /**
     * Revisão P-3: juntar por um nome contido no outro, ou por «Caixa» sem mais,
     * pode juntar dois bancos — junta-se, mas vai tudo para «Rever». O mesmo
     * banco pelo nome exato ou por um alias mantém a confiança.
     */
    public function test_banks_merged_by_a_partial_or_ambiguous_name_go_to_review(): void
    {
        $loose = [
            ['Banco Atlântico', 'Banco Exemplo Atlântico'],
            ['Caixa', 'Caixa Geral de Depósitos'],
            ['Caixa', 'Caixa de Crédito Agrícola Mútuo'],
            ['Caixa', 'Caixa'],
        ];
        foreach ($loose as [$a, $b]) {
            $result = $this->extract($this->fine($a, 'mista', 2.8) . ",\n" . $this->fine($b, 'fixa', 3.4));
            $this->assertCount(2, $result['scenarios'], "{$a} + {$b}");
            foreach ($result['scenarios'] as $scenario) {
                $this->assertLessThanOrEqual(0.5, $scenario['confidence']['tan'], "{$a} + {$b}: {$scenario['type']}");
                $this->assertLessThanOrEqual(0.5, $scenario['confidence']['montante_credito'], "{$a} + {$b}: {$scenario['type']}");
            }
        }

        foreach ([['Caixa Geral de Depósitos, S.A.', 'CGD'], ['Banco BPI, S.A.', 'BPI']] as [$a, $b]) {
            $result = $this->extract($this->fine($a, 'mista', 2.8) . ",\n" . $this->fine($b, 'fixa', 3.4));
            foreach ($result['scenarios'] as $scenario) {
                $this->assertSame(1.0, $scenario['confidence']['tan'], "{$a} + {$b}: o mesmo código mantém a confiança");
            }
        }
    }

    /** Revisão P-4: «Banco» ou «Portugal» não identificam um banco — é um documento sem nome. */
    public function test_a_mutuante_that_normalises_to_nothing_is_a_missing_name(): void
    {
        // «Banco, S.A.» normaliza para «s a», um banco desconhecido: dá «mais do
        // que um banco», que já é o lado seguro.
        foreach (['Banco', 'Portugal', 'Banco Portugal'] as $generic) {
            $result = $this->extract($this->fine('Banco BPI', 'mista', 2.8) . ",\n" . $this->fine($generic, 'fixa', 3.4));

            $byType = array_column($result['scenarios'], null, 'type');
            $this->assertSame(1.0, $byType['mista']['confidence']['tan'], $generic);
            $this->assertLessThanOrEqual(0.5, $byType['fixa']['confidence']['tan'], $generic);
        }
    }

    public function test_a_truncated_reply_still_fails_with_the_generic_message(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('não devolveu um resultado válido');

        $this->extract('{"fields":{"mutuante_nome":{"value":"CGD","confidence":1},"cenarios":[{"tipo_cenario":{"value":"mis');
    }

    private function azure(): void
    {
        // Revisão L-3: a recusa do JSON mode é lembrada por processo — cada teste começa limpo.
        config([
            'services.mida.azure.endpoint' => 'https://example.openai.azure.com',
            'services.mida.azure.api_key' => 'test-key',
            'services.mida.azure.deployment' => 'gpt-test',
            'services.mida.azure.api_version' => '2024-10-21',
        ]);
    }

    private function okResponse()
    {
        return \Illuminate\Support\Facades\Http::response([
            'choices' => [['message' => ['role' => 'assistant', 'content' => '{"fields":{}}'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        ]);
    }

    private function bindingProvider(): MidaProvider
    {
        $service = app(FineExtractionService::class);

        return (new \ReflectionProperty($service, 'provider'))->getValue($service);
    }

    public function test_the_fine_call_uses_json_mode_and_mida_does_not(): void
    {
        $this->azure();
        \Illuminate\Support\Facades\Http::fake(['example.openai.azure.com/*' => $this->okResponse()]);

        $this->bindingProvider()->chat([['role' => 'system', 'content' => 'Devolve JSON.']]);
        app(MidaProvider::class)->chat([['role' => 'user', 'content' => 'olá']]);

        $sent = \Illuminate\Support\Facades\Http::recorded()->map(fn ($pair) => $pair[0]->data());
        $this->assertSame(['type' => 'json_object'], $sent[0]['response_format'] ?? null);
        $this->assertArrayNotHasKey('response_format', $sent[1]);
    }

    public function test_a_deployment_that_rejects_json_mode_gets_one_retry_without_it(): void
    {
        $this->azure();
        \Illuminate\Support\Facades\Http::fakeSequence('example.openai.azure.com/*')
            ->push(['error' => ['code' => 'BadRequest', 'message' => "Invalid parameter: 'response_format' of type 'json_object' is not supported with this model."]], 400)
            ->pushResponse($this->okResponse());

        $result = $this->bindingProvider()->chat([['role' => 'system', 'content' => 'Devolve JSON.']]);

        $this->assertSame('{"fields":{}}', $result['content']);
        $sent = \Illuminate\Support\Facades\Http::recorded()->map(fn ($pair) => $pair[0]->data());
        $this->assertCount(2, $sent);
        $this->assertArrayHasKey('response_format', $sent[0]);
        $this->assertArrayNotHasKey('response_format', $sent[1]);
    }

    public function test_an_unrelated_400_is_not_retried(): void
    {
        $this->azure();
        \Illuminate\Support\Facades\Http::fake(['example.openai.azure.com/*' => \Illuminate\Support\Facades\Http::response(['error' => ['code' => 'BadRequest', 'message' => "Invalid value for 'temperature': must be between 0 and 2."]], 400)]);

        try {
            $this->bindingProvider()->chat([['role' => 'system', 'content' => 'Devolve JSON.']]);
            $this->fail('um 400 que não é do response_format tem de falhar');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('HTTP 400', $e->getMessage());
        }
        \Illuminate\Support\Facades\Http::assertSentCount(1);
    }

    /**
     * LF-100363 — o 400 de janela de contexto também não se repete (repetir dá o
     * mesmo 400) e diz ao utilizador o que resolve, não um «HTTP 400» genérico.
     */
    public function test_a_context_length_400_is_not_retried_and_says_so(): void
    {
        $this->azure();
        \Illuminate\Support\Facades\Http::fake(['example.openai.azure.com/*' => \Illuminate\Support\Facades\Http::response(['error' => ['code' => 'context_length_exceeded', 'message' => 'This model maximum context length is 128000 tokens.']], 400)]);

        try {
            $this->bindingProvider()->chat([['role' => 'system', 'content' => 'Devolve JSON.']]);
            $this->fail('um 400 de janela de contexto tem de falhar');
        } catch (RuntimeException $e) {
            $this->assertSame(\App\Services\Mida\AzureOpenAIProvider::CONTEXT_EXCEEDED_MESSAGE, $e->getMessage());
        }
        \Illuminate\Support\Facades\Http::assertSentCount(1);
    }

    public function test_the_prompt_never_asks_for_arithmetic_and_explains_several_fines(): void
    {
        $prompt = (new \ReflectionMethod(FineExtractionService::class, 'systemPrompt'))->invoke(app(FineExtractionService::class));

        $this->assertStringNotContainsString('divide por 12', $prompt);
        $this->assertStringContainsString('NÃO dividas por 12', $prompt);
        $this->assertStringContainsString('NUNCA escrevas uma conta ou expressão', $prompt);
        $this->assertStringContainsString('"fines"', $prompt);
        // JSON mode exige a palavra JSON nas mensagens.
        $this->assertStringContainsString('JSON', $prompt);
    }
}
