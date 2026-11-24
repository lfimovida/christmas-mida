<?php

namespace App\Services\MidaMeet\Finance;

use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/** Aggregate-only, offline reconciliation. No meeting allocation or notification dispatch. */
final class FinancialReconciliation
{
    public function preview(array $summary): array
    {
        $records = $this->records();
        $from = $summary['from'];
        $until = $summary['until'];
        $start = Tariff::date($from);
        $end = Tariff::date($until);
        if ($start >= $end) {
            throw new \InvalidArgumentException('Invalid reconciliation period');
        }
        $selected = array_values(array_filter($records, fn ($r) => Tariff::date($r->from) < $end && Tariff::date($r->until) > $start));
        $hash = hash('sha256', json_encode([$summary, array_map(fn ($r) => [$r->identity_hash, $r->version, $r->payload_hash], $selected)], JSON_THROW_ON_ERROR));
        $groups = [];
        foreach ($summary['lines'] as $line) {
            $m = $line['measurement'];
            $key = $this->key($m['provider'], 'mida-meetings', $m['service'], $line['currency'], $from, $until);
            $groups[$key] ??= $this->group($m['provider'], 'mida-meetings', $m['service'], $line['currency'], $from, $until);
            $groups[$key]['estimated'] = Decimal::add($groups[$key]['estimated'] ?? '0', $line['amount']);
            $unit = $m['unit'];
            $groups[$key]['quantities'][$unit] = Decimal::add($groups[$key]['quantities'][$unit] ?? '0', $line['quantity']);
        }
        foreach ($selected as $record) {
            if ($record->kind !== 'invoice') {
                continue;
            }
            $key = $this->key($record->provider, $record->account, $record->service, $record->currency, $record->from, $record->until);
            $groups[$key] ??= $this->group($record->provider, $record->account, $record->service, $record->currency, $record->from, $record->until);
            $group = &$groups[$key];
            if ($record->from !== $from || $record->until !== $until) {
                $group['reasons'][] = 'period_mismatch';
            }
            if ($record->account !== 'mida-meetings') {
                $group['reasons'][] = 'account_scope_unmapped';
            }
            $group['invoiced'] = Decimal::add($group['invoiced'] ?? '0', $record->payload['amount']);
            if (! $record->payload['complete']) {
                $group['reasons'][] = 'incomplete_invoice';
            }
            if (isset($record->payload['reason'])) {
                $group['reasons'][] = $record->payload['reason'];
            }
            unset($group);
        }
        foreach ($selected as $record) {
            if ($record->kind !== 'usage') {
                continue;
            }
            $currency = $record->currency;
            if ($currency === null) {
                $matches = array_values(array_filter($groups, fn ($g) => $g['provider'] === $record->provider && $g['account'] === $record->account
                    && $g['service'] === $record->service && $g['from'] === $record->from && $g['until'] === $record->until && $g['currency'] !== null));
                if (count($matches) === 1) {
                    $currency = $matches[0]['currency'];
                }
            }
            $key = $this->key($record->provider, $record->account, $record->service, $currency, $record->from, $record->until);
            $groups[$key] ??= $this->group($record->provider, $record->account, $record->service, $currency, $record->from, $record->until);
            $groups[$key]['reports'][] = $record->payload;
            if ($currency === null) {
                $groups[$key]['reasons'][] = 'ambiguous_usage_currency';
            }
            if ($record->from !== $from || $record->until !== $until) {
                $groups[$key]['reasons'][] = 'period_mismatch';
            }
            if ($record->account !== 'mida-meetings') {
                $groups[$key]['reasons'][] = 'account_scope_unmapped';
            }
        }
        $rows = [];
        foreach ($groups as $group) {
            $unknown = $this->hasUnknown($summary, $group['provider'], $group['service'], $group['currency']);
            $reasons = $group['reasons'];
            if ($unknown) {
                $reasons[] = 'incomplete_local_cost';
            }
            if ($group['estimated'] === null) {
                $reasons[] = 'missing_local_estimate';
            }
            if ($group['invoiced'] === null) {
                $reasons[] = 'missing_invoice';
            }
            $reported = null;
            $unit = null;
            if (count($group['reports']) > 1) {
                // Reports describe aggregate windows, not disjoint events. Do not add overlapping reports.
                $reasons[] = 'overlapping_usage_reports';
            }
            foreach ($group['reports'] as $report) {
                if (! $report['complete'] || ($report['quantity'] ?? null) === null) {
                    $reasons[] = 'incomplete_provider_usage';
                    continue;
                }
                if ($unit !== null && $unit !== $report['unit']) {
                    $reasons[] = 'incompatible_usage_units';
                    continue;
                }
                $unit = $report['unit'];
                $reported = Decimal::add($reported ?? '0', $report['quantity']);
            }
            if ($reported !== null) {
                $localQuantity = $this->quantity($group['quantities'], $unit);
                if ($localQuantity === null) {
                    $reasons[] = 'missing_local_usage';
                } elseif (Decimal::cmp($reported, $localQuantity) !== 0) {
                    $reasons[] = 'usage_difference';
                }
            }
            $blocked = array_intersect($reasons, ['period_mismatch', 'account_scope_unmapped', 'incomplete_invoice', 'incomplete_local_cost', 'missing_local_estimate', 'incomplete_provider_usage', 'incompatible_usage_units', 'missing_local_usage', 'overlapping_usage_reports']);
            if (in_array('overlapping_usage_reports', $reasons)) {
                $reported = null;
            }
            $difference = $blocked || $group['invoiced'] === null ? null : Decimal::add($group['invoiced'], Decimal::mul($group['estimated'], '-1'));
            $status = $group['invoiced'] === null ? 'unreconciled' : ($difference === null ? 'unknown' : (Decimal::cmp($difference, '0') === 0 && ! in_array('usage_difference', $reasons) ? 'matched' : 'difference'));
            $rows[] = [
                ...array_intersect_key($group, array_flip(['provider', 'service', 'currency', 'from', 'until', 'estimated', 'invoiced'])),
                'difference' => $difference, 'unallocated' => $group['invoiced'], 'status' => $status,
                'reported_quantity' => $reported, 'unit' => $unit, 'reasons' => array_values(array_unique($reasons)),
                // Whitelist financial metrics; provider bot/session IDs stay in the import history.
                'usage_reports' => array_map(fn ($r) => array_intersect_key($r, array_flip(['quantity', 'unit', 'complete', 'observed', 'billable', 'billed', 'estimated', 'eligible', 'scope', 'origin'])), $group['reports']),
            ];
        }
        $totals = [];
        foreach ($summary['totals'] as $currency => $estimated) {
            $totals[$currency] = ['estimated' => $estimated, 'invoiced' => null, 'difference' => null, 'unallocated' => null];
        }
        foreach ($rows as $row) {
            if ($row['currency'] === null || $row['from'] !== $from || $row['until'] !== $until) {
                continue; // Never prorate a provider aggregate or move charges between periods.
            }
            $currency = $row['currency'];
            $totals[$currency] ??= ['estimated' => null, 'invoiced' => null, 'difference' => null, 'unallocated' => null];
            foreach (['invoiced', 'unallocated'] as $field) {
                if ($row[$field] !== null) {
                    $totals[$currency][$field] = Decimal::add($totals[$currency][$field] ?? '0', $row[$field]);
                }
            }
        }
        foreach ($totals as $currency => &$total) {
            $currencyRows = array_values(array_filter($rows, fn ($r) => $r['currency'] === $currency));
            if ($currencyRows && ! array_filter($currencyRows, fn ($r) => $r['difference'] === null) && ! $this->hasUnknown($summary, null, null, $currency)) {
                $total['difference'] = array_reduce($currencyRows, fn ($sum, $r) => Decimal::add($sum, $r['difference']), '0');
            }
        }
        unset($total);
        $statuses = array_column($rows, 'status');
        $status = ! $rows ? 'unknown' : (count(array_unique($statuses)) === 1 ? $statuses[0] : 'partial');
        $result = [
            'synthetic' => true, 'status' => $status, 'persisted' => false, 'rows' => $rows, 'totals' => $totals,
            'limits' => $this->limits($selected, $summary, $rows, $totals),
            'credits' => $this->credits($selected, $from, $until),
            'alerts' => ['delivery' => 'disabled', 'count' => DB::table('mida_finance_alerts')->where('from', $from)->where('until', $until)->count()],
        ];
        $result['persisted'] = DB::table('mida_finance_reconciliations')->where('input_hash', $hash)->exists();
        if (! $result['persisted'] && in_array($status, ['matched', 'difference', 'partial'])) {
            $result['status'] = 'pending';
        }

        return ['input_hash' => $hash, 'result' => $result, 'records' => $selected, 'computed_status' => $status];
    }

