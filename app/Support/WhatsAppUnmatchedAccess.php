<?php

namespace App\Support;

use App\Models\User;
use App\Models\WhatsAppUnmatchedMessage;

/**
 * LF-1132 — quem vê as mensagens WhatsApp por associar (/whatsapp/por-associar).
 *
 * A audiência é a gestão de crédito (a Super Gestora, as gestoras e o CEO),
 * nunca a rede comercial: as linhas são números e textos de pessoas que podem
 * não ter relação nenhuma connosco, sem consentimento por trás.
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
