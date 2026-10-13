<?php

namespace App\Services\MidaMeet\Finance;

use App\Models\MidaMeeting;
use App\Models\MidaMeetingQuote;
use Illuminate\Database\Eloquent\Builder;

final class FinancialSummary
{
    /** Public financial totals: whitelist fields and group away all meeting identities. */
    public function aggregate(array $summary): array
    {
        $lines = [];
        $unknown = [];
        foreach ($summary['lines'] as $line) {
            $measurement = array_intersect_key($line['measurement'], array_flip(['provider', 'service', 'unit']));
            $key = json_encode([$measurement, $line['currency'], $line['cost_status']], JSON_THROW_ON_ERROR);
            $group = $lines[$key] ?? [
                'measurement' => $measurement, 'quantity' => '0', 'amount' => '0',
                'currency' => $line['currency'], 'cost_status' => $line['cost_status'],
            ];
            $group['quantity'] = Decimal::add($group['quantity'], $line['measurement']['quantity']);
            $group['amount'] = Decimal::money(Decimal::add($group['amount'], $line['amount']), $line['tariff']['moneyScale']);
            $lines[$key] = $group;
        }
        foreach ($summary['unknown'] as $item) {
            $measurement = array_intersect_key($item['measurement'] ?? [], array_flip(['provider', 'service', 'unit']));
            $key = json_encode([$measurement, $item['reason']], JSON_THROW_ON_ERROR);
            $group = $unknown[$key] ?? ['measurement' => $measurement, 'reason' => $item['reason'], 'count' => 0];
            $group['count'] += $item['meetings'] ?? 1;
            $unknown[$key] = $group;
        }

        return [
            'from' => $summary['from'], 'until' => $summary['until'],
            'lines' => array_values($lines), 'unknown' => array_values($unknown),
            'totals' => $summary['totals'], 'incomplete' => $summary['incomplete'], 'cost_status' => $summary['cost_status'],
        ];
    }

    public function meeting(MidaMeeting $meeting): array
    {
        $saved = app(MeetingFinance::class)->latest($meeting);

        return $saved ? $saved->quote : (new QuoteEngine)->meeting($meeting->uuid, [], []);
    }

    /** Only the latest cumulative quote of each visible meeting contributes. */
    public function month(Builder $visibleMeetings, string $month): array
    {
        $from = Tariff::date($month.'-01');
        $until = $from->modify('+1 month');

        return $this->range($visibleMeetings, $from->format('Y-m-d\TH:i:s\Z'), $until->format('Y-m-d\TH:i:s\Z'));
    }

    public function range(Builder $visibleMeetings, string $from, string $until): array
    {
        $scope = (clone $visibleMeetings)->reorder()->select('mida_meetings.id', 'mida_meetings.uuid', 'mida_meetings.generation');
        $latest = MidaMeetingQuote::query()
            ->joinSub($scope, 'visible', fn ($join) => $join->on('visible.id', '=', 'mida_meeting_quotes.meeting_id')
                ->on('visible.uuid', '=', 'mida_meeting_quotes.meeting_uuid')
                ->on('visible.generation', '=', 'mida_meeting_quotes.generation'))
            ->selectRaw('MAX(mida_meeting_quotes.id) AS latest_id')->groupBy('mida_meeting_quotes.meeting_id');
        $quotes = MidaMeetingQuote::query()->whereIn('id', $latest)->get()->pluck('quote')->all();
        $missing = (clone $scope)->whereNotExists(function ($query) {
            $query->selectRaw('1')->from('mida_meeting_quotes')
                ->whereColumn('meeting_id', 'mida_meetings.id')
                ->whereColumn('meeting_uuid', 'mida_meetings.uuid')
                ->whereColumn('generation', 'mida_meetings.generation');
        })->count();
        if ($missing) {
            $quotes[] = ['unknown' => [['reason' => 'missing_quote', 'meetings' => $missing]]];
        }

        return $this->period($quotes, $from, $until);
    }

    /** Reuse frozen tariffs, never today's catalogue, when assigning period costs. */
    public function period(array $quotes, string $from, string $until): array
    {
        $engine = new QuoteEngine;
        $engine->period([], [], $from, $until);
        $lines = [];
        $unknown = [];
        $totals = [];
        $scales = [];
        $incomplete = false;
        foreach ($quotes as $quote) {
            $incomplete = $incomplete || ($quote['incomplete'] ?? false);
            foreach ($quote['lines'] ?? [] as $line) {
                $result = $engine->period([$line['measurement']], [$line['tariff']], $from, $until);
                foreach ($result['unknown'] as $item) {
                    if ($item['reason'] !== 'no_measurements') {
                        $unknown[] = $item;
                    }
                }
                foreach ($result['lines'] as $item) {
                    $currency = $item['currency'];
                    $scale = $item['tariff']['moneyScale'];
                    if (isset($scales[$currency]) && $scales[$currency] !== $scale) {
                        $unknown[] = ['measurement' => $item['measurement'], 'reason' => 'conflicting_currency_precision'];

                        continue;
                    }
                    $scales[$currency] = $scale;
                    $lines[] = $item;
                    $totals[$currency] = Decimal::money(Decimal::add($totals[$currency] ?? '0', $item['amount']), $scale);
                }
            }
            foreach ($quote['unknown'] ?? [] as $item) {
                if (! isset($item['measurement'])) {
                    $unknown[] = $item;

                    continue;
                }
                $selection = $engine->period([$item['measurement']], [], $from, $until);
                if (array_column($selection['unknown'], 'reason') !== ['no_measurements']) {
                    $unknown[] = $item;
                }
            }
        }

        return [
            'from' => $from, 'until' => $until, 'lines' => $lines, 'unknown' => $unknown,
            'totals' => $totals, 'incomplete' => $incomplete,
            'cost_status' => $unknown || $incomplete ? ($lines ? 'partial' : 'unknown') : ($lines ? 'estimated' : 'unknown'),
        ];
    }
}
