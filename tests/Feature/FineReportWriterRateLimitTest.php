<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Models\ProposalClientReport;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Fine\FineReportWriter;
use App\Services\Mida\AzureOpenAIProvider;
use App\Services\Mida\Contracts\MidaProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100211 — decisão do André (11/09): o rascunho do relatório gasta a mesma
 * quota por minuto do Azure que a extração da FINE (a GC gera-o normalmente logo
 * a seguir a aplicar uma FINE), por isso tem a mesma espera longa em 429: até
 * 120 s no total, no máximo 5 pedidos, cada espera = a maior indicação do Azure
 * + jitter. O limite de resposta e a temperatura continuam os da Mida; a Mida
 * (chat) fica com 3 × Retry-After.
 */
class FineReportWriterRateLimitTest extends TestCase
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
            'services.fine.max_tokens' => 4000,
            'services.fine.temperature' => 0.0,
            'services.fine.rate_limit_budget_seconds' => 120,
            'services.fine.rate_limit_max_attempts' => 5,
        ]);
    }

    private function proposalWithOffer(): Proposal
    {
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $status = new ProposalStatus();
        $status->forceFill(['slug' => 'funding-pending-validation-rl', 'name' => 'Pendente', 'business_sector_id' => 2])->save();

        $p = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'stage' => 'Documentos Aprovados',
            'priority' => 'media',
        ]);
        FundingSimulationMap::create([
            'proposal_id' => $p->id,
            'scenario_index' => 0,
            'bank_name' => 'CGD',
            'prestacao' => '951,59',
            'despesas_totais' => '981,93',
        ]);

        return $p;
    }

    private function ok(string $content)
    {
        return Http::response([
            'choices' => [['message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        ]);
    }

    private function writerProvider(): AzureOpenAIProvider
    {
        $writer = app(FineReportWriter::class);

        return (new \ReflectionProperty($writer, 'provider'))->getValue($writer);
    }

    private function prop(AzureOpenAIProvider $provider, string $name)
    {
        return (new \ReflectionProperty(AzureOpenAIProvider::class, $name))->getValue($provider);
    }

    public function test_the_report_writer_binding_carries_the_fine_rate_limit_policy_and_mida_limits(): void
    {
        $writer = $this->writerProvider();

        $this->assertSame(120, $this->prop($writer, 'rateLimitBudgetSeconds'));
        $this->assertSame(5, $this->prop($writer, 'rateLimitMaxAttempts'));
        // Resposta e temperatura: as da Mida, não as da FINE.
        $this->assertNull($this->prop($writer, 'maxTokens'));
        $this->assertNull($this->prop($writer, 'temperature'));
        $this->assertNull($this->prop($writer, 'responseFormat'));

        // A Mida (chat) continua sem orçamento longo.
        $this->assertNull($this->prop(app(MidaProvider::class), 'rateLimitBudgetSeconds'));
        $this->assertSame(3, $this->prop(app(MidaProvider::class), 'rateLimitMaxAttempts'));
    }

    public function test_a_429_waits_for_the_token_window_and_the_draft_is_written(): void
    {
        Http::fakeSequence(self::URL)
            ->push(['error' => ['code' => '429']], 429, ['Retry-After' => '30', 'x-ratelimit-reset-tokens' => '87'])
            ->pushResponse($this->ok('O montante de empréstimo simulado pelo Banco CGD tem uma prestação mensal de 951,59€.'));

        $sleeps = new \ArrayObject();
        $provider = new AzureOpenAIProvider(
            rateLimitBudgetSeconds: (int) config('services.fine.rate_limit_budget_seconds'),
            rateLimitMaxAttempts: (int) config('services.fine.rate_limit_max_attempts'),
            sleeper: function (float $s) use ($sleeps) { $sleeps[] = $s; },
        );

        $result = (new FineReportWriter($provider))->writeFor($this->proposalWithOffer(), 0);

        $this->assertStringContainsString('prestação mensal de 951,59€', $result['draft']);
        $this->assertCount(1, $sleeps);
        $this->assertGreaterThanOrEqual(87.0, $sleeps[0]);
        $this->assertLessThanOrEqual(88.0, $sleeps[0]);

        $sent = Http::recorded()->map(fn ($pair) => $pair[0]->data())->values();
        $this->assertCount(2, $sent);
        $this->assertSame(2048, $sent[1]['max_tokens'], 'o limite de resposta continua o da Mida');
        $this->assertEqualsWithDelta(0.4, $sent[1]['temperature'], 0.0001, 'a temperatura continua a da Mida');
        $this->assertArrayNotHasKey('response_format', $sent[1]);
    }

    /** Revisão M-1, também no rascunho: a janela de tokens passa o orçamento, o Retry-After cabe. */
    public function test_the_writer_waits_retry_after_when_the_token_window_passes_the_budget(): void
    {
        Http::fakeSequence(self::URL)
            ->push(['error' => ['code' => '429']], 429, ['Retry-After' => '30', 'x-ratelimit-reset-tokens' => '125'])
            ->pushResponse($this->ok('O montante de empréstimo simulado pelo Banco CGD tem uma prestação mensal de 951,59€.'));

        $sleeps = new \ArrayObject();
        $provider = new AzureOpenAIProvider(
            rateLimitBudgetSeconds: (int) config('services.fine.rate_limit_budget_seconds'),
            rateLimitMaxAttempts: (int) config('services.fine.rate_limit_max_attempts'),
            sleeper: function (float $s) use ($sleeps) { $sleeps[] = $s; },
        );

        $result = (new FineReportWriter($provider))->writeFor($this->proposalWithOffer(), 0);

        $this->assertStringContainsString('951,59€', $result['draft']);
        $this->assertCount(1, $sleeps);
        $this->assertLessThanOrEqual(31.0, $sleeps[0]);
    }

    public function test_an_exhausted_budget_ends_in_the_rate_limit_message(): void
    {
        Http::fake([self::URL => Http::response(['error' => ['code' => '429']], 429, ['x-ratelimit-reset-tokens' => '50'])]);

        $sleeps = new \ArrayObject();
        $provider = new AzureOpenAIProvider(
            rateLimitBudgetSeconds: 120,
            rateLimitMaxAttempts: 5,
            sleeper: function (float $s) use ($sleeps) { $sleeps[] = $s; },
        );

        try {
            (new FineReportWriter($provider))->writeFor($this->proposalWithOffer(), 0);
            $this->fail('um 429 que não passa dentro do orçamento tem de falhar');
        } catch (RuntimeException $e) {
            $this->assertSame(AzureOpenAIProvider::RATE_LIMITED_MESSAGE, $e->getMessage());
            $this->assertStringContainsString('limite de utilização', $e->getMessage());
        }

        Http::assertSentCount(3);
        $this->assertLessThanOrEqual(120.0, array_sum($sleeps->getArrayCopy()));
    }

    /** O caminho da GC: o 422 do «Gerar rascunho com a Mida» traz a mensagem. */
    public function test_the_ai_draft_endpoint_returns_the_rate_limit_message(): void
    {
        config([
            'services.fine.enabled' => true,
            // Orçamento 0: o primeiro 429 já não pode esperar — o teste não dorme.
            'services.fine.rate_limit_budget_seconds' => 0,
        ]);
        Role::findOrCreate('CEO', 'web');
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $p = $this->proposalWithOffer();

        Http::fake([self::URL => Http::response(['error' => ['code' => '429']], 429, ['Retry-After' => '30'])]);

        $this->actingAs($ceo)
            ->postJson(route('process.client-report.ai-draft', ['id' => $p->id]), ['scenario_index' => 0])
            ->assertStatus(422)
            ->assertJson(['success' => false, 'message' => AzureOpenAIProvider::RATE_LIMITED_MESSAGE]);

        Http::assertSentCount(1);
        $this->assertNull(ProposalClientReport::where('proposal_id', $p->id)->value('ai_draft'));
    }
}
