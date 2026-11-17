<?php

namespace App\Services\MidaMeet\Finance;

use App\Models\MidaMeeting;
use App\Models\MidaMeetingQuote;
use App\Models\MidaTariff;
use App\Services\MidaMeet\MeetingLock;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Log;

final class MeetingFinance
{
    public static function provision(Tariff $tariff): MidaTariff
    {
        $attributes = [
            'provider' => $tariff->provider, 'service' => $tariff->service, 'model' => $tariff->model,
            'unit' => $tariff->unit, 'currency' => $tariff->currency, 'price' => $tariff->price,
            'effective_from' => $tariff->effectiveFrom, 'effective_until' => $tariff->effectiveUntil,
            'provenance' => $tariff->provenance, 'version' => $tariff->version, 'money_scale' => $tariff->moneyScale,
        ];
        $key = array_intersect_key($attributes, array_flip(['provider', 'service', 'model', 'unit', 'currency', 'version']));
        $saved = MidaTariff::firstOrCreate($key, $attributes);
        $existing = $saved->tariff();
        $date = fn ($value) => $value === null ? null : Tariff::date($value)->format('Y-m-d\TH:i:s.u\Z');
        if (BigDecimal::of($existing->price)->compareTo($tariff->price) !== 0 || $date($existing->effectiveFrom) !== $date($tariff->effectiveFrom)
            || $date($existing->effectiveUntil) !== $date($tariff->effectiveUntil)
            || $existing->provenance !== $tariff->provenance || $existing->moneyScale !== $tariff->moneyScale) {
            throw new \InvalidArgumentException('Conflicting immutable tariff version');
        }

        return $saved;
    }

    public static function captureSafely(MidaMeeting $meeting): void
    {
        try {
            app(self::class)->capture($meeting);
        } catch (\Throwable) {
            // Usage is already durable; sync can retry without interrupting the meeting.
            Log::warning('Mida financial snapshot pending', ['meeting_id' => $meeting->id]);
        }
    }

