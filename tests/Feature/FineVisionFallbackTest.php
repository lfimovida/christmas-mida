<?php

namespace Tests\Feature;

use App\Services\Fine\FineExtractionService;
use App\Services\Fine\FineFieldMapper;
use App\Services\Fine\FineOcr;
use App\Services\Mida\AzureOpenAIProvider;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaProviderException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\Fixtures\FineSyntheticText;
use Tests\TestCase;

/**
 * LF-100447 — uma FINE do novobanco impressa do portal do banco pelo PDFCreator
 * 1.7.3 / Ghostscript 9.10 tem só fontes Type 3 sem ToUnicode: as páginas leem-se
 * bem, o pdftotext devolve letras trocadas. Quando o texto não se lê, as páginas
 * vão ao mesmo modelo como imagens, com o mesmo prompt e o mesmo contrato JSON.
 */
class FineVisionFallbackTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        // Estes testes cobrem a leitura por imagem; o OCR local tem o seu ficheiro (FineOcrFirstTest).
        config(['services.fine.ocr_enabled' => false]);
        $this->dir = sys_get_temp_dir() . '/fine-vision-' . uniqid();
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private const FIELDS = [
        'mutuante_nome' => ['value' => 'Banco Exemplo', 'confidence' => 0.9],
        'montante_credito' => ['value' => 150000, 'confidence' => 0.9],
        'prazo_meses' => ['value' => 360, 'confidence' => 0.9],
        'tan' => ['value' => 3.25, 'confidence' => 0.9],
        'prestacao' => ['value' => 652.10, 'confidence' => 0.9],
    ];

    /** pdftotext devolve $text; devolve o caminho de um PDF de faz-de-conta. */
    private function stubPdftotext(string $text): string
    {
        file_put_contents($this->dir . '/text.txt', $text);
        file_put_contents($this->dir . '/pdftotext', "#!/bin/bash\ncat " . escapeshellarg($this->dir . '/text.txt') . "\n");
        chmod($this->dir . '/pdftotext', 0755);
        config(['services.fine.pdftotext_bin' => $this->dir . '/pdftotext']);

        file_put_contents($this->dir . '/input.pdf', '%PDF-1.4 dummy');

        return $this->dir . '/input.pdf';
    }

    /**
     * pdftoppm de faz-de-conta: regista os argumentos e escreve $pages «JPEGs»
     * com o prefixo pedido (o último argumento), com os nomes do pdftoppm.
     */
    private function stubPdftoppm(int $pages = 3, int $exitCode = 0): void
    {
        $script = "#!/bin/bash\necho \"\$@\" > " . escapeshellarg($this->dir . '/pdftoppm.args') . "\n"
            . "prefix=\"\${@: -1}\"\n";
        for ($i = 1; $i <= $pages; $i++) {
            $n = sprintf('%02d', $i);
            $script .= "printf 'jpeg-page-{$n}' > \"\$prefix-{$n}.jpg\"\n";
        }
        $script .= "exit {$exitCode}\n";
        file_put_contents($this->dir . '/pdftoppm', $script);
        chmod($this->dir . '/pdftoppm', 0755);
        config(['services.fine.pdftoppm_bin' => $this->dir . '/pdftoppm']);
    }

    /** Provider que regista as mensagens; responde $reply ou lança $throw. */
    private function provider(?string $reply = null, ?RuntimeException $throw = null): object
    {
        return new class($reply ?? json_encode(['fields' => self::FIELDS]), $throw) implements MidaProvider {
            public array $calls = [];

            public function __construct(private string $reply, private ?RuntimeException $throw) {}

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls[] = $messages;
                if ($this->throw) {
                    throw $this->throw;
                }

                return ['content' => $this->reply, 'tool_calls' => [], 'finish_reason' => 'stop', 'prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];
            }

            public function name(): string
            {
                return 'fake';
            }
        };
    }

    /** As partes de imagem da mensagem do utilizador. */
    private static function imageParts(array $messages): array
    {
        $content = $messages[1]['content'];

        return is_array($content) ? array_values(array_filter($content, fn ($part) => ($part['type'] ?? null) === 'image_url')) : [];
    }

    public function test_scrambled_text_is_sent_to_the_model_as_page_images(): void
    {
        $pdf = $this->stubPdftotext(FineSyntheticText::scrambled(20));
        $this->stubPdftoppm(3);
        $provider = $this->provider();

        $result = (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($pdf);

        $this->assertCount(1, $provider->calls);
        $images = self::imageParts($provider->calls[0]);
        $this->assertCount(3, $images);
        foreach ($images as $i => $part) {
            $n = sprintf('%02d', $i + 1);
            $this->assertSame('data:image/jpeg;base64,' . base64_encode("jpeg-page-{$n}"), $part['image_url']['url'], "página {$n}, pela ordem");
            $this->assertSame('high', $part['image_url']['detail']);
        }
        // O lixo do pdftotext não vai ao modelo.
        $this->assertStringNotContainsString(mb_substr(FineSyntheticText::scrambled(20), 0, 40), json_encode($provider->calls[0], JSON_UNESCAPED_UNICODE));
        // O que vem depois do modelo é o de sempre.
        $this->assertSame(150000.0, (float) $result['extracted']['montante_credito']['value']);
        $this->assertNotEmpty($result['raw_response']);
    }

    public function test_readable_text_stays_on_the_text_path(): void
    {
        $pdf = $this->stubPdftotext(FineSyntheticText::readable(20));
        $this->stubPdftoppm(3);
        $provider = $this->provider();

        (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($pdf);

        $this->assertCount(1, $provider->calls);
        $user = $provider->calls[0][1]['content'];
        $this->assertIsString($user);
        $this->assertStringContainsString('Montante do empréstimo a conceder: 150 000,00 EUR', $user);
        $this->assertSame([], self::imageParts($provider->calls[0]));
        $this->assertFileDoesNotExist($this->dir . '/pdftoppm.args', 'o pdftoppm não pode correr numa FINE com texto');
    }

    /** O mesmo prompt de sistema (o contrato JSON) nos dois caminhos. */
    public function test_both_paths_use_the_same_system_prompt(): void
    {
        $this->stubPdftoppm(1);

        $text = $this->provider();
        (new FineExtractionService($text, new FineFieldMapper()))->extractFromPdf($this->stubPdftotext(FineSyntheticText::readable(20)));
        $vision = $this->provider();
        (new FineExtractionService($vision, new FineFieldMapper()))->extractFromPdf($this->stubPdftotext(FineSyntheticText::scrambled(20)));

        $this->assertCount(1, self::imageParts($vision->calls[0]));
        $this->assertStringContainsString('Ficha de Informação Normalizada Europeia', $text->calls[0][0]['content']);
        $this->assertSame($text->calls[0][0], $vision->calls[0][0]);
    }

    /** Digitalizado sem OCR: antes um erro seco, agora lê-se como imagem. */
    public function test_form_feed_only_text_is_read_as_images(): void
    {
        $pdf = $this->stubPdftotext("\x0C\x0C\x0C");
        $this->stubPdftoppm(3);
        $provider = $this->provider();

        $result = (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($pdf);

        $this->assertCount(3, self::imageParts($provider->calls[0]));
        $this->assertSame(150000.0, (float) $result['extracted']['montante_credito']['value']);
    }

    public function test_images_without_any_fine_number_give_the_unreadable_message(): void
    {
        $pdf = $this->stubPdftotext(FineSyntheticText::scrambled(20));
        $this->stubPdftoppm(3);
        $provider = $this->provider(json_encode(['fields' => ['mutuante_nome' => ['value' => null, 'confidence' => 0]]]));

        try {
            (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($pdf);
            $this->fail('Esperava-se a mensagem de PDF ilegível.');
        } catch (RuntimeException $e) {
            $this->assertSame(FineExtractionService::UNREADABLE_PDF_MESSAGE, $e->getMessage());
        }
        $this->assertCount(1, $provider->calls, 'as imagens foram mesmo enviadas');
    }

    public function test_a_non_json_answer_on_images_gives_the_unreadable_message(): void
    {
        $pdf = $this->stubPdftotext(FineSyntheticText::scrambled(20));
        $this->stubPdftoppm(3);
        $provider = $this->provider('Não consigo ler estas imagens.');

        $this->expectExceptionMessage(FineExtractionService::UNREADABLE_PDF_MESSAGE);
        (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($pdf);
    }

    public function test_a_failed_page_conversion_gives_the_unreadable_message_without_calling_the_model(): void
    {
        $pdf = $this->stubPdftotext(FineSyntheticText::scrambled(20));
        $this->stubPdftoppm(0, exitCode: 1);
        $provider = $this->provider();

        try {
            (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($pdf);
            $this->fail('Esperava-se a mensagem de PDF ilegível.');
        } catch (RuntimeException $e) {
            $this->assertSame(FineExtractionService::UNREADABLE_PDF_MESSAGE, $e->getMessage());
        }
        $this->assertFileExists($this->dir . '/pdftoppm.args', 'o pdftoppm correu');
        $this->assertSame([], $provider->calls);
    }

    /**
     * Um 429 nas imagens: tentar outra vez e, se não passar, a alternativa —
     * uma FINE longa como imagens pode não caber na quota por minuto.
     */
    public function test_a_rate_limit_on_images_says_to_retry_and_what_else_to_do(): void
    {
        $pdf = $this->stubPdftotext(FineSyntheticText::scrambled(20));
        $this->stubPdftoppm(3);
        $provider = $this->provider(throw: new MidaProviderException(AzureOpenAIProvider::RATE_LIMITED_MESSAGE, 429));

        try {
            (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($pdf);
            $this->fail('Esperava-se o 429.');
        } catch (MidaProviderException $e) {
            $this->assertSame(FineExtractionService::VISION_RATE_LIMITED_MESSAGE, $e->getMessage());
            $this->assertSame(429, $e->status, 'o estado segue para o GlitchTip');
        }
        $this->assertCount(1, $provider->calls);
    }

    /** Outro erro do serviço (ex.: 500) fica com a sua mensagem. */
    public function test_another_provider_error_on_images_keeps_its_message(): void
    {
        $pdf = $this->stubPdftotext(FineSyntheticText::scrambled(20));
        $this->stubPdftoppm(3);
        $provider = $this->provider(throw: new MidaProviderException('Falha ao contactar o serviço de IA (HTTP 500).', 500));

        $this->expectExceptionMessage('Falha ao contactar o serviço de IA (HTTP 500).');
        (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($pdf);
    }

    /** No caminho do texto, um 429 continua a ser o 429 de sempre. */
    public function test_a_rate_limit_on_text_keeps_its_own_message(): void
    {
        $pdf = $this->stubPdftotext(FineSyntheticText::readable(20));
        $provider = $this->provider(throw: new MidaProviderException(AzureOpenAIProvider::RATE_LIMITED_MESSAGE, 429));

        $this->expectExceptionMessage(AzureOpenAIProvider::RATE_LIMITED_MESSAGE);
        (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($pdf);
    }

    public function test_the_page_cap_and_size_come_from_config(): void
    {
        $pdf = $this->stubPdftotext(FineSyntheticText::scrambled(20));
        $this->stubPdftoppm(2);
        config(['services.fine.vision_max_pages' => 7, 'services.fine.vision_scale_to' => 900]);

        (new FineExtractionService($this->provider(), new FineFieldMapper()))->extractFromPdf($pdf);

        $args = trim((string) file_get_contents($this->dir . '/pdftoppm.args'));
        $this->assertStringContainsString('-f 1 -l 7 ', $args);
        $this->assertStringContainsString('-scale-to 900 ', $args);
        $this->assertStringContainsString('-jpeg ', $args);
    }

    /** O log diz que caminho correu e quantas páginas — nunca o conteúdo. */
    public function test_the_log_names_the_path_without_content(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $logged[] = [$event->level, $event->message, $event->context];
        });
        $scrambled = FineSyntheticText::scrambled(20);
        $pdf = $this->stubPdftotext($scrambled);
        $this->stubPdftoppm(3);

        (new FineExtractionService($this->provider(), new FineFieldMapper()))->extractFromPdf($pdf);

        $completed = array_values(array_filter($logged, fn ($entry) => $entry[1] === 'FINE extraction completed'));
        $this->assertCount(1, $completed);
        $this->assertSame('vision', $completed[0][2]['path']);
        $this->assertSame(3, $completed[0][2]['pages']);
        $unreadable = array_values(array_filter($logged, fn ($entry) => str_contains($entry[1], 'unreadable text layer')));
        $this->assertSame('not_language', $unreadable[0][2]['reason'] ?? null);

        // Nenhum pedaço do texto (dados de cliente) nem das imagens nos logs.
        $all = json_encode($logged, JSON_UNESCAPED_UNICODE);
        foreach ([mb_substr($scrambled, 0, 12), mb_substr($scrambled, 5000, 12), base64_encode('jpeg-page-01')] as $needle) {
            $this->assertStringNotContainsString($needle, $all);
        }
    }

    /**
     * Ponta a ponta com o poppler a sério: um PDF com fonte Type 3 sem
     * ToUnicode (tests/fixtures/fine/make-type3-pdf.py). O pdftotext devolve
     * lixo, o pdftoppm desenha a página, o modelo recebe uma imagem JPEG.
     */
    public function test_a_real_type3_pdf_without_tounicode_is_read_as_an_image(): void
    {
        foreach (['pdftotext', 'pdftoppm'] as $bin) {
            if (trim((string) shell_exec('command -v ' . $bin)) === '') {
                $this->markTestSkipped("{$bin} (poppler-utils) não está instalado");
            }
        }
        config(['services.fine.pdftotext_bin' => 'pdftotext', 'services.fine.pdftoppm_bin' => 'pdftoppm']);
        $tempBefore = glob(FineOcr::tmpDir() . '/fine_vision_*') ?: [];
        $provider = $this->provider();

        (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf(base_path('tests/fixtures/fine/type3-no-tounicode.pdf'));

        $images = self::imageParts($provider->calls[0]);
        $this->assertCount(1, $images);
        $jpeg = base64_decode(substr($images[0]['image_url']['url'], strlen('data:image/jpeg;base64,')), true);
        $this->assertSame("\xFF\xD8\xFF", substr($jpeg, 0, 3), 'é um JPEG');
        [$width, $height] = getimagesizefromstring($jpeg);
        $this->assertSame(1024, max($width, $height), 'o lado maior é o -scale-to');
        // Os ficheiros temporários das páginas foram apagados (só os desta chamada).
        $this->assertSame([], array_values(array_diff(glob(FineOcr::tmpDir() . '/fine_vision_*') ?: [], $tempBefore)));
    }

    // ---- LF-100447: a FINE que não cabe num só pedido lê-se em partes ----

    /** Respostas por ordem de chamada; um RuntimeException é lançado em vez de devolvido. */
    private function sequence(array $steps): object
    {
        return new class($steps) implements MidaProvider {
            public array $calls = [];

            public function __construct(private array $steps) {}

            public function chat(array $messages, array $tools = []): array
            {
                $step = $this->steps[count($this->calls)] ?? end($this->steps);
                $this->calls[] = $messages;
                if ($step instanceof \Throwable) {
                    throw $step;
                }
                $finish = 'stop';
                if (is_array($step)) {
                    [$step, $finish] = $step;
                }

                return ['content' => $step, 'tool_calls' => [], 'finish_reason' => $finish, 'prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15];
            }

            public function name(): string
            {
                return 'fake';
            }
        };
    }

    private static function reply(array $fields): string
    {
        return json_encode(['fields' => $fields]);
    }

    /** Orçamento em que cabem exatamente $pagesPerRequest páginas por pedido. */
    private function fitPages(int $pagesPerRequest, int $perPage = 10000, int $maxTokens = 1000): void
    {
        $prompt = (new \ReflectionMethod(FineExtractionService::class, 'systemPrompt'));
        $service = new FineExtractionService($this->provider(), new FineFieldMapper());
        $fixed = (int) ceil(strlen($prompt->invoke($service)) / 3) + 400 + $maxTokens;
        config([
            'services.fine.vision_tokens_per_page' => $perPage,
            'services.fine.max_tokens' => $maxTokens,
            'services.fine.vision_max_input_tokens' => $fixed + $maxTokens + $pagesPerRequest * $perPage,
        ]);
    }

    /** O número de cada página de imagem de um pedido (jpeg-page-NN), pela ordem. */
    private static function pageNumbers(array $messages): array
    {
        return array_map(
            fn ($part) => (int) substr(base64_decode(substr($part['image_url']['url'], strlen('data:image/jpeg;base64,'))), -2),
            self::imageParts($messages)
        );
    }

    private static function userText(array $messages): string
    {
        return $messages[1]['content'][0]['text'];
    }

    private function extractParts(object $provider, int $pages, int $fit): array
    {
        $pdf = $this->stubPdftotext(FineSyntheticText::scrambled(20));
        $this->stubPdftoppm($pages);
        $this->fitPages($fit);

        return (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($pdf);
    }

    public function test_a_fine_that_fits_the_budget_goes_in_one_request(): void
    {
        $provider = $this->sequence([self::reply(self::FIELDS)]);

        $this->extractParts($provider, pages: 6, fit: 6);

        $this->assertCount(1, $provider->calls);
        $this->assertSame([1, 2, 3, 4, 5, 6], self::pageNumbers($provider->calls[0]));
        $this->assertStringNotContainsString('Já foi extraído', self::userText($provider->calls[0]));
    }

    /**
     * Com números de produção (a resposta máxima vale mais do que uma página) a
     * parte 2 reserva o JSON anterior: 20 páginas por parte onde 23 caberiam
     * sozinhas — senão a continuação passava do orçamento.
     */
    public function test_continuation_parts_reserve_room_for_the_previous_json(): void
    {
        $provider = $this->sequence([self::reply(self::FIELDS)]);
        $pdf = $this->stubPdftotext(FineSyntheticText::scrambled(20));
        $this->stubPdftoppm(24);
        // Páginas de 1000 tokens, resposta máxima de 3000 (= 3 páginas de JSON anterior).
        $this->fitPages(6, perPage: 1000, maxTokens: 3000);

        (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($pdf);

        // Sem reserva o orçamento daria 9 páginas por parte; com ela, 6.
        $this->assertSame([1, 2, 3, 4, 5, 6], self::pageNumbers($provider->calls[0]));
        $this->assertSame([6, 7, 8, 9, 10, 11], self::pageNumbers($provider->calls[1]));
    }

    public function test_scenarios_are_matched_by_type_not_by_position(): void
    {
        $scenario = fn (string $type, ?float $fixed, float $tan) => [
            'tipo_cenario' => ['value' => $type, 'confidence' => 0.9],
            'taxa_fixa_taxa' => ['value' => $fixed, 'confidence' => 0.9],
            'tan' => ['value' => $tan, 'confidence' => 0.9],
        ];
        $provider = $this->sequence([
            self::reply(['cenarios' => [$scenario('variavel_6m', null, 3.0)]]),
            // A parte 2 reordena, sobrepõe um valor e acrescenta uma oferta (chave `scenarios`).
            self::reply(['scenarios' => [$scenario('mista', 3.9, 3.5), $scenario('variavel_6m', 2.2, 9.9)]]),
        ]);

        $result = $this->extractParts($provider, pages: 7, fit: 4);

        $fields = json_decode($result['raw_response'], true)['fields'];
        $this->assertArrayNotHasKey('scenarios', $fields);
        $this->assertCount(2, $fields['cenarios']);
        $this->assertSame('variavel_6m', $fields['cenarios'][0]['tipo_cenario']['value']);
        $this->assertEquals(3.0, $fields['cenarios'][0]['tan']['value'], 'o TAN já encontrado fica');
        $this->assertSame(2.2, $fields['cenarios'][0]['taxa_fixa_taxa']['value'], 'o buraco da MESMA oferta preenche-se');
        $this->assertSame('mista', $fields['cenarios'][1]['tipo_cenario']['value']);
        $this->assertSame(3.9, $fields['cenarios'][1]['taxa_fixa_taxa']['value'], 'a oferta nova não perde as suas taxas');
        $this->assertSame(3.5, $fields['cenarios'][1]['tan']['value']);
    }

    /** Uma parte que só devolve o cenário novo não o funde no primeiro. */
    public function test_a_part_that_returns_only_the_new_scenario_appends_it(): void
    {
        $scenario = fn (string $type, float $tan) => [
            'tipo_cenario' => ['value' => $type, 'confidence' => 0.9],
            'tan' => ['value' => $tan, 'confidence' => 0.9],
        ];
        $provider = $this->sequence([
            self::reply(['cenarios' => [$scenario('variavel_6m', 3.0)]]),
            self::reply(['cenarios' => [$scenario('fixa', 4.4)]]),
        ]);

        $result = $this->extractParts($provider, pages: 7, fit: 4);

        $fields = json_decode($result['raw_response'], true)['fields'];
        $this->assertSame(['variavel_6m', 'fixa'], array_map(fn ($c) => $c['tipo_cenario']['value'], $fields['cenarios']));
        $this->assertEquals(3.0, $fields['cenarios'][0]['tan']['value']);
        $this->assertSame(4.4, $fields['cenarios'][1]['tan']['value']);
    }

    /** Texto vazio não conta como «encontrado»; zero conta. */
    public function test_an_empty_string_is_filled_later_but_zero_is_kept(): void
    {
        $provider = $this->sequence([
            self::reply(['finalidade' => ['value' => '', 'confidence' => 0], 'valor_imovel' => ['value' => 0, 'confidence' => 0.5], 'montante_credito' => ['value' => 1, 'confidence' => 0.5]]),
            self::reply(['finalidade' => ['value' => 'Aquisição de habitação', 'confidence' => 0.9], 'valor_imovel' => ['value' => 200000, 'confidence' => 0.9], 'montante_credito' => ['value' => 1, 'confidence' => 0.5]]),
        ]);

        $result = $this->extractParts($provider, pages: 7, fit: 4);

        $fields = json_decode($result['raw_response'], true)['fields'];
        $this->assertSame('Aquisição de habitação', $fields['finalidade']['value']);
        $this->assertSame(0, $fields['valor_imovel']['value']);
    }

    /** A fronteira exata: estimativa == orçamento cabe; um token a menos parte. */
    public function test_the_budget_boundary_is_inclusive(): void
    {
        $this->fitPages(5);
        $maxTokens = (int) config('services.fine.max_tokens');
        $perPage = (int) config('services.fine.vision_tokens_per_page');
        $fixed = (int) config('services.fine.vision_max_input_tokens') - $maxTokens - 5 * $perPage;
        $exact = 6 * $perPage + $fixed;

        foreach ([[$exact, 1], [$exact - 1, 2]] as [$budget, $calls]) {
            $provider = $this->sequence([self::reply(self::FIELDS)]);
            $pdf = $this->stubPdftotext(FineSyntheticText::scrambled(20));
            $this->stubPdftoppm(6);
            config(['services.fine.vision_max_input_tokens' => $budget]);

            (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($pdf);

            $this->assertCount($calls, $provider->calls, "orçamento {$budget}");
        }
    }

    public function test_a_fine_over_the_budget_is_read_in_overlapping_parts_chained_by_json(): void
    {
        $part1 = self::reply(['mutuante_nome' => ['value' => 'Banco Marcador Um', 'confidence' => 0.9], 'montante_credito' => ['value' => 150000, 'confidence' => 0.9]]);
        $part2 = self::reply(['mutuante_nome' => ['value' => 'Banco Marcador Um', 'confidence' => 0.9], 'montante_credito' => ['value' => 150000, 'confidence' => 0.9], 'tan' => ['value' => 3.25, 'confidence' => 0.8]]);
        $part3 = self::reply(['mutuante_nome' => ['value' => 'Banco Marcador Um', 'confidence' => 0.9], 'montante_credito' => ['value' => 150000, 'confidence' => 0.9], 'tan' => ['value' => 3.25, 'confidence' => 0.8], 'prazo_meses' => ['value' => 360, 'confidence' => 0.8]]);
        $provider = $this->sequence([$part1, $part2, $part3]);

        $result = $this->extractParts($provider, pages: 10, fit: 4);

        $this->assertCount(3, $provider->calls);
        // Sobreposição de uma página: 1-4, 4-7, 7-10.
        $this->assertSame([1, 2, 3, 4], self::pageNumbers($provider->calls[0]));
        $this->assertSame([4, 5, 6, 7], self::pageNumbers($provider->calls[1]));
        $this->assertSame([7, 8, 9, 10], self::pageNumbers($provider->calls[2]));
        // A primeira parte não leva JSON; a segunda leva o da primeira; a terceira o da segunda.
        $this->assertStringNotContainsString('Já foi extraído', self::userText($provider->calls[0]));
        $this->assertStringContainsString('Banco Marcador Um', self::userText($provider->calls[1]));
        $this->assertStringNotContainsString('"tan"', self::userText($provider->calls[1]));
        $this->assertStringContainsString('"tan"', self::userText($provider->calls[2]));
        // O sistema é o mesmo em todas as partes.
        $this->assertSame($provider->calls[0][0], $provider->calls[2][0]);
        // O resultado é o da última parte, tratado como sempre.
        $this->assertSame(150000.0, (float) $result['extracted']['montante_credito']['value']);
        $this->assertSame(360.0, (float) $result['extracted']['prazo_meses']['value']);
        $this->assertSame(3.25, (float) $result['extracted']['tan']['value']);
        // A leitura em partes é o caminho da maioria das FINEs digitalizadas (18–29 páginas):
        // tem de dizer que veio de imagens, senão o aviso do diálogo desaparece (LF-100447).
        $this->assertSame('vision', $result['source']);
    }

    /**
     * Nenhuma parte leva mais páginas do que o máximo por parte, mesmo que no
     * orçamento coubessem mais: em dev a 01/10, 20 imagens num só pedido
     * voltaram vazias e 3 páginas leram-se bem.
     */
    public function test_parts_never_carry_more_pages_than_the_per_part_cap(): void
    {
        $provider = $this->sequence([self::reply(self::FIELDS), self::reply(self::FIELDS), self::reply(self::FIELDS)]);
        $pdf = $this->stubPdftotext(FineSyntheticText::scrambled(20));
        $this->stubPdftoppm(10);
        $this->fitPages(10);
        config(['services.fine.vision_max_pages_per_part' => 4]);

        (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($pdf);

        $this->assertCount(3, $provider->calls);
        // Sobreposição de uma página: 1-4, 4-7, 7-10.
        $this->assertSame([1, 2, 3, 4], self::pageNumbers($provider->calls[0]));
        $this->assertSame([4, 5, 6, 7], self::pageNumbers($provider->calls[1]));
        $this->assertSame([7, 8, 9, 10], self::pageNumbers($provider->calls[2]));
    }

    /**
     * LF-1524 — as partes leem-se todas enquanto houver tempo; a que já não cabe
     * no pedido web não começa, e o resultado diz até que página se leu (o ecrã
     * de revisão avisa). Com tempo, todas as páginas: coverage 10 de 10.
     */
    public function test_parts_stop_when_the_time_runs_out_and_the_result_says_how_far_it_read(): void
    {
        $provider = $this->sequence([self::reply(self::FIELDS), self::reply(self::FIELDS), self::reply(self::FIELDS)]);
        $pdf = $this->stubPdftotext(FineSyntheticText::scrambled(20));
        $this->stubPdftoppm(10);
        $this->fitPages(10);
        config(['services.fine.vision_max_pages_per_part' => 4, 'services.fine.total_budget_seconds' => 5, 'services.fine.part_min_seconds' => 60]);

        $result = (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($pdf);

        $this->assertCount(1, $provider->calls);
        $this->assertSame(['pages_read' => 4, 'pages_total' => 10, 'parts_read' => 1, 'parts' => 3, 'skipped_table_pages' => []], $result['coverage']);

        config(['services.fine.total_budget_seconds' => 240, 'services.fine.part_min_seconds' => 30]);
        $provider = $this->sequence([self::reply(self::FIELDS), self::reply(self::FIELDS), self::reply(self::FIELDS)]);
        $result = (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($pdf);
        $this->assertCount(3, $provider->calls);
        $this->assertSame(10, $result['coverage']['pages_read']);
    }

    public function test_a_later_part_never_overwrites_a_value_already_found(): void
    {
        $provider = $this->sequence([
            self::reply([
                'montante_credito' => ['value' => 150000, 'confidence' => 0.9],
                'prazo_meses' => ['value' => null, 'confidence' => 0],
                'cenarios' => [['tan' => ['value' => 3.25, 'confidence' => 0.9], 'spread' => ['value' => null, 'confidence' => 0]]],
            ]),
            self::reply([
                'montante_credito' => ['value' => 999999, 'confidence' => 0.99],
                'prazo_meses' => ['value' => 300, 'confidence' => 0.8],
                'cenarios' => [
                    ['tan' => ['value' => 7.77, 'confidence' => 0.99], 'spread' => ['value' => 1.1, 'confidence' => 0.8]],
                    ['tan' => ['value' => 4.5, 'confidence' => 0.8]],
                ],
            ]),
        ]);

        $result = $this->extractParts($provider, pages: 7, fit: 4);

        $this->assertCount(2, $provider->calls);
        $fields = json_decode($result['raw_response'], true)['fields'];
        $this->assertSame(150000, $fields['montante_credito']['value'], 'o valor já encontrado fica');
        $this->assertSame(0.9, $fields['montante_credito']['confidence']);
        $this->assertSame(300, $fields['prazo_meses']['value'], 'o que estava a null preenche-se');
        $this->assertCount(2, $fields['cenarios'], 'o cenário novo acrescenta-se');
        $this->assertSame(3.25, $fields['cenarios'][0]['tan']['value'], 'o cenário já encontrado fica');
        $this->assertSame(1.1, $fields['cenarios'][0]['spread']['value'], 'o buraco do cenário preenche-se');
        $this->assertSame(4.5, $fields['cenarios'][1]['tan']['value']);
    }

    /** A primeira parte pode ser só capa: sem campos-chave não é «não é uma FINE». */
    public function test_a_first_part_without_key_fields_is_not_an_error_if_a_later_part_finds_them(): void
    {
        $provider = $this->sequence([
            self::reply(['mutuante_nome' => ['value' => 'Banco Exemplo', 'confidence' => 0.9]]),
            self::reply(self::FIELDS),
        ]);

        $result = $this->extractParts($provider, pages: 7, fit: 4);

        $this->assertCount(2, $provider->calls);
        $this->assertSame(150000.0, (float) $result['extracted']['montante_credito']['value']);
    }

    public function test_no_key_field_in_any_part_gives_the_unreadable_message(): void
    {
        $empty = self::reply(['mutuante_nome' => ['value' => 'Banco Exemplo', 'confidence' => 0.9]]);
        $provider = $this->sequence([$empty, $empty]);

        $this->expectExceptionMessage(FineExtractionService::UNREADABLE_PDF_MESSAGE);
        $this->extractParts($provider, pages: 7, fit: 4);
    }

    public function test_a_failure_in_a_later_part_fails_the_whole_extraction(): void
    {
        $first = self::reply(self::FIELDS);
        $cases = [
            'json inválido' => ['not json at all', FineExtractionService::UNREADABLE_PDF_MESSAGE],
            'erro do serviço' => [new MidaProviderException('Falha ao contactar o serviço de IA (HTTP 500).', 500), 'Falha ao contactar o serviço de IA (HTTP 500).'],
            '429' => [new MidaProviderException(AzureOpenAIProvider::RATE_LIMITED_MESSAGE, 429), FineExtractionService::VISION_RATE_LIMITED_MESSAGE],
            'resposta cortada' => [[$first, 'length'], 'cortada antes do fim'],
        ];
        foreach ($cases as $label => [$step, $message]) {
            $provider = $this->sequence([$first, $step]);
            try {
                $this->extractParts($provider, pages: 7, fit: 4);
                $this->fail("{$label}: esperava-se um erro, não uma FINE meio preenchida.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($message, $e->getMessage(), $label);
            }
            $this->assertCount(2, $provider->calls, $label);
        }
    }

    public function test_the_log_says_how_many_parts_without_content(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $logged[] = [$event->level, $event->message, $event->context];
        });
        $provider = $this->sequence([self::reply(['mutuante_nome' => ['value' => 'Banco Marcador Dois', 'confidence' => 0.9]]), self::reply(self::FIELDS)]);

        $this->extractParts($provider, pages: 7, fit: 4);

        $completed = array_values(array_filter($logged, fn ($entry) => $entry[1] === 'FINE extraction completed'));
        $this->assertCount(1, $completed);
        $this->assertSame(2, $completed[0][2]['parts']);
        $this->assertSame(7, $completed[0][2]['pages']);
        $this->assertSame(20, $completed[0][2]['prompt_tokens'], 'soma das partes');
        $this->assertStringNotContainsString('Banco Marcador Dois', json_encode($logged, JSON_UNESCAPED_UNICODE));
    }

    /** O texto legível não sabe de imagens nem de partes, caiba ou não o orçamento. */
    public function test_the_text_path_ignores_the_vision_budget(): void
    {
        $pdf = $this->stubPdftotext(FineSyntheticText::readable(20));
        $this->stubPdftoppm(30);
        config(['services.fine.vision_max_input_tokens' => 1000]);
        $provider = $this->sequence([self::reply(self::FIELDS)]);

        (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($pdf);

        $this->assertCount(1, $provider->calls);
        $this->assertIsString($provider->calls[0][1]['content']);
        $this->assertFileDoesNotExist($this->dir . '/pdftoppm.args');
    }

    /** Orçamento absurdamente pequeno: continua a avançar (2 páginas por parte). */
    public function test_a_tiny_budget_still_terminates_with_two_pages_per_part(): void
    {
        $provider = $this->sequence([self::reply(self::FIELDS)]);
        $pdf = $this->stubPdftotext(FineSyntheticText::scrambled(20));
        $this->stubPdftoppm(5);
        config(['services.fine.vision_max_input_tokens' => 1000]);

        (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($pdf);

        $this->assertCount(4, $provider->calls);
        $this->assertSame([1, 2], self::pageNumbers($provider->calls[0]));
        $this->assertSame([4, 5], self::pageNumbers($provider->calls[3]));
    }
}
