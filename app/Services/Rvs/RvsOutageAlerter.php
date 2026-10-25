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
 * Histerese (config services.rvs_alerts): «em baixo» só à N-ésima falha dentro
 * da janela (uma falha isolada seguida de sucesso não avisa nada) e
 * «recuperada» só com N sucessos seguidos ou X minutos sem falhas. Cada post
 * confirma, ao sair, que o estado ainda é aquele que o motivou (sequência),
 * para uma retoma nunca ultrapassar o aviso de queda; se o aviso de queda
 * falha, volta a tentar-se na falha seguinte.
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

    /** Segundos mínimos entre tentativas do aviso de queda enquanto ele não sai. */
    private const RETRY_AFTER = 30;

    public static function failure(string $product, ?int $status, \Throwable $e): void
    {
        $url = self::webhook();
        if ($url === '') {
            return;
        }

        try {
            $now = now()->getTimestamp();
            $window = (int) config('services.rvs_alerts.down_window_seconds', 300);
            $needed = (int) config('services.rvs_alerts.down_failures', 2);
            $post = null;

            self::mutate($product, function (?array $state) use ($now, $window, $needed, $status, $e, &$post) {
                $state ??= ['down' => false, 'fails' => [], 'count' => 0];
                $state['status'] = $status;
                $state['class'] = class_basename($e);
                $state['last_fail'] = $now;
                $state['ok_streak'] = 0;

                if (! $state['down']) {
                    $state['fails'] = array_values(array_filter($state['fails'], fn ($t) => $t > $now - $window));
                    $state['fails'][] = $now;
                    if (count($state['fails']) < $needed) {
                        return $state;
                    }
                    $state = array_merge($state, [
                        'down' => true,
                        'since' => min($state['fails']),
                        'count' => count($state['fails']),
                        'seq' => bin2hex(random_bytes(4)),
                        'down_posted' => false,
                        'try_at' => 0,
                    ]);
                    unset($state['recovered']);   // queda nova: a retoma pendente era da anterior
                } else {
                    $state['count']++;
                }

                if (! $state['down_posted'] && $state['try_at'] <= $now) {
                    $state['try_at'] = $now + self::RETRY_AFTER;
                    $post = $state;
                }

                return $state;
            });

            if ($post !== null) {
                $seq = $post['seq'];
                $text = sprintf(
                    ":red_circle: **Real Vida indisponível** · %s · %s\n%s desde as %s (%s). %d falhas até agora.",
                    app()->environment(),
                    $product,
                    $post['status'] !== null ? "HTTP {$post['status']}" : 'sem resposta',
                    self::hm($post['since']),
                    $post['class'],
                    $post['count'],
                );
                self::send($url, $text, function (bool $ok) use ($url, $product, $seq) {
                    // Só conta se o estado ainda é este (a sequência não mudou).
                    $late = null;
                    self::mutate($product, function (?array $s) use ($ok, $seq, &$late) {
                        if (! $ok || ! is_array($s) || ($s['seq'] ?? null) !== $seq) {
                            return $s;
                        }
                        if ($s['down']) {
                            $s['down_posted'] = true;

                            return $s;
                        }
                        // A retoma chegou enquanto este aviso seguia: sai agora, depois dele.
                        $late = $s['recovered'] ?? null;
                        unset($s['recovered']);

                        return $late === null ? $s : null;
                    });
                    if ($late !== null) {
                        self::postRecovery($url, $product, $late, now()->getTimestamp());
                    }
                }, fn () => self::stillDown($product, $seq));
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
            if (! MailGuardStore::cache()->has(self::key($product))) {
                return;
            }

            $now = now()->getTimestamp();
            $recovered = null;

            self::mutate($product, function (?array $state) use ($now, &$recovered) {
                if (! is_array($state) || ! $state['down']) {
                    // Falha isolada: não há queda; as falhas caducam sozinhas.
                    return $state;
                }
                $state['ok_streak'] = ($state['ok_streak'] ?? 0) + 1;
                $quiet = $now - $state['last_fail'] >= (int) config('services.rvs_alerts.recover_quiet_seconds', 600);
                if ($state['ok_streak'] < (int) config('services.rvs_alerts.recover_successes', 3) && ! $quiet) {
                    return $state;
                }
                if (! $state['down_posted']) {
                    // O aviso de queda ainda não saiu (em voo, ou o Discord falhou):
                    // guarda-se a retoma; se o aviso sair a seguir, sai logo depois.
                    $state['down'] = false;
                    $state['fails'] = [];
                    $state['recovered'] = ['since' => $state['since'], 'last_fail' => $state['last_fail'], 'count' => $state['count']];

                    return $state;
                }
                $recovered = $state;

                return null;
            });

            if ($recovered !== null) {
                self::postRecovery($url, $product, $recovered, $now);
            }
        } catch (\Throwable $t) {
            Log::warning('Aviso de retoma da Real Vida não registado', ['exception' => get_class($t)]);
        }
    }

    private static function postRecovery(string $url, string $product, array $r, int $now): void
    {
        $minutes = max(1, (int) round(($now - $r['since']) / 60));
        self::send($url, sprintf(
            ":green_circle: **Real Vida recuperada** · %s · %s\nEsteve %d min em baixo (última falha às %s). %d %s afetadas nesse período.",
            app()->environment(),
            $product,
            $minutes,
            self::hm($r['last_fail']),
            $r['count'],
            $r['count'] === 1 ? 'simulação' : 'simulações',
        ), null, fn () => ! self::stillDown($product, null));
    }

    /** Lê-modifica-escreve o estado sob lock; $fn devolve o novo estado (null = apagar). */
    private static function mutate(string $product, \Closure $fn): void
    {
        $key = self::key($product);
        $store = MailGuardStore::cache();

        $store->lock($key . ':lock', 5)->block(2, function () use ($store, $key, $fn) {
            $new = $fn($store->get($key));
            if ($new === null) {
                $store->forget($key);
            } else {
                $store->put($key, $new, self::STATE_TTL);
            }
        });
    }

    private static function stillDown(string $product, ?string $seq): bool
    {
        $s = MailGuardStore::cache()->get(self::key($product));

        return is_array($s) && $s['down'] && ($seq === null || $s['seq'] === $seq);
    }

    private static function hm(int $ts): string
    {
        return \Illuminate\Support\Carbon::createFromTimestamp($ts, 'Europe/Lisbon')->format('H:i');
    }

    private static function webhook(): string
    {
        return trim((string) config('services.rvs_alerts.discord_webhook'));
    }

    private static function key(string $product): string
    {
        return self::PREFIX . strtolower(preg_replace('/[^A-Za-z0-9]+/', '_', $product));
    }

    /**
     * Depois da resposta; timeout curto; erros engolidos; o URL nunca vai para o
     * log. $guard corre mesmo antes de enviar (false = o estado mudou, não envia);
     * $done recebe se o envio resultou.
     */
    private static function send(string $url, string $content, ?\Closure $done, \Closure $guard): void
    {
        ReleaseClientEarly::afterResponse(function () use ($url, $content, $done, $guard) {
            try {
                if (! $guard()) {
                    return;
                }
                Http::timeout(5)->connectTimeout(3)->post($url, ['content' => $content])->throw();
                $ok = true;
            } catch (\Throwable $e) {
                $ok = false;
                Log::warning('Aviso da Real Vida não enviado ao Discord', ['exception' => get_class($e)]);
            }
            try {
                $done && $done($ok);
            } catch (\Throwable $e) {
                Log::warning('Estado do aviso da Real Vida não gravado', ['exception' => get_class($e)]);
            }
        });
    }
}
