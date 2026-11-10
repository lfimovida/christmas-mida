<?php

namespace App\Support;

use App\Http\Middleware\EnsureUserIsActive;
use App\Models\GeneralSetting;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * LF-1654 — validade do curso PDEADS e quem tem de o renovar.
 *
 * A validade é a data do curso (`pdeads_course_on`, LF-1411) + N meses, com N
 * nas Definições Gerais (12 por omissão). Calculada aqui, nunca guardada: ver
 * a migração 2026_11_08_100000. O curso deixa de valer NO dia da validade
 * (curso a 10/03/2025, 12 meses → expirado a partir de 10/03/2026), e é esse
 * dia que a lista mostra como «Expira em».
 *
 * Contam só as pessoas activas (não arquivadas — papel Inactive) marcadas
 * com «já fez o curso». Quem o fez sem data fica numa lista à parte: a
 * validade é desconhecida e é isso que a Diretora Financeira precisa de ver.
 */
class PdeadsRenewal
{
    public const VALIDITY_SETTING = 'pdeads_course_validity_months';
    public const WARNING_SETTING = 'pdeads_renewal_warning_days';

    public const DEFAULT_VALIDITY_MONTHS = 12;
    public const DEFAULT_WARNING_DAYS = 60;

    /** Limites do formulário e da leitura: um valor absurdo na BD não esvazia a lista. */
    public const MAX_VALIDITY_MONTHS = 120;
    public const MAX_WARNING_DAYS = 365;

    public static function validityMonths(): int
    {
        return self::bounded(GeneralSetting::getValue(self::VALIDITY_SETTING), self::DEFAULT_VALIDITY_MONTHS, self::MAX_VALIDITY_MONTHS);
    }

    public static function warningDays(): int
    {
        return self::bounded(GeneralSetting::getValue(self::WARNING_SETTING), self::DEFAULT_WARNING_DAYS, self::MAX_WARNING_DAYS);
    }

    /**
     * Data do curso + N meses SEM transbordar para o mês seguinte: 29/02/2024
     * + 12 meses = 28/02/2025, e 31/08 + 6 meses = 28 ou 29/02 (o Carbon
     * «normal» daria 01/03 ou 03/03, um aviso fora do dia).
     */
    public static function expiresOn(CarbonInterface $courseOn, ?int $months = null): Carbon
    {
        return self::day($courseOn->toDateString())
            ->addMonthsNoOverflow($months ?? self::validityMonths());
    }

    /**
     * As três listas da página «Renovação PDEADS», ordenadas pela validade
     * (a mais antiga primeiro). `expiring` = ainda válido e expira dentro da
     * janela de aviso; o resto dos válidos não aparece.
     *
     * @return array{expired: list<array>, expiring: list<array>, undated: list<array>}
     */
    public static function buckets(?CarbonInterface $today = null): array
    {
        $today = self::day(($today ?? self::today())->toDateString());
        $months = self::validityMonths();
        $warningDays = self::warningDays();

        $buckets = ['expired' => [], 'expiring' => [], 'undated' => []];

        foreach (self::candidates() as $user) {
            $row = self::row($user, $today, $months);

            if ($row['expires_on'] === null) {
                $buckets['undated'][] = $row;
            } elseif ($row['days_left'] <= 0) {
                $buckets['expired'][] = $row;
            } elseif ($row['days_left'] <= $warningDays) {
                $buckets['expiring'][] = $row;
            }
        }

        foreach (['expired', 'expiring'] as $key) {
            usort($buckets[$key], fn (array $a, array $b) => [$a['expires_on'], $a['name']] <=> [$b['expires_on'], $b['name']]);
        }
        usort($buckets['undated'], fn (array $a, array $b) => strcmp((string) $a['name'], (string) $b['name']));

        return $buckets;
    }

    /** «Hoje» em Lisboa: o aviso das 08:00 não pode cair no dia anterior. */
    public static function today(): Carbon
    {
        return Carbon::now('Europe/Lisbon')->startOfDay();
    }

    /** @return \Illuminate\Support\Collection<int, User> */
    private static function candidates()
    {
        return User::query()
            ->where('pdeads_course_done', true)
            ->whereDoesntHave('roles', fn ($q) => $q->where('name', EnsureUserIsActive::INACTIVE_ROLE))
            ->with('roles:id,name,display_name')
            ->get(['id', 'name', 'pdeads_course_on', 'pdeads_renewal_warned_expiry', 'pdeads_expiry_notified_on']);
    }

    private static function row(User $user, Carbon $today, int $months): array
    {
        $courseOn = $user->pdeads_course_on;
        $expiresOn = $courseOn ? self::expiresOn($courseOn, $months) : null;
        $role = $user->roles->first();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'role' => $role ? ($role->display_name ?: $role->name) : null,
            'course_on' => $courseOn?->toDateString(),
            'expires_on' => $expiresOn?->toDateString(),
            'days_left' => $expiresOn ? (int) round($today->diffInDays($expiresOn, false)) : null,
            // Só para o comando dos avisos (não vai para a página).
            'warned_expiry' => $user->pdeads_renewal_warned_expiry?->toDateString(),
            'expiry_notified_on' => $user->pdeads_expiry_notified_on?->toDateString(),
        ];
    }

    /**
     * Um dia de calendário, à meia-noite UTC: as contas de dias não podem
     * apanhar a mudança da hora de Lisboa (um dia de 23 h contava 0,96 dias).
     */
    private static function day(string $date): Carbon
    {
        return Carbon::parse($date, 'UTC')->startOfDay();
    }

    private static function bounded(mixed $value, int $default, int $max): int
    {
        $int = filter_var($value, FILTER_VALIDATE_INT);

        return ($int === false || $int < 1 || $int > $max) ? $default : $int;
    }
}
