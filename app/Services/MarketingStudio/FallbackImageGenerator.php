<?php

namespace App\Services\MarketingStudio;

use App\Services\MarketingStudio\Contracts\ImageGenerator;
use App\Services\MarketingStudio\Exceptions\ImageProviderUnavailableException;
use Illuminate\Support\Facades\Log;

/**
 * LF-101136 — o Estúdio com uma segunda via de imagens (demo 8/12, LF-1937):
 * uma falha do fornecedor não pode parar esta parte da Mida.
 *
 * Usa o primário; passa ao secundário só quando o primário não está
 * configurado ou não respondeu (ImageProviderUnavailableException: ligação
 * falhada ou fora de tempo, 429, 5xx). Uma recusa do filtro de conteúdo ou uma
 * resposta sem imagens sobem tal como estão: outro fornecedor não as corrige.
 *
 * Só existe quando MARKETING_STUDIO_IMAGE_FALLBACK_DEPLOYMENT está definido
 * (AppServiceProvider); sem ele o Estúdio liga o AzureOpenAIImageGenerator,
 * como antes. Os dois são deployments Azure: os dados da casa não saem do Azure
 * (MidaProviderFactory::CONSUMERS).
 */
class FallbackImageGenerator implements ImageGenerator
{
    private ?string $lastModel = null;

    private bool $usedFallback = false;

    public function __construct(
        private readonly ImageGenerator $primary,
        private readonly ImageGenerator $secondary,
    ) {}

    public function available(): bool
    {
        return $this->primary->available() || $this->secondary->available();
    }

    public function model(): string
    {
        return $this->primary->available() ? $this->primary->model() : $this->secondary->model();
    }

    /** O modelo que desenhou na última chamada (o secundário quando o primário falhou); null antes de uma. */
    public function lastModel(): ?string
    {
        return $this->lastModel;
    }

    /** LF-101156 — a última chamada foi desenhada pela segunda via (o custo é o dela). */
    public function usedFallback(): bool
    {
        return $this->usedFallback;
    }

    public function primaryAvailable(): bool
    {
        return $this->primary->available();
    }

    public function fallbackAvailable(): bool
    {
        return $this->secondary->available();
    }

    public function generate(string $prompt, int $count, string $size, array $references = []): array
    {
        $this->lastModel = null;
        $this->usedFallback = false;

        if ($this->primary->available()) {
            try {
                $images = $this->primary->generate($prompt, $count, $size, $references);
                $this->lastModel = $this->primary->model();

                return $images;
            } catch (ImageProviderUnavailableException $e) {
                if (! $this->secondary->available()) {
                    // LF-101156 — a segunda via existe (deployment definido) mas
                    // não pode ser usada: sem este aviso a falha parecia a de
                    // quem não tem segunda via. Só os nomes, nunca os valores.
                    Log::warning('Marketing studio image call: primary unavailable and the fallback is not fully configured', [
                        'primary' => $this->primary->model(),
                        'missing' => method_exists($this->secondary, 'missingSettings') ? $this->secondary->missingSettings() : [],
                    ]);

                    throw $e;
                }
                // Nunca o prompt nem a resposta: só que se mudou de via.
                Log::warning('Marketing studio image call: primary unavailable, using the fallback', [
                    'primary' => $this->primary->model(),
                    'fallback' => $this->secondary->model(),
                ]);
            }
        }

        $images = $this->secondary->generate($prompt, $count, $size, $references);
        $this->lastModel = $this->secondary->model();
        $this->usedFallback = true;

        return $images;
    }
}
