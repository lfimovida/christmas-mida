<?php

use App\Support\EnvDefault;

/*
|--------------------------------------------------------------------------
| Hashing (LF-100120, LF-100334)
|--------------------------------------------------------------------------
|
| Só as chaves que diferem do default do Laravel; o resto (driver, argon)
| vem de vendor/laravel/framework/config/hashing.php, fundido ao primeiro
| nível pelo LoadConfiguration (por isso o bloco `bcrypt` repete-se inteiro).
|
| LF-100120: BCRYPT_ROUNDS passa por EnvDefault porque o docker-compose.yml o
| passa como `${BCRYPT_ROUNDS}` e, vazio, o `env('BCRYPT_ROUNDS', 12)` do
| framework devolvia "" — custo inválido para o password_hash().
|
*/

return [

    'bcrypt' => [
        'rounds' => EnvDefault::get('BCRYPT_ROUNDS', 12),
        'verify' => env('HASH_VERIFY', true),
    ],

    /*
    | LF-100334 (24/09/2026) desligou isto: o rehash do Laravel grava com
    | forceFill()->save() e a guarda App\Casts\PasswordCast recusava-o em cada
    | login («Blocked attempt to replace hash with different hash»).
    |
    | LF-100486 (25/10/2026) volta a ligá-lo com o provider próprio
    | App\Auth\RehashingUserProvider (config/auth.php): depois de a password
    | bater, um hash bcrypt de custo abaixo de `bcrypt.rounds` é reescrito por
    | UPDATE direto, fora do cast e dos eventos do modelo. A guarda fica como
    | está; nenhum outro caminho passa a poder escrever a password.
    */
    'rehash_on_login' => true,

];
