<?php

namespace App\Services\ProcessEmail;

use App\Mail\ProcessEmailMessage;
use App\Models\ProcessEmail;
use App\Models\Proposal;
use App\Models\User;
use App\Models\UserMailbox;
use App\Services\BankEmailCorrelation;
use App\Services\EmailNotificationService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/**
 * Envia, pela caixa da gestora, um email escrito no processo (LF-100372).
 *
 *  - Sai pelo SMTP DELA (process_email.smtp: 465 com TLS implícito ou 587 com
 *    STARTTLS obrigatório), com o endereço dela no From: a resposta volta à
 *    caixa dela e é lida pelo poller como qualquer outra.
 *  - O assunto leva sempre o token deste processo (e só este: um token de
 *    outro processo colado no texto sai, como no BankEmailCorrelation::subject).
 *  - Numa resposta, In-Reply-To/References do email respondido.
 *  - Passa pelo interruptor de Definições de Email (process_email_reply) e
 *    pelo desvio de testes (MAIL_OVERRIDE_RECIPIENT): o mailer é construído
 *    pelo Mail::build do Laravel, por isso o listener de MessageSending do
 *    AppServiceProvider aplica-se como a qualquer outro email.
 *  - Uma cópia vai para a pasta dos enviados dela (IMAP APPEND), para o fio
 *    estar também no programa de email. Se falhar, o envio não falha.
 */
class ProcessEmailSender
{
    public const MAX_RECIPIENTS = 10;

    public function __construct(
        private readonly MailboxConnector $connector,
        private readonly ProcessEmailRecorder $recorder,
        private readonly SmtpMailerFactory $mailers,
    ) {
    }

    /**
     * @param  array<int, string>  $to
     * @param  array<int, string>  $cc
     *
     * @return ProcessEmail|null null when the email left but could not be
     *                           recorded (it comes back from Sent on the next read)
     *
     * @throws ValidationException
     */
    /**
     * @param  array<int, array{content: string, name: string, mime: string}>  $files  anexos guardados de
     *         um email encaminhado da caixa (LF-100454)
     */
    public function send(User $user, Proposal $proposal, array $to, array $cc, string $subject, string $body, ?ProcessEmail $replyTo = null, array $files = []): ?ProcessEmail
    {
        $fail = fn (string $field, string $message) => throw ValidationException::withMessages([$field => $message]);

        if (! EmailNotificationService::isEnabled('process_email_reply')) {
            $fail('body', 'O envio de emails a partir dos processos está desligado em Definições de Email.');
        }

        $mailbox = UserMailbox::where('user_id', $user->id)->first();
        if (! $mailbox) {
            $fail('body', 'Liga primeiro a tua caixa de email (Email, no topo da página).');
        }
        if ($mailbox->status !== UserMailbox::STATUS_ACTIVE) {
            $fail('body', 'A tua caixa de email deixou de aceitar a palavra-passe. Volta a ligá-la antes de enviar.');
        }

        try {
            $password = (string) $mailbox->password;
        } catch (DecryptException) {
            $fail('body', 'A palavra-passe guardada já não é válida. Volta a ligar a caixa de email.');
        }

        $to = self::cleanAddresses($to);
        $cc = array_values(array_diff(self::cleanAddresses($cc), $to));
        if ($to === []) {
            $fail('to', 'Indica pelo menos um destinatário válido.');
        }
        if (count($to) + count($cc) > self::MAX_RECIPIENTS) {
            $fail('to', 'No máximo ' . self::MAX_RECIPIENTS . ' destinatários por email.');
        }

        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $body = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $body) ?? '';
        if (trim($body) === '') {
            $fail('body', 'Escreve a mensagem.');
        }

        $finalSubject = self::subjectFor($proposal, $subject, $replyTo);
        $messageId = BankEmailCorrelation::messageId($proposal);
        [$inReplyTo, $references] = self::threadHeaders($replyTo);

        $mailable = (new ProcessEmailMessage($body, $messageId, $inReplyTo, $references, $files))
            ->from($mailbox->email, $user->name)
            ->to($to)
            ->subject($finalSubject);
        if ($cc !== []) {
            $mailable->cc($cc);
        }

        try {
            $sent = $this->mailers->make($mailbox->email, $password)->send($mailable);
        } catch (TransportExceptionInterface $e) {
            // Sem o texto do erro no log: um «550 <cliente@…> rejected» traz o
            // endereço do cliente, e o laravel.log não é alcançado pelo expurgo.
            Log::warning('Email do processo não enviado', ['proposal_id' => $proposal->id, 'user_id' => $user->id, 'exception' => get_class($e), 'code' => $e->getCode()]);
            $auth = preg_match('/\b(535|534|530)\b|authenticat/i', $e->getMessage()) === 1;
            $fail('body', $auth
                ? 'O servidor de email recusou a tua palavra-passe. Volta a ligar a caixa e tenta de novo.'
                : 'O servidor de email não aceitou o envio. Tenta de novo dentro de instantes.');
        }

