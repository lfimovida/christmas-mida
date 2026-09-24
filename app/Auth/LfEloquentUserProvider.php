<?php

namespace App\Auth;

use App\Support\PasswordRehashAuthorization;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable as UserContract;
use Illuminate\Database\Eloquent\Model;

/**
 * O provider Eloquent do Laravel, com uma diferença: o rehash da password no
 * login passa pela autorização explícita que a guarda de password do User
 * reconhece (LF-100334). Sem isto, cada login de um hash com custo antigo
 * registava «PasswordCast: Blocked attempt to replace hash with different
 * hash» e o hash nunca era actualizado.
 */
class LfEloquentUserProvider extends EloquentUserProvider
{
    public function rehashPasswordIfRequired(UserContract $user, #[\SensitiveParameter] array $credentials, bool $force = false)
    {
        $current = $user->getAuthPassword();

        if (! $this->hasher->needsRehash($current) && ! $force) {
            return;
        }

        $plain = $credentials['password'] ?? null;

        // Só a MESMA password: o hash novo tem de corresponder à password que
        // acabou de abrir o hash antigo. Qualquer outra coisa não é um rehash.
        if (! is_string($plain) || ! $this->hasher->check($plain, $current) || ! $user instanceof Model) {
            return;
        }

        $newHash = $this->hasher->make($plain);

        PasswordRehashAuthorization::run($user, $newHash, fn () => $user->forceFill([
            $user->getAuthPasswordName() => $newHash,
        ])->save());
    }
}
