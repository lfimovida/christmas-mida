<?php

namespace App\Services\ProcessEmail;

use App\Mail\ProcessEmailMessage;
use App\Models\ProcessEmail;
use App\Models\User;
use App\Models\UserMailbox;
use App\Services\EmailNotificationService;
use App\Support\ReleaseClientEarly;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * LF-100454 — escrever, responder e encaminhar a partir da página Email, pela
 * caixa da gestora, um email que NÃO é de um processo (o de um processo vai
 * pelo ProcessEmailSender, com o token e o fio do processo).
 *
 *  - Sai pelo SMTP DELA (o mesmo SmtpMailerFactory do #450), com o endereço
 *    dela no From. Sem token [LF-n]: não é de nenhum processo.
 *  - Passa pelo interruptor de Definições de Email `mailbox_email_send` e pelo
 *    desvio de testes (MAIL_OVERRIDE_RECIPIENT), como todo o email.
 *  - Numa resposta, In-Reply-To/References do email respondido; num
 *    encaminhamento, os anexos que a plataforma guardou do original.
 *  - Fica só como linha de ÍNDICE na caixa dela (regra do André, 07/10: sem
 *    processo, o texto não fica na plataforma; lê-se dos Enviados quando ela
 *    o abre) e a cópia vai para a pasta dos enviados DEPOIS da resposta ao
 *    browser (ReleaseClientEarly: em mod_php um
 *    defer() não liberta o cliente). A cópia volta pela leitura seguinte e a
 *    deduplicação por Message-ID não a grava duas vezes.
 */
class MailboxEmailSender
{
    public const MAX_RECIPIENTS = ProcessEmailSender::MAX_RECIPIENTS;

    public function __construct(
        private readonly MailboxConnector $connector,
        private readonly ProcessEmailRecorder $recorder,
        private readonly SmtpMailerFactory $mailers,
    ) {
    }

    /**
     * @param  array<int, string>  $to
     * @param  array<int, string>  $cc
     * @param  array<int, array{content: string, name: string, mime: string}>  $files
     *
     * @throws ValidationException
     */
    public function send(User $user, array $to, array $cc, string $subject, string $body, ?ProcessEmail $replyTo = null, array $files = []): ?ProcessEmail
    {
        $fail = fn (string $field, string $message) => throw ValidationException::withMessages([$field => $message]);

        if (! EmailNotificationService::isEnabled('mailbox_email_send')) {
            $fail('body', 'O envio de emails a partir da caixa está desligado em Definições de Email.');
        }

        $mailbox = UserMailbox::where('user_id', $user->id)->first();
        if (! $mailbox) {
            $fail('body', 'Liga primeiro a tua caixa de email.');
        }
        if ($mailbox->status !== UserMailbox::STATUS_ACTIVE) {
            $fail('body', 'A tua caixa de email deixou de aceitar a palavra-passe. Volta a ligá-la antes de enviar.');
        }

        try {
            $password = (string) $mailbox->password;
        } catch (DecryptException) {
            $fail('body', 'A palavra-passe guardada já não é válida. Volta a ligar a caixa de email.');
        }

        $to = ProcessEmailSender::cleanAddresses($to);
        $cc = array_values(array_diff(ProcessEmailSender::cleanAddresses($cc), $to));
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

        $finalSubject = mb_substr(MimeParser::cleanLine($subject, 400), 0, 240);
        if (trim($finalSubject) === '') {
            $fail('subject', 'Escreve o assunto.');
        }

        $messageId = self::messageId($mailbox->email);
        [$inReplyTo, $references] = ProcessEmailSender::threadHeaders($replyTo);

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
            // Sem o texto do erro no log (traz endereços de terceiros).
            Log::warning('Email da caixa não enviado', ['user_id' => $user->id, 'exception' => get_class($e), 'code' => $e->getCode()]);
            $auth = preg_match('/\b(535|534|530)\b|authenticat/i', $e->getMessage()) === 1;
            $fail('body', $auth
                ? 'O servidor de email recusou a tua palavra-passe. Volta a ligar a caixa e tenta de novo.'
                : 'O servidor de email não aceitou o envio. Tenta de novo dentro de instantes.');
        }

        $raw = $sent?->getSymfonySentMessage()?->toString();
        if ($raw) {
            $email = $mailbox->email;
            $done = false;
            ReleaseClientEarly::afterResponse(function () use (&$done, $email, $password, $raw) {
                // Uma vez: num processo que serve vários pedidos (os testes),
                // os terminating() acumulam-se e correriam outra vez.
                if (! $done) {
                    $done = true;
                    $this->copyToSent($email, $password, $raw);
                }
            });
        }

        try {
            return $this->recorder->record($user, null, new ParsedEmail(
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
                attachments: array_map(fn ($f) => ['filename' => $f['name'], 'mime' => $f['mime'], 'content' => $f['content']], $files),
            ), ProcessEmail::DIRECTION_OUT, null, ['folder' => ProcessEmail::FOLDER_PLATFORM]);
        } catch (\Throwable $e) {
            // Já saiu: dizer que falhou fazia-a enviar outra vez. A cópia nos
            // enviados trá-lo de volta na próxima leitura.
            Log::error('Email da caixa enviado mas não registado', ['user_id' => $user->id, 'exception' => get_class($e), 'code' => (string) $e->getCode()]);

            return null;
        }
    }

    /** «Re: » / «Enc: » + o assunto original, sem prefixos repetidos. */
    public static function prefixedSubject(string $prefix, ?string $original): string
    {
        $base = MimeParser::cleanLine((string) $original, 400);
        $base = trim((string) preg_replace('/^((re|res|fw|fwd|enc|reenc)\s*:\s*)+/i', '', $base));

        return mb_substr($prefix . $base, 0, 240);
    }

    /** Um Message-ID nosso, sem processo: 24 caracteres aleatórios no domínio da caixa. */
    public static function messageId(string $mailboxEmail): string
    {
        $domain = Str::after(mb_strtolower($mailboxEmail), '@');

        return sprintf('lf.m.%s@%s', Str::lower(Str::random(24)), $domain !== '' ? $domain : 'lfimovida.pt');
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
            Log::info('Cópia do email da caixa na pasta dos enviados não guardada', ['exception' => get_class($e)]);
        }
    }
}
