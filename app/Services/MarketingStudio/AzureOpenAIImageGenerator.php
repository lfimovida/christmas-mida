<?php

namespace App\Services\MarketingStudio;

use App\Services\MarketingStudio\Contracts\ImageGenerator;
use App\Services\MarketingStudio\Exceptions\ImageProviderUnavailableException;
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
 *
 * LF-101136 — a mesma classe serve a segunda via (FallbackImageGenerator):
 * `services.marketing_studio.image_fallback`, outro deployment Azure com a
 * mesma API de imagens. Ligação falhada, 429 e 5xx lançam
 * ImageProviderUnavailableException (a única falha que passa à segunda via).
 */
class AzureOpenAIImageGenerator implements ImageGenerator
{
    public const UNAVAILABLE_MESSAGE = 'A geração de imagens não está configurada neste ambiente.';

    public const UNREACHABLE_MESSAGE = 'Não foi possível contactar o serviço de imagens (a ligação falhou ou demorou demasiado). Tente novamente dentro de instantes.';

    public const RATE_LIMITED_MESSAGE = 'O serviço de imagens está no limite de utilização neste momento. Tente novamente dentro de um minuto.';

    public const REFUSED_MESSAGE = 'O pedido foi recusado pelo filtro de conteúdo do serviço de imagens. Reformule o texto e tente novamente.';

    public const FAILED_MESSAGE = 'O serviço de imagens não devolveu imagens. Tente novamente; se voltar a acontecer, avise a equipa técnica.';

    /** @param  string  $configKey  o bloco de config (o primário por omissão; LF-101136). */
    public function __construct(private readonly string $configKey = 'services.marketing_studio.image') {}

    private function config(string $key): mixed
    {
        return config($this->configKey.'.'.$key);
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

    /**
     * LF-101156 — os NOMES das definições em falta (nunca os valores), para o
     * aviso de uma segunda via configurada pela metade.
     *
     * @return list<string>
     */
    public function missingSettings(): array
    {
        return array_values(array_map(
            fn (string $key) => $this->configKey.'.'.$key,
            array_filter(['deployment', 'endpoint', 'api_key'], fn (string $key) => ! filled($this->config($key))),
        ));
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
        // LF-101136: max_n (o primário não o tem = 4, como hoje) e quality vazia
        // (= não se envia) para um modelo que só aceita uma imagem por pedido ou
        // não conhece `quality`. Menos imagens do que as pedidas já é aceite.
        $fields = [
            'prompt' => $prompt,
            'n' => max(1, min(4, (int) ($this->config('max_n') ?? 4), $count)),
            'size' => $size,
        ];
        if (filled($this->config('quality'))) {
            $fields['quality'] = (string) $this->config('quality');
        }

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

            throw new ImageProviderUnavailableException(self::UNREACHABLE_MESSAGE);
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

            throw new ImageProviderUnavailableException(self::RATE_LIMITED_MESSAGE);
        }

        if ($response->status() === 400 && in_array($response->json('error.code'), ['content_policy_violation', 'moderation_blocked', 'content_filter'], true)) {
            Log::info('Marketing studio image call: refused by content filter', $context);

            throw new RuntimeException(self::REFUSED_MESSAGE);
        }

        if (! $response->successful()) {
            Log::warning('Marketing studio image call failed', $context + ['error_code' => $response->json('error.code')]);

            // LF-101136: um 5xx é o serviço em baixo (a segunda via pode responder);
            // um 4xx é o pedido, e esse falha igual em qualquer fornecedor.
            throw $response->serverError()
                ? new ImageProviderUnavailableException(self::FAILED_MESSAGE)
                : new RuntimeException(self::FAILED_MESSAGE);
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
