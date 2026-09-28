<?php

namespace App\Services\Mida\External;

use Carbon\CarbonImmutable;

class MidaExternalMetadata
{
    private const MONTHS = [
        'janeiro' => 1, 'fevereiro' => 2, 'março' => 3, 'marco' => 3,
        'abril' => 4, 'maio' => 5, 'junho' => 6, 'julho' => 7,
        'agosto' => 8, 'setembro' => 9, 'outubro' => 10,
        'novembro' => 11, 'dezembro' => 12,
    ];

    public static function dateFromPortugueseTitle(string $title): ?string
    {
        if (preg_match('/\b(\d{1,2})\s+de\s+([\p{L}]+)\s+de\s+(\d{4})\b/iu', $title, $match)) {
            [$day, $monthName, $year] = [$match[1], $match[2], $match[3]];
        } elseif (preg_match('/\b(\d{1,2})\s+de\s+([\p{L}]+)\b/iu', $title, $dayMonth)
            && preg_match('~(?:^|/)(20\d{2})(?:/|\b)~u', $title, $yearMatch)) {
            [$day, $monthName, $year] = [$dayMonth[1], $dayMonth[2], $yearMatch[1]];
        } else {
            return null;
        }

        $month = self::MONTHS[mb_strtolower($monthName)] ?? null;
        if ($month === null) {
            return null;
        }

        try {
            $date = CarbonImmutable::createSafe((int) $year, $month, (int) $day);
        } catch (\Throwable) {
            return null;
        }

        return $date->format('Y-m-d');
    }

    public static function identifier(string $title): ?string
    {
        $identifier = trim((string) preg_split('/\s[-–:]\s|,\s+de\s+\d/iu', $title, 2)[0]);

        return $identifier !== '' ? $identifier : null;
    }

    public static function type(string $title): ?string
    {
        foreach ([
            'Normas Regulamentares' => 'Norma Regulamentar',
            'Norma Regulamentar' => 'Norma Regulamentar',
            'Cartas Circulares' => 'Carta Circular',
            'Carta Circular' => 'Carta Circular',
            'Carta-Circular' => 'Carta Circular',
            'Circulares Informativas' => 'Circular Informativa',
            'Circular Informativa' => 'Circular Informativa',
            'Circulares' => 'Circular',
            'Circular' => 'Circular',
            'Orientações Genéricas' => 'Orientação Genérica',
            'Orientação Genérica' => 'Orientação Genérica',
            'Orientações' => 'Orientação',
            'Orientação' => 'Orientação',
            'Recomendações' => 'Recomendação',
            'Recomendação' => 'Recomendação',
            'Boletim Oficial' => 'Boletim Oficial',
            'Ficha Técnica' => 'Ficha Técnica',
        ] as $prefix => $type) {
            if (str_starts_with(mb_strtolower($title), mb_strtolower($prefix))) {
                return $type;
            }
        }

        return null;
    }
}
