<?php

namespace App\Services\ProcessEmail;

use App\Models\ProcessEmail;
use App\Models\UserMailbox;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Log;

/**
 * LF-100454 — lê do servidor de email, NA HORA, um email que só existe na
 * plataforma como linha de índice (regra do André, 07/10: a plataforma não é
 * uma cópia da caixa).
 *
 *  - Abrir um email sem processo, citá-lo numa resposta, encaminhar os anexos,
 *    descarregar um anexo e «Ligar a um processo» passam todos por aqui.
 *  - Nada é gravado: o texto e os anexos ficam só em memória, neste pedido
 *    (cache por id dentro da instância).
 *  - Tempo máximo curto para a leitura inteira (LIVE_TIMEOUT_SECONDS, uma
 *    hora-limite no ImapClient) e nunca rebenta: uma falha do
 *    servidor é um MailboxReadFailed com a frase para a página. O log leva só
 *    o id e o tipo de falha, nunca o conteúdo. Uma palavra-passe recusada
 *    conta para o auth_failed como no poller (MailboxPoller::recordAuthFailure).
 *  - O UIDVALIDITY tem de ser o que o índice guardou: com outro, o UID aponta
 *    para outra mensagem — melhor dizer «tenta daqui a um minuto» (a leitura
 *    seguinte acerta o índice) do que mostrar o email errado.
 */
class MailboxLiveReader
{
    public const LIVE_TIMEOUT_SECONDS = 10;

    /** @var array<int, ParsedEmail> */
    private array $cache = [];

    public function __construct(
        private readonly MailboxConnector $connector,
        private readonly MailboxPoller $poller,
    ) {
    }

    /** @throws MailboxReadFailed */
    public function read(UserMailbox $mailbox, ProcessEmail $email): ParsedEmail
    {
        if (isset($this->cache[$email->id])) {
            return $this->cache[$email->id];
        }

        if ($mailbox->status !== UserMailbox::STATUS_ACTIVE) {
            throw new MailboxReadFailed('A tua caixa de email deixou de aceitar a palavra-passe. Volta a ligá-la para abrir este email.');
        }
        // Em espera depois de uma palavra-passe recusada: não se tenta outra
        // vez antes da hora (é assim que o servidor bloqueia uma conta).
        if (in_array($mailbox->last_error_code, [MailboxException::AUTH, MailboxException::CREDENTIAL], true)
            && $mailbox->next_poll_at && $mailbox->next_poll_at->isFuture()) {
            throw new MailboxReadFailed('O servidor de email recusou a palavra-passe há pouco. Tenta depois das ' . $mailbox->next_poll_at->format('H:i') . ', ou volta a ligar a caixa.');
        }
        if ($email->imap_uid === null || $email->folder === null || $email->folder === ProcessEmail::FOLDER_PLATFORM) {
            throw new MailboxReadFailed('Este email ainda não chegou à pasta dos Enviados do servidor. Tenta daqui a um minuto.');
        }
        if ((int) $email->size > (int) config('process_email.max_message_bytes')) {
            throw new MailboxReadFailed('Este email é grande de mais para abrir aqui. Abre-o no teu programa de email.');
        }

        try {
            $password = (string) $mailbox->password;
        } catch (DecryptException) {
            $this->poller->recordAuthFailure($mailbox, MailboxException::CREDENTIAL);
            throw new MailboxReadFailed('A palavra-passe guardada já não é válida. Volta a ligar a caixa de email.');
        }

        // Tempo máximo da leitura INTEIRA (ligar, entrar, ler), não por leitura de socket.
        $previous = config('process_email.timeout');
        config([
            'process_email.timeout'       => min(max(5, (int) $previous), self::LIVE_TIMEOUT_SECONDS),
            'process_email.live_deadline' => microtime(true) + self::LIVE_TIMEOUT_SECONDS,
        ]);
        try {
            $session = $this->connector->open($mailbox->email, $password);
            try {
                $info = $session->examine((string) $email->folder);
                if ($email->uid_validity !== null && (int) $info['uidvalidity'] !== (int) $email->uid_validity) {
                    throw new MailboxReadFailed('A pasta deste email mudou no servidor. Tenta daqui a um minuto.');
                }
                $parsed = MimeParser::parse($session->fetchRaw((int) $email->imap_uid));
            } finally {
                $session->logout();
            }
        } catch (MailboxReadFailed $e) {
            throw $e;
        } catch (MailboxException $e) {
            Log::info('Email da caixa não lido do servidor', ['email_id' => $email->id, 'kind' => $e->kind]);
            if ($e->isAuth()) {
                $this->poller->recordAuthFailure($mailbox, $e->kind);
            }
            throw new MailboxReadFailed($e->isAuth()
                ? 'O servidor de email recusou a palavra-passe. Volta a ligar a caixa.'
                : 'Não foi possível ler este email no servidor de email agora. Tenta de novo dentro de instantes.');
        } catch (\Throwable $e) {
            Log::warning('Email da caixa não lido do servidor', ['email_id' => $email->id, 'exception' => get_class($e)]);
            throw new MailboxReadFailed('Não foi possível ler este email no servidor de email agora. Tenta de novo dentro de instantes.');
        } finally {
            config(['process_email.timeout' => $previous, 'process_email.live_deadline' => null]);
        }

        // O mesmo email? (um UID reutilizado depois de apagado não pode
        // mostrar outra mensagem).
        if ($email->message_id_hash && ProcessEmail::hashMessageId($parsed->messageId) !== null
            && ProcessEmail::hashMessageId($parsed->messageId) !== $email->message_id_hash) {
            throw new MailboxReadFailed('Este email já não está nessa pasta do servidor. Tenta daqui a um minuto.');
        }

        return $this->cache[$email->id] = $parsed;
    }

