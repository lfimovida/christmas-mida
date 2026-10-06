<?php

namespace App\Support;

use Closure;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * LF-100329 — trabalho que corre depois de a resposta chegar ao browser.
 *
 * O `app()->terminating()` do Laravel corre depois de `Response::send()`. Com
 * PHP-FPM, `send()` chama `fastcgi_finish_request()` e o cliente fica livre.
 * A plataforma corre em Apache mod_php (Dockerfile: php:8.2-apache), onde essa
 * função não existe: `send()` só faz `flush()`, a resposta vai em
 * «Transfer-Encoding: chunked» (e gzip) e o último pedaço só sai quando o PHP
 * acaba. O browser — e o Traefik à frente — ficam à espera do trabalho do
 * `terminating` inteiro. Medido a 24/09 na imagem de dev, directo e através
 * do Traefik v3.6: 8 s de trabalho diferido = 8 s de espera no cliente.
 *
 * Remédio clássico de mod_php: a resposta diz o seu tamanho (Content-Length),
 * pede «Connection: close» e não passa pelo mod_deflate (que tiraria o
 * Content-Length). O cliente dá-a por completa ao receber o último byte, e o
 * PHP continua (ignore_user_abort). Medido nas mesmas condições: 2 ms.
 *
 * Só se aplica em apache2handler e ao pedido que agendou trabalho; o resto
 * das respostas fica como está.
 */
final class ReleaseClientEarly
{
    /** Só para testes: o SAPI a simular (null = PHP_SAPI). */
    public static ?string $sapi = null;

    private const LISTENING = 'lf.release-client-early.listening';

    private const PENDING = 'lf.release-client-early.pending';

    /**
     * Agenda $work para depois de a resposta sair e prepara a resposta deste
     * pedido para libertar o cliente antes de $work correr.
     */
    public static function afterResponse(Closure $work): void
    {
        self::releaseThisResponse();
        app()->terminating($work);
    }

    /**
     * Só a metade «libertar o cliente»: para quem agenda o trabalho por outro
     * caminho que também corre no terminate() — p.ex. defer(), que além disso
     * sabe correr depois de cada job de uma fila assíncrona e de um comando
     * (LF-1468, push do OneSignal). Idempotente: chamar várias vezes no mesmo
     * pedido prepara a resposta uma vez.
     */
    public static function releaseThisResponse(): void
    {
        $app = app();

        if (! $app->bound(self::LISTENING)) {
            $app->instance(self::LISTENING, true);
            $app['events']->listen(RequestHandled::class, function (RequestHandled $event) use ($app) {
                if ($app->bound(self::PENDING)) {
                    $app->forgetInstance(self::PENDING);
                    self::prepare($event->response);
                }
            });
        }

        $app->instance(self::PENDING, true);
    }

    /**
     * Torna a resposta auto-delimitada em mod_php. Devolve true se mexeu.
     */
    public static function prepare(Response $response): bool
    {
        if ((self::$sapi ?? PHP_SAPI) !== 'apache2handler') {
            return false;
        }
        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            return false;
        }

        $content = $response->getContent();
        if ($content === false) {
            return false;
        }

        $response->headers->remove('Transfer-Encoding');
        $response->headers->set('Content-Length', (string) strlen($content));
        $response->headers->set('Connection', 'close');

        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1');
        }
        ignore_user_abort(true);

        return true;
    }
}
