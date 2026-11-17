<?php

namespace App\Services\ProcessEmail;

use App\Models\ProcessEmail;
use App\Models\UserMailbox;
use App\Notifications\MailboxConnectionFailedNotification;
use App\Services\Accounting\AccountingEmailCapture;
use App\Services\EmailNotificationService;
use App\Support\ProcessEmailAccess;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * A leitura das caixas ligadas (comando process-email:poll, a cada minuto;
 * cada caixa é lida de process_email.poll_minutes em process_email.poll_minutes).
 * Só o scheduler lê: nenhum pedido web abre uma ligação IMAP para ler (o
 * «Atualizar agora» da página só antecipa a vez da caixa — LF-100454).
 *
 * Incremental por UID: por pasta guarda-se o UIDVALIDITY e o último UID lido,
 * e cada leitura pede só o que veio depois. A primeira leitura (ou uma mudança
 * de UIDVALIDITY, que invalida os UIDs) procura os últimos
 * process_email.initial_sync_days dias; a deduplicação por Message-ID impede
 * que um email já guardado entre duas vezes.
 *
 * LF-100454: a página Email é a caixa inteira. Regra do André (07/10): a
 * plataforma não é uma cópia da caixa. Os emails que casam com um processo que
 * a dona da caixa gere (ProcessEmailMatcher) são descarregados e guardados
 * inteiros, ligados ao processo, como no #450; todos os outros ficam só como
 * linha de ÍNDICE (cabeçalhos: remetente, destinatários, data, assunto, tem
 * anexos, tamanho) — o corpo deles nunca sai do servidor de email na leitura
 * (MailboxLiveReader lê-o quando ela o abre; MailboxRetention diz quanto tempo
 * fica o índice). A deduplicação por Message-ID (por
 * dona) faz a leitura idempotente: ler duas vezes o mesmo email não o grava
 * duas vezes, nem avisa duas vezes.
 *
 * Email novo que chega (recebido, depois de ela ligar a caixa, que não seja
 * uma resposta automática) → MailboxNewEmailAlert: sino dela, agrupado por
 * remetente e assunto, e push/email se as Definições de Email o pedirem.
 * Nunca o corpo.
 *
 * Falhas:
 *  - Palavra-passe recusada: nova tentativa daqui a AUTH_BACKOFF_MINUTES; à
 *    MAX_AUTH_FAILURES.ª seguida a caixa fica `auth_failed`, a leitura PÁRA
 *    (insistir com uma palavra-passe errada é como uma conta fica bloqueada
 *    pelo fail2ban do servidor) e a gestora é avisada uma vez (Definições de
 *    Email → mailbox_connection_failed). Volta a ler quando ela voltar a
 *    ligar a caixa.
 *    LF-100519 (the mail host bans the IP after 5 failed logins in an hour):
 *    LF-100521: ONE refusal and the mailbox stops (a stored password the
 *    server refused will not become right by itself: retrying only spends
 *    the account's and the managers' MailLoginGuard budget; since 02/11 that
 *    budget is config, see MailLoginGuard); rows
 *    with the SAME address (DEV's test mailbox linked to the whole team) are
 *    one account on the server and share the count: one refusal counts for
 *    all of them and they stop together. Reading resumes only when the
 *    mailbox is linked again with ANOTHER password.
 *  - Host, or this address on it (LF-100521), at its hourly cap of refused
 *    logins (MailLoginGuard, THROTTLED):
 *    the login is not even tried; the mailbox waits for the window and
 *    counts nothing.
 *  - Palavra-passe que já não se decifra (APP_KEY rodada sem reencriptar):
 *    `auth_failed` logo, com o mesmo aviso — só ela pode resolver.
 *  - Rede, TLS, servidor em baixo: nova tentativa com espera crescente até
 *    uma hora, sem aviso (não é nada que ela possa corrigir).
 *
 * LF-1657 — exceção estreita para a caixa da Diretora Financeira (flag do
 * pacote, AccountingEmailCapture::enabledFor): de um email RECEBIDO sem
 * processo que traz anexos (multipart/mixed), descarrega-se a mensagem para
 * captar os anexos de faturação (AccountingEmailCapture); o email em si
 * continua só como linha de índice (nem o texto é guardado). Tem o seu
 * próprio limite por leitura (MAX_CAPTURES_PER_RUN, à parte do dos corpos de
 * processo), usa a mesma marca de tentativas dos corpos e a mesma ligação
 * (nenhum login novo). Uma falha a captar não grava a linha de índice: a
 * próxima leitura tenta outra vez, até MAX_BODY_ATTEMPTS — depois o email
 * entra só no índice. Com a flag desligada nada disto corre.
 *
 * O scheduler corre como root noutro contentor: os ficheiros que a leitura
 * escreve passam para o dono do disco (AttachmentStore::giveToDiskOwner).
 */
class MailboxPoller
{
    /** Only used if MAX_AUTH_FAILURES goes back above 1 (LF-100519 had 2: a second attempt after half an hour). */
    public const AUTH_BACKOFF_MINUTES = [30];

    /** LF-100521: one refused login stops the mailbox (LF-100519 had 2). */
    public const MAX_AUTH_FAILURES = 1;

    public const CONNECTION_BACKOFF_MINUTES = [5, 15, 30, 60];

    /** Quanto tempo uma leitura «segura» a caixa (outra leitura não entra). */
    public const LEASE_MINUTES = 15;

    /** Emails novos vistos por pasta numa leitura (só cabeçalhos). */
    public const MAX_HEADERS_PER_FOLDER = 500;

    /**
     * Emails descarregados por leitura; o resto fica para a próxima, que é
     * marcada para daqui a CATCH_UP_MINUTES em vez de poll_minutes (a 1.ª
     * leitura de uma caixa cheia apanha-se em poucos minutos).
     */
    public const MAX_BODIES_PER_RUN = 100;

    public const CATCH_UP_MINUTES = 1;

    /** LF-1657: emails descarregados por leitura para captar faturas (à parte de MAX_BODIES_PER_RUN). */
    public const MAX_CAPTURES_PER_RUN = 25;

    /** Emails recebidos nesta leitura que dão aviso (ver MailboxNewEmailAlert). */
    private array $fresh = [];

    /** Ficou alguma pasta por ler até ao fim nesta leitura. */
    private bool $backlog = false;

    /**
     * Tentativas de descarregar UM email (entre leituras). A marca é gravada
     * ANTES de pedir o corpo, por isso conta também uma tentativa que morreu
     * sem exceção (memória esgotada, processo morto): à MAX_BODY_ATTEMPTS.ª o
     * email é guardado só com os cabeçalhos e a leitura segue — um email
     * envenenado nunca prende a caixa.
     */
    public const MAX_BODY_ATTEMPTS = 3;

    public function __construct(
        private readonly MailboxConnector $connector,
        private readonly ProcessEmailMatcher $matcher,
        private readonly ProcessEmailRecorder $recorder,
        private readonly MailboxNewEmailAlert $alert,
        private readonly AccountingEmailCapture $accountingCapture,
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
        if (! $mailbox) {
            return null;
        }

        // A dona saiu (utilizador apagado) ou deixou a gestão de crédito:
        // nenhum processo aceitaria os emails dela, e guardar a palavra-passe
        // de quem já não a usa aqui é guardar uma credencial sem motivo. A
        // caixa é desligada (a linha, e a palavra-passe, apagadas); os emails
        // já ligados a processos ficam.
        $owner = $mailbox->user;
        if (! $owner || ! ProcessEmailAccess::eligible($owner)) {
            Log::info('Caixa de email desligada: a dona já não usa o email dos processos', ['mailbox_id' => $mailbox->id]);
            $mailbox->delete();
            // A cópia da caixa dela (os emails sem processo) vai com a caixa.
            MailboxRetention::forgetMailbox((int) $mailbox->user_id);

            return null;
        }

        // LF-100454: o cargo dela saiu de «Quem vê a caixa de email»
        // (Definições). Esconder não é perder o acesso: a caixa e a credencial
        // ficam, mas não se lê nada enquanto ela não a pode ver.
        if (! ProcessEmailAccess::roleVisible($owner)) {
            return null;
        }

        try {
            $password = $mailbox->password;
        } catch (DecryptException) {
            $this->authFailure($mailbox, MailboxException::CREDENTIAL);

            return ['ok' => false, 'stored' => 0];
        }

        $stored = 0;
        $this->fresh = [];
        $this->backlog = false;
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
            } elseif ($e->kind === MailboxException::THROTTLED) {
                $this->throttled($mailbox);
            } else {
                $this->connectionFailure($mailbox, $e->kind);
            }

            return ['ok' => false, 'stored' => $stored];
        } catch (\Throwable $e) {
            Log::error('Leitura de caixa de email falhou', ['mailbox_id' => $mailbox->id, 'exception' => get_class($e), 'code' => (string) $e->getCode()]);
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
            'next_poll_at'         => now()->addMinutes($this->backlog ? self::CATCH_UP_MINUTES : max(1, (int) config('process_email.poll_minutes'))),
        ])->save();

        // Fora do caminho da leitura: um aviso ou uma limpeza que falhe não
        // faz a leitura falhar (os emails já estão gravados).
        try {
            $this->alert->notify($owner, $this->fresh);
        } catch (\Throwable $e) {
            Log::warning('Aviso de email novo não enviado', ['mailbox_id' => $mailbox->id, 'exception' => get_class($e)]);
        }
        try {
            MailboxRetention::prune((int) $owner->id);
        } catch (\Throwable $e) {
            Log::warning('Limpeza dos emails antigos da caixa falhou', ['mailbox_id' => $mailbox->id, 'exception' => get_class($e)]);
        }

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
        // LF-1657: lido uma vez por leitura (a flag e o cargo dela).
        $captureInvoices = AccountingEmailCapture::enabledFor($owner);
        $captures = 0;

        // Os enviados primeiro: um email que ela mandou com cópia para si
        // própria fica guardado como DELA antes de a cópia da caixa de entrada
        // aparecer (a deduplicação é por Message-ID).
        $folders = $session->folders();
        uksort($folders, fn ($a, $b) => ($a === 'sent' ? 0 : 1) <=> ($b === 'sent' ? 0 : 1));

        foreach ($folders as $role => $folder) {
            $info = $session->examine($folder);
            $previous = is_array($state[$folder] ?? null) ? $state[$folder] : null;
            $sameValidity = $previous !== null && (int) ($previous['uidvalidity'] ?? 0) === (int) $info['uidvalidity'];
            $lastUid = $sameValidity ? (int) ($previous['last_uid'] ?? 0) : 0;
            $pending = $sameValidity && is_array($previous['pending'] ?? null) ? $previous['pending'] : null;
            // A direção vem da PASTA, não do From (que qualquer pessoa escreve).
            $direction = $role === 'sent' ? ProcessEmail::DIRECTION_OUT : ProcessEmail::DIRECTION_IN;

            $found = $sameValidity
                ? $session->searchUids($lastUid)
                : $session->searchUids(0, $this->initialSince($mailbox, $previous !== null));
            $uids = array_slice($found, 0, self::MAX_HEADERS_PER_FOLDER);
            $completed = count($found) === count($uids);

            // Na leitura pela janela (SINCE), o que está abaixo do 1.º UID da
            // janela já não é para ler. Fixa-se ANTES do ciclo: o estado é
            // gravado email a email, e uma leitura interrompida logo no 1.º
            // deixava last_uid a 0 — a seguinte, já incremental, percorria a
            // pasta desde sempre (revisões C e D).
            if (! $sameValidity) {
                $floor = $found !== [] ? min($found) : (int) ($info['uidnext'] ?? 1);
                $lastUid = max($lastUid, $floor - 1);
            }

            $headers = $uids === [] ? [] : $session->fetchHeaders($uids);
            // Há uma tentativa de corpo em curso (marca gravada, ainda sem êxito).
            $markerActive = false;

            $save = function (?array $marker = null) use (&$state, $folder, $info, &$lastUid, $mailbox) {
                $state[$folder] = array_filter([
                    'uidvalidity' => (int) $info['uidvalidity'],
                    'last_uid'    => $lastUid,
                    'pending'     => $marker,
                ], fn ($v) => $v !== null);
                $mailbox->forceFill(['folders' => $state])->save();
            };

            foreach ($uids as $uid) {
                $entry = $headers[$uid] ?? null;
                if ($entry === null) {
                    $lastUid = max($lastUid, $uid);
                    continue;
                }

                $headerMap = MimeParser::parseHeaderBlock($entry['headers']);

                // Já guardado (a mesma mensagem noutra pasta, ou relida depois
                // de uma mudança de UIDVALIDITY): nem se pede o corpo.
                $hash = ProcessEmail::hashMessageId(MimeParser::messageIds($headerMap['message-id'] ?? '')[0] ?? null);
                $existing = $hash !== null
                    ? ProcessEmail::where('user_id', $owner->id)->where('message_id_hash', $hash)->first(['id', 'proposal_id', 'folder', 'imap_uid'])
                    : null;
                if ($existing) {
                    // Uma linha de índice aponta para onde o email está AGORA:
                    // é por aí que o texto se lê ao abrir. A que nasceu de um
                    // envio da plataforma (sem UID) ganha o da cópia nos
                    // Enviados; a da mesma pasta, o UID novo depois de uma
                    // mudança de UIDVALIDITY.
                    if ($existing->proposal_id === null && ($existing->imap_uid === null || $existing->folder === $folder)) {
                        ProcessEmail::whereKey($existing->id)->update([
                            'folder' => mb_substr($folder, 0, 190), 'imap_uid' => $uid, 'uid_validity' => (int) $info['uidvalidity'],
                            'size' => (int) $entry['size'], 'updated_at' => now(),
                        ]);
                    }
                    $lastUid = max($lastUid, $uid);
                    continue;
                }

                // Todos os emails entram (LF-100454); $match diz se é de um
                // processo dela.
                $match = $this->matcher->match($owner, $headerMap);

                // Aponta para um processo com o consentimento retirado ou
                // apagado: não entra NADA (nem como email sem processo). Só o
                // UID fica em log.
                if ($match === null && $this->matcher->refusedForRgpd($headerMap)) {
                    Log::info('Email da caixa não guardado: aponta para um processo retirado ou apagado (RGPD)', ['mailbox_id' => $mailbox->id, 'uid' => $uid]);
                    $lastUid = max($lastUid, $uid);
                    continue;
                }

                // Sem processo: só a linha de índice, a partir dos cabeçalhos
                // que já temos. O corpo nunca sai do servidor (regra do André,
                // 07/10): lê-se quando ela o abre.
                if ($match === null) {
                    // LF-1657: ANTES da linha de índice — com ela gravada, uma
                    // releitura salta o email e o anexo nunca era captado.
                    if ($captureInvoices && $direction === ProcessEmail::DIRECTION_IN
                        && self::looksLikeItHasAttachments($headerMap['content-type'] ?? '')
                        && (int) $entry['size'] <= (int) config('process_email.max_message_bytes')) {
                        if ($captures >= self::MAX_CAPTURES_PER_RUN) {
                            $completed = false;
                            break;
                        }
                        $captures++;
                        $attempts = ($pending && (int) $pending['uid'] === $uid) ? (int) $pending['attempts'] : 0;
                        // Um email que já falhou MAX_BODY_ATTEMPTS vezes fica só no índice.
                        if ($attempts < self::MAX_BODY_ATTEMPTS) {
                            $save(['uid' => $uid, 'attempts' => $attempts + 1]);
                            $markerActive = true;
                            if (! $this->captureInvoices($mailbox, $owner, $session, $folder, (int) $info['uidvalidity'], $uid, $hash, $attempts + 1)) {
                                // Como no corpo de um email de processo: a pasta
                                // pára aqui, a marca fica contada, e a próxima
                                // leitura tenta outra vez (sem linha de índice,
                                // que faria a releitura saltar o email).
                                $completed = false;
                                break;
                            }
                        }
                        $pending = null;
                        $markerActive = false;
                    }
                    if ($this->storeIndex($mailbox, $owner, $folder, (int) $info['uidvalidity'], $uid, $entry, $headerMap, $direction)) {
                        $stored++;
                    }
                    $lastUid = max($lastUid, $uid);
                    if ($captureInvoices && ($state[$folder]['pending'] ?? null) !== null) {
                        $save();
                    }
                    continue;
                }
                if ($bodies >= self::MAX_BODIES_PER_RUN) {
                    $completed = false;
                    break;
                }
                $bodies++;

                $attempts = ($pending && (int) $pending['uid'] === $uid) ? (int) $pending['attempts'] : 0;
                $save(['uid' => $uid, 'attempts' => $attempts + 1]);
                $markerActive = true;

                $gaveUp = $attempts > self::MAX_BODY_ATTEMPTS;
                $failed = null;
                try {
                    $headersOnly = $attempts >= self::MAX_BODY_ATTEMPTS
                        || (int) $entry['size'] > (int) config('process_email.max_message_bytes');
                    if ($this->storeEmail($mailbox, $owner, $session, $folder, (int) $info['uidvalidity'], $uid, $entry, $headerMap, $match, $direction, $headersOnly)) {
                        $stored++;
                    }
                } catch (MailboxException $e) {
                    if ($e->kind === MailboxException::CONNECTION) {
                        // A ligação caiu: a leitura inteira repete-se mais
                        // tarde (a tentativa já ficou contada).
                        throw $e;
                    }
                    $failed = $e;
                    if (! $gaveUp) {
                        Log::error('Email da caixa não descarregado; nova tentativa na próxima leitura', self::failureContext($mailbox, $uid, $attempts + 1, $e));
                        $completed = false;
                        break;
                    }
                } catch (\Throwable $e) {
                    $failed = $e;
                    // Uma falha passageira (bloqueio da base de dados, disco)
                    // não pode perder o email: a pasta pára aqui e a próxima
                    // leitura tenta outra vez — até MAX_BODY_ATTEMPTS, e
                    // depois só com os cabeçalhos. Se nem assim se deixa
                    // gravar, fica em log e a leitura segue: um email não
                    // prende a pasta para sempre.
                    if (! $gaveUp) {
                        Log::error('Email da caixa não gravado; nova tentativa na próxima leitura', self::failureContext($mailbox, $uid, $attempts + 1, $e));
                        $completed = false;
                        break;
                    }
                }
                if ($failed !== null) {
                    Log::error('Email da caixa abandonado depois de todas as tentativas', self::failureContext($mailbox, $uid, $attempts + 1, $failed));
                }

                $pending = null;
                $markerActive = false;
                $lastUid = max($lastUid, $uid);
                $save();
            }

            if (! $completed) {
                $this->backlog = true;
            }

            // Primeira leitura (ou UIDVALIDITY nova) lida até ao fim: o que
            // está abaixo do UIDNEXT e fora da janela já não é para ler — sem
            // isto, uma janela vazia deixava last_uid a 0 e a leitura seguinte
            // percorria a pasta desde sempre.
            if (! $sameValidity && $completed && ! empty($info['uidnext'])) {
                $lastUid = max($lastUid, (int) $info['uidnext'] - 1);
            }

            // Uma tentativa falhada fica contada para a próxima leitura.
            $save($markerActive ? ($state[$folder]['pending'] ?? null) : null);
        }

        return $stored;
    }

    /** A linha de índice de um email sem processo (sem pedir o corpo). */
    private function storeIndex(UserMailbox $mailbox, $owner, string $folder, int $uidvalidity, int $uid, array $entry, array $headerMap, string $direction): bool
    {
        $parsed = $this->headersOnly($headerMap);
        $connectedAt = $mailbox->connected_at ?? now();
        $before = $parsed->date !== null && Carbon::instance($parsed->date)->lt($connectedAt);

        $email = $this->recorder->record($owner, null, $parsed, $direction, null, [
            'folder'          => $folder,
            'uid'             => $uid,
            'uidvalidity'     => $uidvalidity,
            'mailbox_id'      => $mailbox->id,
            'read'            => $before,
            'has_attachments' => self::looksLikeItHasAttachments($headerMap['content-type'] ?? ''),
            'size'            => (int) $entry['size'],
        ]);

        if ($email !== null && $direction === ProcessEmail::DIRECTION_IN && ! $before && ! $parsed->autoGenerated) {
            $this->fresh[] = $email;
        }

        return $email !== null;
    }

    /**
     * LF-1657 — descarrega a mensagem e capta os anexos de faturação. false
     * numa falha que não seja a ligação a cair (essa sobe): fica em log (classe
     * e código) e o chamador deixa o email para a próxima leitura.
     */
    private function captureInvoices(UserMailbox $mailbox, $owner, MailboxSession $session, string $folder, int $uidvalidity, int $uid, ?string $hash, int $attempt): bool
    {
        try {
            $parsed = MimeParser::parse($session->fetchRaw($uid));
            $this->accountingCapture->capture(
                $owner,
                $parsed,
                $hash ?? sha1('uid:' . $mailbox->id . ':' . $folder . ':' . $uidvalidity . ':' . $uid),
            );
        } catch (MailboxException $e) {
            if ($e->kind === MailboxException::CONNECTION) {
                throw $e;
            }
            Log::error('Contabilidade: anexos de um email da caixa não captados; nova tentativa na próxima leitura', self::failureContext($mailbox, $uid, $attempt, $e));

            return false;
        } catch (\Throwable $e) {
            Log::error('Contabilidade: anexos de um email da caixa não captados; nova tentativa na próxima leitura', self::failureContext($mailbox, $uid, $attempt, $e));

            return false;
        }

        return true;
    }

    /** Do cabeçalho só: multipart/mixed é como os programas de email mandam anexos. */
    public static function looksLikeItHasAttachments(string $contentType): bool
    {
        return (bool) preg_match('#^\s*multipart/mixed\b#i', $contentType);
    }

    /** @param  array{proposal: \App\Models\Proposal, matched_by: string, log: ?\App\Models\ProposalEmailLog, ours: bool}|null  $match */
    private function storeEmail(UserMailbox $mailbox, $owner, MailboxSession $session, string $folder, int $uidvalidity, int $uid, array $entry, array $headerMap, ?array $match, string $direction, bool $headersOnly): bool
    {
        if ($headersOnly) {
            Log::warning('Email da caixa guardado só com os cabeçalhos', ['mailbox_id' => $mailbox->id, 'uid' => $uid, 'size' => $entry['size']]);
        }

        $parsed = $headersOnly
            ? $this->headersOnly($headerMap)
            : MimeParser::parse($session->fetchRaw($uid));

        // O que chegou antes de ela ligar a caixa entra já lido e sem aviso:
        // a 1.ª leitura traz os últimos initial_sync_days dias, e eram dezenas
        // de «por ler» e de avisos de emails que ela já viu no programa dela.
        $connectedAt = $mailbox->connected_at ?? now();
        $before = $parsed->date !== null && Carbon::instance($parsed->date)->lt($connectedAt);

        $email = $this->recorder->record($owner, $match['proposal'] ?? null, $parsed, $direction, $match['matched_by'] ?? null, [
            'folder'      => $folder,
            'uid'         => $uid,
            'uidvalidity' => $uidvalidity,
            'mailbox_id'  => $mailbox->id,
            'truncated'   => $headersOnly,
            'read'        => $before,
        ], $match['log'] ?? null, (bool) ($match['ours'] ?? false));

        if ($email !== null && $direction === ProcessEmail::DIRECTION_IN && ! $before && ! $parsed->autoGenerated) {
            $this->fresh[] = $email;
        }

        return $email !== null;
    }

    /**
     * O que fica em log de uma falha: a classe e o código, nunca a mensagem —
     * a de uma QueryException traz o SQL com os valores (assunto, texto,
     * endereços), e o laravel.log não é alcançado pelo expurgo RGPD.
     */
    private static function failureContext(UserMailbox $mailbox, int $uid, int $attempt, \Throwable $e): array
    {
        return [
            'mailbox_id' => $mailbox->id,
            'uid'        => $uid,
            'attempt'    => $attempt,
            'exception'  => get_class($e),
            'code'       => $e instanceof MailboxException ? $e->kind : (string) $e->getCode(),
        ];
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
            to: $parsed->to,
            cc: [],
            date: $parsed->date,
            text: '',
            attachments: [],
            autoGenerated: $parsed->autoGenerated,
        );
    }

    /**
     * Desde quando se procura numa leitura que não pode ser incremental: na
     * primeira, os últimos initial_sync_days dias antes de ligar a caixa;
     * depois de uma mudança de UIDVALIDITY, dois dias antes da última leitura
     * que correu bem (os UIDs mudaram, os emails não).
     */
    private function initialSince(UserMailbox $mailbox, bool $validityChanged): Carbon
    {
        if ($validityChanged && $mailbox->last_success_at) {
            return $mailbox->last_success_at->copy()->subDays(2);
        }

        return ($mailbox->connected_at ?? now())->copy()->subDays(max(1, (int) config('process_email.initial_sync_days')));
    }

    /**
     * LF-100454: uma palavra-passe recusada numa leitura NA HORA (abrir um
     * email do índice) conta como a do poller — com a mesma espera e o mesmo
     * «auth_failed» à terceira — para cliques repetidos não martelarem o
     * servidor de email (fail2ban, bloqueio da conta).
     */
    public function recordAuthFailure(UserMailbox $mailbox, string $kind): void
    {
        $this->authFailure($mailbox->fresh() ?? $mailbox, $kind);
    }

    private function authFailure(UserMailbox $mailbox, string $kind): void
    {
        // LF-100519: a password that no longer decrypts is this row's problem;
        // a password the SERVER refused is the address's problem, and every
        // row with that address (same account on the server) shares the count
        // and stops together.
        $rows = $kind === MailboxException::CREDENTIAL
            ? collect([$mailbox])
            : UserMailbox::with('user')->whereRaw('LOWER(email) = ?', [mb_strtolower((string) $mailbox->email)])->get();

        $previousAuth = (int) $rows->max(fn (UserMailbox $row): int => in_array($row->last_error_code, [MailboxException::AUTH, MailboxException::CREDENTIAL], true)
            ? (int) $row->consecutive_failures
            : 0);
        $failures = $previousAuth + 1;
        $givesUp = $kind === MailboxException::CREDENTIAL || $failures >= self::MAX_AUTH_FAILURES;

        foreach ($rows as $row) {
            $row->forceFill([
                'status'               => $givesUp ? UserMailbox::STATUS_AUTH_FAILED : UserMailbox::STATUS_ACTIVE,
                'consecutive_failures' => $failures,
                'last_error_code'      => $kind,
                'last_error_at'        => now(),
                'last_polled_at'       => now(),
                'next_poll_at'         => $givesUp
                    ? null
                    : now()->addMinutes(self::AUTH_BACKOFF_MINUTES[min($failures, count(self::AUTH_BACKOFF_MINUTES)) - 1]),
            ])->save();
        }

        Log::warning('Caixa de email recusou as credenciais', [
            'mailbox_id'  => $mailbox->id,
            'mailbox_ids' => $rows->pluck('id')->all(),
            'failures'    => $failures,
            'gives_up'    => $givesUp,
            'next_poll_at' => $givesUp ? null : now()->addMinutes(self::AUTH_BACKOFF_MINUTES[min($failures, count(self::AUTH_BACKOFF_MINUTES)) - 1])->toIso8601String(),
        ]);

        if ($givesUp) {
            foreach ($rows as $row) {
                if ($row->alerted_at === null) {
                    $this->alertOwner($row);
                }
            }
        }
    }

    /**
     * LF-100519: the host is at its hourly cap of refused logins; nothing was
     * tried. Wait for the window, keep the refusal count as it is.
     */
    private function throttled(UserMailbox $mailbox): void
    {
        $until = \App\Support\MailLoginGuard::nextAttemptAt((string) config('process_email.imap.host'), (string) $mailbox->email, \App\Support\MailLoginGuard::POOL_MAILBOXES);
        $mailbox->forceFill([
            'last_polled_at' => now(),
            'next_poll_at'   => $until && $until->isFuture() ? $until->copy()->addMinute() : now()->addMinutes(self::CONNECTION_BACKOFF_MINUTES[0]),
        ])->save();

        Log::info('Leitura de caixa de email adiada: limite de logins falhados por hora no servidor de email', [
            'mailbox_id'   => $mailbox->id,
            'next_poll_at' => $mailbox->next_poll_at?->toIso8601String(),
        ]);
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
     * O aviso de que a caixa deixou de ligar, uma vez por falha. O EMAIL passa
     * por Definições de Email (mailbox_connection_failed) como qualquer email;
     * a notificação na plataforma (sininho) sai sempre — nunca uma falha
     * silenciosa. A caixa inteligente mostra também a faixa «Volta a ligar».
     */
    private function alertOwner(UserMailbox $mailbox): void
    {
        $mailbox->forceFill(['alerted_at' => now()])->save();

        try {
            $notification = new MailboxConnectionFailedNotification([
                'mailbox_email' => $mailbox->email,
                'failed_at'     => now()->format('d-m-Y H:i'),
                'url'           => route('process-email.inbox', [], false),
                'reason'        => $mailbox->last_error_code,
            ]);
            $notification->withMail = EmailNotificationService::isEnabled('mailbox_connection_failed');
            $mailbox->user?->notify($notification);
        } catch (\Throwable $e) {
            Log::warning('Aviso de caixa de email sem ligação não enviado', ['mailbox_id' => $mailbox->id, 'exception' => get_class($e)]);
        }
    }
}