    public function reconcile(array $summary): array
    {
        return DB::transaction(function () use ($summary) {
            $preview = $this->preview($summary);
            $result = $preview['result'];
            $result['persisted'] = true;
            $result['status'] = $preview['computed_status'];
            $applicable = $this->applicableLimits($preview['records'], $summary);
            foreach ($result['limits'] as $index => $evaluation) {
                if (! in_array($evaluation['status'], ['near', 'reached', 'exceeded'])) {
                    continue;
                }
                $limit = $applicable[$index];
                // The evaluated month, not the limit's own period: a standing limit spans many months (LF-1922).
                $eventHash = hash('sha256', json_encode([$limit->identity_hash, $limit->version, $summary['from'], $summary['until'], $limit->currency, $evaluation['basis'], $evaluation['status']], JSON_THROW_ON_ERROR));
                DB::table('mida_finance_alerts')->insertOrIgnore([
                    'event_hash' => $eventHash, 'input_hash' => $preview['input_hash'], 'limit_identity' => $limit->identity_hash,
                    'limit_version' => $limit->version, 'from' => $summary['from'], 'until' => $summary['until'],
                    'currency' => $limit->currency, 'basis' => $evaluation['basis'], 'status' => $evaluation['status'],
                    'evaluation' => json_encode($evaluation, JSON_THROW_ON_ERROR), 'delivery' => 'disabled',
                ]);
            }
            $result['alerts']['count'] = DB::table('mida_finance_alerts')->where('from', $summary['from'])->where('until', $summary['until'])->count();
            DB::table('mida_finance_reconciliations')->insertOrIgnore([
                'input_hash' => $preview['input_hash'], 'from' => $summary['from'], 'until' => $summary['until'],
                'result' => json_encode($result, JSON_THROW_ON_ERROR),
            ]);

            return $result;
        });
    }

