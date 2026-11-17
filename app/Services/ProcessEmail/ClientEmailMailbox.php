<?php

namespace App\Services\ProcessEmail;

use App\Models\ProcessEmail;
use App\Models\Proposal;
use App\Models\User;
use App\Models\UserMailbox;
use App\Services\EmailNotificationService;
use App\Support\ProcessEmailAccess;
use App\Support\ReleaseClientEarly;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;

/**
 * LF-1469 — «Enviar email» ao cliente pela caixa da pessoa que envia.
 *
 * Decisão 2 do card: se quem envia tem a caixa ligada (#450), o email ao
 * cliente sai pelo SMTP DELA (From = o endereço dela, a resposta volta à caixa
 * dela), fica no fio de emails dela na plataforma e numa cópia na pasta dos
 * enviados (IMAP APPEND). Sem caixa utilizável sai como antes, pela plataforma
 * (ProcessClientEmailController, GcSenderFallback) — nada de novo a
 * configurar para quem não tem caixa.
 *
 * «Utilizável» é tudo o que o envio pela caixa já exigia no #450
 * (ProcessEmailSender): o email dos processos ligado, ela gere este processo
 * (ProcessEmailAccess::allows — senão o email ficava gravado num processo cujo
 * fio ela não vê), o tipo «Resposta a partir do processo» ligado em Definições
 * de Email, a caixa ativa e a palavra-passe legível. O tipo do email ao
 * cliente (process_client_email) é verificado ANTES, pelo controlador, para os
 * dois caminhos.
 *
 * O mailer é construído pelo Mail::build do Laravel: o desvio de testes
 * (MAIL_OVERRIDE_RECIPIENT, AppServiceProvider) aplica-se como a qualquer
 * outro email.
 */
class ClientEmailMailbox
{
    public function __construct(
        private readonly SmtpMailerFactory $mailers,
        private readonly MailboxConnector $connector,
        private readonly ProcessEmailRecorder $recorder,
    ) {
    }

    /**
     * A caixa de $user, se este envio pode sair por ela; null = pela plataforma.
     *
     * @return array{mailbox: UserMailbox, password: string}|null
     */
    public static function usableFor(User $user, Proposal $proposal): ?array
    {
        if (! ProcessEmailAccess::allows($user, $proposal)) {
            return null;
        }
        if (! EmailNotificationService::isEnabled('process_email_reply')) {
            return null;
        }
        if (trim((string) config('process_email.smtp.host')) === '') {
            return null;
        }

        $mailbox = UserMailbox::where('user_id', $user->id)->first();
        if (! $mailbox || $mailbox->status !== UserMailbox::STATUS_ACTIVE) {
            return null;
        }
        try {
            $password = (string) $mailbox->password;
        } catch (DecryptException) {
            return null;
        }

        return $password === '' ? null : ['mailbox' => $mailbox, 'password' => $password];
    }

    /** O remetente do email: o endereço da caixa e o nome de quem envia. */
    public static function sender(array $box, User $user): array
    {
        return ['address' => $box['mailbox']->email, 'name' => $user->name, 'is_gc' => true];
    }

    /** Um mailer SMTP para todo o envio (uma ligação, vários emails). */
    public function mailer(array $box): Mailer
    {
        return $this->mailers->make($box['mailbox']->email, $box['password']);
    }

    /**
     * Envia e devolve a mensagem em bruto (para a cópia nos enviados), ou null.
     *
     * @throws \Throwable o erro do transporte, para o chamador decidir
     */
    public function send(Mailer $mailer, Mailable $mailable): ?string
    {
        $sent = $mailer->send($mailable);

        return $sent?->getSymfonySentMessage()?->toString();
    }

    /** Os códigos SMTP de uma recusa de autenticação (RFC 4954). */
    public const AUTH_CODES = [530, 534, 535];

    /**
     * O SMTP recusou a palavra-passe: nada saiu, por isso pode sair pela
     * plataforma sem o cliente o receber duas vezes. Qualquer outro erro
     * (pode ter saído a meio) NÃO volta a ser tentado por outro caminho.
     *
     * Pelo CÓDIGO da resposta que o transporte do Symfony põe na exceção
     * (UnexpectedResponseException / a falha do EsmtpTransport::handleAuth,
     * 535 por omissão) e nunca pelo texto: um «550 <joana.535@…> rejected»
     * leva «535» no texto e não é uma recusa de palavra-passe (revisão A).
     */
    public static function isAuthFailure(\Throwable $e): bool
    {
        return $e instanceof \Symfony\Component\Mailer\Exception\TransportExceptionInterface
            && in_array((int) $e->getCode(), self::AUTH_CODES, true);
    }

    /**
     * Grava o envio no fio de emails dela (process_emails, sentido «out»), com
     * o Message-ID desse email: é por ele que uma resposta do cliente por
     * email volta ao processo, e é por ele que a leitura dos enviados não o
     * grava duas vezes. Best effort: o email já saiu.
     *
     * @param  array<int, array{email: string, name: ?string}>  $to
     */
    public function record(User $user, Proposal $proposal, array $box, string $messageId, string $subject, string $body, array $to): void
    {
        try {
            $this->recorder->record($user, $proposal, new ParsedEmail(
                messageId: $messageId,
                inReplyTo: null,
                references: [],
                subject: $subject,
                fromEmail: mb_strtolower($box['mailbox']->email),
                fromName: $user->name,
                to: array_map(fn ($r) => ['email' => $r['email'], 'name' => $r['name'] ?? null], $to),
                cc: [],
                date: new \DateTimeImmutable(),
                text: $body,
                attachments: [],
            ), ProcessEmail::DIRECTION_OUT, ProcessEmail::MATCHED_BY_PLATFORM, ['folder' => ProcessEmail::FOLDER_PLATFORM]);
        } catch (\Throwable $e) {
            // Classe e código só: a mensagem de uma QueryException leva os valores.
            Log::warning('Email ao cliente enviado pela caixa mas não registado no fio dela', ['proposal_id' => $proposal->id, 'user_id' => $user->id, 'exception' => get_class($e), 'code' => (string) $e->getCode()]);
        }
    }

    /**
     * A cópia na pasta dos enviados dela, DEPOIS de a resposta sair (mod_php:
     * ReleaseClientEarly, não defer()). Uma falha não desfaz nada.
     *
     * @param  array<int, string>  $raws
     */
    public function copyToSentAfterResponse(array $box, array $raws): void
    {
        $raws = array_values(array_filter($raws));
        if ($raws === []) {
            return;
        }
        $email = $box['mailbox']->email;
        $password = $box['password'];
        $connector = $this->connector;

        ReleaseClientEarly::afterResponse(function () use ($connector, $email, $password, $raws) {
            try {
                $session = $connector->open($email, $password);
                try {
                    $sentFolder = $session->folders()['sent'] ?? null;
                    if ($sentFolder !== null) {
                        foreach ($raws as $raw) {
                            $session->append($sentFolder, $raw);
                        }
                    }
                } finally {
                    $session->logout();
                }
            } catch (\Throwable $e) {
                Log::info('Cópia do email ao cliente na pasta dos enviados não guardada', ['exception' => get_class($e)]);
            }
        });
    }
}
