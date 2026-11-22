<?php

namespace App\Support\CreditPrecheck;

use Carbon\CarbonImmutable;

/**
 * LF-1906 — a pré-análise de crédito a partir das leituras dos documentos
 * (MidaCreditDocumentReader, LF-101099). Puro: sem base de dados nem modelo.
 *
 * Decisões em vigor (André, 19/11): D2 a — mostra rendimento, dívidas e taxa
 * de esforço já; o montante máximo só depois de as regras da Liliana baterem
 * (LF-100092), por isso NÃO é calculado aqui. D3 b — nas dívidas conta só a
 * prestação escrita no mapa de responsabilidades; um cartão sem prestação no
 * mapa aparece, mas não entra na soma, até haver a convenção dela.
 *
 * Indicativo, nunca uma aprovação: a decisão é do banco (RGPD art. 22).
 */
class CreditPrecheckCalculator
{
    /** Sobe quando uma regra muda: cada resultado guarda a versão com que foi feito. */
    public const PARAMS_VERSION = '2026-11-22.1';

    public const MIN_PAYSLIPS = 3;

    /** Diferença máxima entre o ilíquido dos recibos e o do IRS (÷ 14) antes de assinalar. */
    public const IRS_GAP_LIMIT = 0.15;

    /** Último mês do prazo de entrega do IRS do ano anterior (30 de junho). */
    public const IRS_DEADLINE_MONTH = 6;

    /** O recibo mais antigo usado não pode ter mais do que estes meses. */
    public const PAYSLIP_MAX_AGE_MONTHS = 4;

