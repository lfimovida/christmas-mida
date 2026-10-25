<?php

namespace App\Services\Rvs;

use App\Support\MailGuardStore;
use App\Support\ReleaseClientEarly;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * LF-100261 — avisa no Discord quando a API da Real Vida cai durante uma
 * simulação, e outra vez quando volta.
 *
 * O estado «em baixo» (por produto: VP, Saúde, VH, Acidentes, Autenticação)
 * vive no store `mail_guard` (MailGuardStore): o `cache:clear` do arranque do
 * contentor limpa o store por omissão, e um redeploy a meio de uma queda
 * repetiria o aviso. Primeira falha → uma mensagem; as seguintes só somam ao
 * contador; o primeiro sucesso depois de uma falha → uma mensagem de retoma.
 *
 * Sem DISCORD_ALERTS_WEBHOOK não se faz nada (nem estado): dev e stagings
 * ficam calados. As mensagens não levam dados do cliente: produto, classe da
 * exceção, estado HTTP, hora e contagem.
 *
 * Nunca atrasa nem parte a simulação: o estado é uma linha de base de dados,
 * o POST corre depois de a resposta sair (ReleaseClientEarly, porque em
 * mod_php o defer() não liberta o cliente) com timeout curto, e qualquer erro
 * aqui é engolido.
 */
final class RvsOutageAlerter
{
    private const PREFIX = 'rvs_outage:';

    private const STATE_TTL = 7 * 86400;

    public static function failure(string $product, ?int $status, \Throwable $e): void
    {
        $url = self::webhook();
        if ($url === '') {
            return;
        }

        try {
            $first = false;
            $count = 0;
            $key = self::key($product);
            $store = MailGuardStore::cache();

            $store->lock($key . ':lock', 5)->block(2, function () use ($store, $key, $status, $e, &$first, &$count) {
                $state = $store->get($key);
                if (! is_array($state)) {
                    $first = true;
                    $state = ['since' => time(), 'count' => 0];
                }
                $state['count']++;
                $state['status'] = $status;
                $state['class'] = get_class($e);
                $store->put($key, $state, self::STATE_TTL);
                $count = $state['count'];
            });

            if ($first) {
                self::post($url, sprintf(
                    ":red_circle: **Real Vida indisponível** · %s · %s\n%s desde as %s (%s). Primeira simulação afetada.",
                    app()->environment(),
                    $product,
                    $status !== null ? "HTTP {$status}" : 'sem resposta',
                    now('Europe/Lisbon')->format('H:i'),
                    class_basename($e),
                ));
            }
        } catch (\Throwable $t) {
            Log::warning('Aviso de indisponibilidade da Real Vida não registado', ['exception' => get_class($t)]);
        }
    }

    public static function success(string $product): void
    {
        $url = self::webhook();
        if ($url === '') {
            return;
        }

        try {
            $key = self::key($product);
            $store = MailGuardStore::cache();
            if (! $store->has($key)) {
                return;
            }

            $state = null;
            $store->lock($key . ':lock', 5)->block(2, function () use ($store, $key, &$state) {
                $state = $store->get($key);
                $store->forget($key);
            });

            if (is_array($state)) {
                $minutes = max(1, (int) round((time() - $state['since']) / 60));
                self::post($url, sprintf(
                    ":green_circle: **Real Vida recuperada** · %s · %s\nEsteve %d min em baixo. %d %s afetadas nesse período.",
                    app()->environment(),
                    $product,
                    $minutes,
                    $state['count'],
                    $state['count'] === 1 ? 'simulação' : 'simulações',
                ));
            }
        } catch (\Throwable $t) {
            Log::warning('Aviso de retoma da Real Vida não registado', ['exception' => get_class($t)]);
        }
    }

    private static function webhook(): string
    {
        return trim((string) config('services.rvs_alerts.discord_webhook'));
    }

    private static function key(string $product): string
    {
        return self::PREFIX . strtolower(preg_replace('/[^A-Za-z0-9]+/', '_', $product));
    }

    /** Depois da resposta; timeout curto; erros engolidos; o URL nunca vai para o log. */
    private static function post(string $url, string $content): void
    {
        ReleaseClientEarly::afterResponse(function () use ($url, $content) {
            try {
                Http::timeout(5)->connectTimeout(3)->post($url, ['content' => $content])->throw();
            } catch (\Throwable $e) {
                Log::warning('Aviso da Real Vida não enviado ao Discord', ['exception' => get_class($e)]);
            }
        });
    }
}
