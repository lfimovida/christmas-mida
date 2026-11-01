<?php

namespace App\Support;

use App\Models\User;
use App\Models\WhatsAppUnmatchedMessage;

/**
 * LF-1132 — quem vê as mensagens WhatsApp por associar (/whatsapp/por-associar).
 *
 * A audiência é quem vê todos os processos (a Super Gestora e o CEO), nunca a
 * rede comercial: as linhas são números e textos de pessoas que podem não ter
 * relação nenhuma connosco, sem consentimento por trás. Uma linha retida não
 * tem processo e portanto não tem gestora: não há como limitar a lista ou o
 * descarte ao âmbito de uma Gestor(a) de Crédito, por isso ela não entra.
 *
 * A lista de papéis vive na ROTA (`role:` em routes/web.php) e é lida daí por
 * RouteRoleGate, para o contador do menu e a rota nunca discordarem.
 */
final class WhatsAppUnmatchedAccess
{
    public const ROUTE = 'whatsapp-unmatched.index';

    public static function allows(?User $user): bool
    {
        return RouteRoleGate::allows($user, self::ROUTE);
    }

    /**
     * A mesma decisão, lida pelos nomes dos papéis: é o que a Mida usa (o
     * destino de navegação e a linha do mapa), para oferecer a página a
     * exatamente quem a rota deixa entrar (paridade, LF-1132).
     */
    public static function allowsByRoleNames(?User $user): bool
    {
        if ($user === null) {
            return false;
        }
        $names = $user->getRoleNames();
        foreach (RouteRoleGate::roleLists(self::ROUTE) as $roles) {
            if ($names->intersect($roles)->isEmpty()) {
                return false;
            }
        }

        return true;
    }

    /**
     * O contador do menu: null para quem não tem a página (o menu não desenha
     * a entrada), o número de linhas à espera para quem tem.
     */
    public static function pendingCount(?User $user): ?int
    {
        if (! self::allows($user)) {
            return null;
        }

        return WhatsAppUnmatchedMessage::count();
    }
}
