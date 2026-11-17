<?php

namespace Tests\Unit\DynamicSettings;

use App\Services\DynamicSettings\DreProvider;
use App\Services\Mida\MidaDreFeedClient;
use App\Services\Mida\MidaDrePdfExtractor;
use Mockery;
use Tests\TestCase;

class DreProviderTest extends TestCase
{
    private function item(): array
    {
        return ['series' => 'I', 'document_title' => 'Lei fiscal', 'description' => 'Imposto municipal', 'official_url' => 'https://dre.test/a.pdf', 'official_identifier' => 'Lei 1/2026', 'published_at' => '2026-09-28', 'representation_type' => 'DRE_PDF', 'source_key' => 'a'];
    }

    public function test_fiscal_mentions_create_review_only_observations_with_evidence(): void
    {
        $result = (new DreProvider(Mockery::mock(MidaDreFeedClient::class), Mockery::mock(MidaDrePdfExtractor::class)))
            ->fromText($this->item(), 'O imposto municipal sobre as transmissões onerosas mantém-se em análise.', 'hash');
        $this->assertCount(1, $result);
        $this->assertSame('imt_hpp_continente', $result[0]['variable_key']);
        $this->assertNull($result[0]['value']);
        $this->assertSame('hash', $result[0]['metadata']['raw_hash']);
        $this->assertNull($result[0]['metadata']['effective_date']);
        $this->assertStringContainsString('transmissões', $result[0]['metadata']['evidence']);
    }

    public function test_noise_without_fiscal_mentions_creates_no_observation(): void
    {
        $result = (new DreProvider(Mockery::mock(MidaDreFeedClient::class), Mockery::mock(MidaDrePdfExtractor::class)))
            ->fromText($this->item(), 'Aviso sobre transporte IMT e serviços administrativos.', 'hash');
        $this->assertSame([], $result);
    }

    public function test_two_tax_mentions_are_preserved_independently(): void
    {
        $result = (new DreProvider(Mockery::mock(MidaDreFeedClient::class), Mockery::mock(MidaDrePdfExtractor::class)))
            ->fromText($this->item(), 'O imposto do selo e o imposto municipal sobre as transmissões onerosas são referidos.', 'hash');
        $this->assertSame(['imt_hpp_continente', 'selo'], array_column($result, 'variable_key'));
        $this->assertCount(2, $result);
    }

    public function test_empty_feed_produces_no_review(): void
    {
        $feed = Mockery::mock(MidaDreFeedClient::class);
        $feed->shouldReceive('fetch')->with(50)->once()->andReturn([]);
        $feed->shouldNotReceive('downloadPdf');
        $extractor = Mockery::mock(MidaDrePdfExtractor::class);
        $extractor->shouldNotReceive('extract');
        $this->assertSame([], iterator_to_array((new DreProvider($feed, $extractor))->observations()));
    }

    public function test_malformed_feed_failure_propagates_without_observation(): void
    {
        $feed = Mockery::mock(MidaDreFeedClient::class);
        $feed->shouldReceive('fetch')->with(50)->once()->andThrow(new \RuntimeException('Malformed feed'));
        $extractor = Mockery::mock(MidaDrePdfExtractor::class);
        $extractor->shouldNotReceive('extract');
        $this->expectException(\RuntimeException::class);
        iterator_to_array((new DreProvider($feed, $extractor))->observations());
    }
}
