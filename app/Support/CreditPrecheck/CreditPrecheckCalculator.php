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
    public const PARAMS_VERSION = '2026-11-20.1';

    public const MIN_PAYSLIPS = 3;

    /** Diferença máxima entre o ilíquido dos recibos e o do IRS (÷ 14) antes de assinalar. */
    public const IRS_GAP_LIMIT = 0.15;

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
                if (isset($byType[$r['type'] ?? ''])) {
                    $byType[$r['type']][] = $r;
                }
            }

            // Rendimento: os últimos 3 recibos com líquido lido (pelo mês).
            $payslips = array_values(array_filter($byType['payslip'], fn ($r) => self::v($r, 'net') !== null && self::v($r, 'month') !== null));
            usort($payslips, fn ($a, $b) => strcmp(self::v($b, 'month'), self::v($a, 'month')));
            $used = array_slice($payslips, 0, self::MIN_PAYSLIPS);
            $netAvg = $used ? round(array_sum(array_map(fn ($r) => self::v($r, 'net'), $used)) / count($used), 2) : null;
            $grossValues = array_values(array_filter(array_map(fn ($r) => self::v($r, 'gross'), $used), fn ($g) => $g !== null));
            $grossAvg = $grossValues ? round(array_sum($grossValues) / count($grossValues), 2) : null;

            if (count($used) < self::MIN_PAYSLIPS) {
                $issues[] = self::issue('few_payslips', $id, "{$label}: só ".count($used).' recibo(s) de vencimento lido(s); são precisos '.self::MIN_PAYSLIPS.'.');
            }
            if ($used) {
                $oldest = CarbonImmutable::createFromFormat('!Y-m', self::v(end($used), 'month'));
                if ($oldest->diffInMonths($today->startOfMonth()) > self::PAYSLIP_MAX_AGE_MONTHS) {
                    $issues[] = self::issue('old_payslips', $id, "{$label}: os recibos não são dos últimos meses (o mais antigo é de ".$oldest->format('m/Y').').');
                }
                $employers = array_unique(array_filter(array_map(fn ($r) => self::norm(self::v($r, 'employer')), $used)));
                if (count($employers) > 1) {
                    $issues[] = self::issue('employer_mismatch', $id, "{$label}: os recibos têm entidades patronais diferentes.");
                }
            }

            // IRS: o ano mais recente; cruzamento com o ilíquido dos recibos (rendimento global ÷ 14).
            $irs = null;
            $irsReadings = array_values(array_filter($byType['irs'], fn ($r) => self::v($r, 'year') !== null));
            usort($irsReadings, fn ($a, $b) => self::v($b, 'year') <=> self::v($a, 'year'));
            if ($irsReadings === []) {
                $issues[] = self::issue('no_irs', $id, "{$label}: sem declaração de IRS lida.");
            } else {
                $latest = $irsReadings[0];
                $year = self::v($latest, 'year');
                $global = self::v($latest, 'global_income');
                // O IRS «separado» de um casal declara o rendimento do titular; o conjunto, o do agregado: só o separado cruza.
                $monthly = $global !== null && self::v($latest, 'household') !== 'joint' ? round($global / 14, 2) : null;
                $gap = $monthly && $grossAvg ? round(abs($grossAvg - $monthly) / $monthly, 3) : null;
                $irs = ['year' => $year, 'monthly_gross' => $monthly, 'gap' => $gap];
                if ($year < $today->year - 1) {
                    $issues[] = self::issue('old_irs', $id, "{$label}: o IRS lido é de {$year}; o mais recente é o de ".($today->year - 1).'.');
                }
                if ($gap !== null && $gap > self::IRS_GAP_LIMIT) {
                    $issues[] = self::issue('irs_gap', $id, "{$label}: o ilíquido dos recibos difere ".round($gap * 100).'% do IRS (÷ 14).');
                }
            }

            // Dívidas: as linhas do mapa de responsabilidades mais recente.
            $debts = [];
            $debtMonthly = 0.0;
            if ($byType['bdp_map'] === []) {
                $issues[] = self::issue('no_bdp_map', $id, "{$label}: sem mapa de responsabilidades do Banco de Portugal lido.");
            } else {
                foreach (end($byType['bdp_map'])['fields']['rows'] ?? [] as $row) {
                    $instalment = $row['instalment'] ?? null;
                    $counted = $instalment !== null && empty($row['guarantor']);
                    $reason = match (true) {
                        ! empty($row['guarantor']) => 'fiador: não entra na soma',
                        $instalment === null => 'sem prestação no mapa: não entra na soma',
                        default => null,
                    };
                    if ($counted) {
                        $debtMonthly += $instalment;
                    }
                    if (($row['overdue'] ?? 0) > 0) {
                        $issues[] = self::issue('overdue_debt', $id, "{$label}: há valores em atraso no mapa ({$row['entity']}).");
                    }
                    $debts[] = ['entity' => $row['entity'] ?? null, 'product' => $row['product'] ?? null, 'owed' => $row['owed'] ?? null,
                        'instalment' => $instalment, 'counted' => $counted, 'reason' => $reason, 'page' => $row['page'] ?? null];
                }
            }
            $debtMonthly = round($debtMonthly, 2);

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

    private static function v(array $reading, string $field): mixed
    {
        $f = $reading['fields'][$field] ?? null;

        return is_array($f) ? ($f['value'] ?? null) : null;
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
