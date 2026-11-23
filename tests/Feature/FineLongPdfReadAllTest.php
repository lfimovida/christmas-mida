<?php

namespace Tests\Feature;

use App\Services\Fine\FineExtractionService;
use App\Services\Fine\FineFieldMapper;
use App\Services\Fine\FineTextChunker;
use App\Services\Mida\AzureOpenAIProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * LF-1524 — uma FINE de 87 páginas (processo 5054, 26/10) lê-se TODA.
 *
 * Antes: o texto ia cortado aos 200 000 caracteres de FINE_MAX_CHARS (página
 * ~45 de 87) e o resto perdia-se sem aviso. Agora o texto parte-se pelas
 * páginas em pedidos que cabem na quota por minuto, as respostas juntam-se
 * (mesmo banco + mesma oferta = uma oferta) e o resultado diz que páginas se
 * leram.
 *
 * Os PDFs são sintéticos (cliente e NIF fictícios, gerados por
 * tests/fixtures/fine/make-87p-fines.php) e correm pelo pdftotext a sério. O
 * Azure é Http::fake: um «modelo» de faz-de-conta que devolve as ofertas que
 * estão no texto que recebeu, e nada mais — por isso uma oferta só aparece no
 * resultado se as páginas dela chegaram ao modelo.
 */
class FineLongPdfReadAllTest extends TestCase
{
    private const ONE_FINE = __DIR__ . '/../fixtures/fine/synthetic-87p-one-fine.pdf';

    private const TEN_FINES = __DIR__ . '/../fixtures/fine/synthetic-87p-ten-fines.pdf';

    /** @var list<string> o texto de utilizador de cada pedido ao Azure */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (trim((string) shell_exec('command -v pdftotext')) === '') {
            $this->markTestSkipped('pdftotext (poppler-utils) não está instalado.');
        }

