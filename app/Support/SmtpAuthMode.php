<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Transport\Smtp\Auth\AuthenticatorInterface;
use Symfony\Component\Mailer\Transport\Smtp\Auth\CramMd5Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\LoginAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\PlainAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\XOAuth2Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

/**
 * LF-100519 — one SMTP authentication method per send.
 *
 * symfony/mailer tries every authenticator the server advertises, in order
 * (CRAM-MD5, LOGIN, PLAIN, XOAUTH2), before giving up: with a refused
 * password each send costs one failed login per method, and the mail host
 * bans the source IP after 5 failed logins in an hour. The platform uses one
 * method, chosen by MAIL_AUTH_MODE (default `login`, the first one the host
 * advertises and the one that worked until now), so a send never costs more
 * than one login attempt.
 */
final class SmtpAuthMode
{
    public const DEFAULT = 'login';

    /** @var array<string, class-string<AuthenticatorInterface>> */
    private const AUTHENTICATORS = [
        'login' => LoginAuthenticator::class,
        'plain' => PlainAuthenticator::class,
        'cram-md5' => CramMd5Authenticator::class,
        'xoauth2' => XOAuth2Authenticator::class,
    ];

    /** The configured method, normalised; an unknown value falls back to the default with a warning. */
    public static function resolve(?string $mode): string
    {
        $mode = strtolower(trim((string) $mode));
        if ($mode === '') {
            return self::DEFAULT;
        }
        if (! isset(self::AUTHENTICATORS[$mode])) {
            Log::warning('Email: MAIL_AUTH_MODE desconhecido; a usar «' . self::DEFAULT . '».', [
                'mode' => $mode,
                'known' => array_keys(self::AUTHENTICATORS),
            ]);

            return self::DEFAULT;
        }

        return $mode;
    }

    /** Leaves the transport with exactly one authenticator. */
    public static function apply(EsmtpTransport $transport, ?string $mode): EsmtpTransport
    {
        $class = self::AUTHENTICATORS[self::resolve($mode)];
        $transport->setAuthenticators([new $class()]);

        return $transport;
    }

    /** @return list<string> */
    public static function known(): array
    {
        return array_keys(self::AUTHENTICATORS);
    }
}
