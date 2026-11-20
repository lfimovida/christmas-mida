<?php

namespace App\Services\MidaMeet\Finance;

final class QuoteEngine
{
    /** Explicit allocation: a measurement belonging to another meeting stays unknown. */
    public function meeting(string $meetingId, array $measurements, array $tariffs): array
    {
        if (trim($meetingId) === '') {
            throw new \InvalidArgumentException('Meeting identity is required');
        }
        $selected = [];
        $unknown = [];
        foreach ($measurements as $measurement) {
            if (($measurement['meeting_id'] ?? null) !== $meetingId) {
                $unknown[] = ['reason' => 'meeting_mismatch'];

                continue;
            }
            $selected[] = $measurement;
        }
        $result = $this->quote($selected, $tariffs);
        if ($unknown) {
            $result['unknown'] = [...$result['unknown'], ...$unknown];
            $result['status'] = $result['lines'] ? 'partial' : 'unknown';
            $result['cost_status'] = $result['status'];
        }

        return ['meeting_id' => $meetingId, ...$result];
    }

    /** @param list<array> $measurements @param list<Tariff> $tariffs */
    public function quote(array $measurements, array $tariffs): array
    {
        if ($measurements === []) {
            return ['status' => 'unknown', 'cost_status' => 'unknown', 'lines' => [], 'unknown' => [['reason' => 'no_measurements']], 'totals' => []];
        }
        $tariffs = array_map(fn ($t) => $t instanceof Tariff ? $t : Tariff::fromSnapshot($t), $tariffs);
        $scales = [];
        foreach ($tariffs as $tariff) {
            if (isset($scales[$tariff->currency]) && $scales[$tariff->currency] !== $tariff->moneyScale) {
                throw new \InvalidArgumentException('Conflicting currency precision');
            }
            $scales[$tariff->currency] = $tariff->moneyScale;
        }
        $lines = [];
        $unknown = [];
        $totals = [];
        foreach ($measurements as $measurement) {
            $quantity = $measurement['quantity'] ?? null;
            if (($measurement['complete'] ?? true) === false || ! is_string($quantity) || ! preg_match('/^\d+(?:\.\d+)?$/D', $quantity)
                || ! is_string($measurement['unit'] ?? null) || $measurement['unit'] === '') {
                $unknown[] = ['measurement' => $measurement, 'reason' => 'missing_or_invalid_quantity'];

                continue;
            }
            $matches = array_values(array_filter($tariffs, fn (Tariff $t) => $t->appliesTo($measurement) && self::compatible($measurement['unit'] ?? $t->unit, $t->unit)));
            if (count($matches) !== 1) {
                $unknown[] = ['measurement' => $measurement, 'reason' => count($matches) ? 'ambiguous_tariff' : 'missing_tariff'];

                continue;
            }
            $tariff = $matches[0];
            $divisor = self::divisor($measurement['unit'] ?? $tariff->unit, $tariff->unit);
            // Multiply before division/rounding, keeping high-precision quantities exact.
            $amount = \Brick\Math\BigDecimal::of($quantity)->multipliedBy($tariff->price)->dividedBy($divisor, $tariff->moneyScale, \Brick\Math\RoundingMode::HALF_UP)->__toString();
            $quantity = self::billableQuantity($quantity, $measurement['unit'] ?? $tariff->unit, $tariff->unit);
            $line = ['measurement' => $measurement, 'quantity' => $quantity, 'amount' => $amount,
                'currency' => $tariff->currency, 'estimated' => (bool) ($measurement['estimated'] ?? false),
                'usage_kind' => ($measurement['estimated'] ?? false) ? 'estimated' : 'measured', 'cost_status' => 'estimated',
                'tariff' => $tariff->snapshot()];
            $lines[] = $line;
            $totals[$tariff->currency] = Decimal::money(Decimal::add($totals[$tariff->currency] ?? '0', $amount), $tariff->moneyScale);
        }

        return ['status' => $unknown ? ($lines ? 'partial' : 'unknown') : 'known', 'cost_status' => $unknown ? ($lines ? 'partial' : 'unknown') : 'estimated', 'lines' => $lines, 'unknown' => $unknown, 'totals' => $totals];
    }