        config([
            'services.mida.azure.endpoint' => 'https://example.openai.azure.com',
            'services.mida.azure.api_key' => 'test-key',
            'services.mida.azure.deployment' => 'gpt-test',
            'services.mida.azure.api_version' => '2024-10-21',
            'services.fine.pdftotext_bin' => 'pdftotext',
            'services.fine.max_tokens' => 4000,
            // FINE_CHUNK_MAX_CHARS e FINE_MAX_CHARS ficam com os valores por
            // omissão do config: com o código antigo (max_chars 200 000) o
            // primeiro teste é vermelho, que é o que ele prova.
            'services.fine.skip_repayment_tables' => true,
            'services.fine.total_budget_seconds' => 240,
            'services.fine.part_min_seconds' => 30,
            'services.fine.tokens_per_minute' => 0,
        ]);
    }

    /** @return array{0: AzureOpenAIProvider, 1: \ArrayObject} o provider da FINE e as esperas dele (429) */
    private function provider(): array
    {
        $sleeps = new \ArrayObject();

        return [new AzureOpenAIProvider(
            maxTokens: 4000,
            rateLimitBudgetSeconds: 120,
            rateLimitMaxAttempts: 5,
            temperature: 0.0,
            responseFormat: ['type' => 'json_object'],
            sleeper: function (float $s) use ($sleeps) { $sleeps[] = $s; },
        ), $sleeps];
    }

    private function ok(string $content, int $promptTokens = 1000)
    {
        return Http::response([
            'choices' => [['message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => $promptTokens, 'completion_tokens' => 300, 'total_tokens' => $promptTokens + 300],
        ]);
    }

    private static function userText(Request $request): string
    {
        foreach ($request->data()['messages'] ?? [] as $message) {
            if (($message['role'] ?? null) === 'user') {
                return (string) $message['content'];
            }
        }

        return '';
    }

    /**
     * O «modelo»: as FINEs e as ofertas que ESTE texto mostra. Uma oferta é uma
     * linha «Oferta N — <nome>»; o banco é a linha «Mutuante <nome>» (ou
     * «Mutuante: <nome> ·» do anexo); o montante, o da FINE em que está.
     */
    private static function model(string $text, ?string $bank = null): string
    {
        $fines = [];
        foreach (preg_split('/(?=FICHA DE INFORMAÇÃO NORMALIZADA EUROPEIA)/u', $text) as $part) {
            preg_match_all('/^Oferta (\d+) — (.+?)\s*$/mu', $part, $offers, PREG_OFFSET_CAPTURE);
            $name = null;
            if (preg_match('/^Mutuante\s{2,}(\S.+?)\s*$/mu', $part, $m) || preg_match('/Mutuante: (.+?) ·/u', $part, $m)) {
                $name = $bank ?? $m[1];
            }
            if ($offers[0] === [] && $name === null) {
                continue;
            }
            $amount = preg_match('/Montante do empréstimo\s+([\d.]+,\d{2})/u', $part, $a) ? (float) str_replace(['.', ','], ['', '.'], $a[1]) : null;

            $scenarios = [];
            foreach ($offers[2] as $k => [$label, $offset]) {
                $after = substr($part, $offset, 1500);
                $tan = preg_match('/TAN contratada[^\n]*?([\d]+,\d{3}) %/u', $after, $t) ? (float) str_replace(',', '.', $t[1]) : null;
                $type = match (true) {
                    str_contains($label, '6M') => 'variavel_6m',
                    str_contains($label, '12M') => 'variavel_12m',
                    str_contains($label, 'mista') => 'mista',
                    default => 'fixa',
                };
                $scenarios[] = [
                    'tipo_cenario' => ['value' => $type, 'confidence' => 0.95],
                    'montante_credito' => ['value' => $amount, 'confidence' => 0.95],
                    'prazo_meses' => ['value' => 360, 'confidence' => 0.95],
                    'tan' => ['value' => $tan, 'confidence' => 0.95],
                ] + ($type === 'fixa' || $type === 'mista' ? ['taxa_fixa_taxa' => ['value' => $tan, 'confidence' => 0.95]] : []);
            }
            $fines[] = ['fields' => ['mutuante_nome' => ['value' => $name, 'confidence' => $name ? 0.95 : 0]] + ['cenarios' => $scenarios]];
        }

        return json_encode(count($fines) === 1 ? $fines[0] : ['fines' => $fines], JSON_UNESCAPED_UNICODE);
    }

    private function fakeModel(?string $bank = null): void
    {
        Http::fake(['example.openai.azure.com/*' => function (Request $request) use ($bank) {
            $text = self::userText($request);
            $this->sent[] = $text;

            return $this->ok(self::model($text, $bank), (int) (mb_strlen($text) / 4));
        }]);
    }

    /** @return list<array{type: ?string, tan: mixed, pages: mixed}> */
    private static function offers(array $result): array
    {
        return array_map(fn (array $s) => [
            'type' => $s['type'] ?? null,
            'tan' => $s['extracted']['tan']['value'] ?? null,
            'pages' => $s['pages'] ?? null,
        ], $result['scenarios']);
    }

    /**
     * RED antes / GREEN depois: a 4.ª oferta (taxa fixa, página 80 de 87) não
     * chegava ao modelo — o corte dos 200 000 caracteres caía na página 45.
     */
    public function test_an_87_page_fine_is_read_to_the_last_page_and_keeps_the_offer_on_page_80(): void
    {
        [$provider] = $this->provider();
        $this->fakeModel();

        $result = (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf(realpath(self::ONE_FINE));

        $offers = self::offers($result);
        $this->assertCount(4, $offers, 'as 3 ofertas da FINE e a 4.ª do anexo III');
        $this->assertSame([2.962, 2.987, 2.95, 3.4], array_map(fn ($o) => (float) $o['tan'], $offers));
        $this->assertSame(['pages_read' => 87, 'pages_total' => 87], array_intersect_key($result['coverage'], ['pages_read' => 1, 'pages_total' => 1]));

        // Leu-se tudo, mas em pedidos que cabem na quota: nenhum passa FINE_CHUNK_MAX_CHARS.
        $this->assertGreaterThan(1, count($this->sent));
        foreach ($this->sent as $text) {
            $this->assertLessThan(150000 + 3000, mb_strlen($text));
        }
        $all = implode("\n", $this->sent);
        $this->assertStringContainsString('Oferta 4 — Taxa fixa', $all);
        $this->assertStringContainsString('480. Todas as comunicações', $all, 'o texto da página 79 também foi');
        // As páginas só de quadros de amortização não se enviaram (e contam como lidas)…
        $this->assertNotEmpty($result['coverage']['skipped_table_pages']);
        $this->assertContains(84, $result['coverage']['skipped_table_pages']);
        // …mas a página 80, que tem a oferta 4 e o início do quadro, foi.
        $this->assertNotContains(80, $result['coverage']['skipped_table_pages']);
        // Proveniência: a 4.ª oferta veio da parte que tem a página 80.
        $this->assertMatchesRegularExpression('/^\d+–80$/', $offers[3]['pages'][0]);
    }

    public function test_ten_fines_in_one_pdf_reach_the_model_and_the_single_bank_rule_still_holds(): void
    {
        [$provider] = $this->provider();
        $this->fakeModel();

        try {
            (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf(realpath(self::TEN_FINES));
            $this->fail('7 bancos num PDF continua a ser o erro de «mais do que um banco».');
        } catch (RuntimeException $e) {
            $this->assertSame(FineExtractionService::MULTIPLE_BANKS_MESSAGE, $e->getMessage());
        }
    }

    public function test_ten_fines_of_one_bank_merge_into_every_offer_of_every_fine(): void
    {
        [$provider] = $this->provider();
        // As 10 FINEs como se fossem todas da CGD: tudo se junta, nada se perde.
        $this->fakeModel('Caixa Geral de Depósitos, S.A.');

        $result = (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf(realpath(self::TEN_FINES));

        $all = implode("\n", $this->sent);
        for ($n = 200; $n <= 209; $n++) {
            $this->assertStringContainsString('TST-B' . $n, $all, 'a FINE ' . ($n - 199) . ' chegou ao modelo');
        }
        // 2+3+2+2+3+2+2+1+1+1 ofertas, cada FINE com o seu montante: nenhuma junta a outra.
        $this->assertCount(19, $result['scenarios']);
        $this->assertSame(87, $result['coverage']['pages_read']);
        $this->assertSame(87, $result['coverage']['pages_total']);
        $this->assertGreaterThan(1, $result['coverage']['parts']);
        // A última FINE (TST-B209, CGD taxa fixa, 225 000 €) está lá.
        $this->assertSame(225000.0, (float) end($result['scenarios'])['extracted']['montante_credito']['value']);
    }

    public function test_a_429_between_parts_waits_for_the_azure_hint_and_every_part_is_read(): void
    {
        [$provider, $sleeps] = $this->provider();
        $calls = 0;
        Http::fake(['example.openai.azure.com/*' => function (Request $request) use (&$calls) {
            $calls++;
            $text = self::userText($request);
            if ($calls === 2) {
                return Http::response(['error' => ['code' => '429', 'message' => 'Rate limit']], 429, ['Retry-After' => '7', 'x-ratelimit-reset-tokens' => '41s']);
            }
            $this->sent[] = $text;

            return $this->ok(self::model($text));
        }]);

        $result = (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf(realpath(self::ONE_FINE));

        $this->assertCount(1, $sleeps, 'um 429, uma espera');
        $this->assertGreaterThanOrEqual(41, $sleeps[0], 'espera a janela de tokens do Azure, não só o Retry-After');
        $this->assertCount(4, $result['scenarios']);
        $this->assertSame(87, $result['coverage']['pages_read']);
    }

    public function test_with_the_per_minute_quota_set_the_parts_are_paced_instead_of_hitting_a_429(): void
    {
        config(['services.fine.tokens_per_minute' => 50000]);
        [$provider, $providerSleeps] = $this->provider();
        Http::fake(['example.openai.azure.com/*' => function (Request $request) {
            $text = self::userText($request);
            $this->sent[] = $text;

            // Cada parte reserva ~40k tokens (+4000 da resposta): duas não cabem no mesmo minuto.
            return $this->ok(self::model($text), 40000);
        }]);
        $paced = [];

        $result = (new FineExtractionService($provider, new FineFieldMapper(), function (float $s) use (&$paced) { $paced[] = $s; }))
            ->extractFromPdf(realpath(self::ONE_FINE));

        $this->assertCount(count($this->sent) - 1, $paced, 'uma espera antes de cada parte depois da primeira');
        foreach ($paced as $wait) {
            $this->assertGreaterThan(55, $wait);
            $this->assertLessThanOrEqual(61.5, $wait);
        }
        $this->assertCount(0, $providerSleeps, 'nenhum 429');
        $this->assertSame(87, $result['coverage']['pages_read']);
    }

    public function test_a_quota_wait_that_would_not_leave_time_for_the_part_stops_and_reports(): void
    {
        // Espera de ~61 s + a parte (30 s) não cabem em 80 s: não se espera para nada.
        config(['services.fine.tokens_per_minute' => 50000, 'services.fine.total_budget_seconds' => 80]);
        [$provider] = $this->provider();
        Http::fake(['example.openai.azure.com/*' => function (Request $request) {
            $text = self::userText($request);
            $this->sent[] = $text;

            return $this->ok(self::model($text), 40000);
        }]);
        $paced = [];

        $result = (new FineExtractionService($provider, new FineFieldMapper(), function (float $s) use (&$paced) { $paced[] = $s; }))
            ->extractFromPdf(realpath(self::ONE_FINE));

        $this->assertSame([], $paced);
        $this->assertCount(1, $this->sent);
        $this->assertLessThan(87, $result['coverage']['pages_read']);
        $this->assertSame(87, $result['coverage']['pages_total']);
    }

    public function test_when_the_web_request_budget_runs_out_the_result_says_which_pages_were_read(): void
    {
        // Sem tempo para uma segunda parte: lê-se a primeira e diz-se até onde.
        // 8 s: a 1.ª parte cabe (MIN_REQUEST_SECONDS = 5), a 2.ª não (60 s por parte).
        config(['services.fine.total_budget_seconds' => 8, 'services.fine.part_min_seconds' => 60]);
        [$provider] = $this->provider();
        $this->fakeModel();

        $result = (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf(realpath(self::ONE_FINE));

        $this->assertCount(1, $this->sent);
        $this->assertSame(87, $result['coverage']['pages_total']);
        $this->assertGreaterThan(0, $result['coverage']['pages_read']);
        $this->assertLessThan(87, $result['coverage']['pages_read']);
        $this->assertSame(1, $result['coverage']['parts_read']);
        $this->assertCount(3, $result['scenarios'], 'as ofertas da primeira parte ficam; a GC é avisada do resto');
    }

    public function test_the_safety_cap_on_the_total_text_is_reported_not_silent(): void
    {
        config(['services.fine.max_chars' => 100000]);
        [$provider] = $this->provider();
        $this->fakeModel();

        $result = (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf(realpath(self::ONE_FINE));

        $this->assertSame(87, $result['coverage']['pages_total']);
        $this->assertLessThan(87, $result['coverage']['pages_read']);
        $this->assertStringNotContainsString('Oferta 4 — Taxa fixa', implode("\n", $this->sent));
    }

    public function test_a_normal_fine_still_goes_in_one_request_with_the_same_prompt(): void
    {
        [$provider] = $this->provider();
        $this->fakeModel();
        $text = "FICHA DE INFORMAÇÃO NORMALIZADA EUROPEIA (FINE)\nMutuante                Banco Exemplo, S.A.\nMontante do empréstimo      150.000,00 €\n"
            . "Oferta 1 — Taxa variável Euribor 6M\nTAN contratada (período inicial)   3,250 %\n" . str_repeat("O mutuário pode reembolsar antecipadamente o empréstimo.\n", 40) . "\x0C"
            . str_repeat("Condições gerais do contrato de mútuo com hipoteca.\n", 40) . "\x0C";
        $pdf = $this->stubPdftotext($text);

        $result = (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf($pdf);

        $this->assertSame(["Texto integral da FINE:\n\n" . $text . "\n\nDevolve o JSON com os campos extraídos."], $this->sent);
        $this->assertSame(['pages_read' => 2, 'pages_total' => 2, 'parts_read' => 1, 'parts' => 1, 'skipped_table_pages' => []], $result['coverage']);
        $this->assertArrayNotHasKey('pages', $result['scenarios'][0], 'num pedido só, nada de proveniência por parte');
    }

    private function stubPdftotext(string $text): string
    {
        $dir = sys_get_temp_dir() . '/fine_readall_' . uniqid();
        mkdir($dir);
        file_put_contents($dir . '/text.txt', $text);
        file_put_contents($dir . '/pdftotext.sh', "#!/bin/bash\ncat " . escapeshellarg($dir . '/text.txt') . "\n");
        chmod($dir . '/pdftotext.sh', 0755);
        config(['services.fine.pdftotext_bin' => $dir . '/pdftotext.sh']);
        file_put_contents($dir . '/input.pdf', '%PDF-1.4 dummy');

        return $dir . '/input.pdf';
    }

    // --- a junção das partes, com respostas feitas à mão ---------------------

    private function scripted(array $replies): FineExtractionService
    {
        [$provider] = $this->provider();
        $i = 0;
        Http::fake(['example.openai.azure.com/*' => function () use (&$i, $replies) {
            return $this->ok(json_encode($replies[min($i++, count($replies) - 1)], JSON_UNESCAPED_UNICODE));
        }]);
        // Três páginas grandes = três partes.
        config(['services.fine.chunk_max_chars' => 1000]);

        return new FineExtractionService($provider, new FineFieldMapper());
    }

    private function threePages(): string
    {
        $page = str_repeat("Texto da FINE do Banco Exemplo com montante, taxa e spread.\n", 14);

        return $this->stubPdftotext($page . "\x0C" . $page . "\x0C" . $page . "\x0C");
    }

    private static function f(mixed $value): array
    {
        return ['value' => $value, 'confidence' => 0.9];
    }

    public function test_the_same_offer_split_across_parts_becomes_one_offer_with_both_halves(): void
    {
        $service = $this->scripted([
            ['fields' => ['mutuante_nome' => self::f('Caixa Geral de Depósitos'), 'cenarios' => [
                ['tipo_cenario' => self::f('variavel_6m'), 'montante_credito' => self::f(200000), 'prazo_meses' => self::f(360), 'tan' => self::f(2.962)],
            ]]],
            ['fields' => ['mutuante_nome' => self::f('Caixa Geral de Depósitos'), 'cenarios' => [
                ['tipo_cenario' => self::f('variavel_6m'), 'tan' => self::f(2.962), 'spread' => self::f(0.85), 'seguro_multirriscos' => ['value' => 180, 'confidence' => 0.9, 'basis' => 'anual']],
            ]]],
            ['fields' => ['mutuante_nome' => self::f(null), 'cenarios' => []]],
        ]);

        $result = $service->extractFromPdf($this->threePages());

        $this->assertCount(1, $result['scenarios']);
        $offer = $result['scenarios'][0];
        $this->assertSame(200000.0, (float) $offer['extracted']['montante_credito']['value']);
        $this->assertSame(0.85, (float) $offer['extracted']['spread']['value']);
        $this->assertSame(['1', '2'], $offer['pages']);
        $this->assertSame(['pages_read' => 3, 'pages_total' => 3, 'parts_read' => 3, 'parts' => 3, 'skipped_table_pages' => []], $result['coverage']);
    }

    public function test_two_offers_of_the_same_type_with_a_different_number_stay_two(): void
    {
        $service = $this->scripted([
            ['fields' => ['mutuante_nome' => self::f('Caixa Geral de Depósitos'), 'cenarios' => [
                ['tipo_cenario' => self::f('variavel_6m'), 'montante_credito' => self::f(200000), 'spread' => self::f(0.85)],
            ]]],
            ['fields' => ['mutuante_nome' => self::f('Caixa Geral de Depósitos'), 'cenarios' => [
                ['tipo_cenario' => self::f('variavel_6m'), 'montante_credito' => self::f(200000), 'spread' => self::f(0.95)],
            ]]],
            ['fields' => ['mutuante_nome' => self::f('Caixa Geral de Depósitos'), 'cenarios' => [
                ['tipo_cenario' => self::f('variavel_6m'), 'montante_credito' => self::f(200000), 'spread' => self::f(0.85)],
            ]]],
        ]);

        $result = $service->extractFromPdf($this->threePages());

        // A 1.ª e a 3.ª são a mesma oferta (a FINE repetida no PDF); a 2.ª tem outro spread.
        $this->assertSame([0.85, 0.95], array_map(fn ($s) => (float) $s['extracted']['spread']['value'], $result['scenarios']));
        $this->assertSame(['1', '3'], $result['scenarios'][0]['pages']);
    }

    public function test_different_banks_in_different_parts_are_still_refused(): void
    {
        $service = $this->scripted([
            ['fields' => ['mutuante_nome' => self::f('Caixa Geral de Depósitos'), 'cenarios' => [['tipo_cenario' => self::f('mista'), 'tan' => self::f(2.95)]]]],
            ['fields' => ['mutuante_nome' => self::f('Banco BPI, S.A.'), 'cenarios' => [['tipo_cenario' => self::f('mista'), 'tan' => self::f(2.9)]]]],
        ]);

        $this->expectExceptionMessage(FineExtractionService::MULTIPLE_BANKS_MESSAGE);
        $service->extractFromPdf($this->threePages());
    }

    public function test_a_part_without_any_offer_number_adds_nothing_and_a_pdf_with_none_is_still_not_a_fine(): void
    {
        $service = $this->scripted([
            ['fields' => ['mutuante_nome' => self::f('Caixa Geral de Depósitos'), 'cenarios' => [['tipo_cenario' => self::f(null)]]]],
            ['fields' => ['mutuante_nome' => self::f(null)]],
        ]);

        $this->expectExceptionMessage(FineExtractionService::NOT_A_FINE_MESSAGE);
        $service->extractFromPdf($this->threePages());
    }

    /**
     * Revisão #762 (MED) — uma prestação solta numa parte, com duas ofertas de
     * taxa fixa candidatas (TAN 3,5 e 3,9), não vai para a primeira: fica à
     * parte e em «Rever».
     */
    public function test_a_numbered_continuation_with_two_candidates_is_not_merged_silently(): void
    {
        $service = $this->scripted([
            ['fields' => ['mutuante_nome' => self::f('Caixa Geral de Depósitos'), 'cenarios' => [
                ['tipo_cenario' => self::f('fixa'), 'montante_credito' => self::f(200000), 'tan' => self::f(3.5), 'taxa_fixa_taxa' => self::f(3.5)],
                ['tipo_cenario' => self::f('fixa'), 'montante_credito' => self::f(200000), 'tan' => self::f(3.9), 'taxa_fixa_taxa' => self::f(3.9)],
            ]]],
            ['fields' => ['mutuante_nome' => self::f('Caixa Geral de Depósitos'), 'cenarios' => [
                ['tipo_cenario' => self::f('fixa'), 'prestacao' => self::f(950)],
            ]]],
            ['fields' => ['mutuante_nome' => self::f(null), 'cenarios' => []]],
        ]);

        $result = $service->extractFromPdf($this->threePages());

        $this->assertCount(3, $result['scenarios']);
        foreach ($result['scenarios'] as $scenario) {
            if (in_array((float) ($scenario['extracted']['tan']['value'] ?? 0), [3.5, 3.9], true)) {
                $this->assertNull($scenario['extracted']['prestacao']['value'] ?? null, 'a prestação 950 não foi colada a uma das ofertas');
            }
        }
        $loose = array_values(array_filter($result['scenarios'], fn ($s) => (float) ($s['extracted']['prestacao']['value'] ?? 0) === 950.0));
        $this->assertCount(1, $loose);
        $this->assertLessThanOrEqual(0.5, $loose[0]['confidence']['prestacao'], 'vai para «Rever»');
    }

    /** Revisão #762 (MED) — duas ofertas fixa com o mesmo montante, a 2.ª sem TAN: ficam duas. */
    public function test_two_fixed_offers_with_the_same_amount_and_a_missing_tan_stay_two(): void
    {
        $service = $this->scripted([
            ['fields' => ['mutuante_nome' => self::f('Caixa Geral de Depósitos'), 'cenarios' => [
                ['tipo_cenario' => self::f('fixa'), 'montante_credito' => self::f(200000), 'prazo_meses' => self::f(360), 'tan' => self::f(3.5)],
            ]]],
            ['fields' => ['mutuante_nome' => self::f('Caixa Geral de Depósitos'), 'cenarios' => [
                ['tipo_cenario' => self::f('fixa'), 'montante_credito' => self::f(200000), 'prazo_meses' => self::f(360), 'prestacao' => self::f(880)],
            ]]],
            ['fields' => ['mutuante_nome' => self::f(null), 'cenarios' => []]],
        ]);

        $result = $service->extractFromPdf($this->threePages());

        $this->assertCount(2, $result['scenarios']);
        $this->assertSame(3.5, (float) $result['scenarios'][0]['extracted']['tan']['value']);
        $this->assertNull($result['scenarios'][0]['extracted']['prestacao']['value'] ?? null);
        $this->assertLessThanOrEqual(0.5, $result['scenarios'][1]['confidence']['prestacao']);
    }

    /**
     * LF-101074 — a fine-15 sintética (81 páginas, secções 6–8 depois de 80
     * páginas de anexos), medida no DEV a 18/11: a parte 2 devolve um cenário
     * sem tipo e sem taxa (prazo + prestação + multirriscos). Antes ficava uma
     * 2.ª «oferta» e a oferta lida ficava sem prestação nem seguro.
     */
    public function test_the_untyped_rate_less_sections_6_to_8_of_a_long_fine_join_the_only_offer(): void
    {
        $service = $this->scripted([
            ['fields' => ['mutuante_nome' => self::f('Crédito do Norte, S.A.'), 'cenarios' => [
                ['tipo_cenario' => self::f('mista'), 'montante_credito' => self::f(339500), 'prazo_meses' => self::f(480),
                    'tan' => self::f(2.9), 'taxa_fixa_taxa' => self::f(2.9), 'taxa_fixa_meses' => self::f(24), 'spread' => self::f(0.85)],
            ]]],
            ['fields' => ['mutuante_nome' => self::f('Crédito do Norte, S.A.'), 'cenarios' => [
                ['tipo_cenario' => self::f(null), 'prazo_meses' => self::f(480), 'prestacao' => self::f(1195.87),
                    'seguro_multirriscos' => ['value' => 26.1, 'confidence' => 0.9, 'basis' => 'mensal']],
            ]]],
            ['fields' => ['mutuante_nome' => self::f(null), 'cenarios' => []]],
        ]);

        $result = $service->extractFromPdf($this->threePages());

        $this->assertCount(1, $result['scenarios'], 'uma oferta, não duas');
        $offer = $result['scenarios'][0];
        $this->assertSame(1195.87, (float) $offer['extracted']['prestacao']['value']);
        $this->assertSame(26.1, (float) $offer['extracted']['seguro_multirriscos']['value']);
        $this->assertSame(2.9, (float) $offer['extracted']['tan']['value']);
        $this->assertLessThanOrEqual(0.5, $offer['confidence']['prestacao'], 'juntado entre partes: vai para «Rever»');
        $this->assertSame(0.9, (float) $offer['confidence']['tan'], 'o que a oferta já tinha não perde confiança');
        $this->assertSame(['1', '2'], $offer['pages']);
    }

    /**
     * LF-101074 reaberto (Francisco, DEV/DeepSeek 19/11): o mesmo pedaço vem com tipo «outros» (o tipo de
     * recurso do prompt) em vez de vazio. Continua a ser a continuação da única oferta, não um «novo cenário».
     */
    public function test_sections_6_to_8_typed_outros_without_a_rate_also_join_the_only_offer(): void
    {
        $service = $this->scripted([
            ['fields' => ['mutuante_nome' => self::f('Crédito do Norte, S.A.'), 'cenarios' => [
                ['tipo_cenario' => self::f('mista'), 'montante_credito' => self::f(339500), 'prazo_meses' => self::f(480),
                    'tan' => self::f(2.9), 'taxa_fixa_taxa' => self::f(2.9), 'taxa_fixa_meses' => self::f(24), 'spread' => self::f(0.85)],
            ]]],
            ['fields' => ['mutuante_nome' => self::f('Crédito do Norte, S.A.'), 'cenarios' => [
                ['tipo_cenario' => self::f('outros'), 'prazo_meses' => self::f(480), 'prestacao' => self::f(1195.87),
                    'seguro_multirriscos' => ['value' => 26.1, 'confidence' => 0.9, 'basis' => 'mensal']],
            ]]],
            ['fields' => ['mutuante_nome' => self::f(null), 'cenarios' => []]],
        ]);

        $result = $service->extractFromPdf($this->threePages());

        $this->assertCount(1, $result['scenarios'], 'uma oferta, sem «Outros — novo cenário»');
        $offer = $result['scenarios'][0];
        $this->assertSame('mista', $offer['type']);
        $this->assertSame(1195.87, (float) $offer['extracted']['prestacao']['value']);
        $this->assertSame(26.1, (float) $offer['extracted']['seguro_multirriscos']['value']);
        $this->assertLessThanOrEqual(0.5, $offer['confidence']['prestacao']);
    }

    /** LF-101074 — uma oferta «outros» COM taxa é uma oferta: fica à parte, como antes. */
    public function test_an_outros_offer_with_a_rate_stays_its_own_offer(): void
    {
        $service = $this->scripted([
            ['fields' => ['mutuante_nome' => self::f('Crédito do Norte, S.A.'), 'cenarios' => [
                ['tipo_cenario' => self::f('mista'), 'montante_credito' => self::f(339500), 'prazo_meses' => self::f(480), 'tan' => self::f(2.9)],
            ]]],
            ['fields' => ['mutuante_nome' => self::f('Crédito do Norte, S.A.'), 'cenarios' => [
                ['tipo_cenario' => self::f('outros'), 'montante_credito' => self::f(339500), 'prazo_meses' => self::f(480), 'tan' => self::f(4.1), 'prestacao' => self::f(1400)],
            ]]],
            ['fields' => ['mutuante_nome' => self::f(null), 'cenarios' => []]],
        ]);

        $result = $service->extractFromPdf($this->threePages());

        $this->assertCount(2, $result['scenarios']);
        $this->assertNull($result['scenarios'][0]['extracted']['prestacao']['value'] ?? null);
    }

    /** LF-101074 — o mesmo pedaço sem tipo e sem taxa, com duas ofertas candidatas: não vai para nenhuma. */
    public function test_an_untyped_rate_less_part_with_two_candidate_offers_stays_apart(): void
    {
        $service = $this->scripted([
            ['fields' => ['mutuante_nome' => self::f('Crédito do Norte, S.A.'), 'cenarios' => [
                ['tipo_cenario' => self::f('fixa'), 'montante_credito' => self::f(200000), 'tan' => self::f(3.5)],
                ['tipo_cenario' => self::f('mista'), 'montante_credito' => self::f(200000), 'tan' => self::f(2.9)],
            ]]],
            ['fields' => ['mutuante_nome' => self::f('Crédito do Norte, S.A.'), 'cenarios' => [
                ['tipo_cenario' => self::f(null), 'prestacao' => self::f(950)],
            ]]],
            ['fields' => ['mutuante_nome' => self::f(null), 'cenarios' => []]],
        ]);

        $result = $service->extractFromPdf($this->threePages());

        $this->assertCount(3, $result['scenarios']);
        $this->assertNull($result['scenarios'][0]['extracted']['prestacao']['value'] ?? null);
        $this->assertNull($result['scenarios'][1]['extracted']['prestacao']['value'] ?? null);
    }

    /** LF-101074 — sem tipo e sem taxa, mas com um prazo diferente do da oferta: é outra coisa, fica à parte. */
    public function test_an_untyped_rate_less_part_that_contradicts_the_offer_stays_apart(): void
    {
        $service = $this->scripted([
            ['fields' => ['mutuante_nome' => self::f('Crédito do Norte, S.A.'), 'cenarios' => [
                ['tipo_cenario' => self::f('mista'), 'montante_credito' => self::f(339500), 'prazo_meses' => self::f(480), 'tan' => self::f(2.9)],
            ]]],
            ['fields' => ['mutuante_nome' => self::f('Crédito do Norte, S.A.'), 'cenarios' => [
                ['tipo_cenario' => self::f(null), 'prazo_meses' => self::f(360), 'prestacao' => self::f(1400)],
            ]]],
            ['fields' => ['mutuante_nome' => self::f(null), 'cenarios' => []]],
        ]);

        $result = $service->extractFromPdf($this->threePages());

        $this->assertCount(2, $result['scenarios']);
        $this->assertNull($result['scenarios'][0]['extracted']['prestacao']['value'] ?? null);
    }

    // --- o prazo de 240 s também dentro de cada pedido (revisão #762) --------

    /**
     * Respostas lentas de verdade (3 s cada) e um prazo de 10 s: a 3.ª parte
     * teria 4 s, menos do que um pedido precisa (MIN_REQUEST_SECONDS), por isso
     * nem começa. A análise acaba dentro do prazo, com as páginas lidas.
     */
    public function test_slow_responses_never_take_the_analysis_past_the_budget(): void
    {
        config(['services.fine.total_budget_seconds' => 10, 'services.fine.part_min_seconds' => 0]);
        [$provider] = $this->provider();
        Http::fake(['example.openai.azure.com/*' => function (Request $request) {
            usleep(3_000_000);
            $text = self::userText($request);
            $this->sent[] = $text;

            return $this->ok(self::model($text));
        }]);

        $started = microtime(true);
        $result = (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf(realpath(self::ONE_FINE));
        $elapsed = microtime(true) - $started;

        $this->assertLessThanOrEqual(10 + 1.5, $elapsed, 'o total fica no prazo (mais uma margem pequena)');
        $this->assertCount(2, $this->sent, 'a 3.ª parte não começou');
        $this->assertSame(2, $result['coverage']['parts_read']);
        $this->assertLessThan(87, $result['coverage']['pages_read']);
    }

    /**
     * Um 429 numa parte seguinte, com o Azure a pedir 60 s e só ~20 s de prazo:
     * o provider não espera (a espera não cabe) e a análise acaba com o que leu,
     * em vez de esperar 60 s e passar o pedido web.
     */
    public function test_a_429_wait_that_does_not_fit_the_deadline_is_not_waited(): void
    {
        config(['services.fine.total_budget_seconds' => 20, 'services.fine.part_min_seconds' => 0]);
        [$provider, $sleeps] = $this->provider();
        $calls = 0;
        Http::fake(['example.openai.azure.com/*' => function (Request $request) use (&$calls) {
            $calls++;
            if ($calls >= 2) {
                return Http::response(['error' => ['code' => '429', 'message' => 'Rate limit']], 429, ['Retry-After' => '60', 'x-ratelimit-reset-tokens' => '60s']);
            }
            $text = self::userText($request);

            return $this->ok(self::model($text));
        }]);

        $result = (new FineExtractionService($provider, new FineFieldMapper()))->extractFromPdf(realpath(self::ONE_FINE));

        $this->assertCount(0, $sleeps, 'nenhuma espera de 60 s');
        $this->assertSame(1, $result['coverage']['parts_read']);
        $this->assertLessThan(87, $result['coverage']['pages_read']);
        $this->assertCount(3, $result['scenarios'], 'as ofertas da 1.ª parte ficam');
    }

    public function test_the_http_timeout_is_capped_at_the_time_left_and_a_request_without_time_does_not_start(): void
    {
        $provider = new AzureOpenAIProvider(requestTimeoutSeconds: 150);
        $timeout = new \ReflectionMethod($provider, 'timeoutSeconds');

        $this->assertSame(150, $timeout->invoke($provider, false));
        $provider->setDeadline(microtime(true) + 7.5);
        $this->assertSame(7, $timeout->invoke($provider, false));

        Http::fake();
        $provider->setDeadline(microtime(true) + 2);
        try {
            $provider->chat([['role' => 'user', 'content' => 'x']]);
            $this->fail('sem tempo para um pedido, o pedido não começa');
        } catch (\App\Services\Mida\MidaProviderException $e) {
            $this->assertSame(408, $e->status);
        }
        Http::assertNothingSent();

        // A Mida (sem prazo) fica como estava.
        $provider->setDeadline(null);
        $this->assertSame(150, $timeout->invoke($provider, false));
    }

    /**
     * Revisão #762 (MED) — a janela da quota é partilhada: outra FINE já
     * reservou 90k dos 100k deste minuto, por isso esta espera logo antes da
     * 1.ª parte; e as reservas desta ficam na janela para a próxima ver.
     */
    public function test_two_fines_at_once_share_the_per_minute_quota(): void
    {
        config(['services.fine.tokens_per_minute' => 100000]);
        \Illuminate\Support\Facades\Cache::put('fine:tokens-per-minute-window', [[microtime(true), 90000]], 120);
        [$provider] = $this->provider();
        Http::fake(['example.openai.azure.com/*' => function (Request $request) {
            $text = self::userText($request);
            $this->sent[] = $text;

            return $this->ok(self::model($text), 40000);
        }]);
        $paced = [];

        $result = (new FineExtractionService($provider, new FineFieldMapper(), function (float $s) use (&$paced) { $paced[] = $s; }))
            ->extractFromPdf(realpath(self::ONE_FINE));

        $this->assertNotEmpty($paced);
        $this->assertGreaterThan(55, $paced[0], 'a 1.ª parte esperou pela outra FINE');
        $this->assertSame(87, $result['coverage']['pages_read']);
        $window = \Illuminate\Support\Facades\Cache::get('fine:tokens-per-minute-window');
        $this->assertGreaterThanOrEqual(1, count($window), 'as reservas desta FINE ficam visíveis às outras');
    }

    // --- as páginas de plano financeiro --------------------------------------

    public function test_only_pure_repayment_table_pages_are_left_out(): void
    {
        $rows = '';
        for ($k = 1; $k <= 40; $k++) {
            $rows .= sprintf("%d   15/%02d/2030   184.349,13 €   455,04 €   384,08 €   18,20 €   857,32 €\n", $k, ($k % 12) + 1);
        }
        $header = "N.º   Data   Capital em dívida   Juros   Amortização   Imposto do Selo   Prestação\n";

        $this->assertTrue(FineTextChunker::isRepaymentTablePage($rows . "Página 9 de 87\n"));
        // Revisão #762 (LOW) — o cabeçalho com «Prestação»/«Imposto do Selo», MTIC ou comissões: a página fica.
        $this->assertFalse(FineTextChunker::isRepaymentTablePage($header . $rows));
        $this->assertFalse(FineTextChunker::isRepaymentTablePage($rows . "MTIC 245.678,90\n"));
        $this->assertFalse(FineTextChunker::isRepaymentTablePage($rows . "Comissão de abertura 300,00\n"));
        $this->assertFalse(FineTextChunker::isRepaymentTablePage($rows . "Comissões de processamento 2,50\n"));
        $this->assertFalse(FineTextChunker::isRepaymentTablePage($rows . "Imposto do selo 18,20\n"));
        $this->assertFalse(FineTextChunker::isRepaymentTablePage($rows . "Prestação 900,00\n"));
        // Uma linha de oferta (taxa, spread, %) na página: fica.
        $this->assertFalse(FineTextChunker::isRepaymentTablePage("Oferta 4 — Taxa fixa\n" . $rows));
        $this->assertFalse(FineTextChunker::isRepaymentTablePage($rows . "TAN contratada   3,400 %\n"));
        $this->assertFalse(FineTextChunker::isRepaymentTablePage($rows . "Spread contratado 0,85\n"));
        // Poucas linhas: um quadro de 6 ofertas não é um plano financeiro.
        $this->assertFalse(FineTextChunker::isRepaymentTablePage(implode("\n", array_slice(explode("\n", $rows), 0, 6))));
    }

    public function test_the_chunks_start_at_a_fine_when_one_begins_in_the_second_half(): void
    {
        $plain = str_repeat("texto de anexo\n", 30);   // ~450 caracteres
        $fine = "FICHA DE INFORMAÇÃO NORMALIZADA EUROPEIA\nMutuante   Banco Exemplo\n" . $plain;
        $pages = [$fine, $plain, $plain, $fine, $plain, $plain];

        $chunks = FineTextChunker::chunks($pages, 2000);

        $this->assertSame([[1, 3], [4, 6]], array_map(fn ($c) => [$c['from'], $c['to']], $chunks), 'a segunda FINE começa a sua parte');
        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(2000, mb_strlen($chunk['text']));
        }
    }
}
