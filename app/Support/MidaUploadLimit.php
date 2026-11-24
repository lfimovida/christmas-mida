<?php

namespace App\Support;

use App\Models\GeneralSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * LF-1661 (decisão D3 do André, 10/11) — limites dos anexos do chat da Mida:
 * 15 MB por ficheiro, 5 por mensagem, 30 por pessoa e por dia (Configurações
 * Gerais; 0 = sem limite).
 *
 * O contador diário é a coluna `uploads` da mesma linha de `mida_daily_usage`
 * que conta as mensagens (MidaDailyLimit): o mesmo dia de Lisboa e o mesmo
 * UPDATE condicional atómico, que vale em InnoDB e em MyISAM sem SELECT ... FOR
 * UPDATE. Conta-se no upload, e não por linhas de `mida_attachments`: apagar
 * uma conversa apaga os anexos, mas não devolve o que já foi gasto no dia.
 */
final class MidaUploadLimit
{
    public const SETTING_KEY = 'mida_daily_upload_limit';

    public const DEFAULT_DAILY_LIMIT = 30;

    public const MAX_DAILY_LIMIT = 10000;

    public const MAX_FILE_BYTES = 15 * 1024 * 1024;

    public const PER_MESSAGE = 5;

    public const MESSAGE = 'Atingiu o limite diário de ficheiros enviados à Mida. Volte a tentar amanhã.';

    public static function dailyLimit(): int
    {
        $value = GeneralSetting::getValue(self::SETTING_KEY);
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return self::DEFAULT_DAILY_LIMIT;
        }

        return max(0, (int) $value);
    }

    /**
     * Gasta $count ficheiros do dia de hoje, tudo ou nada. false = passaria o
     * limite (nada foi gasto).
     */
    public static function consume(User $user, int $count): bool
    {
        $limit = self::dailyLimit();
        if ($limit === 0 || $count < 1) {
            return true;
        }
        if ($count > $limit) {
            return false;
        }

        $day = MidaDailyLimit::today();
        $now = now();
        $inserted = DB::affectingStatement(
            'INSERT INTO mida_daily_usage (user_id, usage_date, turns, uploads, created_at, updated_at) VALUES (?, ?, 0, 0, ?, ?)
             ON DUPLICATE KEY UPDATE user_id = user_id',
            [$user->id, $day, $now, $now]
        );
        if ($inserted === 1) {
            DB::table('mida_daily_usage')->where('user_id', $user->id)->where('usage_date', '<', $day)->delete();
        }

        return DB::update(
            'UPDATE mida_daily_usage SET uploads = uploads + ?, updated_at = ? WHERE user_id = ? AND usage_date = ? AND uploads + ? <= ?',
            [$count, $now, $user->id, $day, $count, $limit]
        ) === 1;
    }

    /** Devolve ficheiros gastos hoje que acabaram recusados (tipo, tamanho). */
    public static function refund(User $user, int $count): void
    {
        if ($count < 1 || self::dailyLimit() === 0) {
            return;
        }
        DB::update(
            'UPDATE mida_daily_usage SET uploads = GREATEST(uploads, ?) - ? WHERE user_id = ? AND usage_date = ?',
            [$count, $count, $user->id, MidaDailyLimit::today()]
        );
    }

    public static function usedToday(User $user): int
    {
        return (int) DB::table('mida_daily_usage')->where('user_id', $user->id)
            ->where('usage_date', MidaDailyLimit::today())->value('uploads');
    }
}
