<?php

namespace App\Services\ProcessEmail;

use App\Models\ProcessEmail;
use App\Models\UserMailbox;
use App\Notifications\MailboxConnectionFailedNotification;
use App\Services\EmailNotificationService;
use App\Support\ProcessEmailAccess;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * A leitura das caixas ligadas (comando process-email:poll, a cada minuto;
 * cada caixa é lida de process_email.poll_minutes em process_email.poll_minutes).
 *
 * Incremental por UID: por pasta guarda-se o UIDVALIDITY e o último UID lido,
 * e cada leitura pede só o que veio depois. A primeira leitura (ou uma mudança
 * de UIDVALIDITY, que invalida os UIDs) procura os últimos
 * process_email.initial_sync_days dias; a deduplicação por Message-ID impede
 * que um email já guardado entre duas vezes.
 *
 * De cada email novo pedem-se SÓ os cabeçalhos de correlação. O corpo e os
 * anexos só saem do servidor quando o email casa com um processo que a dona da
 * caixa gere (ProcessEmailMatcher). O resto da caixa nunca é descarregado nem
 * guardado.
 *
 * Falhas:
 *  - Palavra-passe recusada: nova tentativa daqui a AUTH_BACKOFF_MINUTES; à
 *    MAX_AUTH_FAILURES.ª seguida a caixa fica `auth_failed`, a leitura PÁRA
 *    (insistir com uma palavra-passe errada é como uma conta fica bloqueada
 *    pelo fail2ban do servidor) e a gestora é avisada uma vez (Definições de
 *    Email → mailbox_connection_failed). Volta a ler quando ela voltar a
 *    ligar a caixa.
 *  - Palavra-passe que já não se decifra (APP_KEY rodada sem reencriptar):
 *    `auth_failed` logo, com o mesmo aviso — só ela pode resolver.
 *  - Rede, TLS, servidor em baixo: nova tentativa com espera crescente até
 *    uma hora, sem aviso (não é nada que ela possa corrigir).
 *
 * O scheduler corre como root noutro contentor: os ficheiros que a leitura
 * escreve passam para o dono do disco (AttachmentStore::giveToDiskOwner).
 */
class MailboxPoller
{
    public const AUTH_BACKOFF_MINUTES = [10, 30];

    public const MAX_AUTH_FAILURES = 3;

    public const CONNECTION_BACKOFF_MINUTES = [5, 15, 30, 60];

    /** Quanto tempo uma leitura «segura» a caixa (outra leitura não entra). */
    public const LEASE_MINUTES = 15;

    /** Emails novos vistos por pasta numa leitura (só cabeçalhos). */
    public const MAX_HEADERS_PER_FOLDER = 500;

    /** Emails de processo descarregados por leitura; o resto fica para a próxima. */
    public const MAX_BODIES_PER_RUN = 50;

    public function __construct(
        private readonly MailboxConnector $connector,
        private readonly ProcessEmailMatcher $matcher,
        private readonly ProcessEmailRecorder $recorder,
    ) {
    }

    /**
     * Lê todas as caixas cuja vez chegou.
     *
     * @return array{mailboxes: int, stored: int, failed: int}
     */
    public function pollDue(?int $onlyMailboxId = null): array
    {
        $ids = UserMailbox::where('status', UserMailbox::STATUS_ACTIVE)
            ->where(fn ($q) => $q->whereNull('next_poll_at')->orWhere('next_poll_at', '<=', now()))
            ->when($onlyMailboxId, fn ($q) => $q->whereKey($onlyMailboxId))
            ->orderByRaw('next_poll_at IS NULL DESC')
            ->orderBy('next_poll_at')
            ->pluck('id');

        $stats = ['mailboxes' => 0, 'stored' => 0, 'failed' => 0];
        foreach ($ids as $id) {
            $result = $this->pollMailbox((int) $id);
            if ($result === null) {
                continue;
            }
            $stats['mailboxes']++;
            $stats['stored'] += $result['stored'];
            $stats['failed'] += $result['ok'] ? 0 : 1;
        }

        return $stats;
    }