    /**
     * LF-1551 — o TEXTO de vários emails do índice, para um resumo: UMA ligação
     * ao servidor (um login, não um por email — o servidor bloqueia o IP com
     * logins a mais), as mesmas verificações do read() por email, nada gravado.
     * Cada mensagem passa logo a texto cortado e anonimizado
     * (EmailSummarySources::liveBody) e a mensagem inteira, com os anexos, é
     * largada antes da seguinte: a memória é a de UM email, não a do período
     * (revisão MED-1 do #787: 1000 emails com PDFs rebentavam os 512 MB). Sem a
     * cache do read() por isso mesmo.
     * Nunca rebenta: devolve, por id, o texto ou a falha. Uma falha da ligação
     * (ou uma palavra-passe recusada) dá a mesma falha aos que faltam, sem
     * nova tentativa.
     *
     * @param  iterable<ProcessEmail>  $emails
     * @return array<int, array{body:string,truncated:bool}|MailboxReadFailed>
     */
    public function readTexts(UserMailbox $mailbox, iterable $emails): array
    {
        $out = [];
        $pending = [];
        foreach ($emails as $email) {
            if ($email->imap_uid === null || $email->folder === null || $email->folder === ProcessEmail::FOLDER_PLATFORM) {
                $out[$email->id] = new MailboxReadFailed('Este email ainda não chegou à pasta dos Enviados do servidor. Tenta daqui a um minuto.');
            } elseif ((int) $email->size > (int) config('process_email.max_message_bytes')) {
                $out[$email->id] = new MailboxReadFailed('Este email é grande de mais para abrir aqui. Abre-o no teu programa de email.');
            } else {
                $pending[(string) $email->folder][] = $email;
            }
        }
        if ($pending === []) {
            return $out;
        }
        $failAll = function (MailboxReadFailed $failure) use (&$out, &$pending): array {
            foreach ($pending as $list) {
                foreach ($list as $email) {
                    $out[$email->id] ??= $failure;
                }
            }

            return $out;
        };

        if ($mailbox->status !== UserMailbox::STATUS_ACTIVE) {
            return $failAll(new MailboxReadFailed('A tua caixa de email deixou de aceitar a palavra-passe. Volta a ligá-la para abrir este email.'));
        }
        if (in_array($mailbox->last_error_code, [MailboxException::AUTH, MailboxException::CREDENTIAL], true)
            && $mailbox->next_poll_at && $mailbox->next_poll_at->isFuture()) {
            return $failAll(new MailboxReadFailed('O servidor de email recusou a palavra-passe há pouco. Tenta depois das ' . $mailbox->next_poll_at->format('H:i') . ', ou volta a ligar a caixa.'));
        }
        try {
            $password = (string) $mailbox->password;
        } catch (DecryptException) {
            $this->poller->recordAuthFailure($mailbox, MailboxException::CREDENTIAL);

            return $failAll(new MailboxReadFailed('A palavra-passe guardada já não é válida. Volta a ligar a caixa de email.'));
        }

        // A hora-limite cresce com o número de emails, com um teto: um resumo
        // grande não prende uma ligação ao servidor de email indefinidamente.
        $count = array_sum(array_map('count', $pending));
        $previous = config('process_email.timeout');
        config([
            'process_email.timeout'       => min(max(5, (int) $previous), self::LIVE_TIMEOUT_SECONDS),
            'process_email.live_deadline' => microtime(true) + min(self::LIVE_TIMEOUT_SECONDS + 2 * $count, 300),
        ]);
        $unreadable = new MailboxReadFailed('Não foi possível ler este email no servidor de email agora. Tenta de novo dentro de instantes.');
        try {
            $session = $this->connector->open($mailbox->email, $password);
            try {
                foreach ($pending as $folder => $list) {
                    $info = $session->examine($folder);
                    foreach ($list as $email) {
                        if ($email->uid_validity !== null && (int) $info['uidvalidity'] !== (int) $email->uid_validity) {
                            $out[$email->id] = new MailboxReadFailed('A pasta deste email mudou no servidor. Tenta daqui a um minuto.');

                            continue;
                        }
                        try {
                            $parsed = MimeParser::parse($session->fetchRaw((int) $email->imap_uid));
                        } catch (MailboxException $e) {
                            if ($e->kind !== MailboxException::PROTOCOL) {
                                throw $e; // a ligação, não este email
                            }
                            $out[$email->id] = $unreadable;

                            continue;
                        }
                        if ($email->message_id_hash && ProcessEmail::hashMessageId($parsed->messageId) !== null
                            && ProcessEmail::hashMessageId($parsed->messageId) !== $email->message_id_hash) {
                            $out[$email->id] = new MailboxReadFailed('Este email já não está nessa pasta do servidor. Tenta daqui a um minuto.');

                            continue;
                        }
                        $out[$email->id] = EmailSummarySources::liveBody((string) $parsed->text);
                        unset($parsed);
                    }
                }
            } finally {
                $session->logout();
            }
        } catch (MailboxException $e) {
            Log::info('Emails da caixa não lidos do servidor', ['count' => $count, 'kind' => $e->kind]);
            if ($e->isAuth()) {
                $this->poller->recordAuthFailure($mailbox, $e->kind);
            }

            return $failAll($e->isAuth() ? new MailboxReadFailed('O servidor de email recusou a palavra-passe. Volta a ligar a caixa.') : $unreadable);
        } catch (\Throwable $e) {
            Log::warning('Emails da caixa não lidos do servidor', ['count' => $count, 'exception' => get_class($e)]);

            return $failAll($unreadable);
        } finally {
            config(['process_email.timeout' => $previous, 'process_email.live_deadline' => null]);
        }

        return $out;
    }

    /**
     * Os anexos que a plataforma serve e encaminha a partir do servidor: os
     * que passam as regras do AttachmentStore (PDF/JPEG/PNG verificados pelos
     * bytes, 16 MB). Os outros ficam só como nome e motivo.
     *
     * @return array<int, array{index: int, name: string, mime: ?string, size: int, refusal: ?string, content: string}>
     */
    public static function attachments(ParsedEmail $parsed): array
    {
        $out = [];
        foreach (array_values(array_slice($parsed->attachments, 0, 30)) as $i => $attachment) {
            $name = AttachmentStore::safeDisplayName($attachment['filename'] ?? null) ?? ('anexo-' . ($i + 1));
            [$mime, $refusal] = AttachmentStore::inspect($attachment['content'], $name);
            $out[] = [
                'index'   => $i,
                'name'    => $name,
                'mime'    => $mime,
                'size'    => strlen($attachment['content']),
                'refusal' => $refusal,
                'content' => $attachment['content'],
            ];
        }

        return $out;
    }
}
