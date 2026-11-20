<?php

namespace Tests\Feature\Mida;

use App\Models\User;
use App\Services\Mida\AzureOpenAIProvider;
use App\Services\Mida\FireworksProvider;
use App\Services\Mida\MidaAiUsageRecorder;
use App\Services\Mida\MidaEmbedder;
use App\Services\RealEstateListingTextWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-1784 (a) — every model call leaves one `mida_ai_usage` row (numbers and
 * technical ids only), written by the provider layer, attributed to the
 * MidaProviderFactory::CONSUMERS class on the stack, and never breaking the
 * caller. Synthetic prompts only.
 */
class MidaAiUsageRecorderTest extends TestCase
{
    use MakesRealEstateProcesses;
    use RefreshDatabase;

    private const PROMPT_MARKER = 'PROMPT_MARKER_1784';

    private const ANSWER_MARKER = 'ANSWER_MARKER_1784';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.mida.azure' => [
            'endpoint' => 'https://lf1784-fake.openai.azure.com', 'api_key' => 'k', 'deployment' => 'gpt-test-1784',
            'api_version' => '2024-10-21', 'embedding_deployment' => 'embed-test-1784',
        ]]);
        config()->set('services.mida.fireworks', [
            'api_key' => 'fw-test-key', 'base_url' => 'https://api.fireworks.test/inference/v1/',
            'model' => 'accounts/fireworks/models/test-1784', 'fallback_model' => '',
            'timeout' => 60, 'stream_timeout' => 120, 'connect_timeout' => 10,
        ]);
        Http::preventStrayRequests();
        MidaAiUsageRecorder::$pruneOnWrite = false;
        MidaAiUsageRecorder::$baseTransactionLevel = DB::transactionLevel();
    }

    protected function tearDown(): void
    {
        MidaAiUsageRecorder::$pruneOnWrite = null;
        MidaAiUsageRecorder::$baseTransactionLevel = 0;
        parent::tearDown();
    }

    private function completion(array $usage = ['prompt_tokens' => 120, 'completion_tokens' => 30, 'total_tokens' => 150,
        'prompt_tokens_details' => ['cached_tokens' => 64], 'completion_tokens_details' => ['reasoning_tokens' => 7]]): array
    {
        return [
            'choices' => [['message' => ['role' => 'assistant', 'content' => self::ANSWER_MARKER], 'finish_reason' => 'stop']],
            'usage' => $usage,
        ];
    }

    private function prompt(): array
    {
        return [['role' => 'user', 'content' => self::PROMPT_MARKER]];
    }

    public function test_a_chat_call_records_one_row_with_its_tokens_and_no_content(): void
    {
        Http::fake(['lf1784-fake.openai.azure.com/*' => Http::response($this->completion())]);
        $user = User::factory()->create();
        $this->actingAs($user);

        $result = (new AzureOpenAIProvider)->chat($this->prompt());

        $this->assertSame(self::ANSWER_MARKER, $result['content']);
        $row = (array) DB::table('mida_ai_usage')->sole();
        $this->assertSame('azure', $row['provider']);
        $this->assertSame('gpt-test-1784', $row['model']);
        $this->assertSame('chat', $row['kind']);
        $this->assertSame('ok', $row['outcome']);
        $this->assertSame([120, 30, 64, 7, 1], [(int) $row['prompt_tokens'], (int) $row['completion_tokens'],
            (int) $row['cached_tokens'], (int) $row['reasoning_tokens'], (int) $row['attempts']]);
        $this->assertSame($user->id, (int) $row['user_id']);
        $this->assertNull($row['consumer'], 'no declared consumer on the stack (the test called the provider)');
        $this->assertNull($row['conversation_id']);
        $this->assertNotNull($row['duration_ms']);

        $dump = json_encode($row);
        $this->assertStringNotContainsString(self::PROMPT_MARKER, $dump);
        $this->assertStringNotContainsString(self::ANSWER_MARKER, $dump);
    }

    public function test_a_system_job_records_a_null_user(): void
    {
        Http::fake(['lf1784-fake.openai.azure.com/*' => Http::response($this->completion())]);

        (new AzureOpenAIProvider)->chat($this->prompt());

        $this->assertNull(DB::table('mida_ai_usage')->value('user_id'));
    }

    public function test_the_row_is_attributed_to_the_declared_consumer_on_the_stack(): void
    {
        $this->seedRealEstateWorld();
        $process = $this->makeProcess($this->userWithRole('Consultant'), ['stage' => 'Marketing do Imóvel']);
        Http::fake(['lf1784-fake.openai.azure.com/*' => Http::response($this->completion())]);

        (new RealEstateListingTextWriter(new AzureOpenAIProvider))->writeFor($process->fresh());

        $row = DB::table('mida_ai_usage')->sole();
        $this->assertSame(RealEstateListingTextWriter::class, $row->consumer);
        // The feature is whatever the factory declares for that consumer (main moved
        // this one from azure_only to real_estate_text, 18/11): assert the invariant.
        $this->assertSame(\App\Services\Mida\MidaProviderFactory::CONSUMERS[RealEstateListingTextWriter::class], $row->feature);
        $this->assertNotNull($row->feature);
    }

    public function test_a_failed_call_is_recorded_as_failed_and_still_throws(): void
    {
        Http::fake(['lf1784-fake.openai.azure.com/*' => Http::response(['error' => ['code' => 'boom']], 500)]);

        try {
            (new AzureOpenAIProvider)->chat($this->prompt());
            $this->fail('the provider error must reach the caller');
        } catch (RuntimeException) {
        }

        $row = DB::table('mida_ai_usage')->sole();
        $this->assertSame('failed', $row->outcome);
        $this->assertNull($row->prompt_tokens);
    }

    public function test_each_leg_of_a_streamed_fireworks_call_is_recorded_with_its_model(): void
    {
        $sse = 'data: '.json_encode(['choices' => [['delta' => ['content' => self::ANSWER_MARKER], 'index' => 0]]])."\n\n"
            .'data: '.json_encode(['choices' => [['delta' => [], 'finish_reason' => 'stop', 'index' => 0]]])."\n\n"
            .'data: '.json_encode(['choices' => [], 'usage' => ['prompt_tokens' => 11, 'completion_tokens' => 5, 'total_tokens' => 16]])."\n\n"
            ."data: [DONE]\n\n";
        Http::fake(['api.fireworks.test/*' => Http::response($sse, 200, ['Content-Type' => 'text/event-stream'])]);

        (new FireworksProvider)->chatStream($this->prompt(), [], static function (string $text): void {});

        $row = DB::table('mida_ai_usage')->sole();
        $this->assertSame('fireworks', $row->provider);
        $this->assertSame('accounts/fireworks/models/test-1784', $row->model);
        $this->assertTrue((bool) $row->streaming);
        $this->assertSame([11, 5], [(int) $row->prompt_tokens, (int) $row->completion_tokens]);
    }

    public function test_rows_inside_a_context_carry_its_conversation_and_the_outer_context_comes_back(): void
    {
        Http::fake(['lf1784-fake.openai.azure.com/*' => Http::response($this->completion())]);
        $provider = new AzureOpenAIProvider;

        MidaAiUsageRecorder::during(['conversation_id' => 41], function () use ($provider) {
            $provider->chat($this->prompt());
            MidaAiUsageRecorder::during(['conversation_id' => 42], fn () => $provider->chat($this->prompt()));
            $provider->chat($this->prompt());
        });
        $provider->chat($this->prompt());

        $this->assertSame([41, 42, 41, null], DB::table('mida_ai_usage')->orderBy('id')->pluck('conversation_id')
            ->map(fn ($id) => $id === null ? null : (int) $id)->all());
    }

    public function test_a_recording_failure_never_breaks_the_call(): void
    {
        Http::fake(['lf1784-fake.openai.azure.com/*' => Http::response($this->completion())]);
        Schema::drop('mida_ai_usage');
        Log::spy();

        $result = (new AzureOpenAIProvider)->chat($this->prompt());

        $this->assertSame(self::ANSWER_MARKER, $result['content']);
    }

    public function test_embeddings_record_their_tokens_not_their_input(): void
    {
        Http::fake(['lf1784-fake.openai.azure.com/*' => Http::response([
            'data' => [['index' => 0, 'embedding' => [0.1, 0.2]]],
            'usage' => ['prompt_tokens' => 9, 'total_tokens' => 9],
        ])]);

        (new MidaEmbedder)->embedOne(self::PROMPT_MARKER);

        $row = (array) DB::table('mida_ai_usage')->sole();
        $this->assertSame(['embedding', 'embed-test-1784', 'ok', 9], [$row['kind'], $row['model'], $row['outcome'], (int) $row['prompt_tokens']]);
        $this->assertSame(MidaEmbedder::class, $row['consumer']);
        $this->assertStringNotContainsString(self::PROMPT_MARKER, json_encode($row));
    }

    public function test_prune_removes_only_rows_past_the_retention_window(): void
    {
        $base = ['provider' => 'azure', 'kind' => 'chat', 'outcome' => 'ok'];
        DB::table('mida_ai_usage')->insert([
            $base + ['model' => 'old', 'created_at' => now()->subDays(MidaAiUsageRecorder::RETENTION_DAYS + 1)],
            $base + ['model' => 'recent', 'created_at' => now()->subDays(MidaAiUsageRecorder::RETENTION_DAYS - 1)],
        ]);

        $this->assertSame(1, MidaAiUsageRecorder::prune());
        $this->assertSame(['recent'], DB::table('mida_ai_usage')->pluck('model')->all());
    }

    public function test_the_prune_also_runs_on_write(): void
    {
        DB::table('mida_ai_usage')->insert(['provider' => 'azure', 'model' => 'old', 'kind' => 'chat', 'outcome' => 'ok',
            'created_at' => now()->subDays(MidaAiUsageRecorder::RETENTION_DAYS + 5)]);
        MidaAiUsageRecorder::$pruneOnWrite = true;
        Http::fake(['lf1784-fake.openai.azure.com/*' => Http::response($this->completion())]);

        (new AzureOpenAIProvider)->chat($this->prompt());

        $this->assertSame(['gpt-test-1784'], DB::table('mida_ai_usage')->pluck('model')->all(), 'the old row went, the new one stayed');
    }

    public function test_the_prune_on_write_never_runs_inside_a_callers_transaction(): void
    {
        DB::table('mida_ai_usage')->insert(['provider' => 'azure', 'model' => 'old', 'kind' => 'chat', 'outcome' => 'ok',
            'created_at' => now()->subDays(MidaAiUsageRecorder::RETENTION_DAYS + 5)]);
        MidaAiUsageRecorder::$pruneOnWrite = true;
        Http::fake(['lf1784-fake.openai.azure.com/*' => Http::response($this->completion())]);

        DB::transaction(fn () => (new AzureOpenAIProvider)->chat($this->prompt()));

        $this->assertEqualsCanonicalizing(['old', 'gpt-test-1784'], DB::table('mida_ai_usage')->pluck('model')->all());
    }

    public function test_a_call_that_waits_through_429s_records_one_ok_row_with_its_attempts(): void
    {
        Http::fake(['lf1784-fake.openai.azure.com/*' => Http::sequence()
            ->push(['error' => ['code' => '429']], 429, ['Retry-After' => '0'])
            ->push(['error' => ['code' => '429']], 429, ['Retry-After' => '0'])
            ->push($this->completion())]);

        (new AzureOpenAIProvider(sleeper: static function (float $s): void {}))->chat($this->prompt());

        $row = DB::table('mida_ai_usage')->sole();
        $this->assertSame('ok', $row->outcome);
        $this->assertSame(3, (int) $row->attempts);
        $this->assertSame(120, (int) $row->prompt_tokens);
    }

    public function test_a_response_format_retry_records_one_ok_row(): void
    {
        Http::fake(['lf1784-fake.openai.azure.com/*' => Http::sequence()
            ->push(['error' => ['code' => 'BadRequest', 'message' => "Invalid parameter: 'response_format' of type 'json_schema' is not supported with this model.", 'param' => 'response_format']], 400)
            ->push($this->completion())]);

        (new AzureOpenAIProvider(responseFormat: ['type' => 'json_object']))->chat($this->prompt());

        $row = DB::table('mida_ai_usage')->sole();
        $this->assertSame('ok', $row->outcome);
        $this->assertSame(2, (int) $row->attempts);
    }

    public function test_deleting_the_account_deletes_its_usage(): void
    {
        $gone = User::factory()->create();
        $stays = User::factory()->create();
        $base = ['provider' => 'azure', 'kind' => 'chat', 'outcome' => 'ok', 'created_at' => now()];
        DB::table('mida_ai_usage')->insert([$base + ['user_id' => $gone->id], $base + ['user_id' => $stays->id]]);

        $gone->delete();

        $this->assertSame([$stays->id], DB::table('mida_ai_usage')->pluck('user_id')->map(fn ($id) => (int) $id)->all());
    }
}
