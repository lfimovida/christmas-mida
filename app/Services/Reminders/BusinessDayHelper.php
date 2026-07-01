<?php

namespace App\Services\Reminders;

use Carbon\Carbon;

/**
 * Weekend / Portuguese-public-holiday awareness for reminder scheduling.
 *
 * Business rule (agreed with the client): when a reminder lands on a weekend or
 * a public holiday, it fires on the PRECEDING business day ("Friday before"), so
 * the team can act on/ahead of the date rather than after it.
 */
class BusinessDayHelper
{
    /** Cache of computed holiday date strings (Y-m-d) per year. */
    protected static array $holidayCache = [];

    /**
     * Portuguese mandatory national public holidays for a given year, as Y-m-d.
     * Includes the movable, Easter-derived ones (Good Friday, Easter, Corpus Christi).
     */
    public static function holidays(int $year): array
    {
        if (isset(self::$holidayCache[$year])) {
            return self::$holidayCache[$year];
        }

        $easter = self::easter($year); // Carbon (Easter Sunday)

        $dates = [
            "$year-01-01", // Ano Novo
            $easter->copy()->subDays(2)->format('Y-m-d'), // Sexta-feira Santa
            $easter->format('Y-m-d'),                     // Páscoa
            "$year-04-25", // Dia da Liberdade
            "$year-05-01", // Dia do Trabalhador
            $easter->copy()->addDays(60)->format('Y-m-d'), // Corpo de Deus
            "$year-06-10", // Dia de Portugal
            "$year-08-15", // Assunção de Nossa Senhora
            "$year-10-05", // Implantação da República
            "$year-11-01", // Todos os Santos
            "$year-12-01", // Restauração da Independência
            "$year-12-08", // Imaculada Conceição
            "$year-12-25", // Natal
        ];

        return self::$holidayCache[$year] = $dates;
    }

    public static function isHoliday(Carbon $date): bool
    {
        return in_array($date->format('Y-m-d'), self::holidays((int) $date->year), true);
    }

    public static function isBusinessDay(Carbon $date): bool
    {
        return ! $date->isWeekend() && ! self::isHoliday($date);
    }

    /**
     * Return the date itself if it is a business day, otherwise the most recent
     * business day before it (skips weekends + holidays).
     */
    public static function previousBusinessDay(Carbon $date): Carbon
    {
        $d = $date->copy();
        while (! self::isBusinessDay($d)) {
            $d->subDay();
        }
        return $d;
    }

    /**
     * Anonymous Gregorian algorithm (Meeus/Jones/Butcher) for Easter Sunday.
     */
    protected static function easter(int $year): Carbon
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return Carbon::create($year, $month, $day, 0, 0, 0);
    }
}
