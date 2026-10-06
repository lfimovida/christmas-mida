<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\OneSignalPushService;
use Illuminate\Console\Command;

/**
 * LF-1468 — teste ponta a ponta do push com a app móvel (TestFlight / Play
 * interno): `php artisan push:test <users.id> [--title=...]`.
 *
 * As mesmas guardas do canal: só em produção (APP_ENV=production e APP_URL
 * lfimovida.pt) e com a chave REST presente. Noutro ambiente diz porquê e sai
 * sem enviar. O texto é fixo (nada de dados do utilizador); a chave nunca é
 * escrita.
 */
class PushTest extends Command
{
    protected $signature = 'push:test {user : users.id do destinatário (o external_id da app)} {--title= : título do push}';

    protected $description = 'Envia um push de teste (OneSignal) a um utilizador. Só em produção.';

    public function handle(OneSignalPushService $push): int
    {
        if (! OneSignalPushService::configured()) {
            $this->error('Sem chave REST do OneSignal (ONESIGNAL_REST_KEY): nada enviado.');

            return self::FAILURE;
        }

        if (! OneSignalPushService::isProductionHost()) {
            $this->error('Push só sai em produção (APP_ENV=production e APP_URL lfimovida.pt): nada enviado.');

            return self::FAILURE;
        }

        $user = User::find((int) $this->argument('user'));
        if (! $user) {
            $this->error('Utilizador não encontrado: nada enviado.');

            return self::FAILURE;
        }

        $title = trim((string) $this->option('title')) ?: 'Teste de notificação';

        $result = $push->send(
            (int) $user->getKey(),
            $title,
            'Notificação de teste da plataforma L&F.',
            OneSignalPushService::bellLink(),
            ['type' => 'push_test'],
        );

        if ($result === OneSignalPushService::SENT) {
            $this->info("Push enviado ao utilizador {$user->getKey()}.");

            return self::SUCCESS;
        }

        if ($result === OneSignalPushService::NO_DEVICE) {
            $this->warn("O OneSignal não conhece nenhum dispositivo do utilizador {$user->getKey()} (a app ainda não fez login com ele).");

            return self::FAILURE;
        }

        if ($result === OneSignalPushService::DOWN) {
            $until = (string) \Illuminate\Support\Facades\Cache::get(OneSignalPushService::DOWN_KEY);
            $this->error("Nada tentado: o OneSignal falhou há menos de um minuto e está marcado como indisponível até {$until}.");
            $this->line('Para forçar já: php artisan cache:forget ' . OneSignalPushService::DOWN_KEY);

            return self::FAILURE;
        }

        $this->error($result === OneSignalPushService::SKIPPED
            ? 'O OneSignal recusou a chave (401/403: IP fora da allowlist ou chave revogada). Ver o log.'
            : 'O envio falhou. Ver o log (sem dados pessoais).');

        return self::FAILURE;
    }
}
