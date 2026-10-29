<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Fine\FineExtractionService;
use App\Services\Mida\AzureOpenAIProvider;
use App\Services\Mida\Contracts\MidaProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100211 (R1 + S3) — stress test de 10/09 em dev: com FINEs seguidas, 9 de
 * 36 pedidos levaram 429. O Azure mandava `Retry-After: 30` mas a janela de
 * tokens só repunha aos 87 s (`x-ratelimit-reset-tokens`), por isso as 3
 * tentativas × 30 s da Mida caíam todas dentro da janela esgotada.
 *
 * Fixa: (a) a FINE espera pela MAIOR indicação do Azure, dentro de um orçamento
 * total e de um número máximo de pedidos; (b) a Mida continua com 3 ×
 * Retry-After; (c) 429 esgotado e falha de ligação chegam à GC como mensagens
 * claras — nunca o texto do cURL. Nenhum teste dorme: o sleeper só regista.
 */
class FineAzureRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'example.openai.azure.com/*';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.mida.azure.endpoint' => 'https://example.openai.azure.com',
            'services.mida.azure.api_key' => 'test-key',
            'services.mida.azure.deployment' => 'gpt-test',
            'services.mida.azure.api_version' => '2024-10-21',
            'services.mida.max_tokens' => 2048,
            'services.mida.temperature' => 0.4,
        ]);
    }

    private function ok(string $content = '{"fields":{}}')
    {
        return Http::response([
            'choices' => [['message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        ]);
    }

    private function tooMany(array $headers)
    {
        return Http::response(['error' => ['code' => '429', 'message' => 'Rate limit']], 429, $headers);
    }

    /** @return array{0: AzureOpenAIProvider, 1: \ArrayObject} */
    private function fineProvider(int $budget = 120, int $attempts = 5): array
    {
        $sleeps = new \ArrayObject();
        $provider = new AzureOpenAIProvider(
            maxTokens: 4000,
            rateLimitBudgetSeconds: $budget,
            rateLimitMaxAttempts: $attempts,
            sleeper: function (float $s) use ($sleeps) { $sleeps[] = $s; },
        );

        return [$provider, $sleeps];
    }

    public function test_a_fine_429_waits_for_the_token_window_not_just_retry_after(): void
    {
        Http::fakeSequence(self::URL)
            ->push(['error' => []], 429, ['Retry-After' => '30', 'x-ratelimit-reset-tokens' => '87'])
            ->pushResponse($this->ok('{"fields":{"ok":1}}'));

        [$provider, $sleeps] = $this->fineProvider();
        $result = $provider->chat([['role' => 'user', 'content' => 'x']]);

        $this->assertSame('{"fields":{"ok":1}}', $result['content']);
        $this->assertCount(1, $sleeps);
        // A maior indicação (87 s) + jitter até 1 s — não os 30 s do Retry-After.
        $this->assertGreaterThanOrEqual(87.0, $sleeps[0]);
        $this->assertLessThanOrEqual(88.0, $sleeps[0]);
        Http::assertSentCount(2);
    }

    public function test_retry_after_ms_and_duration_formats_are_understood(): void
    {
        $this->assertSame(87.0, AzureOpenAIProvider::parseDuration('87'));
        $this->assertSame(87.0, AzureOpenAIProvider::parseDuration('1m27s'));
        $this->assertSame(360.0, AzureOpenAIProvider::parseDuration('6m0s'));
        $this->assertSame(0.5, AzureOpenAIProvider::parseDuration('500ms'));
        $this->assertSame(1.5, AzureOpenAIProvider::parseDuration('1500', millis: true));
        $this->assertNull(AzureOpenAIProvider::parseDuration('Wed, 10 Sep 2026 18:00:00 GMT'));
        $this->assertNull(AzureOpenAIProvider::parseDuration(''));
        $this->assertNull(AzureOpenAIProvider::parseDuration(null));
    }

    /**
     * Revisão M-1: com `x-ratelimit-reset-tokens: 125` (mais do que o orçamento
     * de 120 s) a FINE desistia logo — 0 esperas, 1 pedido —, enquanto a Mida
     * esperava os 30 s do Retry-After e passava.
     */
    public function test_when_the_token_window_passes_the_budget_the_fine_still_waits_retry_after(): void
    {
        Http::fakeSequence(self::URL)
            ->push(['error' => []], 429, ['Retry-After' => '30', 'x-ratelimit-reset-tokens' => '125'])
            ->pushResponse($this->ok('{"fields":{"ok":1}}'));

        [$provider, $sleeps] = $this->fineProvider(budget: 120, attempts: 5);
        $result = $provider->chat([['role' => 'user', 'content' => 'x']]);

        $this->assertSame('{"fields":{"ok":1}}', $result['content']);
        $this->assertCount(1, $sleeps);
        $this->assertGreaterThanOrEqual(30.0, $sleeps[0]);
        $this->assertLessThanOrEqual(31.0, $sleeps[0]);
        Http::assertSentCount(2);
    }

    public function test_the_short_wait_is_capped_to_what_is_left_of_the_budget(): void
    {
        Http::fakeSequence(self::URL)
            ->push(['error' => []], 429, ['Retry-After' => '30', 'x-ratelimit-reset-tokens' => '100'])
            ->push(['error' => []], 429, ['Retry-After' => '15', 'x-ratelimit-reset-tokens' => '125'])
            ->pushResponse($this->ok('{"fields":{"ok":2}}'));

        [$provider, $sleeps] = $this->fineProvider(budget: 120, attempts: 5);
        $result = $provider->chat([['role' => 'user', 'content' => 'x']]);

        $this->assertSame('{"fields":{"ok":2}}', $result['content']);
        $this->assertCount(2, $sleeps);
        $this->assertGreaterThanOrEqual(100.0, $sleeps[0], 'a janela de tokens cabia: espera-se por ela');
        $this->assertGreaterThanOrEqual(15.0, $sleeps[1], 'depois só cabe o Retry-After');
        $this->assertLessThanOrEqual(120.0, array_sum($sleeps->getArrayCopy()));
    }

    /**
     * Revisão R-6: a espera curta é limitada ao que resta — com 30 s de orçamento
     * e Retry-After 30, o jitter não a pode levar acima dos 30 s.
     */
    public function test_the_short_wait_never_passes_the_budget_by_the_jitter(): void
    {
        Http::fakeSequence(self::URL)
            ->push(['error' => []], 429, ['Retry-After' => '30', 'x-ratelimit-reset-tokens' => '125'])
            ->pushResponse($this->ok('{"fields":{"ok":4}}'));

        [$provider, $sleeps] = $this->fineProvider(budget: 30, attempts: 5);
        $provider->chat([['role' => 'user', 'content' => 'x']]);

        $this->assertCount(1, $sleeps);
        $this->assertSame(30.0, $sleeps[0]);
    }

    public function test_it_gives_up_only_when_not_even_retry_after_fits(): void
    {
        Http::fakeSequence(self::URL)
            ->push(['error' => []], 429, ['Retry-After' => '30', 'x-ratelimit-reset-tokens' => '100'])
            ->push(['error' => []], 429, ['Retry-After' => '30', 'x-ratelimit-reset-tokens' => '100'])
            ->pushResponse($this->ok());

        [$provider, $sleeps] = $this->fineProvider(budget: 120, attempts: 5);

        try {
            $provider->chat([['role' => 'user', 'content' => 'x']]);
            $this->fail('com ~19 s de orçamento, um Retry-After de 30 s já não cabe');
        } catch (RuntimeException $e) {
            $this->assertSame(AzureOpenAIProvider::RATE_LIMITED_MESSAGE, $e->getMessage());
        }
        $this->assertCount(1, $sleeps);
        Http::assertSentCount(2);
    }

    /** Revisão L-2: uma pista a 0 não pode gastar as tentativas em ~2 s. */
    public function test_a_zero_hint_still_waits_a_sane_minimum(): void
    {
        $sequence = Http::fakeSequence(self::URL);
        for ($i = 0; $i < 4; $i++) {
            $sequence->push(['error' => []], 429, ['Retry-After' => '0']);
        }
        $sequence->pushResponse($this->ok('{"fields":{"ok":3}}'));

        [$provider, $sleeps] = $this->fineProvider(budget: 120, attempts: 5);
        $provider->chat([['role' => 'user', 'content' => 'x']]);

        $waits = $sleeps->getArrayCopy();
        $this->assertCount(4, $waits);
        foreach ($waits as $i => $wait) {
            $this->assertGreaterThanOrEqual(($i + 1) * 5.0, $wait, 'espera ' . ($i + 1));
        }
        $this->assertLessThanOrEqual(120.0, array_sum($waits));
    }

    /**
     * Revisão P-7: quando a janela de tokens não cabe no orçamento e se espera a
     * indicação curta, o mínimo de 5 s × tentativa também vale — o mínimo só
     * estava fixado no caminho em que a maior indicação cabe.
     */
    public function test_the_capped_fallback_wait_keeps_the_minimum(): void
    {
        Http::fakeSequence(self::URL)
            ->push(['error' => []], 429, ['Retry-After' => '0', 'x-ratelimit-reset-tokens' => '200'])
            ->push(['error' => []], 429, ['Retry-After' => '0', 'x-ratelimit-reset-tokens' => '200'])
            ->pushResponse($this->ok('{"fields":{"ok":5}}'));

        [$provider, $sleeps] = $this->fineProvider(budget: 120, attempts: 5);
        $provider->chat([['role' => 'user', 'content' => 'x']]);

        $waits = $sleeps->getArrayCopy();
        $this->assertCount(2, $waits);
        $this->assertGreaterThanOrEqual(5.0, $waits[0], '1.ª espera: mínimo de 5 s');
        $this->assertLessThanOrEqual(6.0, $waits[0], 'a janela de 200 s não cabe: é a espera curta');
        $this->assertGreaterThanOrEqual(10.0, $waits[1], '2.ª espera: mínimo de 10 s');
        $this->assertLessThanOrEqual(11.0, $waits[1]);
    }

    /** O jitter fica entre 0 e 1 s acima da indicação do Azure (antes sem teste). */
    public function test_every_wait_is_the_hint_plus_at_most_one_second_of_jitter(): void
    {
        $sequence = Http::fakeSequence(self::URL);
        for ($i = 0; $i < 10; $i++) {
            $sequence->push(['error' => []], 429, ['Retry-After' => '30', 'x-ratelimit-reset-tokens' => '30'])
                ->pushResponse($this->ok());
        }

        for ($run = 0; $run < 10; $run++) {
            [$provider, $sleeps] = $this->fineProvider();
            $provider->chat([['role' => 'user', 'content' => 'x']]);
            $this->assertCount(1, $sleeps);
            $this->assertGreaterThanOrEqual(30.0, $sleeps[0]);
            $this->assertLessThanOrEqual(31.0, $sleeps[0]);
        }
    }

    /**
     * Revisão L-3: o 400 do JSON mode não contava para o máximo (6 pedidos com
     * «máx. 5»), não era lembrado e o aviso no log não tinha teste.
     */
    public function test_the_json_mode_fallback_counts_as_an_attempt_is_logged_and_remembered(): void
    {
        Log::spy();

        $sequence = Http::fakeSequence(self::URL)
            ->push(['error' => ['code' => 'BadRequest', 'message' => "Invalid parameter: 'response_format' of type 'json_object' is not supported with this model."]], 400);
        for ($i = 0; $i < 4; $i++) {
            $sequence->push(['error' => []], 429, ['Retry-After' => '1']);
        }
        $sequence->pushResponse($this->ok('{"fields":{"second":1}}'));

        $sleeps = new \ArrayObject();
        $provider = new AzureOpenAIProvider(
            maxTokens: 4000,
            rateLimitBudgetSeconds: 120,
            rateLimitMaxAttempts: 5,
            responseFormat: ['type' => 'json_object'],
            sleeper: function (float $s) use ($sleeps) { $sleeps[] = $s; },
        );

        try {
            $provider->chat([['role' => 'system', 'content' => 'Devolve JSON.']]);
            $this->fail('400 + 4 × 429 esgota os 5 pedidos');
        } catch (RuntimeException $e) {
            $this->assertSame(AzureOpenAIProvider::RATE_LIMITED_MESSAGE, $e->getMessage());
        }
        Http::assertSentCount(5);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains((string) $message, 'rejected response_format'))->once();

        // A chamada seguinte já não manda o response_format (nem paga outro 400).
        $result = $provider->chat([['role' => 'system', 'content' => 'Devolve JSON.']]);
        $this->assertSame('{"fields":{"second":1}}', $result['content']);
        $sent = Http::recorded()->map(fn ($pair) => $pair[0]->data())->values();
        $this->assertCount(6, $sent);
        $this->assertArrayNotHasKey('response_format', $sent[5]);
    }

    /**
     * Decisão L-3 (11/09): a recusa do JSON mode vale só para o pedido. Um 400
     * causado pelo prompt («'messages' must contain the word 'json'…») ficava
     * lembrado no processo e desligava o JSON mode para todas as FINEs seguintes
     * do worker; o pedido seguinte resolve um provider novo e volta a usá-lo.
     */
    public function test_a_json_mode_rejection_is_not_remembered_by_the_next_request(): void
    {
        Http::fakeSequence(self::URL)
            ->push(['error' => ['code' => 'BadRequest', 'message' => "'messages' must contain the word 'json' in some form, to use 'response_format' of type 'json_object'."]], 400)
            ->pushResponse($this->ok('{"fields":{"first":1}}'))
            ->pushResponse($this->ok('{"fields":{"second":1}}'));

        $providerOf = fn () => (new \ReflectionProperty(FineExtractionService::class, 'provider'))->getValue(app(FineExtractionService::class));

        $first = $providerOf();
        $first->chat([['role' => 'user', 'content' => 'x']]);

        $next = $providerOf();
        $this->assertNotSame($first, $next, 'cada pedido resolve um provider novo');
        $this->assertSame('{"fields":{"second":1}}', $next->chat([['role' => 'user', 'content' => 'x']])['content']);

        $sent = Http::recorded()->map(fn ($pair) => $pair[0]->data())->values();
        $this->assertCount(3, $sent);
        $this->assertArrayHasKey('response_format', $sent[0]);
        $this->assertArrayNotHasKey('response_format', $sent[1]);
        $this->assertArrayHasKey('response_format', $sent[2], 'o pedido seguinte volta a usar o JSON mode');
    }

    public function test_the_wait_budget_is_never_exceeded_and_ends_in_a_clear_message(): void
    {
        // Cada 429 pede 50 s: 50 + 50 cabem em 120, a 3.ª espera já não.
        Http::fake([self::URL => $this->tooMany(['x-ratelimit-reset-tokens' => '50'])]);

        [$provider, $sleeps] = $this->fineProvider(budget: 120, attempts: 5);

        try {
            $provider->chat([['role' => 'user', 'content' => 'x']]);
            $this->fail('um 429 que não passa dentro do orçamento tem de falhar');
        } catch (RuntimeException $e) {
            $this->assertSame(AzureOpenAIProvider::RATE_LIMITED_MESSAGE, $e->getMessage());
        }

        $this->assertCount(2, $sleeps);
        $this->assertLessThanOrEqual(120.0, array_sum($sleeps->getArrayCopy()));
        Http::assertSentCount(3);
    }

    public function test_the_fine_stops_at_the_maximum_number_of_attempts(): void
    {
        Http::fake([self::URL => $this->tooMany(['Retry-After' => '1'])]);

        [$provider, $sleeps] = $this->fineProvider(budget: 120, attempts: 5);

        try {
            $provider->chat([['role' => 'user', 'content' => 'x']]);
            $this->fail('429 em todas as tentativas tem de falhar');
        } catch (RuntimeException $e) {
            $this->assertSame(AzureOpenAIProvider::RATE_LIMITED_MESSAGE, $e->getMessage());
        }

        Http::assertSentCount(5);
        $this->assertCount(4, $sleeps);
    }

    public function test_mida_chat_keeps_three_attempts_on_retry_after(): void
    {
        Http::fake([self::URL => $this->tooMany(['Retry-After' => '30', 'x-ratelimit-reset-tokens' => '87'])]);

        $sleeps = new \ArrayObject();
        $mida = new AzureOpenAIProvider(sleeper: function (float $s) use ($sleeps) { $sleeps[] = $s; });

        try {
            $mida->chat([['role' => 'user', 'content' => 'x']]);
            $this->fail('a Mida continua a desistir ao 3.º 429');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('sobrecarregado', $e->getMessage());
        }

        Http::assertSentCount(3);
        $this->assertSame([30.0, 30.0], $sleeps->getArrayCopy());
    }

    public function test_only_the_fine_binding_carries_the_long_budget(): void
    {
        config(['services.fine.rate_limit_budget_seconds' => 120, 'services.fine.rate_limit_max_attempts' => 5]);

        $service = app(FineExtractionService::class);
        $fine = (new \ReflectionProperty($service, 'provider'))->getValue($service);
        $mida = app(MidaProvider::class);

        $budget = fn ($p) => (new \ReflectionProperty(AzureOpenAIProvider::class, 'rateLimitBudgetSeconds'))->getValue($p);
        $attempts = fn ($p) => (new \ReflectionProperty(AzureOpenAIProvider::class, 'rateLimitMaxAttempts'))->getValue($p);

        $this->assertSame(120, $budget($fine));
        $this->assertSame(5, $attempts($fine));
        $this->assertNull($budget($mida));
        $this->assertSame(3, $attempts($mida));
    }

    public function test_a_connection_failure_becomes_a_clear_message_without_the_endpoint(): void
    {
        Http::fake(function () {
            throw new ConnectionException('cURL error 28: Operation timed out after 60001 milliseconds for https://example.openai.azure.com/openai/deployments/gpt-test/chat/completions');
        });

        [$provider] = $this->fineProvider();

        try {
            $provider->chat([['role' => 'user', 'content' => 'x']]);
            $this->fail('uma ligação falhada tem de falhar');
        } catch (RuntimeException $e) {
            $this->assertSame(AzureOpenAIProvider::UNREACHABLE_MESSAGE, $e->getMessage());
            $this->assertStringNotContainsString('azure.com', $e->getMessage());
        }
    }

    /** O caminho completo: o que a GC lê no 422 do «Adiciona mais FINES». */
    public function test_the_analyze_endpoint_surfaces_the_rate_limit_and_timeout_messages(): void
    {
        foreach (['CreditTeamManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        config([
            'services.fine.enabled' => true,
            // Orçamento 0: o primeiro 429 já não pode esperar — o teste não dorme.
            'services.fine.rate_limit_budget_seconds' => 0,
        ]);
        Storage::fake('private');

        $dir = sys_get_temp_dir() . '/fine-429-' . uniqid();
        mkdir($dir, 0700, true);
        $stub = $dir . (PHP_OS_FAMILY === 'Windows' ? '/pdftotext.bat' : '/pdftotext');
        $stubContents = PHP_OS_FAMILY === 'Windows'
            ? "@echo off\r\necho FINE Banco Exemplo - Montante do emprestimo 150 000,00 EUR\r\n"
            : "#!/bin/bash\necho 'FINE Banco Exemplo — Montante do empréstimo 150 000,00 EUR'\n";
        file_put_contents($stub, $stubContents);
        if (PHP_OS_FAMILY !== 'Windows') {
            chmod($stub, 0755);
        }
        config(['services.fine.pdftotext_bin' => $stub]);

        $status = new ProposalStatus();
        $status->forceFill(['slug' => 'funding-pending-validation-429', 'name' => 'Pendente', 'business_sector_id' => 2])->save();
        $gc = User::factory()->create();
        $gc->assignRole('CreditTeamManager');
        $creator = User::factory()->create();
        $creator->assignRole('Consultant');
        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => $creator->id,
            'credit_manager_id' => $gc->id,
            'stage' => 'Novo',
            'priority' => 'media',
        ]);

        try {
            Http::fake([self::URL => $this->tooMany(['Retry-After' => '30'])]);
            $this->actingAs($gc)
                ->post(route('process.analyze-fine', $proposal->id), ['fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')])
                ->assertStatus(422)
                ->assertJson(['success' => false, 'message' => AzureOpenAIProvider::RATE_LIMITED_MESSAGE]);

            Http::fake(function () {
                throw new ConnectionException('cURL error 28: timed out for https://example.openai.azure.com/x');
            });
            $this->actingAs($gc)
                ->post(route('process.analyze-fine', $proposal->id), ['fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf')])
                ->assertStatus(422)
                ->assertJson(['success' => false, 'message' => AzureOpenAIProvider::UNREACHABLE_MESSAGE]);
        } finally {
            @unlink($stub);
            @rmdir($dir);
        }
    }
}
