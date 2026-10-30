<?php

namespace App\Services\MarketingStudio;

use App\Services\MarketingStudio\Contracts\ImageGenerator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * LF-1558 — imagens do Estúdio pelo Azure OpenAI (gpt-image-1 ou o deployment
 * que MARKETING_STUDIO_IMAGE_DEPLOYMENT nomear).
 *
 * Sem referências: POST …/openai/deployments/{d}/images/generations (JSON).
 * Com referências (fotografia da casa, retrato da Mida): …/images/edits em
 * multipart, com cada referência como `image[]`. As duas respostas trazem
 * `data[].b64_json`.
 *
 * Declarado em MidaProviderFactory::CONSUMERS como azure_only: o prompt pode
 * levar dados de uma casa e só sai para o Azure. Nunca regista o endpoint, a
 * chave, o prompt nem a resposta — só o estado HTTP e o id do pedido.
 */
class AzureOpenAIImageGenerator implements ImageGenerator
{
    public const UNAVAILABLE_MESSAGE = 'A geração de imagens não está configurada neste ambiente.';

    public const UNREACHABLE_MESSAGE = 'Não foi possível contactar o serviço de imagens (a ligação falhou ou demorou demasiado). Tente novamente dentro de instantes.';

    public const RATE_LIMITED_MESSAGE = 'O serviço de imagens está no limite de utilização neste momento. Tente novamente dentro de um minuto.';

    public const REFUSED_MESSAGE = 'O pedido foi recusado pelo filtro de conteúdo do serviço de imagens. Reformule o texto e tente novamente.';

    public const FAILED_MESSAGE = 'O serviço de imagens não devolveu imagens. Tente novamente; se voltar a acontecer, avise a equipa técnica.';

    private function config(string $key): mixed
    {
        return config('services.marketing_studio.image.'.$key);
    }

    public function available(): bool
    {
        return filled($this->config('deployment'))
            && filled($this->config('endpoint'))
            && filled($this->config('api_key'));
    }

    public function model(): string
    {
        return (string) $this->config('deployment');
    }

    public function generate(string $prompt, int $count, string $size, array $references = []): array
    {
        if (! $this->available()) {
            throw new RuntimeException(self::UNAVAILABLE_MESSAGE);
        }

        $base = rtrim((string) $this->config('endpoint'), '/')
            .'/openai/deployments/'.rawurlencode((string) $this->config('deployment'))
            .'/images/';
        $query = '?api-version='.rawurlencode((string) $this->config('api_version'));
        $fields = [
            'prompt' => $prompt,
            'n' => max(1, min(4, $count)),
            'size' => $size,
            'quality' => (string) $this->config('quality'),
        ];

        $request = Http::withHeaders(['api-key' => (string) $this->config('api_key')])
            ->timeout(max(30, (int) $this->config('timeout')))
            ->connectTimeout(10);

        try {
            if ($references === []) {
                $response = $request->asJson()->post($base.'generations'.$query, $fields + ['output_format' => 'png']);
            } else {
                foreach ($references as $i => $path) {
                    $bytes = @file_get_contents($path);
                    if ($bytes === false) {
                        continue;
                    }
                    $request = $request->attach('image[]', $bytes, 'referencia-'.$i.'.'.(pathinfo($path, PATHINFO_EXTENSION) ?: 'png'));
                }
                $response = $request->post($base.'edits'.$query, array_map('strval', $fields));
            }
        } catch (ConnectionException) {
            Log::warning('Marketing studio image call: connection failed');

            throw new RuntimeException(self::UNREACHABLE_MESSAGE);
        }

        return $this->images($response, $fields['n']);
    }

    /** @return array<int, string> */
    private function images(Response $response, int $count): array
    {
        $context = [
            'status' => $response->status(),
            'request_id' => $response->header('apim-request-id') ?: $response->header('x-request-id') ?: null,
        ];

        if ($response->status() === 429) {
            Log::warning('Marketing studio image call: rate limited', $context);

            throw new RuntimeException(self::RATE_LIMITED_MESSAGE);
        }

        if ($response->status() === 400 && in_array($response->json('error.code'), ['content_policy_violation', 'moderation_blocked', 'content_filter'], true)) {
            Log::info('Marketing studio image call: refused by content filter', $context);

            throw new RuntimeException(self::REFUSED_MESSAGE);
        }

        if (! $response->successful()) {
            Log::warning('Marketing studio image call failed', $context + ['error_code' => $response->json('error.code')]);

            throw new RuntimeException(self::FAILED_MESSAGE);
        }

        $images = [];
        foreach ((array) $response->json('data', []) as $item) {
            $bytes = is_array($item) && is_string($item['b64_json'] ?? null) ? base64_decode($item['b64_json'], true) : false;
            // Só imagens a sério (StudioPng::isImage) e nunca mais do que se pediu.
            if (is_string($bytes) && StudioPng::isImage($bytes) && count($images) < $count) {
                $images[] = $bytes;
            }
        }

        if ($images === []) {
            Log::warning('Marketing studio image call returned no images', $context);

            throw new RuntimeException(self::FAILED_MESSAGE);
        }

        return $images;
    }
}
