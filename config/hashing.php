<?php

/*
 * Só as chaves que diferem do default do Laravel; o resto (driver, bcrypt,
 * argon) vem de vendor/laravel/framework/config/hashing.php, fundido pelo
 * LoadConfiguration.
 */
return [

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
