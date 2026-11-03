<?php

namespace App\Services\PortalRobot;

/**
 * LF-1560 (fatia 2) — as assinaturas entre a plataforma e o serviço de
 * sessões (tools/portal-robot/lib/stream/sign.mjs tem o par em Node).
 *
 *  - Pedido (nos dois sentidos):
 *      X-Portal-Robot-Signature: t=<unix>,v1=<hex HMAC-SHA256(segredo, "<t>.<MÉTODO>.<caminho>.<corpo>")>
 *    aceite durante ±300 s.
 *  - Bilhete da página: "<base64url(JSON {sid, exp, n, tab})>.<hex HMAC-SHA256(segredo, "ticket.<payload>")>",
 *    curto (config portal_robot.stream.ticket_seconds) e de uso único (o
 *    serviço guarda o `n`).
 */
final class PortalRobotSigner
{
    public const HEADER = 'X-Portal-Robot-Signature';

    public const MAX_SKEW = 300;

    public static function secret(): string
    {
        return (string) config('portal_robot.stream.secret');
    }

    public static function sign(string $method, string $path, string $body, ?int $now = null): string
    {
        $t = $now ?? time();

        return "t={$t},v1=" . hash_hmac('sha256', "{$t}." . strtoupper($method) . ".{$path}.{$body}", self::secret());
    }

    public static function verify(?string $header, string $method, string $path, string $body, ?int $now = null): bool
    {
        $secret = self::secret();
        if (strlen($secret) < 32 || ! is_string($header)) {
            return false;
        }
        if (! preg_match('/^t=(\d{1,12}),v1=([a-f0-9]{64})$/', $header, $m)) {
            return false;
        }
        $t = (int) $m[1];
        if (abs(($now ?? time()) - $t) > self::MAX_SKEW) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', "{$t}." . strtoupper($method) . ".{$path}.{$body}", $secret), $m[2]);
    }

    /** $tab: o separador a que o bilhete pertence (o serviço só deixa voltar esse). */
    public static function ticket(string $sid, ?int $now = null, ?string $tab = null): string
    {
        $payload = rtrim(strtr(base64_encode(json_encode(array_filter([
            'sid' => $sid,
            'exp' => ($now ?? time()) + (int) config('portal_robot.stream.ticket_seconds', 60),
            'n'   => bin2hex(random_bytes(12)),
            'tab' => $tab,
        ], fn ($v) => $v !== null))), '+/', '-_'), '=');

        return $payload . '.' . hash_hmac('sha256', "ticket.{$payload}", self::secret());
    }
}
