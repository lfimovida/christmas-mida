<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Guarda a outra ponta da LF-1135: produção SEM as variáveis de tracking.
 *
 * Os valores por omissão de config/tracking.php eram os IDs de produção, o que
 * fazia com que qualquer ambiente sem variáveis definidas reportasse para a
 * conta real do Google Ads (aconteceu na lf-mida). Com os valores por omissão
 * vazios essa armadilha desaparece — e aparece a simétrica, muito menos grave
 * mas igualmente silenciosa: produção sem as variáveis definidas fica sem tags
 * nenhumas, e ninguém dá por isso até faltarem conversões num relatório.
 *
 * Esta classe torna esse caso audível. Mesmo desenho do QueueWorkerGuard
 * (LF-100160): `error` porque é esse o nível que este deployment reencaminha
 * para o Sentry (LOG_STACK=single,sentry com LOG_LEVEL_SENTRY=error), e um log
 * em vez de uma exceção porque rebentar no arranque transformaria "o site não
 * mede conversões" em "o site não abre".
 */
class MarketingTagsGuard
{
    /**
     * Um processo regista no máximo uma linha, mesmo que o boot() corra várias
     * vezes (testes, Octane, workers).
     */
    protected static bool $reported = false;

    /**
     * O problema desta combinação, ou null se não houver nenhum. Puro e sem
     * efeitos, para poder ser afirmado diretamente.
     *
     * Só fala em produção: num ambiente que não é produção, vazio é exatamente
     * o que se quer, e é o que os valores por omissão passaram a dar.
     */
    public static function warningFor(
        ?string $environment,
        ?string $googleAdsId,
        ?string $metaPixelId = null,
        ?string $conversionLabel = null,
    ): ?string {
        if ($environment !== 'production') {
            return null;
        }

        $missing = [];

        if (trim((string) $googleAdsId) === '') {
            $missing[] = 'GOOGLE_ADS_ID';
        }

        if (trim((string) $metaPixelId) === '') {
            $missing[] = 'META_PIXEL_ID';
        }

        // C1-11 — o rótulo é a terceira peça, e a mais silenciosa: com o ID e o
        // pixel definidos o gtag carrega e tudo parece bem, mas googleAdsSendTo()
        // devolve null e nenhuma conversão é reportada. Vale nos dois sentidos:
        // um rótulo sem ID também não serve para nada (o ID em falta já é
        // nomeado acima).
        if (trim((string) $conversionLabel) === '') {
            $missing[] = 'GOOGLE_ADS_CONVERSION_LABEL';
        }

        if ($missing === []) {
            return null;
        }

        return sprintf(
            'Produção sem tags de marketing configuradas (%s por definir). Desde a LF-1135 os '
            . 'valores por omissão de config/tracking.php são VAZIOS — de propósito, para que uma '
            . 'staging nunca reporte para a conta real — por isso produção tem de os definir nas '
            . 'variáveis de ambiente. Assim, nenhuma conversão é medida e o banner de cookies '
            . 'pede consentimento para tags que não existem.',
            implode(', ', $missing),
        );
    }

    /** Lê a configuração viva e grita uma vez se produção ficou sem tags. */
    public static function check(): void
    {
        if (self::$reported) {
            return;
        }

        $warning = self::warningFor(
            app()->environment(),
            config('tracking.google_ads_id'),
            config('tracking.meta_pixel_id'),
            config('tracking.google_ads_conversion_label'),
        );

        if ($warning === null) {
            return;
        }

        self::$reported = true;

        Log::error($warning, [
            'google_ads_id_definido' => trim((string) config('tracking.google_ads_id')) !== '',
            'meta_pixel_id_definido' => trim((string) config('tracking.meta_pixel_id')) !== '',
            'google_ads_conversion_label_definido' => trim((string) config('tracking.google_ads_conversion_label')) !== '',
            'task' => 'LF-1135',
        ]);
    }

    /** Para os testes: volta a permitir um aviso neste processo. */
    public static function resetReported(): void
    {
        self::$reported = false;
    }
}
