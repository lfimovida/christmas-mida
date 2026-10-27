<?php

namespace App\Services\Academy\VideoGeneration;

use App\Models\AcademyVideoGeneration;
use Illuminate\Support\Facades\Http;

/**
 * LF-100445 — a plataforma a pedir ao worker dos vídeos de formação
 * (lf-seguros-motion-graphics, formacao/worker.mjs) que gere um vídeo.
 *
 * Contrato (JSON, bearer partilhado ACADEMY_VIDEO_WORKER_TOKEN):
 *   POST /api/videos {uuid, title, module, script, callback_url, callback_token, draft}
 *        → 202 {status: queued} (aceite) · 200 (o mesmo uuid já lá estava)
 * O worker é idempotente no uuid. Quando acaba, chama `callback_url` com o
 * token do pedido (ver AcademyVideoCallbackController). Sem URL configurado
 * nada sai daqui (configured() = false).
 */
class VideoWorkerClient
{
    public function configured(): bool
    {
        return $this->baseUrl() !== '' && trim((string) config('services.academy_video.worker_token')) !== '';
    }

    public function create(AcademyVideoGeneration $generation, string $callbackToken): void
    {
        if (! $this->configured()) {
            throw new VideoWorkerUnavailable('O gerador de vídeos não está configurado (ACADEMY_VIDEO_WORKER_URL).');
        }

        try {
            $response = Http::baseUrl($this->baseUrl())
                ->withToken((string) config('services.academy_video.worker_token'))
                ->acceptJson()
                ->asJson()
                ->withOptions(['allow_redirects' => false])
                ->connectTimeout(5)
                ->timeout(max(1, (int) config('services.academy_video.timeout', 15)))
                ->post('/api/videos', [
                    'uuid' => $generation->uuid,
                    'title' => $generation->titulo,
                    'module' => $generation->module?->nome,
                    'script' => $generation->script,
                    'callback_url' => self::callbackUrl($generation),
                    'callback_token' => $callbackToken,
                    // O selo «RASCUNHO» sai do vídeo só quando a L&F validar os
                    // guiões; até lá todos os vídeos gerados o levam.
                    'draft' => true,
                ]);
        } catch (\Throwable $e) {
            throw new VideoWorkerUnavailable('O gerador de vídeos não respondeu.', 0, $e);
        }

        if (! $response->successful()) {
            $detail = $response->json('error');
            throw new VideoWorkerUnavailable(
                'O gerador de vídeos recusou o pedido (HTTP '.$response->status().')'
                .(is_string($detail) && $detail !== '' ? ': '.mb_substr($detail, 0, 200) : '').'.',
                $response->status()
            );
        }
    }

    public static function callbackUrl(AcademyVideoGeneration $generation): string
    {
        return url('/api/academia-videos/'.$generation->uuid);
    }

    private function baseUrl(): string
    {
        return rtrim(trim((string) config('services.academy_video.worker_url')), '/');
    }
}