    private function records(): array
    {
        $latest = DB::table('mida_finance_records')->selectRaw('identity_hash, MAX(version) AS version')->groupBy('identity_hash');
        return DB::table('mida_finance_records AS records')->joinSub($latest, 'latest', fn ($join) => $join->on('records.identity_hash', '=', 'latest.identity_hash')->on('records.version', '=', 'latest.version'))
            ->select('records.*')->orderBy('records.identity_hash')->get()->map(function ($r) {
                $r->payload = json_decode($r->payload, true, flags: JSON_THROW_ON_ERROR);
                return $r;
            })->all();
    }

    /** Read-only, bounded history without import, meeting or recipient identities. */
    public function history(string $from, string $until): array
    {
        $calculations = DB::table('mida_finance_reconciliations')->where('from', $from)->where('until', $until)
            ->orderByDesc('id')->limit(20)->get()->map(function ($row) {
                $result = json_decode($row->result, true, flags: JSON_THROW_ON_ERROR);
                return ['calculated_at' => $row->created_at, 'status' => $result['status'], 'totals' => $result['totals']];
            })->all();
        $alerts = DB::table('mida_finance_alerts AS alerts')
            ->where('alerts.from', $from)->where('alerts.until', $until)->orderByDesc('alerts.id')->limit(20)
            ->select('alerts.created_at', 'alerts.currency', 'alerts.basis', 'alerts.status', 'alerts.delivery', 'alerts.evaluation')
            ->selectSub(DB::table('mida_finance_alert_attempts')->selectRaw('COUNT(*)')
                ->whereColumn('mida_finance_alert_attempts.event_hash', 'alerts.event_hash'), 'count')
            ->get()->map(fn ($row) => [
                'created_at' => $row->created_at, 'currency' => $row->currency, 'basis' => $row->basis,
                'status' => $row->status, 'delivery' => $row->delivery, 'attempts' => (int) ($row->count ?? 0),
                ...array_intersect_key(json_decode($row->evaluation, true, flags: JSON_THROW_ON_ERROR), array_flip(['amount', 'threshold', 'incomplete'])),
            ])->all();

        return ['calculations' => $calculations, 'alerts' => $alerts, 'limit' => 20];
    }

