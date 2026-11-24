<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\MidaEventMode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * LF-1737 — imprime a ligação de entrada no jantar (MidaEventEntryController):
 * quem prepara o portátil abre-a e fica na conta do evento, sem palavra-passe.
 * Recusa sem o modo ligado, sem MIDA_EVENT_UNTIL (a ligação tem de caducar) ou
 * sem a conta criada. Com --create, cria a conta do evento se faltar (papel
 * Consultant, sem equipa nem clientes nem microsite, palavra-passe aleatória
 * que ninguém vê: só se entra pela ligação). Para invalidar as ligações dadas:
 * mudar MIDA_EVENT_LINK_NONCE.
 */
class MidaEventLink extends Command
{
    protected $signature = 'mida:event-link {--create : cria a conta do evento (a primeira de MIDA_EVENT_ACCOUNTS) se ainda não existir}';

    protected $description = 'LF-1737: ligação de entrada no jantar de Natal (conta do evento, válida até MIDA_EVENT_UNTIL)';

    public function handle(): int
    {
        if ($this->option('create') && MidaEventMode::entryAccount() === null && ($email = MidaEventMode::accounts()[0] ?? null) !== null) {
            $user = User::create([
                'name' => MidaEventMode::ACCOUNT_NAME,
                'email' => $email,
                'email_verified_at' => now(),
                'password' => Str::password(48),
            ]);
            $user->assignRole(Role::findOrCreate('Consultant', 'web'));
            // Criar um utilizador gera um microsite público; a conta do evento não o tem.
            User::whereKey($user->id)->update(['microsite_slug' => null]);
            $this->info("Conta do evento criada: {$email} (Consultant, sem palavra-passe conhecida).");
        }
        $until = MidaEventMode::until();
        $problems = array_filter([
            ! filter_var(config('services.mida.event_mode_enabled', false), FILTER_VALIDATE_BOOL) ? 'MIDA_EVENT_MODE_ENABLED não está ligada.' : null,
            $until === null ? 'Falta MIDA_EVENT_UNTIL (a ligação tem de caducar).' : null,
            $until !== null && $until->isPast() ? 'MIDA_EVENT_UNTIL já passou.' : null,
            ($account = MidaEventMode::entryAccount()) === null ? 'A conta de MIDA_EVENT_ACCOUNTS não existe.' : null,
            $account !== null && ! MidaEventMode::isSafeEntryAccount($account)
                ? 'A primeira conta de MIDA_EVENT_ACCOUNTS não é uma conta de evento (criada por --create: nome «'.MidaEventMode::ACCOUNT_NAME.'», só Consultant, sem equipa nem permissões diretas): a ligação não abre contas de pessoas.' : null,
        ]);
        if ($problems !== []) {
            foreach ($problems as $problem) {
                $this->error($problem);
            }

            return self::FAILURE;
        }
        $path = URL::temporarySignedRoute('mida.event.enter', $until, ['k' => MidaEventMode::linkKey()], false);
        $this->line(rtrim((string) config('app.url'), '/').$path);
        $this->info('Válida até '.$until->format('d/m/Y H:i').' (Lisboa). Só abre a conta do evento.');

        return self::SUCCESS;
    }
}
