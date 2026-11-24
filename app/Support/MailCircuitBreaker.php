<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;

/**
 * LF-100506 — disjuntor do servidor de email da plataforma (o do OneSignal,
 * #556, aplicado ao SMTP).
 *
 * A 08/10 o mail.lfimovida.pt deixou de responder ao nosso servidor e cada
 * envio ficou à espera do timeout TCP: páginas lentas e o scheduler a arrastar
 * o mesmo lembrete minuto a minuto. Depois de uma falha de LIGAÇÃO (não
 * consegue ligar, timeout, ligação fechada, 421 «serviço indisponível»), o
 * servidor fica marcado como em baixo durante DOWN_SECONDS: nesse tempo os
 * envios nem tentam ligar — falham logo com REASON, e quem chama trata essa
 * falha como qualquer outra (LF-1133: fica no histórico do processo e o
 * utilizador vê «NÃO foi enviado»).
 *
 * Não dispara: um 5xx a recusar um destinatário ou o remetente — é o nosso
 * pedido, o servidor respondeu.
 *
 * LF-100510 — o SMTP próprio de cada gestora (Mail::build, LF-100372) passa
 * também por aqui, com as chaves do SEU servidor ($host, hostKey()) e não com
 * a global `mail:down`: uma gestora com um SMTP externo em baixo não desliga o
 * email da plataforma. Só a falha de ligação arma o de um servidor; a
 * palavra-passe recusada de uma gestora é dela (MailLoginGuard, por conta) e
 * não pode parar as outras caixas do mesmo servidor.
 *
 * LF-100519 — a refused authentication (535) ALSO arms the breaker, but for
 * AUTH_DOWN_SECONDS (one hour), not one minute. The mail host bans the source
 * IP after 5 failed logins in an hour, and that IP is shared by every app on
 * the server: with the password refused, a per-minute reminder made 120 failed
 * logins an hour and the IP was banned within 5 minutes. During the hour no
 * send tries to connect; after it, a single send probes the server (half-open,
 * as after a connection failure) and, if still refused, re-arms for another
 * hour. The reason recorded on the blocked sends tells the two cases apart
 * (reason()).
 */
final class MailCircuitBreaker
{
    /** Chave de cache: o valor é a hora (ISO 8601) até quando o servidor está em baixo. */
    public const DOWN_KEY = 'mail:down';

    /** Quanto tempo o servidor fica marcado como indisponível depois de uma falha de ligação. */
    public const DOWN_SECONDS = 60;

    /**
     * LF-100519: how long sends stay suspended after a refused authentication.
     * One hour is the window in which the mail host counts failed logins
     * before banning the IP.
     */
    public const AUTH_DOWN_SECONDS = 3600;

    /** Cache key: why the breaker is armed ('connection' or 'auth'). */
    public const CAUSE_KEY = 'mail:down:cause';

    public const CAUSE_CONNECTION = 'connection';

    public const CAUSE_AUTH = 'auth';

    /**
     * Meio-aberto: houve uma falha de ligação e ainda nenhum envio passou
     * depois dela. Enquanto existe, só um envio de cada vez (o que ganha
     * PROBE_KEY) tenta ligar; os outros falham logo. Sem falhas recentes não
     * existe e os envios nunca ficam em fila uns dos outros.
     */
    public const RECOVERING_KEY = 'mail:recovering';

    /** O cadeado da tentativa de prova (MailGuardStore::cache()->add: só um ganha). */
    public const PROBE_KEY = 'mail:probing';

    /** The reason recorded on every send the breaker blocked (connection failure). */
    public const REASON = 'servidor de email indisponível';

    /** The reason recorded when the breaker was armed by a refused authentication (LF-100519). */
    public const REASON_AUTH = 'autenticação recusada pelo servidor de email';

    /** O disjuntor está armado (houve uma falha de ligação há menos de DOWN_SECONDS). */
    public static function isDown(?string $host = null): bool
    {
        return self::downUntil($host) !== null;
    }

    /** Até quando (ISO 8601), ou null se o servidor não está marcado como em baixo. */
    public static function downUntil(?string $host = null): ?string
    {
        try {
            $until = MailGuardStore::cache()->get(self::hostKey(self::DOWN_KEY, $host));
        } catch (\Throwable) {
            return null; // uma cache em baixo não pode parar o email
        }

        return is_string($until) && $until !== '' ? $until : null;
    }

    /**
     * Arms the breaker after a connection failure. $context: technical ids/names only, never addresses.
     * LF-100510: with $host, only that server's breaker (a manager's own SMTP).
     */
    public static function trip(\Throwable $cause, array $context = [], ?string $host = null): void
    {
        self::arm(self::CAUSE_CONNECTION, self::DOWN_SECONDS, $cause, $context, $host);
    }

