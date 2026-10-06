<?php

namespace App\Support;

use Illuminate\Support\Env;

/**
 * LF-100120 / LF-100161 — um env() com default que sobrevive ao docker-compose.
 *
 * O docker-compose.yml passa cada variável na forma `KEY: ${KEY}`. Quando a
 * variável não está definida no Coolify, o compose não a omite: entrega-a ao
 * contentor como string VAZIA. O env() do Laravel só recorre ao default quando
 * a variável não existe, por isso `env('GS_BINARY', '/bin/gs')` devolve "" e o
 * default escrito em config/ nunca chega a aplicar-se — em silêncio.
 *
 * Aqui "" conta como não definida. Qualquer outro valor passa pelo env() normal
 * e sai exatamente como antes: "true"/"false" → bool, "null" → null, "0" → "0",
 * espaços continuam espaços. Quem precisar mesmo de uma string vazia explícita
 * escreve `(empty)`, que o Laravel já converte em "".
 *
 * Só para config/: fora de config/ lê-se config(), nunca env() (o `config:cache`
 * salta o carregamento do ambiente).
 */
final class EnvDefault
{
    public static function get(string $key, mixed $default = null): mixed
    {
        $raw = Env::getRepository()->get($key);

        if ($raw === null || $raw === '') {
            return value($default);
        }

        return Env::get($key);
    }
}