    /**
     * Uma leitura de uma caixa. null quando a caixa não estava disponível
     * (outra leitura com ela, ou já não é a vez dela).
     *
     * @return array{ok: bool, stored: int}|null
     */
    public function pollMailbox(int $mailboxId): ?array
    {
        if (! ProcessEmailAccess::enabled() || ! $this->claim($mailboxId)) {
            return null;
        }

        $mailbox = UserMailbox::find($mailboxId);
        $owner = $mailbox?->user;
        if (! $mailbox || ! $owner) {
            return null;
        }

        // Mudou de cargo (ou saiu da gestão de crédito): a caixa fica ligada,
        // mas não se lê — nenhum processo a aceitaria.
        if (! ProcessEmailAccess::canUseMailbox($owner)) {
            $mailbox->update(['next_poll_at' => now()->addMinutes(max(1, (int) config('process_email.poll_minutes')))]);

            return ['ok' => true, 'stored' => 0];
        }

        try {
            $password = $mailbox->password;
        } catch (DecryptException) {
            $this->authFailure($mailbox, MailboxException::CREDENTIAL);

            return ['ok' => false, 'stored' => 0];
        }

        $stored = 0;
        try {
            $session = $this->connector->open($mailbox->email, (string) $password);
            try {
                $stored = $this->readFolders($mailbox, $owner, $session);
            } finally {
                $session->logout();
            }
        } catch (MailboxException $e) {
            if ($e->isAuth()) {
                $this->authFailure($mailbox, $e->kind);
            } else {
                $this->connectionFailure($mailbox, $e->kind);
            }

            return ['ok' => false, 'stored' => $stored];
        } catch (\Throwable $e) {
            Log::error('Leitura de caixa de email falhou', ['mailbox_id' => $mailbox->id, 'error' => $e->getMessage()]);
            $this->connectionFailure($mailbox, 'exception');

            return ['ok' => false, 'stored' => $stored];
        }

        $mailbox->forceFill([
            'status'               => UserMailbox::STATUS_ACTIVE,
            'last_polled_at'       => now(),
            'last_success_at'      => now(),
            'consecutive_failures' => 0,
            'last_error_code'      => null,
            'last_error_at'        => null,
            'alerted_at'           => null,
            'next_poll_at'         => now()->addMinutes(max(1, (int) config('process_email.poll_minutes'))),
        ])->save();

        return ['ok' => true, 'stored' => $stored];
    }

    /**
     * Reserva a caixa, de forma atómica: o cron e um «Sincronizar agora» podem
     * chegar ao mesmo tempo, e só um lê.
     */
    private function claim(int $mailboxId): bool
    {
        return UserMailbox::whereKey($mailboxId)
            ->where('status', UserMailbox::STATUS_ACTIVE)
            ->where(fn ($q) => $q->whereNull('next_poll_at')->orWhere('next_poll_at', '<=', now()))
            ->update(['next_poll_at' => now()->addMinutes(self::LEASE_MINUTES), 'updated_at' => now()]) === 1;
    }

    private function readFolders(UserMailbox $mailbox, $owner, MailboxSession $session): int
    {
        $state = is_array($mailbox->folders) ? $mailbox->folders : [];
        $bodies = 0;
        $stored = 0;

        foreach ($session->folders() as $folder) {
            $info = $session->examine($folder);
            $previous = $state[$folder] ?? null;
            $sameValidity = is_array($previous) && (int) ($previous['uidvalidity'] ?? 0) === (int) $info['uidvalidity'];
            $lastUid = $sameValidity ? (int) ($previous['last_uid'] ?? 0) : 0;

            $uids = $sameValidity
                ? $session->searchUids($lastUid)
                : $session->searchUids(0, $this->initialSince($mailbox));
            $uids = array_slice($uids, 0, self::MAX_HEADERS_PER_FOLDER);

            $headers = $uids === [] ? [] : $session->fetchHeaders($uids);

            foreach ($uids as $uid) {
                $entry = $headers[$uid] ?? null;
                if ($entry === null) {
                    $lastUid = max($lastUid, $uid);
                    continue;
                }

                $headerMap = MimeParser::parseHeaderBlock($entry['headers']);
                $match = $this->matcher->match($owner, $headerMap);
                if ($match !== null) {
                    if ($bodies >= self::MAX_BODIES_PER_RUN) {
                        break;
                    }
                    $bodies++;
                    if ($this->storeMatched($mailbox, $owner, $session, $folder, (int) $info['uidvalidity'], $uid, $entry, $headerMap, $match)) {
                        $stored++;
                    }
                }
                $lastUid = max($lastUid, $uid);
            }

            $state[$folder] = ['uidvalidity' => (int) $info['uidvalidity'], 'last_uid' => $lastUid];
            $mailbox->forceFill(['folders' => $state])->save();
        }

        return $stored;
    }

