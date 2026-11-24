<?php

namespace App\Services\Mida;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SensitiveParameter;

/**
 * Wraps the Azure OpenAI embeddings endpoint (text-embedding-3-small) used by
 * Mida's product-docs knowledge base. Shares the chat deployment's endpoint,
 * key and api-version; only the deployment name differs.
 *
 * Mirrors {@see AzureOpenAIProvider}: 429 retry with backoff, defensive errors.
 */
class MidaEmbedder
{
    private const MAX_ATTEMPTS = 3;

    /** Azure caps embeddings requests; stay well under it when ingesting. */
    private const MAX_BATCH = 96;

    /**
     * Embed one or more strings. Returns a list of float vectors in input order.
     *
     * @param  list<string>  $inputs
     * @return list<list<float>>
     */
    public function embed(array $inputs): array
    {
        $inputs = array_values($inputs);
        if ($inputs === []) {
            return [];
        }

        $vectors = [];
        foreach (array_chunk($inputs, self::MAX_BATCH) as $batch) {
            foreach ($this->embedBatch($batch) as $vector) {
                $vectors[] = $vector;
            }
        }

        return $vectors;
    }

    /**
     * Embed a single string, returning its vector. Only the searches call this
     * (with the person's question; ingestion uses embed()), so it takes the
     * query-only timeout and attempts (LF-101135, services.mida.search_fallback.
     * query_*; the defaults are the 60 s and 3 attempts of embed()).
     */
    public function embedOne(#[SensitiveParameter] string $input): array
    {
        $settings = (array) config('services.mida.search_fallback', []);
        $timeout = max(1, (int) ($settings['query_timeout'] ?? 60));
        $attempts = max(1, (int) ($settings['query_attempts'] ?? self::MAX_ATTEMPTS));

        return $this->embedBatch([$input], $timeout, $attempts)[0] ?? [];
    }

    private function embedBatch(#[SensitiveParameter] array $batch, int $timeout = 60, int $maxAttempts = self::MAX_ATTEMPTS): array
    {
        $azure = config('services.mida.azure');

        $endpoint = rtrim((string) ($azure['endpoint'] ?? ''), '/');
        $deployment = $azure['embedding_deployment'] ?? null;
        $apiVersion = $azure['api_version'] ?? null;

        if (empty($endpoint) || empty($azure['api_key']) || empty($deployment)) {
            throw new RuntimeException('Mida (Azure OpenAI embeddings) não está configurado.');
        }

        $url = "{$endpoint}/openai/deployments/{$deployment}/embeddings?api-version={$apiVersion}";

        $attempt = 0;
        $started = microtime(true);
        $elapsed = static fn (): int => (int) round((microtime(true) - $started) * 1000);
        while (true) {
            $attempt++;

            $response = Http::withHeaders([
                'api-key' => $azure['api_key'],
                'Content-Type' => 'application/json',
            ])->timeout($timeout)->post($url, ['input' => $batch]);

            if ($response->status() === 429 && $attempt < $maxAttempts) {
                $retryAfter = (int) ($response->header('Retry-After') ?: ($attempt * 5));
                usleep(max(1, $retryAfter) * 1_000_000);

                continue;
            }

            if (! $response->successful()) {
                Log::error('Mida Azure OpenAI embeddings error', [
                    'status' => $response->status(),
                ]);
                MidaAiUsageRecorder::recordEmbedding((string) $deployment, null, false, $attempt, $elapsed());

                throw new RuntimeException('Falha ao gerar embeddings (HTTP '.$response->status().').');
            }

            // Azure returns data items carrying their input index; sort by it so
            // the returned vectors line up with the input order regardless.
            $data = $response->json('data') ?? [];
            // LF-1784 (a) — tokens only, never the input text.
            $tokens = $response->json('usage.prompt_tokens');
            MidaAiUsageRecorder::recordEmbedding((string) $deployment, is_numeric($tokens) ? (int) $tokens : null, true, $attempt, $elapsed());
            usort($data, fn ($a, $b) => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));

            return array_map(fn ($item) => $item['embedding'] ?? [], $data);
        }
    }
}