    /**
     * LF-100519: arms the breaker after a refused authentication — one hour,
     * so the refused account costs at most one failed login per hour on every
     * path that goes through here.
     */
    public static function tripAuth(\Throwable $cause, array $context = []): void
    {
        self::arm(self::CAUSE_AUTH, self::AUTH_DOWN_SECONDS, $cause, $context);
    }

    private static function arm(string $why, int $seconds, \Throwable $cause, array $context, ?string $host = null): void
    {
        $until = now()->addSeconds($seconds);

        try {
            MailGuardStore::cache()->put(self::hostKey(self::DOWN_KEY, $host), $until->toIso8601String(), $until);
            MailGuardStore::cache()->put(self::hostKey(self::CAUSE_KEY, $host), $why, $until);
            // Fica até um envio passar (recovered()); o dia é só um tecto.
            MailGuardStore::cache()->put(self::hostKey(self::RECOVERING_KEY, $host), true, now()->addDay());
        } catch (\Throwable) {
            // sem cache não há disjuntor; o envio continua a falhar como antes
        }

        $mailer = (string) ($context['mailer'] ?? config('mail.default'));
        $host ??= $context['host'] ?? config("mail.mailers.{$mailer}.host");

        Log::warning(
            ($why === self::CAUSE_AUTH
                ? 'Email: autenticação recusada pelo servidor de email; envios suspensos por '
                : 'Email: falha de ligação ao servidor de email; envios suspensos por ')
            . $seconds . ' s.',
            $context + [
                'host' => $host,
                'next_attempt_at' => $until->toIso8601String(),
                'error' => get_class($cause),
                'code' => $cause->getCode(),
            ]
        );
    }

    /** Why the breaker is armed: CAUSE_CONNECTION, CAUSE_AUTH or null (not armed). */
    public static function cause(?string $host = null): ?string
    {
        try {
            $cause = MailGuardStore::cache()->get(self::hostKey(self::CAUSE_KEY, $host));
        } catch (\Throwable) {
            return null;
        }

        return is_string($cause) && $cause !== '' ? $cause : null;
    }

    /** The reason to record on a send blocked right now (REASON or REASON_AUTH). */
    public static function reason(): string
    {
        return match (true) {
            self::cause() === self::CAUSE_AUTH => self::REASON_AUTH,
            self::cause() === self::CAUSE_CONNECTION => self::REASON,
            ! MailLoginGuard::allows(MailLoginGuard::defaultSmtpHost(), MailLoginGuard::defaultSmtpUsername(), MailLoginGuard::POOL_PLATFORM) => MailLoginGuard::REASON,
            default => self::REASON,
        };
    }