    public function capture(MidaMeeting $meeting): ?MidaMeetingQuote
    {
        return MeetingLock::run($meeting->id, function () use ($meeting): ?MidaMeetingQuote {
            $locked = $meeting->fresh();
            if (! $locked || $locked->data_purged_at) {
                return null;
            }
            if ($locked->generation !== $meeting->generation) {
                throw new \InvalidArgumentException('Financial generation mismatch');
            }
            $usage = $locked->usage ?? [];
            if (isset($usage['session']) && $usage['session'] !== $locked->generation) {
                throw new \InvalidArgumentException('Financial session mismatch');
            }
            $hash = hash('sha256', json_encode([$usage, $this->recallPeriod($locked)], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $tariffs = MidaTariff::query()->orderBy('id')->get()->map(fn ($t) => $t->tariff())->all();
            $tariffHash = hash('sha256', json_encode(array_map(fn ($tariff) => $tariff->snapshot(), $tariffs), JSON_THROW_ON_ERROR));
            $existing = MidaMeetingQuote::where('meeting_id', $locked->id)->where('generation', $locked->generation)->where('usage_hash', $hash)->where('tariff_hash', $tariffHash)->first();
            if ($existing) {
                return $existing;
            }
            $measurements = $this->measurements($locked);
            $previous = $this->latest($locked) ?? MidaMeetingQuote::where('meeting_id', $locked->id)->where('meeting_uuid', $locked->uuid)->latest('id')->first();
            $engine = new QuoteEngine;
            $lines = [];
            $unknown = [];
            foreach ($measurements as $measurement) {
                $frozen = null;
                foreach ($previous?->quote['lines'] ?? [] as $old) {
                    if ($this->identity($old['measurement']) === $this->identity($measurement)) {
                        $frozen = $old;
                        break;
                    }
                }
                if ($frozen) {
                    $measurement['currency'] = $frozen['currency'];
                    $catalogue = [Tariff::fromSnapshot($frozen['tariff'])];
                    // A cumulative interval crossing a price boundary cannot be allocated by guessing.
                    if (! $catalogue[0]->appliesTo($measurement)) {
                        $lines[] = $frozen;
                        $unknown[] = ['measurement' => $measurement, 'reason' => 'unsegmented_tariff_change'];

                        continue;
                    }
                } else {
                    $catalogue = $tariffs;
                    if (empty($measurement['currency'])) {
                        $currencies = [];
                        foreach ($catalogue as $tariff) {
                            if ($tariff->appliesTo([...$measurement, 'currency' => $tariff->currency])
                                && QuoteEngine::compatible($measurement['unit'] ?? '', $tariff->unit)) {
                                $currencies[$tariff->currency] = true;
                            }
                        }
                        if (count($currencies) === 1) {
                            $measurement['currency'] = array_key_first($currencies);
                        }
                    }
                }
                $catalogue = array_values(array_filter($catalogue, fn ($tariff) => $tariff->appliesTo($measurement)
                    && QuoteEngine::compatible($measurement['unit'] ?? '', $tariff->unit)));
                if (count($catalogue) > 1) {
                    $unknown[] = ['measurement' => $measurement, 'reason' => 'ambiguous_tariff'];

                    continue;
                }
                $result = $engine->meeting($locked->uuid, [$measurement], $catalogue);
                $lines = [...$lines, ...$result['lines']];
                $unknown = [...$unknown, ...$result['unknown']];
            }
            $quote = $engine->replay([
                'status' => $unknown ? ($lines ? 'partial' : 'unknown') : 'known',
                'cost_status' => $unknown ? ($lines ? 'partial' : 'unknown') : 'estimated',
                'lines' => $lines, 'unknown' => $unknown,
            ]);
            $quote['meeting_id'] = $locked->uuid;
            $quote['incomplete'] = (bool) ($usage['incomplete'] ?? false);
            if ($quote['incomplete']) {
                $quote['status'] = $lines ? 'partial' : 'unknown';
                $quote['cost_status'] = $quote['status'];
            }

            return MidaMeetingQuote::create([
                'meeting_id' => $locked->id, 'meeting_uuid' => $locked->uuid, 'generation' => $locked->generation,
                'usage_hash' => $hash, 'tariff_hash' => $tariffHash,
                'usage_revision' => collect($usage['sessions'] ?? [])->firstWhere('session', $locked->generation)['revision'] ?? $usage['revision'] ?? null,
                'status' => $quote['status'], 'cost_status' => $quote['cost_status'],
                'measurements' => $measurements, 'quote' => $quote,
            ]);
        });
    }

    public function latest(MidaMeeting $meeting): ?MidaMeetingQuote
    {
        return MidaMeetingQuote::where('meeting_id', $meeting->id)->where('meeting_uuid', $meeting->uuid)
            ->where('generation', $meeting->generation)->latest('id')->first();
    }

    private function identity(array $measurement): array
    {
        return array_map(fn ($key) => $measurement[$key] ?? null, ['meeting_id', 'generation', 'operation', 'component', 'provider', 'service', 'model', 'unit']);
    }

    private function recallPeriod(MidaMeeting $meeting): array
    {
        if (! $meeting->isFinished() || ! $meeting->started_at || ! $meeting->ended_at || $meeting->started_at >= $meeting->ended_at) {
            return [];
        }

        return ['from' => $meeting->started_at->copy()->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'until' => $meeting->ended_at->copy()->utc()->format('Y-m-d\TH:i:s.u\Z')];
    }

    private function measurements(MidaMeeting $meeting): array
    {
        $out = [];
        $sessions = (array) ($meeting->usage['sessions'] ?? []);
        $seenSessions = [];
        foreach ($sessions as $session) {
            if (! is_array($session)) {
                throw new \InvalidArgumentException('Invalid financial session');
            }
            $generation = $session['session'] ?? '__legacy';
            if (! is_string($generation) || $generation === '' || isset($seenSessions[$generation])) {
                throw new \InvalidArgumentException('Ambiguous financial session');
            }
            $seenSessions[$generation] = true;
            if ($generation === '__legacy') {
                $out[] = ['meeting_id' => $meeting->uuid, 'complete' => false, 'provenance' => 'ambiguous_legacy_session'];

                continue;
            }
            $seen = [];
            foreach ((array) ($session['operations'] ?? []) as $key => $data) {
                $service = $data['service'] ?? '';
                $seen[$service] = true;
                if (isset($data['input_tokens']) || isset($data['output_tokens'])) {
                    $seen['openai'] = true;
                }
                $fields = $service === 'tts' ? ['chars' => 'character'] : ($service === 'stt' ? ['seconds' => 'second'] : ($service === 'embeddings' ? ['input_tokens' => 'input_token'] : ['input_tokens' => 'input_token', 'output_tokens' => 'output_token']));
                foreach ($fields as $field => $unit) {
                    $quantity = isset($data[$field]) && is_numeric($data[$field]) && is_finite((float) $data[$field]) && $data[$field] >= 0
                        ? (string) BigDecimal::of((string) $data[$field]) : null;
                    $measurement = [
                        'meeting_id' => $meeting->uuid, 'generation' => $generation, 'operation' => $key,
                        'component' => $field, 'provider' => $data['provider'] ?? '', 'service' => $service,
                        'model' => $data['model'] ?? $data['deployment'] ?? '', 'unit' => $unit, 'quantity' => $quantity,
                        'currency' => $data['currency'] ?? '', 'estimated' => (bool) ($data['estimated'] ?? false),
                        'complete' => ! ($data['incomplete'] ?? false), 'provenance' => 'worker_usage_v'.($session['schema_version'] ?? 'legacy'),
                    ];
                    foreach (['at', 'from', 'until'] as $timestamp) {
                        if (isset($data[$timestamp])) {
                            $measurement[$timestamp] = $data[$timestamp];
                        }
                    }
                    if (isset($measurement['from'], $measurement['until']) && $measurement['from'] === $measurement['until']) {
                        $measurement['at'] = $measurement['from'];
                        unset($measurement['from'], $measurement['until']);
                    }
                    $out[] = $measurement;
                }
            }
            // Aggregate counters with no provider/model attribution cannot silently disappear.
            foreach (['stt_seconds' => 'stt', 'tts_chars' => 'tts', 'llm_tokens' => 'openai'] as $counter => $service) {
                if (! isset($seen[$service]) && (! isset($session[$counter]) || $session[$counter] > 0)) {
                    $out[] = ['meeting_id' => $meeting->uuid, 'generation' => $generation, 'service' => $service, 'component' => $counter, 'complete' => false];
                }
            }
            $out[] = [
                'meeting_id' => $meeting->uuid, 'generation' => $generation, 'operation' => 'recall', 'component' => 'recall_seconds',
                'provider' => 'recall', 'service' => 'bot', 'model' => $session['variant'] ?? '', 'unit' => 'second',
                'quantity' => isset($session['recall_seconds']) ? (string) $session['recall_seconds'] : null,
                'currency' => '', 'estimated' => true, 'complete' => ! in_array('recall_seconds', $session['unknown'] ?? []),
                'provenance' => 'worker_duration_estimate',
                ...($generation === $meeting->generation ? $this->recallPeriod($meeting) : []),
            ];
        }

        return $out ?: [['meeting_id' => $meeting->uuid, 'complete' => false, 'provenance' => 'no_identifiable_sessions']];
    }
}
