<?php

namespace App\Services\DynamicSettings;

use Illuminate\Support\Facades\Http;

/** Read-only BPstat observations; callers decide whether to propose changes. */
class BpstatProvider
{
    private const META = 'https://bpstat.bportugal.pt/data/v1/series/';

    private const DATA = 'https://bpstat.bportugal.pt/data/v1/domains/22/datasets/2829cb9155cb4f6ba6906db6b204c4bc/';

    private const SERIES = ['rates.euribor_6m' => '13168438', 'rates.euribor_12m' => '13168437'];

    public function fetch(string $variableKey): ?array
    {
        $id = self::SERIES[$variableKey] ?? throw new \InvalidArgumentException("Unsupported BPstat variable: {$variableKey}");
        $metaResponse = $this->request(self::META, ['series_ids' => $id, 'lang' => 'PT']);
        $meta = $this->metadata($metaResponse, $id);
        $this->assertMetadata($meta, $id);

        $data = $this->request(self::DATA, ['series_ids' => $id, 'lang' => 'PT', 'decimal' => 'true', 'obs_last_n' => 3]);
        $observation = $this->latestObservation($data, $id, $meta);
        if ($observation === null) {
            return null;
        }
        [$date, $value] = $observation;
        if ($date > now('UTC')->toDateString()) {
            return null;
        }
        if (! is_numeric($value)) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_FLOAT);
        if ($number === false || ! is_finite((float) $number) || $number < -2 || $number > 15) {
            return null;
        }
        $formatted = number_format((float) $number, 4, '.', '');

        return [
            'provider' => 'bpstat', 'variable_key' => $variableKey, 'value' => $formatted,
            'unit' => 'percent', 'source_url' => 'https://bpstat.bportugal.pt/serie/'.$id,
            'source_identifier' => $id, 'reference_date' => $date, 'publication_date' => null,
            'fetched_at' => now('UTC')->toIso8601String(),
            'metadata' => ['label' => $meta['label'], 'domain' => 22,
                'dataset' => $meta['dataset_id'], 'endpoint' => self::DATA,
                'frequency' => 'monthly_average', 'precision' => 4,
                'source_updated_at' => $meta['obs_updated_at'] ?? null,
                'raw_hash' => hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))],
        ];
    }

    private function request(string $url, array $query): array
    {
        return $this->response(Http::withOptions(['allow_redirects' => false])->connectTimeout(5)->timeout(20)->get($url, $query));
    }

    private function response($response): array
    {
        if (! $response->successful()) {
            throw new \RuntimeException('BPstat request failed: '.$response->status());
        }
        $json = $response->json();
        if (! is_array($json)) {
            throw new \RuntimeException('BPstat returned invalid JSON');
        }

        return $json;
    }

    private function metadata(array $json, string $id): array
    {
        foreach ($json as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $id) {
                return $row;
            }
        }
        throw new \RuntimeException('BPstat metadata missing series '.$id);
    }

    private function assertMetadata(array $meta, string $id): void
    {
        $label = strtolower((string) ($meta['label'] ?? '').' '.($meta['description'] ?? ''));
        $dims = [];
        foreach ((array) ($meta['dimension_category'] ?? []) as $d) {
            $dims[(string) ($d['dimension_id'] ?? '')] = (string) ($d['category_id'] ?? '');
        }
        $maturity = $id === '13168438' ? '2751' : '2769';
        $expected = ['40' => '4264', '29' => '3610', '70' => '3327', '58' => '2996', '46' => $maturity];
        foreach ($expected as $key => $value) {
            if (($dims[$key] ?? null) !== $value) {
                throw new \RuntimeException('BPstat metadata validation failed for '.$id);
            }
        }
        if (! str_contains($label, 'euribor') || (string) ($meta['dataset_id'] ?? '') !== '2829cb9155cb4f6ba6906db6b204c4bc' || ! in_array(22, array_map('intval', (array) ($meta['domain_ids'] ?? [])), true)) {
            throw new \RuntimeException('BPstat metadata validation failed for '.$id);
        }
    }

    private function latestObservation(array $json, string $id, array $meta): ?array
    {
        if (($json['version'] ?? null) !== '2.0' || ! is_array($json['id'] ?? null)
            || ! is_array($json['size'] ?? null) || ! is_array($json['extension']['series'] ?? null)) {
            return null;
        }
        if (count($json['extension']['series']) !== 1 || (string) ($json['extension']['series'][0]['id'] ?? '') !== $id) {
            return null;
        }
        $refs = $json['dimension']['reference_date']['category']['index'] ?? null;
        $values = $json['value'] ?? null;
        if (! is_array($refs) || $refs === [] || ! is_array($values)
            || count($json['id']) !== count($json['size'])
            || count($json['id']) !== count($meta['dimension_category']) + 1
            || count(array_unique($json['id'])) !== count($json['id'])) {
            return null;
        }
        $timePosition = array_search('reference_date', $json['id'], true);
        if ($timePosition === false || $json['size'][$timePosition] !== count($refs)) {
            return null;
        }
        foreach ($meta['dimension_category'] as $dimension) {
            $dimensionId = (string) $dimension['dimension_id'];
            $position = array_search($dimensionId, $json['id'], true);
            $categories = $json['dimension'][$dimensionId]['category']['index'] ?? null;
            if ($position === false || $json['size'][$position] !== 1 || ! is_array($categories) || count($categories) !== 1) {
                return null;
            }
            $categoryId = array_is_list($categories) ? $categories[0] : array_key_first($categories);
            if ((string) $categoryId !== (string) $dimension['category_id']) {
                return null;
            }
        }
        if (array_is_list($refs)) {
            if (count(array_unique($refs)) !== count($refs)) {
                return null;
            }
            $refs = array_flip($refs);
        }
        $indices = [];
        foreach ($refs as $date => $index) {
            if (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
                || ! is_int($index) || $index < 0 || $index >= count($refs)) {
                return null;
            }
            $indices[] = $index;
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));
            if (! $parsed || $parsed->format('Y-m-d') !== $date || $parsed->format('Y-m-t') !== $date) {
                return null;
            }
        }
        if (count(array_unique($indices)) !== count($refs)) {
            return null;
        }
        krsort($refs);
        $latest = array_key_first($refs);

        return [$latest, $values[$refs[$latest]] ?? null];
    }
}
