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