    /**
     * @param  list<array{id: int|string, label: string, readings: list<array{type: string, fields: array, document_id?: int}>}>  $holders
     * @return array{params_version: string, holders: list<array>, process: array{net_income: ?float, debt_monthly: float, effort_rate: ?float}, issues: list<array{code: string, holder: int|string|null, text: string}>}
     */
    public static function compute(array $holders, CarbonImmutable $today): array
    {
        $issues = [];
        $out = [];
        $netTotal = 0.0;
        $netKnown = false;
        $debtTotal = 0.0;

        foreach ($holders as $holder) {
            $id = $holder['id'];
            $label = $holder['label'];
            $byType = ['payslip' => [], 'irs' => [], 'bdp_map' => []];
            foreach ($holder['readings'] as $r) {
                if (is_array($r) && isset($byType[$r['type'] ?? ''])) {
                    $byType[$r['type']][] = $r;
                }
            }

            // LF-1906 (#1571 a2): um valor lido que não se consegue interpretar (mês
            // «10/2026», um montante em texto mal formado, …) não rebenta a pré-análise
            // inteira: fica de fora e é assinalado com o código unreadable_value.
            $unreadable = [];

            // Rendimento: os últimos 3 recibos com líquido lido (pelo mês).
            $payslips = [];
            foreach ($byType['payslip'] as $r) {
                $month = self::month(self::v($r, 'month'), $unreadable, 'mês de um recibo');
                $net = self::money(self::v($r, 'net'), $unreadable, 'líquido de um recibo');
                if ($month !== null && $net !== null) {
                    $employer = self::v($r, 'employer');
                    $payslips[] = [
                        'month' => $month,
                        'net' => $net,
                        'gross' => self::money(self::v($r, 'gross'), $unreadable, 'ilíquido de um recibo'),
                        'employer' => is_string($employer) ? $employer : null,
                    ];
                }
            }
            usort($payslips, fn ($a, $b) => strcmp($b['month'], $a['month']));
            $used = array_slice($payslips, 0, self::MIN_PAYSLIPS);
            $netAvg = $used ? round(array_sum(array_column($used, 'net')) / count($used), 2) : null;
            $grossValues = array_values(array_filter(array_column($used, 'gross'), fn ($g) => $g !== null));
            $grossAvg = $grossValues ? round(array_sum($grossValues) / count($grossValues), 2) : null;

            if (count($used) < self::MIN_PAYSLIPS) {
                $issues[] = self::issue('few_payslips', $id, "{$label}: só ".count($used).' recibo(s) de vencimento lido(s); são precisos '.self::MIN_PAYSLIPS.'.');
            }
            if ($used) {
                $oldest = CarbonImmutable::createFromFormat('!Y-m', end($used)['month']);
                if ($oldest->diffInMonths($today->startOfMonth()) > self::PAYSLIP_MAX_AGE_MONTHS) {
                    $issues[] = self::issue('old_payslips', $id, "{$label}: os recibos não são dos últimos meses (o mais antigo é de ".$oldest->format('m/Y').').');
                }
                $employers = array_unique(array_filter(array_map(fn ($r) => self::norm($r['employer']), $used)));
                if (count($employers) > 1) {
                    $issues[] = self::issue('employer_mismatch', $id, "{$label}: os recibos têm entidades patronais diferentes.");
                }
            }

            // IRS: o ano mais recente; cruzamento com o ilíquido dos recibos (rendimento global ÷ 14).
            $irs = null;
            $irsReadings = [];
            foreach ($byType['irs'] as $r) {
                $year = self::year(self::v($r, 'year'), $unreadable);
                if ($year !== null) {
                    $irsReadings[] = ['year' => $year, 'reading' => $r];
                }
            }
            usort($irsReadings, fn ($a, $b) => $b['year'] <=> $a['year']);
            if ($irsReadings === []) {
                $issues[] = self::issue('no_irs', $id, "{$label}: sem declaração de IRS lida.");
            } else {
                $latest = $irsReadings[0]['reading'];
                $year = $irsReadings[0]['year'];
                $global = self::money(self::v($latest, 'global_income'), $unreadable, 'rendimento global do IRS');
                // O IRS «separado» de um casal declara o rendimento do titular; o conjunto, o do agregado: só o separado cruza.
                $monthly = $global !== null && self::v($latest, 'household') !== 'joint' ? round($global / 14, 2) : null;
                $gap = $monthly && $grossAvg ? round(abs($grossAvg - $monthly) / $monthly, 3) : null;
                $irs = ['year' => $year, 'monthly_gross' => $monthly, 'gap' => $gap];
                // O IRS de um ano entrega-se de abril a 30 de junho do ano seguinte: até ao
                // fim de junho, o mais recente que se pode exigir é o de há dois anos (#1571 a1).
                $expected = $today->month > self::IRS_DEADLINE_MONTH ? $today->year - 1 : $today->year - 2;
                if ($year < $expected) {
                    $issues[] = self::issue('old_irs', $id, "{$label}: o IRS lido é de {$year}; o mais recente é o de {$expected}.");
                }
                if ($gap !== null && $gap > self::IRS_GAP_LIMIT) {
                    $issues[] = self::issue('irs_gap', $id, "{$label}: o ilíquido dos recibos difere ".round($gap * 100).'% do IRS (÷ 14).');
                }
            }

            // Dívidas: as linhas do mapa de responsabilidades mais recente. O mapa não
            // traz uma data lida, por isso «mais recente» = o documento carregado por
            // último (o maior document_id); só sem ids conta o último da lista. Nunca a
            // ordem de entrada sozinha: o serviço lê os documentos do mais novo para o
            // mais antigo (#1571 a2).
            $debts = [];
            $debtMonthly = 0.0;
            if ($byType['bdp_map'] === []) {
                $issues[] = self::issue('no_bdp_map', $id, "{$label}: sem mapa de responsabilidades do Banco de Portugal lido.");
            } else {
                $newest = self::newestMap($byType['bdp_map']);
                $rows = $newest['fields']['rows'] ?? [];
                foreach (is_array($rows) ? $rows : [] as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $instalment = self::money($row['instalment'] ?? null, $unreadable, 'prestação no mapa');
                    $overdue = self::money($row['overdue'] ?? null, $unreadable, 'valor em atraso no mapa');
                    $entity = is_string($row['entity'] ?? null) && trim($row['entity']) !== '' ? $row['entity'] : null;
                    $guarantor = ! empty($row['guarantor']);
                    $counted = $instalment !== null && ! $guarantor;
                    $reason = match (true) {
                        $guarantor => 'fiador: não entra na soma',
                        $instalment === null => 'sem prestação no mapa: não entra na soma',
                        default => null,
                    };
                    if ($counted) {
                        $debtMonthly += $instalment;
                    }
                    if (($overdue ?? 0) > 0) {
                        $issues[] = self::issue('overdue_debt', $id, "{$label}: há valores em atraso no mapa (".($entity ?? 'entidade não lida').').');
                    }
                    $debts[] = [
                        'entity' => $entity,
                        'product' => is_string($row['product'] ?? null) ? $row['product'] : null,
                        'owed' => self::money($row['owed'] ?? null, $unreadable, 'montante em dívida no mapa'),
                        'instalment' => $instalment, 'counted' => $counted, 'reason' => $reason,
                        'page' => is_int($row['page'] ?? null) ? $row['page'] : null,
                    ];
                }
            }
            $debtMonthly = round($debtMonthly, 2);

            foreach (array_values(array_unique($unreadable)) as $what) {
                $issues[] = self::issue('unreadable_value', $id, "{$label}: não foi possível interpretar um valor lido ({$what}); ficou de fora.");
            }

            if ($netAvg !== null) {
                $netTotal += $netAvg;
                $netKnown = true;
            }
            $debtTotal += $debtMonthly;
            $out[] = ['id' => $id, 'label' => $label, 'payslips' => count($used), 'net_avg' => $netAvg, 'gross_avg' => $grossAvg,
                'irs' => $irs, 'debts' => $debts, 'debt_monthly' => $debtMonthly];
        }

        $net = $netKnown ? round($netTotal, 2) : null;

        return [
            'params_version' => self::PARAMS_VERSION,
            'holders' => $out,
            'process' => [
                'net_income' => $net,
                'debt_monthly' => round($debtTotal, 2),
                'effort_rate' => $net ? round($debtTotal / $net, 4) : null,
            ],
            'issues' => $issues,
        ];
    }

