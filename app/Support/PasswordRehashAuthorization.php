<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Licença de uso único para o rehash da password no login (LF-100334).
 *
 * A guarda de password do modelo User (PasswordCast + o hook `saving` do
 * User) recusa trocar um hash por outro fora das rotas de reposição e de
 * alteração. O login do Laravel refaz o hash quando o custo do bcrypt
 * configurado difere do guardado (`hashing.rehash_on_login`): é a mesma
 * password com um hash mais forte, uma escrita legítima — mas a guarda não
 * tem a password em claro para o saber.
 *
 * Quem a tem é o provider de autenticação (App\Auth\LfEloquentUserProvider):
 * confirma `Hash::check($plain, $antigo)`, gera o hash novo e só então corre a
 * gravação dentro de `run()`. A guarda aceita a troca apenas se for ESTE
 * utilizador e EXACTAMENTE este hash; fora de `run()` nada muda.
 */
final class PasswordRehashAuthorization
{
    /** @var array{class: class-string, key: mixed, hash: string}|null */
    private static ?array $grant = null;

    /**
     * Corre `$save` com a troca `$model` → `$newHash` autorizada.
     */
    public static function run(Model $model, string $newHash, callable $save): mixed
    {
        $previous = self::$grant;
        self::$grant = ['class' => $model::class, 'key' => $model->getKey(), 'hash' => $newHash];

        try {
            return $save();
        } finally {
            self::$grant = $previous;
        }
    }

    /**
     * A troca de hash de `$model` para `$value` foi autorizada por `run()`?
     */
    public static function allows(Model $model, mixed $value): bool
    {
        $grant = self::$grant;

        return $grant !== null
            && $model::class === $grant['class']
            && $model->getKey() !== null
            && $model->getKey() === $grant['key']
            && is_string($value)
            && hash_equals($grant['hash'], $value);
    }
}
