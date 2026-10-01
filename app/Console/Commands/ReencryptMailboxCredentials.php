<?php

namespace App\Console\Commands;

use App\Models\UserMailbox;
use App\Services\ProcessEmail\MailboxException;
use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Rotação da APP_KEY (#306): volta a cifrar as palavras-passe das caixas de
 * email das gestoras (user_mailboxes.password, LF-100372) com a chave ATUAL.
 *
 * Correr DEPOIS de mudar a APP_KEY, com a chave anterior em APP_PREVIOUS_KEYS
 * (o sítio certo: uma chave na linha de comando fica no histórico da shell e
 * na lista de processos) ou em --old-key. Idempotente: uma palavra-passe que
 * já se lê com a chave atual fica como está. --dry-run só conta.
 *
 * Uma caixa que a plataforma parou por já não conseguir ler a palavra-passe
 * (auth_failed por credencial) volta a ficar ativa depois de reencriptada.
 * Uma palavra-passe que nenhuma das chaves lê é contada e deixa o comando a
 * falhar (código 1): essa gestora tem de voltar a ligar a caixa — e a caixa
 * inteligente dela já lho diz.
 *
 * Nunca escreve palavras-passe nem chaves no ecrã ou no log.
 */
class ReencryptMailboxCredentials extends Command
{
    protected $signature = 'email:reencrypt-credentials
        {--old-key=* : Chave(s) anteriores («base64:…»); por omissão, APP_PREVIOUS_KEYS}
        {--dry-run : Só conta; não escreve nada}';

    protected $description = 'Volta a cifrar com a APP_KEY atual as palavras-passe das caixas de email das gestoras (rotação da chave, #306).';

    public function handle(): int
    {
        $cipher = (string) config('app.cipher');
        $current = new Encrypter(self::keyBytes((string) config('app.key')), $cipher);

        // Como a APP_PREVIOUS_KEYS: várias chaves separadas por vírgulas.
        $oldKeys = [];
        foreach ((array) $this->option('old-key') as $value) {
            $oldKeys = array_merge($oldKeys, array_map('trim', explode(',', (string) $value)));
        }
        $oldKeys = array_values(array_filter($oldKeys));
        if ($oldKeys === []) {
            $oldKeys = array_values(array_filter((array) config('app.previous_keys')));
        }
        $old = [];
        foreach ($oldKeys as $key) {
            try {
                $old[] = new Encrypter(self::keyBytes((string) $key), $cipher);
            } catch (\Throwable) {
                $this->error('Uma das chaves anteriores não é válida para ' . $cipher . '.');

                return self::FAILURE;
            }
        }

        $dry = (bool) $this->option('dry-run');
        $stats = ['atual' => 0, 'reencriptadas' => 0, 'ilegiveis' => 0];
        $unreadable = [];

        DB::table('user_mailboxes')->orderBy('id')->select(['id', 'password', 'status', 'last_error_code'])
            ->each(function ($row) use ($current, $old, $dry, &$stats, &$unreadable) {
                $stoppedByCredential = $row->status === UserMailbox::STATUS_AUTH_FAILED
                    && $row->last_error_code === MailboxException::CREDENTIAL;

                if (self::tryDecrypt($current, (string) $row->password) !== null) {
                    $stats['atual']++;
                    // Já se lê com a chave atual mas a leitura tinha parado por
                    // não a conseguir ler (a chave voltou atrás): volta a ler.
                    if ($stoppedByCredential && ! $dry) {
                        DB::table('user_mailboxes')->where('id', $row->id)->where('password', $row->password)
                            ->update(self::REACTIVATE + ['next_poll_at' => now(), 'updated_at' => now()]);
                    }

                    return;
                }

                $plain = null;
                foreach ($old as $encrypter) {
                    $plain = self::tryDecrypt($encrypter, (string) $row->password);
                    if ($plain !== null) {
                        break;
                    }
                }
                if ($plain === null) {
                    $stats['ilegiveis']++;
                    $unreadable[] = $row->id;

                    return;
                }

                $stats['reencriptadas']++;
                if ($dry) {
                    return;
                }

                $update = ['password' => $current->encryptString($plain), 'updated_at' => now()];
                // Parada por não conseguir ler a palavra-passe: volta a ler.
                if ($stoppedByCredential) {
                    $update += self::REACTIVATE + ['next_poll_at' => now()];
                }
                // Só se a palavra-passe ainda for a que lemos: se ela voltou a
                // ligar a caixa entretanto, a nova fica.
                DB::table('user_mailboxes')->where('id', $row->id)->where('password', $row->password)->update($update);
            });

        $this->info(($dry ? '[simulação] ' : '') . "Já com a chave atual: {$stats['atual']}; reencriptadas: {$stats['reencriptadas']}; ilegíveis: {$stats['ilegiveis']}.");

        if ($unreadable !== []) {
            $this->warn('Caixas cuja palavra-passe nenhuma chave lê (a gestora tem de voltar a ligar): ids ' . implode(', ', $unreadable) . '.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private const REACTIVATE = [
        'status'               => UserMailbox::STATUS_ACTIVE,
        'consecutive_failures' => 0,
        'last_error_code'      => null,
        'last_error_at'        => null,
        'alerted_at'           => null,
    ];

    private static function keyBytes(string $key): string
    {
        return Str::startsWith($key, 'base64:') ? base64_decode(substr($key, 7)) : $key;
    }

    private static function tryDecrypt(Encrypter $encrypter, string $payload): ?string
    {
        try {
            return $encrypter->decryptString($payload);
        } catch (\Throwable) {
            return null;
        }
    }
}
