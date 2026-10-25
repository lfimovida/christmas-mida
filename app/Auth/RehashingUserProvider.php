<?php

namespace App\Auth;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable as UserContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * LF-100486 — sobe o custo do bcrypt no login, sem passar pela guarda.
 *
 * A app grava custo 12 (BCRYPT_ROUNDS) mas ~96% dos hashes vieram do sistema
 * anterior com custo 10. O rehash do Laravel faz forceFill()->save(), e isso
 * a guarda (App\Casts\PasswordCast + hook saving de User) recusa fora das
 * rotas de password — por isso o LF-100334 o tinha desligado.
 *
 * Aqui, depois de o SessionGuard confirmar a password, o hash novo é escrito
 * por UPDATE direto (sem modelo, sem cast, sem eventos), e só quando:
 *   - o hash guardado é bcrypt com custo ABAIXO do configurado (nunca desce
 *     nem troca de algoritmo);
 *   - o hash na BD ainda é o que foi verificado (uma reposição entretanto
 *     ganha).
 * A guarda fica exatamente como está: nenhum outro caminho ganha licença para
 * escrever a password. Uma falha aqui nunca impede o login.
 *
 * O caminho `force` (logoutOtherDevices) segue o do Laravel, com a guarda.
 */
class RehashingUserProvider extends EloquentUserProvider
{
    /**
     * Pressupõe que $credentials['password'] JÁ foi verificada contra o hash
     * guardado (o SessionGuard só chama isto depois de validateCredentials).
     * Não volta a verificar: quem a chamar fora do login tem de o fazer antes.
     */
    public function rehashPasswordIfRequired(UserContract $user, #[\SensitiveParameter] array $credentials, bool $force = false)
    {
        if ($force) {
            parent::rehashPasswordIfRequired($user, $credentials, true);

            return;
        }

        if (! $user instanceof Model || ! isset($credentials['password'])) {
            return;
        }

        $stored = $user->getAuthPassword();
        $target = (int) config('hashing.bcrypt.rounds');
        $from = self::weakerBcryptCost($stored, $target);

        if ($from === null) {
            return;
        }

        $column = $user->getAuthPasswordName();

        try {
            $hash = $this->hasher->make($credentials['password'], ['rounds' => $target]);

            $updated = $user->newQuery()
                ->whereKey($user->getAuthIdentifier())
                ->where($column, $stored)
                ->toBase()
                ->update([$column => $hash]);
        } catch (Throwable $e) {
            Log::warning('LF-100486: rehash da password no login falhou', [
                'user_id' => $user->getAuthIdentifier(),
                'exception' => get_class($e),
            ]);

            return;
        }

        if ($updated !== 1) {
            return;
        }

        // O modelo em memória passa a ter o hash da BD, como original: um
        // save() mais à frente neste pedido (remember_token) não o vê sujo, e
        // o que fica na sessão corresponde ao que está gravado.
        $attributes = $user->getAttributes();
        $attributes[$column] = $hash;
        $user->setRawAttributes($attributes);
        $user->syncOriginalAttribute($column);

        Log::info('LF-100486: custo do bcrypt subido no login', [
            'user_id' => $user->getAuthIdentifier(),
            'from_cost' => $from,
            'to_cost' => $target,
        ]);
    }

    /**
     * Custo do hash quando é bcrypt e está abaixo de $target; null nos outros
     * casos (não bcrypt, custo igual ou maior, hash inválido).
     */
    public static function weakerBcryptCost(?string $hash, int $target): ?int
    {
        if (! is_string($hash) || strlen($hash) !== 60 || $target < 4 || $target > 31) {
            return null;
        }

        $info = password_get_info($hash);

        if (($info['algoName'] ?? null) !== 'bcrypt') {
            return null;
        }

        $cost = (int) ($info['options']['cost'] ?? 0);

        return $cost > 0 && $cost < $target ? $cost : null;
    }
}