    /** O mapa com o maior document_id; sem nenhum id, o último da lista. */
    private static function newestMap(array $maps): array
    {
        $newest = end($maps);
        foreach ($maps as $map) {
            $id = $map['document_id'] ?? null;
            $best = $newest['document_id'] ?? null;
            if (is_int($id) && (! is_int($best) || $id > $best)) {
                $newest = $map;
            }
        }

        return $newest;
    }

    private static function v(array $reading, string $field): mixed
    {
        $f = $reading['fields'][$field] ?? null;

        return is_array($f) ? ($f['value'] ?? null) : null;
    }

    /** Um montante ≥ 0: número, ou texto «1234.5», «1234,50», «1.234,50» (pt-PT). Outro valor → null, assinalado. */
    private static function money(mixed $value, array &$unreadable, string $what): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ((is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0) {
            return (float) $value;
        }
        if (is_string($value)) {
            $t = trim(str_replace(['€', "\u{00A0}", ' '], '', $value));
            if (preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', $t)) {
                return (float) str_replace(['.', ','], ['', '.'], $t);
            }
            if (preg_match('/^\d+([.,]\d+)?$/', $t)) {
                return (float) str_replace(',', '.', $t);
            }
        }
        $unreadable[] = $what;

        return null;
    }

    /** Um mês «AAAA-MM». Outro formato (p. ex. «10/2026») → null, assinalado. */
    private static function month(mixed $value, array &$unreadable, string $what): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value) && preg_match('/^(19|20)\d{2}-(0[1-9]|1[0-2])$/', trim($value))) {
            return trim($value);
        }
        $unreadable[] = $what;

        return null;
    }

    private static function year(mixed $value, array &$unreadable): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ((is_int($value) || (is_string($value) && ctype_digit(trim($value)))) && (int) $value >= 1990 && (int) $value <= 2100) {
            return (int) $value;
        }
        $unreadable[] = 'ano do IRS';

        return null;
    }

    private static function norm(?string $s): ?string
    {
        return $s === null ? null : mb_strtolower(trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s)));
    }

    private static function issue(string $code, int|string|null $holder, string $text): array
    {
        return ['code' => $code, 'holder' => $holder, 'text' => $text];
    }
}