    private function storeMatched(UserMailbox $mailbox, $owner, MailboxSession $session, string $folder, int $uidvalidity, int $uid, array $entry, array $headerMap, array $match): bool
    {
        try {
            $tooBig = (int) $entry['size'] > (int) config('process_email.max_message_bytes');
            $parsed = $tooBig
                ? $this->headersOnly($headerMap)
                : MimeParser::parse($session->fetchRaw($uid));

            $direction = $parsed->fromEmail !== null && mb_strtolower($parsed->fromEmail) === mb_strtolower($mailbox->email)
                ? ProcessEmail::DIRECTION_OUT
                : ProcessEmail::DIRECTION_IN;

            return $this->recorder->record($owner, $match['proposal'], $parsed, $direction, $match['matched_by'], [
                'folder'      => $folder,
                'uid'         => $uid,
                'uidvalidity' => $uidvalidity,
                'mailbox_id'  => $mailbox->id,
                'truncated'   => $tooBig,
            ], $match['log']) !== null;
        } catch (MailboxException $e) {
            // A ligação caiu a meio: a leitura inteira é repetida mais tarde.
            throw $e;
        } catch (\Throwable $e) {
            // Uma mensagem que não se deixa gravar não pode prender a caixa
            // para sempre (repetia-se a cada leitura): fica em log de erro e a
            // leitura segue.
            Log::error('Email de processo não gravado', [
                'mailbox_id'  => $mailbox->id,
                'uid'         => $uid,
                'proposal_id' => $match['proposal']->id ?? null,
                'error'       => $e->getMessage(),
            ]);

            return false;
        }
    }

    /** Um email grande de mais: guarda-se o que os cabeçalhos dizem, sem corpo. */
    private function headersOnly(array $headerMap): ParsedEmail
    {
        $raw = '';
        foreach ($headerMap as $name => $value) {
            $raw .= $name . ': ' . $value . "\r\n";
        }
        $parsed = MimeParser::parse($raw . "\r\n");

        return new ParsedEmail(
            messageId: $parsed->messageId,
            inReplyTo: $parsed->inReplyTo,
            references: $parsed->references,
            subject: $parsed->subject,
            fromEmail: $parsed->fromEmail,
            fromName: $parsed->fromName,
            to: [],
            cc: [],
            date: null,
            text: '',
            attachments: [],
        );
    }

    private function initialSince(UserMailbox $mailbox): Carbon
    {
        return ($mailbox->connected_at ?? now())->copy()->subDays(max(1, (int) config('process_email.initial_sync_days')));
    }

    private function authFailure(UserMailbox $mailbox, string $kind): void
    {
        $previousAuth = in_array($mailbox->last_error_code, [MailboxException::AUTH, MailboxException::CREDENTIAL], true)
            ? (int) $mailbox->consecutive_failures
            : 0;
        $failures = $previousAuth + 1;
        $givesUp = $kind === MailboxException::CREDENTIAL || $failures >= self::MAX_AUTH_FAILURES;

        $mailbox->forceFill([
            'status'               => $givesUp ? UserMailbox::STATUS_AUTH_FAILED : UserMailbox::STATUS_ACTIVE,
            'consecutive_failures' => $failures,
            'last_error_code'      => $kind,
            'last_error_at'        => now(),
            'last_polled_at'       => now(),
            'next_poll_at'         => $givesUp
                ? null
                : now()->addMinutes(self::AUTH_BACKOFF_MINUTES[min($failures, count(self::AUTH_BACKOFF_MINUTES)) - 1]),
        ])->save();

        Log::warning('Caixa de email recusou as credenciais', [
            'mailbox_id' => $mailbox->id,
            'failures'   => $failures,
            'gives_up'   => $givesUp,
        ]);

        if ($givesUp && $mailbox->alerted_at === null) {
            $this->alertOwner($mailbox);
        }
    }

    private function connectionFailure(UserMailbox $mailbox, string $code): void
    {
        $failures = (int) $mailbox->consecutive_failures + 1;
        $mailbox->forceFill([
            'consecutive_failures' => $failures,
            'last_error_code'      => mb_substr($code, 0, 64),
            'last_error_at'        => now(),
            'last_polled_at'       => now(),
            'next_poll_at'         => now()->addMinutes(self::CONNECTION_BACKOFF_MINUTES[min($failures, count(self::CONNECTION_BACKOFF_MINUTES)) - 1]),
        ])->save();

        Log::warning('Leitura de caixa de email sem ligação', ['mailbox_id' => $mailbox->id, 'code' => $code, 'failures' => $failures]);
    }

    /**
     * O aviso de que a caixa deixou de ligar, uma vez por falha. Passa por
     * Definições de Email (mailbox_connection_failed) como qualquer email.
     */
    private function alertOwner(UserMailbox $mailbox): void
    {
        $mailbox->forceFill(['alerted_at' => now()])->save();

        try {
            if (! EmailNotificationService::isEnabled('mailbox_connection_failed')) {
                return;
            }
            $mailbox->user?->notify(new MailboxConnectionFailedNotification([
                'mailbox_email' => $mailbox->email,
                'failed_at'     => now()->format('d-m-Y H:i'),
                'url'           => route('process-email.inbox', [], false),
            ]));
        } catch (\Throwable $e) {
            Log::warning('Aviso de caixa de email sem ligação não enviado', ['mailbox_id' => $mailbox->id, 'error' => $e->getMessage()]);
        }
    }
}
