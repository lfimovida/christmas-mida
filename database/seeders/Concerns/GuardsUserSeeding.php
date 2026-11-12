<?php

namespace Database\Seeders\Concerns;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * LF-100657 (auditoria #9) — os seeders que criam utilizadores.
 *
 * Antes: UsersSeeder, MockUsersSeeder e RealEstateUsersSeeder criavam contas
 * (incluindo SuperAdmin e CEO) com uma password literal escrita no
 * repositório, sem nenhuma guarda de ambiente. Quem lesse o repositório
 * entrava em qualquer conta que nunca tivesse mudado a password.
 *
 * Agora, como o QaAccountsSeeder:
 *  - recusam correr em produção — três perguntas, não uma: environment(),
 *    o allowlist de APP_ENV e o host do APP_URL (o dev da L&F corre com
 *    APP_ENV=staging, por isso o APP_ENV sozinho não separa dev de prod);
 *  - a password vem de SEED_USER_PASSWORD (config app.seed_user_password)
 *    ou, sem ela, é aleatória por corrida e mostrada uma vez na consola.
 */
trait GuardsUserSeeding
{
    /** Ambientes onde se pode semear contas. */
    protected static array $userSeedAllowedEnvironments = ['local', 'dev', 'development', 'testing', 'staging'];

    /** Hosts que são produção mesmo que o APP_ENV diga outra coisa. */
    protected static array $userSeedProductionHosts = ['lfimovida.pt', 'www.lfimovida.pt'];

    private ?string $seedPassword = null;

    protected function assertSafeToSeedUsers(): void
    {
        $name = class_basename(static::class);
        $env = app()->environment();

        if (app()->environment('production')) {
            throw new RuntimeException("{$name}: recusado — APP_ENV=production.");
        }

        if (! in_array($env, self::$userSeedAllowedEnvironments, true)) {
            throw new RuntimeException(
                "{$name}: recusado — APP_ENV='{$env}' não está em ["
                . implode(', ', self::$userSeedAllowedEnvironments) . '].'
            );
        }

        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        if (is_string($host) && in_array(strtolower($host), self::$userSeedProductionHosts, true)) {
            throw new RuntimeException("{$name}: recusado — APP_URL aponta para produção ({$host}).");
        }
    }

    /**
     * A password das contas desta corrida: a de SEED_USER_PASSWORD, ou uma
     * aleatória (a mesma para todas as contas da corrida, para se poder
     * entrar com ela), mostrada uma vez na consola.
     */
    protected function seedUserPassword(): string
    {
        if ($this->seedPassword !== null) {
            return $this->seedPassword;
        }

        $configured = config('app.seed_user_password');

        if (is_string($configured) && $configured !== '') {
            return $this->seedPassword = $configured;
        }

        $this->seedPassword = Str::password(24, symbols: false);
        $this->command?->warn(class_basename(static::class) . ': SEED_USER_PASSWORD não definida; password aleatória desta corrida: ' . $this->seedPassword);

        return $this->seedPassword;
    }
}