    private function hasUnknown(array $summary, ?string $provider, ?string $service, ?string $currency): bool
    {
        if ($summary['incomplete']) {
            return true;
        }
        foreach ($summary['unknown'] as $item) {
            $m = $item['measurement'] ?? [];
            if (($provider === null || empty($m['provider']) || $m['provider'] === $provider)
                && ($service === null || empty($m['service']) || $m['service'] === $service)
                && ($currency === null || empty($m['currency']) || $m['currency'] === $currency)) {
                return true;
            }
        }
        return false;
    }

    private function key(string $provider, string $account, string $service, ?string $currency, string $from, string $until): string
    {
        return json_encode([$provider, $account, $service, $currency, $from, $until], JSON_THROW_ON_ERROR);
    }

    private function group(string $provider, string $account, string $service, ?string $currency, string $from, string $until): array
    {
        return compact('provider', 'account', 'service', 'currency', 'from', 'until') + ['estimated' => null, 'invoiced' => null, 'quantities' => [], 'reports' => [], 'reasons' => []];
    }

    private function quantity(array $quantities, string $unit): ?string
    {
        if (isset($quantities[$unit])) {
            return $quantities[$unit];
        }
        if ($unit === 'hour' && isset($quantities['second'])) {
            return BigDecimal::of($quantities['second'])->dividedBy('3600', 12, \Brick\Math\RoundingMode::DOWN)->__toString();
        }
        if ($unit === 'second' && isset($quantities['hour'])) {
            return Decimal::mul($quantities['hour'], '3600');
        }
        return null;
    }

    /**
     * Limits for this period: imported ones for exactly this month, plus the screen's standing limit
     * (LF-1922) set most recently at or before this month. Earlier months keep the limit they had.
     */
    private function applicableLimits(array $records, array $summary): array
    {
        $exact = array_filter($records, fn ($r) => $r->kind === 'limit' && $r->from === $summary['from'] && $r->until === $summary['until']);
        $standing = array_filter($records, fn ($r) => $r->kind === 'limit' && $r->until === MonthlyLimitSettings::OPEN_UNTIL && $r->from <= $summary['from']);
        usort($standing, fn ($a, $b) => strcmp($b->from, $a->from));

        return array_values([...$exact, ...array_slice($standing, 0, 1)]);
    }

