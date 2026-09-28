<?php

use App\Support\EnvDefault;

/*
|--------------------------------------------------------------------------
| Hashing (LF-100120)
|--------------------------------------------------------------------------
|
| Só existe para o BCRYPT_ROUNDS: o docker-compose.yml passa-o como
| `${BCRYPT_ROUNDS}` e, vazio, o `env('BCRYPT_ROUNDS', 12)` do ficheiro do
| framework devolvia "" — custo inválido para o password_hash(). O resto vem
| do vendor/laravel/framework/config/hashing.php (o Laravel junta os dois ao
| primeiro nível, por isso o bloco `bcrypt` repete-se aqui inteiro).
|
*/

return [

    'bcrypt' => [
        'rounds' => EnvDefault::get('BCRYPT_ROUNDS', 12),
        'verify' => env('HASH_VERIFY', true),
    ],

];