    public function period(array $measurements, array $tariffs, ?string $from = null, ?string $until = null): array
    {
        if (($from === null) !== ($until === null)) {
            throw new \InvalidArgumentException('Both period bounds are required');
        }
        if ($from !== null) {
            $start = Tariff::date($from);
            $end = Tariff::date($until);
            if ($end <= $start) {
                throw new \InvalidArgumentException('Invalid period');
            }
            $selected = [];
            $unknown = [];
            foreach ($measurements as $measurement) {
                try {
                    $at = Tariff::date($measurement['at'] ?? $measurement['from'] ?? '');
                    $last = isset($measurement['until']) ? Tariff::date($measurement['until']) : $at;
                } catch (\Exception) {
                    $unknown[] = ['measurement' => $measurement, 'reason' => 'unknown_period'];

                    continue;
                }
                if ($last < $start || $at >= $end || (isset($measurement['until']) && $last == $start)) {
                    continue;
                }
                if ($at < $start || $last > $end) {
                    $unknown[] = ['measurement' => $measurement, 'reason' => 'unsegmented_period'];

                    continue;
                }
                $selected[] = $measurement;
            }
            $result = $this->quote($selected, $tariffs);
            if ($unknown) {
                $result['unknown'] = [...$result['unknown'], ...$unknown];
                $result['status'] = $result['lines'] ? 'partial' : 'unknown';
                $result['cost_status'] = $result['status'];
            }

            return $result;
        }

        return $this->quote($measurements, $tariffs);
    }

    public function replay(array $quote): array
    {
        $result = ['status' => $quote['status'] ?? 'unknown', 'cost_status' => $quote['cost_status'] ?? 'unknown', 'lines' => [], 'unknown' => $quote['unknown'] ?? [], 'totals' => []];
        foreach ($quote['lines'] ?? [] as $line) {
            $one = $this->quote([$line['measurement']], [Tariff::fromSnapshot($line['tariff'])]);
            $result['lines'] = [...$result['lines'], ...$one['lines']];
            $result['unknown'] = [...$result['unknown'], ...$one['unknown']];
            foreach ($one['totals'] as $currency => $amount) {
                $result['totals'][$currency] = Decimal::money(Decimal::add($result['totals'][$currency] ?? '0', $amount), $one['lines'][0]['tariff']['moneyScale']);
            }
        }
        if ($result['unknown']) {
            $result['status'] = $result['lines'] ? 'partial' : 'unknown';
            $result['cost_status'] = $result['status'];
        }

        return $result;
    }

    /**
     * Measured unit : billed unit => divisor. LF-1919 — gpt-realtime bills text and
     * audio tokens (input, cached input, output) at different prices, so each has
     * its own unit (MidaMeetTariffSeeder::realtimeTariffs).
     */
    private const DIVISORS = [
        'second:hour' => '3600', 'character:million_character' => '1000000', 'token:million_token' => '1000000',
        'input_token:million_input_token' => '1000000', 'output_token:million_output_token' => '1000000',
        'text_input_token:million_text_input_token' => '1000000', 'text_cached_input_token:million_text_cached_input_token' => '1000000',
        'text_output_token:million_text_output_token' => '1000000', 'audio_input_token:million_audio_input_token' => '1000000',
        'audio_cached_input_token:million_audio_cached_input_token' => '1000000', 'audio_output_token:million_audio_output_token' => '1000000',
    ];

    private static function billableQuantity(string $quantity, string $input, string $billing): string
    {
        if ($input === $billing) {
            return $quantity;
        }
        $divisors = self::DIVISORS;
        $key = $input.':'.$billing;
        if (! isset($divisors[$key])) {
            return $quantity;
        }

        return \Brick\Math\BigDecimal::of($quantity)->dividedBy($divisors[$key], 12, \Brick\Math\RoundingMode::DOWN)->__toString();
    }

    private static function divisor(string $input, string $billing): string
    {
        return self::DIVISORS[$input.':'.$billing] ?? '1';
    }

    public static function compatible(string $input, string $billing): bool
    {
        return $input === $billing || isset(self::DIVISORS[$input.':'.$billing]);
    }

    public function reconcile(array $quote, string $invoiceAmount, string $currency): array
    {
        if (! preg_match('/^[A-Z]{3}$/D', $currency) || ! preg_match('/^\d+(?:\.\d+)?$/D', $invoiceAmount)) {
            throw new \InvalidArgumentException('Invalid synthetic invoice');
        }
        $estimated = $quote['totals'][$currency] ?? null;
        if ($estimated === null || ($quote['unknown'] ?? [])) {
            return ['status' => 'unknown', 'currency' => $currency, 'estimated' => $estimated, 'invoiced' => $invoiceAmount, 'difference' => null, 'unallocated' => true];
        }
        $scale = 2;
        foreach ($quote['lines'] ?? [] as $line) {
            if ($line['currency'] === $currency) {
                $scale = $line['tariff']['moneyScale'] ?? 2;
                break;
            }
        }
        $difference = Decimal::money(Decimal::add($invoiceAmount, Decimal::mul($estimated, '-1')), $scale);

        return ['status' => Decimal::cmp($difference, '0', 2) === 0 ? 'matched' : 'difference', 'currency' => $currency, 'estimated' => $estimated, 'invoiced' => $invoiceAmount, 'difference' => $difference, 'unallocated' => false];
    }
}
