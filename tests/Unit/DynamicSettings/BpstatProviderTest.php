<?php

namespace Tests\Unit\DynamicSettings;

use App\Services\DynamicSettings\BpstatProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BpstatProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\Carbon::parse('2026-09-28T12:00:00Z'));
        Http::preventStrayRequests();
    }

    private function fixture(string $name): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/bpstat/'.$name.'.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    private function fake(?array $dataset = null, ?array $metadata = null): void
    {
        Http::fake([
            '*series/*' => Http::response($metadata ?? $this->fixture('metadata')),
            '*domains/*' => Http::response($dataset ?? $this->fixture('13168438')),
        ]);
    }

    #[DataProvider('officialSeries')]
    public function test_official_fixtures_parse_both_series_and_preserve_units_dates_and_precision(string $key, string $id, string $value): void
    {
        $this->fake($this->fixture($id));
        $result = (new BpstatProvider)->fetch($key);
        $this->assertSame($value, $result['value']);
        $this->assertSame('percent', $result['unit']);
        $this->assertSame('2026-08-31', $result['reference_date']);
        $this->assertNull($result['publication_date']);
        $this->assertSame('2026-09-02T16:00:00Z', $result['metadata']['source_updated_at']);
        $this->assertSame('https://bpstat.bportugal.pt/serie/'.$id, $result['source_url']);
    }

    public static function officialSeries(): array
    {
        return [['rates.euribor_6m', '13168438', '2.7133'], ['rates.euribor_12m', '13168437', '2.9537']];
    }

    #[DataProvider('invalidValues')]
    public function test_invalid_or_missing_latest_values_do_not_fall_back(mixed $value): void
    {
        $data = $this->fixture('13168438');
        $data['value'][2] = $value;
        $this->fake($data);
        $this->assertNull((new BpstatProvider)->fetch('rates.euribor_6m'));
    }

    public static function invalidValues(): array
    {
        return [[null], [-2.01], [15.01], ['garbage'], ['NaN'], [true], ['2,85']];
    }

    public function test_sparse_values_and_dictionary_indices_support_negative_percentages(): void
    {
        $data = $this->fixture('13168438');
        $data['value'] = [2 => '-0.1234'];
        $data['dimension']['reference_date']['category']['index'] = ['2026-06-30' => 0, '2026-07-31' => 1, '2026-08-31' => 2];
        $this->fake($data);
        $this->assertSame('-0.1234', (new BpstatProvider)->fetch('rates.euribor_6m')['value']);
    }

    #[DataProvider('invalidDatasets')]
    public function test_invalid_dataset_contract_fails_closed(string $field, mixed $value): void
    {
        $data = $this->fixture('13168438');
        data_set($data, $field, $value);
        $this->fake($data);
        $this->assertNull((new BpstatProvider)->fetch('rates.euribor_6m'));
    }

    public static function invalidDatasets(): array
    {
        return [
            ['version', '1.0'], ['value', 'garbage'], ['extension.series.0.id', 13168437],
            ['dimension.70.category.index', ['wrong-unit']],
            ['dimension.40.category.index', ['wrong-frequency']],
            ['dimension.46.category.index', ['2769']], ['size.0', 2],
            ['dimension.reference_date.category.index.2', '2026-08-30'],
            ['dimension.reference_date.category.index.2', '2026-02-30'],
            ['dimension.reference_date.category.index.2', '2026-12-31'],
        ];
    }

    #[DataProvider('invalidMetadata')]
    public function test_wrong_metadata_is_rejected_before_data_fetch(string $field, mixed $value): void
    {
        $metadata = $this->fixture('metadata');
        $row = array_search(13168438, array_column($metadata, 'id'), true);
        data_set($metadata[$row], $field, $value);
        $this->fake(null, $metadata);
        $this->expectException(\RuntimeException::class);
        try {
            (new BpstatProvider)->fetch('rates.euribor_6m');
        } finally {
            Http::assertSentCount(1);
        }
    }

    public static function invalidMetadata(): array
    {
        return [['id', 999], ['dataset_id', 'wrong'], ['domain_ids', [999]], ['dimension_category', []]];
    }

    public function test_malformed_json_is_rejected(): void
    {
        Http::fake(['*' => Http::response('{invalid-json')]);
        $this->expectException(\RuntimeException::class);
        (new BpstatProvider)->fetch('rates.euribor_6m');
    }

    public function test_http_rate_limit_is_not_retried_immediately(): void
    {
        Http::fake(['*' => Http::response([], 429)]);
        $this->expectException(\RuntimeException::class);
        try {
            (new BpstatProvider)->fetch('rates.euribor_6m');
        } finally {
            Http::assertSentCount(1);
        }
    }

    public function test_timeout_propagates_without_an_observation(): void
    {
        Http::fake(fn () => throw new ConnectionException('timeout'));
        $this->expectException(ConnectionException::class);
        (new BpstatProvider)->fetch('rates.euribor_6m');
    }

    public function test_unconfigured_series_is_not_requested(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new BpstatProvider)->fetch('rates.euribor_3m');
    }
}
