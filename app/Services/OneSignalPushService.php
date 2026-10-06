<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * LF-1468 — envio de push para a app móvel pelo OneSignal (REST «create
 * notification»). A app faz OneSignal.Login(users.id), por isso o destinatário
 * é sempre o alias external_id = users.id.
 *
 * Guardas (todas, sempre, tanto no canal como no push:test):
 *  - chave REST presente (config services.onesignal.rest_key, EnvDefault);
 *  - APP_ENV=production E APP_URL num host de lfimovida.pt. O DEV é uma cópia
 *    de prod: os mesmos users.id na mesma app OneSignal, por isso um push de lá
 *    chegava a telemóveis reais. A allowlist de IPs da chave já o trava (401),
 *    mas o código não depende disso.
 *  - 401/403 do OneSignal = chave fora da allowlist ou revogada: registado como
 *    «skip», nunca como erro que pare o resto.
 *
 * O link vai em data.url (dados adicionais, que a app lê e abre dentro dela),
 * NUNCA no campo `url` de topo: esse abre o browser fora da app.
 *
 * Disjuntor: depois de uma falha de rede ou de um 5xx, o OneSignal fica
 * marcado como indisponível durante DOWN_SECONDS e os envios seguintes saltam
 * logo, sem tentar. O envio corre depois da resposta, mas o processo PHP (e,
 * se a resposta não puder ser libertada cedo, quem a pediu) continua à espera
 * de cada destinatário: sem isto um OneSignal em baixo custava 2–3 s por
 * destinatário; assim custa um timeout por minuto. Um 4xx é o nosso pedido,
 * não uma falha do OneSignal: não dispara o disjuntor.
 *
 * Os logs nunca levam o título, o texto, a chave nem a resposta do OneSignal.
 */
class OneSignalPushService
{
    public const SENT = 'sent';
    public const SKIPPED = 'skipped';
    public const FAILED = 'failed';

    /** O disjuntor está armado: o OneSignal falhou há menos de um minuto, nada foi tentado. */
    public const DOWN = 'down';
    /** 200 sem id: o utilizador não tem nenhum dispositivo com a app (Login). */
    public const NO_DEVICE = 'no_device';

    /** Chave de cache do disjuntor: o valor é a hora (ISO 8601) até quando está em baixo. */
    public const DOWN_KEY = 'onesignal:down';

    /** Quanto tempo o OneSignal fica marcado como indisponível depois de uma falha. */
    public const DOWN_SECONDS = 60;

    /** Chave REST e app id presentes. */
    public static function configured(): bool
    {
        return trim((string) config('services.onesignal.rest_key')) !== ''
            && trim((string) config('services.onesignal.app_id')) !== '';
    }

    /** Este é o servidor de produção da L&F (e nenhum outro). */
    public static function isProductionHost(): bool
    {
        if (! app()->environment('production')) {
            return false;
        }

        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        return $host !== '' && in_array($host, (array) config('services.onesignal.allowed_hosts', []), true);
    }

    /** O canal push pode enviar daqui. Sem isto: nada sai e nada falha. */
    public static function ready(): bool
    {
        return self::configured() && self::isProductionHost();
    }

    /** O link (data.url) da página do sininho, com a notificação. */
    public static function bellLink(?string $notificationId = null): string
    {
        $base = rtrim((string) config('services.onesignal.link_base', 'https://lfimovida.pt'), '/') . '/notificacoes';

        return $notificationId ? $base . '?id=' . rawurlencode($notificationId) : $base;
    }

    /**
     * Envia um push a um utilizador. Devolve SENT, NO_DEVICE, DOWN (disjuntor), SKIPPED (guardas,
     * 401/403) ou FAILED (rede, outros 4xx/5xx). Nunca lança.
     *
     * @param  array<string, mixed>  $context  só ids/tipos, nunca dados pessoais
     */
    public function send(int $userId, string $title, string $body, string $url, array $context = []): string
    {
        $context = ['user_id' => $userId] + $context;

        if (! self::ready()) {
            Log::debug('Push (OneSignal) não enviado: canal desligado neste ambiente.', $context);

            return self::SKIPPED;
        }

        if (($downUntil = Cache::get(self::DOWN_KEY)) !== null) {
            Log::info('Push (OneSignal) não enviado: OneSignal marcado como indisponível até ' . $downUntil . '.', $context);

            return self::DOWN;
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Key ' . config('services.onesignal.rest_key'),
            ])
                ->acceptJson()
                ->connectTimeout(2)
                ->timeout(3)
                ->post((string) config('services.onesignal.api_url'), [
                    'app_id' => config('services.onesignal.app_id'),
                    'target_channel' => 'push',
                    'include_aliases' => ['external_id' => [(string) $userId]],
                    // O OneSignal exige `en`; a plataforma é pt-PT.
                    'headings' => ['en' => $title, 'pt' => $title],
                    'contents' => ['en' => $body, 'pt' => $body],
                    'data' => ['url' => $url],
                ]);
        } catch (\Throwable $e) {
            Log::warning('Push (OneSignal) falhou sem resposta.', $context + ['error' => get_class($e)]);
            $this->markDown();

            return self::FAILED;
        }

        if (in_array($response->status(), [401, 403], true)) {
            Log::info('Push (OneSignal) recusado pela chave (fora da allowlist ou revogada): ignorado.', $context + ['status' => $response->status()]);

            return self::SKIPPED;
        }

        if (! $response->successful()) {
            Log::warning('Push (OneSignal) falhou.', $context + ['status' => $response->status()]);
            if ($response->serverError()) {
                $this->markDown();
            }

            return self::FAILED;
        }

        if (trim((string) $response->json('id')) === '') {
            Log::info('Push (OneSignal) sem dispositivo para o destinatário.', $context);

            return self::NO_DEVICE;
        }

        return self::SENT;
    }

    /** Liga o disjuntor: os envios dos próximos DOWN_SECONDS saltam sem tentar. */
    private function markDown(): void
    {
        try {
            $until = now()->addSeconds(self::DOWN_SECONDS);
            Cache::put(self::DOWN_KEY, $until->toIso8601String(), $until);
        } catch (\Throwable) {
            // Sem cache não há disjuntor; o envio já falhou e ficou registado.
        }
    }
}
