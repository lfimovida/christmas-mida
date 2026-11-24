<?php

namespace App\Support;

/**
 * LF-101093 (UX review, 23/11/2026) — what staff read when an email to a
 * client did not go out: one pt-PT sentence with the next step, never the
 * transport's raw text (English, host and port, sometimes the address). The
 * raw text stays on the proposal_email_logs row, the log and the error tracker.
 *
 * Classified from the stored message with the circuit breaker's own tests
 * (MailCircuitBreaker: connection failure, auth refusal and its reasons) and
 * the sender-rejection rule of GcSenderFallback, not a second list. Used by
 * the insurance RGPD request (card, resend answer, bell); credit keeps its own
 * wording.
 */
final class MailFailureReason
{
    public const SERVER = 'O servidor de email não respondeu. Tente reenviar mais tarde; se continuar, avise a equipa técnica.';

    public const AUTH = 'O servidor de email recusou o envio (autenticação). Avise a equipa técnica.';

    public const RECIPIENT = 'O servidor de email recusou o endereço do cliente. Confirme o email e reenvie.';

    public const OTHER = 'O email não saiu por um erro técnico. Tente reenviar; se continuar, avise a equipa técnica.';

    public static function forStaff(string $raw): string
    {
        $raw = trim($raw);

        return match (true) {
            // The breaker armed (MailServerUnavailable carries its reason).
            in_array($raw, [MailCircuitBreaker::REASON_AUTH, MailLoginGuard::REASON], true) => self::AUTH,
            in_array($raw, [MailCircuitBreaker::REASON, MailLoginGuard::REASON_BUSY], true) => self::SERVER,
            MailCircuitBreaker::isConnectionFailureMessage($raw), self::smtpCode($raw) === 421 => self::SERVER,
            in_array(self::smtpCode($raw), [530, 534, 535, 538], true), stripos($raw, 'Failed to authenticate') !== false => self::AUTH,
            self::isRecipientRefusal($raw) => self::RECIPIENT,
            default => self::OTHER,
        };
    }

    /** The code symfony/mailer quotes («…but got code "550"…»), or null. */
    private static function smtpCode(string $raw): ?int
    {
        return preg_match('/got code "(\d{3})"/', $raw, $m) === 1 ? (int) $m[1] : null;
    }

    /** A 5xx about the recipient (RCPT TO), not about our sender (GcSenderFallback's case). */
    private static function isRecipientRefusal(string $raw): bool
    {
        $code = self::smtpCode($raw) ?? (preg_match('/\b(5\d\d)[ -]/', $raw, $m) === 1 ? (int) $m[1] : null);

        return $code !== null && $code >= 500
            && preg_match('/recipient|rcpt|\b5\.1\.[0-9]\b|user unknown|no such user|mailbox (unavailable|not found)|address rejected/i', $raw) === 1
            && preg_match('/sender|mail from|remetente|verif/i', $raw) !== 1;
    }
}
