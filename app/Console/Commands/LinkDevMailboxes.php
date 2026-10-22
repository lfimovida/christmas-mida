<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\UserMailbox;
use App\Support\ProcessEmailAccess;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Log;

/**
 * LF-1469 (decisão 8) — SÓ DEV: liga a caixa partilhada de testes a todas as
 * pessoas que podem ter caixa (CEO, CreditManager, CreditTeamManager — a regra
 * do ProcessEmailAccess::canUseMailbox), para a equipa testar o envio pela
 * caixa sem ninguém escrever palavras-passe.
 *
 * As credenciais são as que o DEV já tem para o SMTP da plataforma
 * (MAIL_USERNAME / MAIL_PASSWORD → config mail.mailers.smtp): nenhum segredo
 * novo. Ficam cifradas como as do #450 (cast `encrypted` do UserMailbox, com
 * a APP_KEY).
 *
 * Interruptor único: PROCESS_EMAIL_DEV_AUTOLINK=true (config
 * process_email.dev_autolink). Corre no arranque do contentor (entrypoint) e
 * de hora a hora (routes/console.php), para apanhar quem passar a ter o cargo.
 *
 * RECUSA (código 1, nada escrito) com APP_ENV=production ou com o APP_URL em
 * lfimovida.pt ou num subdomínio dele: em produção cada gestora liga a SUA
 * caixa, e uma caixa partilhada ali punha os emails de todos os clientes na
 * mesma caixa.
 *
 * Idempotente: quem já tem esta caixa ligada e ativa fica como está; quem
 * tem OUTRA caixa ligada também fica (não se apaga a ligação de ninguém).
 * Nunca escreve a palavra-passe no ecrã nem no log.
 *
 * LF-100519: NEVER revives an `auth_failed` mailbox with the same password.
 * That is what happened hourly and at every container start: the poller
 * gave up on the refused password, the autolink put the 8 rows back to
 * active with the counter at zero, and the mail host banned the IP. If any
 * row with this address is `auth_failed` with the password MAIL_PASSWORD
 * still holds, the command links NOBODY (not even people without a row yet:
 * it is the same account on the server) and says why. It links again only
 * when MAIL_PASSWORD changes.
 */
class LinkDevMailboxes extends Command
{
    protected $signature = 'process-email:dev-autolink
        {--dry-run : Só diz o que faria}';

    protected $description = 'SÓ DEV (LF-1469): liga a caixa de testes (MAIL_USERNAME/MAIL_PASSWORD) a todos os CEO, CreditManager e CreditTeamManager. Recusa em produção.';

    /** Porque é que este servidor não pode usar a ligação automática, ou null. */
    public static function refusal(): ?string
    {
        if (app()->environment('production')) {
            return 'APP_ENV=production';
        }
        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        if ($host === 'lfimovida.pt' || str_ends_with($host, '.lfimovida.pt')) {
            return 'APP_URL em lfimovida.pt (' . $host . ')';
        }

        return null;
    }

    public function handle(): int
    {
        if (! filter_var(config('process_email.dev_autolink'), FILTER_VALIDATE_BOOLEAN)) {
            $this->line('PROCESS_EMAIL_DEV_AUTOLINK desligado: nada a fazer.');

            return self::SUCCESS;
        }

        if ($why = self::refusal()) {
            $this->error('Recusado: a ligação automática da caixa de testes é só para DEV (' . $why . '). Nada foi ligado.');
            Log::warning('process-email:dev-autolink recusado fora de DEV', ['reason' => $why]);

            return self::FAILURE;
        }

        if (! ProcessEmailAccess::enabled()) {
            $this->warn('PROCESS_EMAIL_ENABLED desligado: sem email dos processos não há caixas a ligar.');

            return self::SUCCESS;
        }

        $address = mb_strtolower(trim((string) config('mail.mailers.smtp.username')));
        $password = (string) config('mail.mailers.smtp.password');
        if (filter_var($address, FILTER_VALIDATE_EMAIL) === false || $password === '') {
            $this->error('MAIL_USERNAME tem de ser um endereço de email e MAIL_PASSWORD não pode estar vazia. Nada foi ligado.');

            return self::FAILURE;
        }

        // LF-100519: the server refused this very password; nothing to link
        // until MAIL_PASSWORD changes (see the class doc).
        $refused = UserMailbox::whereRaw('LOWER(email) = ?', [$address])
            ->where('status', UserMailbox::STATUS_AUTH_FAILED)
            ->get()
            ->first(fn (UserMailbox $m) => self::samePassword($m, $password));
        if ($refused) {
            $this->warn("Caixa de testes {$address}: o servidor de email recusou esta palavra-passe (caixa #{$refused->id}, {$refused->last_error_at?->format('d-m-Y H:i')}). Nada foi ligado; volta a correr quando MAIL_PASSWORD mudar.");
            Log::warning('process-email:dev-autolink: caixa recusada pelo servidor, nada ligado até a palavra-passe mudar', [
                'mailbox_id'    => $refused->id,
                'last_error_at' => $refused->last_error_at?->toIso8601String(),
            ]);

            return self::SUCCESS;
        }

        $linked = 0;
        $unchanged = 0;
        $other = 0;
        $users = User::whereHas('roles', fn ($q) => $q->whereIn('name', ProcessEmailAccess::ROLES))->orderBy('id')->get();
        foreach ($users as $user) {
            if (! ProcessEmailAccess::canUseMailbox($user)) {
                continue;
            }

            $existing = UserMailbox::where('user_id', $user->id)->first();
            if ($existing && mb_strtolower($existing->email) !== $address) {
                $other++;

                continue;
            }
            if ($existing && $existing->status === UserMailbox::STATUS_ACTIVE && self::samePassword($existing, $password)) {
                $unchanged++;

                continue;
            }

            if (! $this->option('dry-run')) {
                UserMailbox::updateOrCreate(['user_id' => $user->id], [
                    'email'                => $address,
                    'password'             => $password,
                    'status'               => UserMailbox::STATUS_ACTIVE,
                    'folders'              => $existing?->folders,
                    'connected_at'         => $existing?->connected_at ?? now(),
                    'consecutive_failures' => 0,
                    'last_error_code'      => null,
                    'last_error_at'        => null,
                    'alerted_at'           => null,
                    'next_poll_at'         => now(),
                ]);
            }
            $linked++;
        }

        // LF-100521: no row had this password yet, so it is new for the
        // account on the server: it starts a new count in MailLoginGuard.
        if ($linked > 0 && $unchanged === 0 && ! $this->option('dry-run')) {
            \App\Support\MailLoginGuard::credentialsChanged($address);
        }

        $verb = $this->option('dry-run') ? 'ligaria' : 'ligadas';
        $this->info("Caixa de testes {$address}: {$linked} {$verb}, {$unchanged} já estavam, {$other} com outra caixa (deixadas como estão).");
        Log::info('process-email:dev-autolink', ['linked' => $linked, 'unchanged' => $unchanged, 'other' => $other, 'dry_run' => (bool) $this->option('dry-run')]);

        return self::SUCCESS;
    }

    private static function samePassword(UserMailbox $mailbox, string $password): bool
    {
        try {
            return hash_equals((string) $mailbox->password, $password);
        } catch (DecryptException) {
            return false;
        }
    }
}