    /**
     * Para os comandos do scheduler: adiar em vez de tentar. Sim quando o
     * disjuntor está armado, ou em meio-aberto com a prova nas mãos de outro
     * processo (um envio agora falhava sem tentar e ficava «failed»). Em
     * meio-aberto sem prova em curso, o comando segue e passa a ser a prova.
     */
    public static function shouldPostpone(): bool
    {
        if (self::isDown()) {
            return true;
        }
        // LF-100519: the hourly cap on failed logins for the platform's mail host;
        // LF-100521: the platform's own pool and account on it (never a manager's).
        if (! MailLoginGuard::allows(MailLoginGuard::defaultSmtpHost(), MailLoginGuard::defaultSmtpUsername(), MailLoginGuard::POOL_PLATFORM)) {
            return true;
        }

        try {
            return self::recovering() && MailGuardStore::cache()->has(self::PROBE_KEY);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Meio-aberto: o disjuntor já expirou mas nenhum envio passou desde a falha. */
    public static function recovering(?string $host = null): bool
    {
        try {
            return (bool) MailGuardStore::cache()->get(self::hostKey(self::RECOVERING_KEY, $host), false);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Reserva a tentativa de prova. Devolve false se outro envio já está a
     * tentar: esse chamador falha logo em vez de prender um worker à espera do
     * mesmo timeout. O cadeado expira sozinho (processo morto a meio).
     * LF-100510: com $host, o cadeado desse servidor e o $timeout do mailer
     * construído para ele (Mail::build não tem entrada em config/mail.php).
     */
    public static function claimProbe(string $mailer = 'smtp', ?string $host = null, ?float $timeout = null): bool
    {
        try {
            return MailGuardStore::cache()->add(self::hostKey(self::PROBE_KEY, $host), true, self::probeSeconds($mailer, $timeout));
        } catch (\Throwable) {
            return true; // sem cache não há cadeado: tenta, como antes
        }
    }

    /** A prova terminou (com ou sem sucesso): larga o cadeado. */
    public static function releaseProbe(?string $host = null): void
    {
        try {
            MailGuardStore::cache()->forget(self::hostKey(self::PROBE_KEY, $host));
        } catch (\Throwable) {
        }
    }

    /** O servidor respondeu: sai do meio-aberto. */
    public static function recovered(?string $host = null): void
    {
        try {
            MailGuardStore::cache()->forget(self::hostKey(self::RECOVERING_KEY, $host));
            MailGuardStore::cache()->forget(self::hostKey(self::DOWN_KEY, $host));
            MailGuardStore::cache()->forget(self::hostKey(self::CAUSE_KEY, $host));
        } catch (\Throwable) {
        }
    }

    /**
     * LF-100510: the key of one server's breaker (a manager's own SMTP), or
     * the global key (the platform's mailers) without a host. Host in lower
     * case, as MailLoginGuard keys it.
     */
    public static function hostKey(string $key, ?string $host): string
    {
        $host = mb_strtolower(trim((string) $host));

        return $host === '' ? $key : $key . ':host:' . $host;
    }

    /**
     * Quanto pode durar uma tentativa: ligar + ler, cada uma até ao timeout do
     * mailer (sem timeout configurado, o default_socket_timeout do PHP).
     */
    private static function probeSeconds(string $mailer, ?float $timeout = null): int
    {
        $timeout = (float) ($timeout ?: config("mail.mailers.{$mailer}.timeout") ?: ini_get('default_socket_timeout') ?: 60);

        return (int) min(300, max(15, ceil($timeout * 2) + 5));
    }

    /**
     * Esta falha diz que o servidor não está lá (ligar, ler, escrever), e não
     * que recusou o que lhe pedimos.
     */
    public static function isConnectionFailure(\Throwable $e): bool
    {
        if ($e instanceof \App\Mail\Transport\MailServerUnavailable) {
            return false; // é o próprio disjuntor: não se rearma a si mesmo
        }

        if ($e instanceof UnexpectedResponseException) {
            // 0 = o servidor não disse nada (ligação morta a meio da conversa);
            // 421 = «service not available, closing transmission channel».
            return in_array((int) $e->getCode(), [0, 421], true);
        }

        if ($e instanceof HttpTransportException) {
            return false; // transportes por API: fora do âmbito (não usados aqui)
        }

        // As falhas de socket do Symfony (SocketStream/AbstractStream: ligar,
        // timeout, ler/escrever, ligação fechada) são TransportException com
        // código 0 e um destes textos. Lista positiva de propósito: as de
        // autenticação trazem o código SMTP (535…), e uma recusa embrulhada
        // por outro código (o GcSenderFallback, um transporte de teste) pode
        // vir com código 0 — não é o servidor em baixo e não pode travar o
        // reenvio que se segue.
        return $e instanceof TransportException
            && (int) $e->getCode() === 0
            && self::isConnectionFailureMessage($e->getMessage());
    }

    /**
     * LF-101093 — the same test on the message alone, for a failure already
     * stored as text (proposal_email_logs keeps only the message).
     */
    public static function isConnectionFailureMessage(string $message): bool
    {
        return preg_match(self::CONNECTION_FAILURE_PATTERN, $message) === 1;
    }

    /**
     * LF-100519: the server refused the credentials. symfony/mailer tries each
     * authenticator (LOGIN, PLAIN…) and throws a TransportException with the
     * last SMTP code (535 «authentication failed»; 530/534/538 are variants:
     * authentication required, mechanism refused). The «Failed to authenticate»
     * text covers a server that refuses without a useful code.
     */
    public static function isAuthRefusal(\Throwable $e): bool
    {
        if ($e instanceof \App\Mail\Transport\MailServerUnavailable || ! $e instanceof TransportException) {
            return false;
        }

        return in_array((int) $e->getCode(), self::AUTH_REFUSAL_CODES, true)
            || stripos($e->getMessage(), 'Failed to authenticate') !== false;
    }

    /** SMTP codes for refused/required authentication (RFC 4954). */
    private const AUTH_REFUSAL_CODES = [530, 534, 535, 538];

    /** Os textos das falhas de ligação do symfony/mailer (Transport/Smtp/Stream). */
    private const CONNECTION_FAILURE_PATTERN = '/could not be established|timed out|closed unexpectedly|Unable to (write bytes|read from connection)|Connection refused|Network is unreachable|getaddrinfo|php_network_getaddresses/i';
}
