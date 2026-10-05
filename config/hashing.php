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
    | LF-100334 (decisão do André, 24/09/2026): o login NÃO reescreve a
    | password. O Laravel, por omissão, refaz o hash no login quando o custo
    | do bcrypt configurado difere do guardado; aqui essa escrita colidia com a
    | guarda App\Casts\PasswordCast (que existe por causa de um bug antigo em
    | que passwords eram reescritas) e cada login registava «PasswordCast:
    | Blocked attempt to replace hash with different hash». Desligado de
    | propósito: o login não escreve nada e a guarda fica como está. Os hashes
    | só mudam quando o utilizador repõe ou altera a password.
    */
    'rehash_on_login' => false,

];