    private function limits(array $records, array $summary, array $rows, array $totals): array
    {
        $evaluations = [];
        foreach ($this->applicableLimits($records, $summary) as $limit) {
            $basis = $limit->payload['basis'];
            $amount = $totals[$limit->currency][$basis] ?? null;
            $scopedRows = array_values(array_filter($rows, fn ($r) => $r['currency'] === $limit->currency && ! in_array('account_scope_unmapped', $r['reasons'])));
            $incomplete = $basis === 'estimated' ? $this->hasUnknown($summary, null, null, $limit->currency)
                : (bool) array_filter($scopedRows, fn ($r) => $r['invoiced'] === null || array_intersect($r['reasons'], ['period_mismatch', 'incomplete_invoice']));
            if ($basis === 'invoiced') {
                $amount = null;
                foreach ($scopedRows as $row) {
                    if ($row['from'] === $limit->from && $row['until'] === $limit->until && $row['invoiced'] !== null) {
                        $amount = Decimal::add($amount ?? '0', $row['invoiced']);
                    }
                }
            }
            if ($limit->account !== 'mida-meetings' || $limit->service !== '*' || $limit->provider !== '*') {
                $amount = null; // Account-wide limits only until scope rules are approved.
                $incomplete = true;
            }
            $comparison = $amount === null ? null : Decimal::cmp($amount, $limit->payload['threshold']);
            // LF-1922: 80% early warning. A known amount is a lower bound, so «near» holds even when the base is incomplete.
            $near = $comparison !== null && $comparison < 0 && Decimal::cmp($amount, Decimal::mul($limit->payload['threshold'], '0.8')) >= 0;
            $status = $comparison === null ? 'indeterminate' : ($comparison >= 0 ? ($comparison === 0 ? 'reached' : 'exceeded') : ($near ? 'near' : ($incomplete ? 'indeterminate' : 'below')));
            $evaluations[] = ['currency' => $limit->currency, 'basis' => $basis, 'threshold' => $limit->payload['threshold'],
                'amount' => $amount, 'status' => $status, 'incomplete' => $incomplete || $amount === null, 'delivery' => 'disabled',
                'source' => $limit->until === MonthlyLimitSettings::OPEN_UNTIL ? 'screen' : 'import'];
        }
        return $evaluations;
    }

    private function credits(array $records, string $from, string $until): array
    {
        $credits = [];
        foreach ($records as $credit) {
            if ($credit->kind !== 'credit') {
                continue;
            }
            $p = $credit->payload;
            $durations = ['observed' => null, 'billable' => null, 'billed' => null, 'estimated' => null, 'eligible' => null];
            $missing = [];
            $found = false;
            $reports = 0;
            foreach ($records as $usage) {
                if ($usage->kind !== 'usage' || $usage->provider !== $credit->provider || $usage->account !== $credit->account || $usage->service !== $credit->service
                    || $usage->from !== $from || $usage->until !== $until) {
                    continue;
                }
                $found = true;
                $reports++;
                foreach ($durations as $field => $value) {
                    $converted = isset($usage->payload[$field]) ? $this->quantity([$usage->payload['unit'] => $usage->payload[$field]], $p['unit']) : null;
                    if ($converted === null || ! $usage->payload['complete']) {
                        $missing[$field] = true;
                    } else {
                        $durations[$field] = Decimal::add($value ?? '0', $converted);
                    }
                }
            }
            foreach (array_keys($missing) as $field) {
                $durations[$field] = null;
            }
            if ($reports > 1) {
                $durations = array_fill_keys(array_keys($durations), null);
            }
            $available = $p['balance_status'] === 'synthetic_confirmed' && $credit->from === $from && $credit->until === $until;
            $remaining = $available && $found && $durations['eligible'] !== null ? Decimal::add($p['balance'], Decimal::mul($durations['eligible'], '-1')) : null;
            $overage = $remaining === null ? null : (Decimal::cmp($remaining, '0') < 0 ? Decimal::mul($remaining, '-1') : '0');
            if ($remaining !== null && Decimal::cmp($remaining, '0') < 0) {
                $remaining = '0';
            }
            $credits[] = [
                'provider' => $credit->provider, 'service' => $credit->service, 'from' => $credit->from, 'until' => $credit->until,
                'unit' => $p['unit'], 'granted' => $p['granted'] ?? null, 'balance' => $available ? $p['balance'] : null,
                'balance_status' => $available ? 'synthetic_confirmed' : 'unavailable', 'conditions' => $p['conditions'],
                ...$durations, 'remaining' => $remaining, 'pay_as_you_go' => $overage,
            ];
        }
        return $credits;
    }
}
