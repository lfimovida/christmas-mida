<?php

namespace App\Support;

use App\Models\GeneralSetting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * LF-100651 — limite diário de mensagens da Mida, por utilizador.
 *
 * Cada mensagem enviada à Mida (rota normal ou stream) gasta uma vez consume()
 * ANTES de chamar o fornecedor de IA. Recusada = a Mida responde MESSAGE e o
 * fornecedor não é chamado.
 *
 * Contagem no servidor e atómica: uma linha por pessoa e dia, criada com
 * INSERT ... ON DUPLICATE KEY (sem efeito se já existir) e incrementada com um
 * UPDATE condicional `turns < limite`. O UPDATE lê a linha atual mesmo sob
 * snapshot isolation (mariadb:11.8) e é atómico em MyISAM (o DEV, dump de
 * produção, tem as tabelas mida_* em MyISAM), por isso pedidos em paralelo
 * nunca passam do limite. Não há SELECT ... FOR UPDATE (ER_CHECKREAD 1020 sob
 * snapshot isolation; sem efeito em MyISAM), nem a cache: a store `database`
 * do Laravel incrementa justamente com lockForUpdate.
 *
 * O dia é o de Lisboa, explícito: a contagem recomeça à meia-noite de Lisboa.
 */
final class MidaDailyLimit
{
    public const SETTING_KEY = 'mida_daily_message_limit';

    /** ~3x o máximo medido no DEV (241 mensagens de uma pessoa num dia, 60 dias até 05/11/2026). */
    public const DEFAULT_LIMIT = 750;

    /** Teto de validação no Admin: qualquer valor acima disto é, na prática, «sem limite». */
    public const MAX_LIMIT = 100000;

    public const MESSAGE = 'Atingiu o limite diário de mensagens da Mida. Volte a tentar amanhã.';

    private const TIMEZONE = 'Europe/Lisbon';

    /** Limite em vigor. 0 = sem limite. Sem a linha da definição, vale DEFAULT_LIMIT. */
    public static function limit(): int
    {
        $value = GeneralSetting::getValue(self::SETTING_KEY);
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return self::DEFAULT_LIMIT;
        }

        return max(0, (int) $value);
    }

    public static function today(): string
    {
        return CarbonImmutable::now(self::TIMEZONE)->toDateString();
    }

    /**
     * Gasta uma mensagem do dia de hoje. false = limite atingido (nada foi gasto).
     */
    public static function consume(User $user): bool
    {
        $limit = self::limit();
        if ($limit === 0) {
            return true;
        }

        $day = self::today();
        $now = now();

        // 1 = linha nova (primeira mensagem do dia), 0 = já existia.
        $inserted = DB::affectingStatement(
            'INSERT INTO mida_daily_usage (user_id, usage_date, turns, created_at, updated_at) VALUES (?, ?, 0, ?, ?)
             ON DUPLICATE KEY UPDATE user_id = user_id',
            [$user->id, $day, $now, $now]
        );
        if ($inserted === 1) {
            // Só o contador de hoje interessa: os dias anteriores desta pessoa saem.
            DB::table('mida_daily_usage')->where('user_id', $user->id)->where('usage_date', '<', $day)->delete();
        }

        return DB::update(
            'UPDATE mida_daily_usage SET turns = turns + 1, updated_at = ? WHERE user_id = ? AND usage_date = ? AND turns < ?',
            [$now, $user->id, $day, $limit]
        ) === 1;
    }

    /** Mensagens já gastas hoje por esta pessoa. */
    public static function usedToday(User $user): int
    {
        return (int) DB::table('mida_daily_usage')->where('user_id', $user->id)
            ->where('usage_date', self::today())->value('turns');
    }
}