        // Grava-se ANTES de pôr a cópia nos enviados dela (uma leitura da pasta
        // dos enviados entre as duas coisas guardava a cópia primeiro, e este
        // registo dava de caras com a deduplicação) — mas a cópia vai SEMPRE,
        // mesmo que o registo falhe: o email já saiu, e a cópia é o que a
        // próxima leitura traz de volta ao processo.
        $raw = $sent?->getSymfonySentMessage()?->toString();
        $recorded = true;
        try {
            $email = $this->recorder->record($user, $proposal, new ParsedEmail(
            messageId: $messageId,
            inReplyTo: $inReplyTo,
            references: $references,
            subject: $finalSubject,
            fromEmail: mb_strtolower($mailbox->email),
            fromName: $user->name,
            to: array_map(fn ($e) => ['email' => $e, 'name' => null], $to),
            cc: array_map(fn ($e) => ['email' => $e, 'name' => null], $cc),
            date: new \DateTimeImmutable(),
            text: $body,
            // O que seguiu (um encaminhamento): fica no processo como saiu —
            // a cópia dos Enviados é depois descartada como repetida.
            attachments: array_map(fn ($f) => ['filename' => $f['name'], 'mime' => $f['mime'], 'content' => $f['content']], $files),
        ), ProcessEmail::DIRECTION_OUT, ProcessEmail::MATCHED_BY_PLATFORM, ['folder' => ProcessEmail::FOLDER_PLATFORM]);
        } catch (\Throwable $e) {
            // The email already left: reporting a failure here makes her send
            // it again and the bank gets it twice. The copy in Sent brings it
            // back to the process on the next read. Class and code only in
            // the log (a QueryException message carries the email's values).
            Log::error('Email do processo enviado mas não registado', ['proposal_id' => $proposal->id, 'user_id' => $user->id, 'exception' => get_class($e), 'code' => (string) $e->getCode()]);
            $recorded = false;
        } finally {
            if ($raw) {
                $this->copyToSent($mailbox->email, $password, $raw);
            }
        }

        if (! $recorded) {
            return null;
        }

        if (! $email) {
            // O email saiu mas o processo foi expurgado entretanto (retirada de
            // consentimento a meio): nada fica gravado sobre o cliente.
            $fail('body', 'O email foi enviado, mas o titular retirou entretanto o consentimento: não fica registado no processo.');
        }

        return $email;
    }

    /**
     * O assunto: numa resposta, «Re: » + o assunto do email respondido; num
     * email novo, o que ela escreveu. Em ambos, o token deste processo à
     * frente e nenhum outro.
     */
    public static function subjectFor(Proposal $proposal, string $subject, ?ProcessEmail $replyTo): string
    {
        $base = $replyTo ? (string) $replyTo->subject : $subject;
        $base = MimeParser::cleanLine($base, 400);
        $base = trim((string) preg_replace(BankEmailCorrelation::TOKEN_PATTERN, '', $base));
        $base = trim((string) preg_replace('/\s{2,}/', ' ', $base));

        $prefix = '';
        if ($replyTo) {
            $base = trim((string) preg_replace('/^((re|res|fw|fwd|enc|reenc)\s*:\s*)+/i', '', $base));
            $prefix = 'Re: ';
        }

        $token = BankEmailCorrelation::token($proposal);

        return mb_substr($prefix . trim($token . ' ' . $base), 0, 240);
    }

    /**
     * In-Reply-To e References de uma resposta. Um id recebido que o Symfony
     * não aceite (sem @, com espaços) fica de fora em vez de rebentar o envio.
     *
     * @return array{0: ?string, 1: array<int, string>}
     */
    public static function threadHeaders(?ProcessEmail $replyTo): array
    {
        if (! $replyTo || ! $replyTo->message_id) {
            return [null, []];
        }

        $valid = fn (string $id) => self::validId($id);
        $parent = trim($replyTo->message_id, '<> ');
        if (! $valid($parent)) {
            return [null, []];
        }

        $references = array_values(array_filter(MimeParser::messageIds((string) $replyTo->references), $valid));
        $references[] = $parent;
        $references = array_slice(array_values(array_unique($references)), -20);

        return [$parent, $references];
    }

    private static function validId(string $id): bool
    {
        if (preg_match('/[\s<>\x00-\x1F\x7F]/', $id) || ! str_contains($id, '@')) {
            return false;
        }
        try {
            (new \Symfony\Component\Mime\Header\IdentificationHeader('Message-ID', $id));

            return true;
        } catch (RfcComplianceException) {
            return false;
        }
    }

    /**
     * @param  array<int, mixed>  $addresses
     * @return array<int, string>
     */
    public static function cleanAddresses(array $addresses): array
    {
        $out = [];
        foreach ($addresses as $address) {
            $address = mb_strtolower(trim((string) $address));
            if ($address === '' || preg_match('/[\s,;<>"\x00-\x1F\x7F]/', $address) || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            try {
                new Address($address);
            } catch (RfcComplianceException) {
                continue;
            }
            $out[] = $address;
        }

        return array_values(array_unique($out));
    }

    /** O SMTP da caixa dela, com o servidor da configuração. */
    public static function smtpConfig(string $email, string $password): array
    {
        $port = (int) config('process_email.smtp.port');

        return [
            'transport'   => 'smtp',
            'scheme'      => $port === 465 ? 'smtps' : 'smtp',
            'host'        => (string) config('process_email.smtp.host'),
            'port'        => $port,
            'username'    => $email,
            'password'    => $password,
            'timeout'     => max(1, (int) config('process_email.smtp.timeout')),
            // Nunca AUTH em claro: no 587 sem STARTTLS o envio falha.
            'require_tls' => true,
            'verify_peer' => (bool) config('process_email.tls_verify'),
            // LF-100519: one authentication method per send (see config/mail.php);
            // 'name' tags the managers' SMTP in the login-guard log.
            'auth_mode'   => config('mail.mailers.smtp.auth_mode'),
            'name'        => 'mailbox',
        ];
    }

    private function copyToSent(string $email, string $password, string $raw): void
    {
        try {
            $session = $this->connector->open($email, $password);
            try {
                $sentFolder = $session->folders()['sent'] ?? null;
                if ($sentFolder !== null) {
                    $session->append($sentFolder, $raw);
                }
            } finally {
                $session->logout();
            }
        } catch (\Throwable $e) {
            Log::info('Cópia do email na pasta dos enviados não guardada', ['exception' => get_class($e)]);
        }
    }
}
