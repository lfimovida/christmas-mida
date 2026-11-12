<?php

namespace App\Support;

/**
 * LF-100648 — links absolutos que saem por email, com a origem do APP_URL.
 *
 * route()/url() usam a raiz do pedido em curso: um email enviado dentro de um
 * pedido com um Host forjado (ou um X-Forwarded-Host aceite) levaria o link,
 * e o token que ele carrega, para outro domínio. Fora de um pedido (comandos,
 * filas) a raiz já é o APP_URL; isto dá o mesmo resultado nos dois casos.
 */
final class AppUrl
{
    public static function route(string $name, mixed $parameters = []): string
    {
        return rtrim((string) config('app.url'), '/').route($name, $parameters, false);
    }
}
