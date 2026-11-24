<?php

namespace App\Services\NeedsYou\Support;

/**
 * LF-1710 — os limiares do bloco «Precisa de ti» (Qd, recomendação a: os
 * valores do Figma). Constantes de código, fáceis de mudar quando a L&F
 * responder; nunca uma definição por utilizador.
 */
final class Thresholds
{
    /** Uma lead sem dono há mais do que isto conta para «leads sem dono» (#3). */
    public const LEAD_UNOWNED_HOURS = 24;

    /** Uma proposta de seguro parada num «Pendente…» há mais do que isto (#17). */
    public const INSURER_STALLED_DAYS = 7;

    /** Estados «Pendente…» que contam como parados na seguradora (sem a validação interna). */
    public const INSURER_STALLED_SLUGS = [
        'insurance-pending-elements',
        'insurance-pending-generic',
        'insurance-pending-medica',
        'insurance-pending-acceptance',
        'insurance-pending-payment',
    ];

    /** Dados da Real Vida mais velhos do que isto pedem nova sincronização (#18). */
    public const RVS_STALE_DAYS = 2;

    /** Uma análise FINE concluída há mais do que isto já não é «por conferir» (#6; FineExtraction::ABANDON_AFTER_HOURS). */
    public const FINE_UNCONFIRMED_HOURS = 24;

    /** O fuso em que «hoje», «este mês» e «o mês passado» se contam. */
    public const TIMEZONE = 'Europe/Lisbon';

    /** Nomes dos meses em pt-PT, para «Compromisso de novembro» e «recibo de setembro». */
    public const MONTHS_PT = [
        1 => 'janeiro', 2 => 'fevereiro', 3 => 'março', 4 => 'abril', 5 => 'maio', 6 => 'junho',
        7 => 'julho', 8 => 'agosto', 9 => 'setembro', 10 => 'outubro', 11 => 'novembro', 12 => 'dezembro',
    ];

    public static function monthName(int $month): string
    {
        return self::MONTHS_PT[$month] ?? (string) $month;
    }
}
