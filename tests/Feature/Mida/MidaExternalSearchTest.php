<?php

namespace Tests\Feature\Mida;

use App\Models\MidaExternalDocument;
use App\Services\Mida\MidaEmbedder;
use App\Services\Mida\MidaExternalSearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class MidaExternalSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_is_source_scoped_and_returns_complete_provenance(): void
    {
        $asf = $this->document('asf', 'Norma ASF', 'https://www.asf.com.pt/documents/a.pdf', [1.0, 0.0]);
        $this->document('impic', 'Orientação IMPIC', 'https://www.impic.pt/a.pdf', [1.0, 0.0]);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embedOne')->once()->andReturn([1.0, 0.0]);

        $results = (new MidaExternalSearchService($embedder))->search('asf', 'distribuição de seguros', 5, 0.1);

        $this->assertCount(1, $results);
        $this->assertSame('Norma ASF', $results[0]['title']);
        $this->assertSame($asf->institution, $results[0]['institution']);
        $this->assertSame('2025-05-27', $results[0]['published_at']);
        $this->assertSame($asf->official_url, $results[0]['official_url']);
        $this->assertSame('Norma Regulamentar n.º 4/2025-R', $results[0]['official_identifier']);
        $this->assertStringContainsString('conteúdo regulatório', $results[0]['excerpt']);
    }

    private function document(string $source, string $title, string $url, array $embedding): MidaExternalDocument
    {
        $document = MidaExternalDocument::create([
            'source' => $source,
            'source_key' => hash('sha256', $url),
            'institution' => $source === 'asf' ? 'Autoridade de Supervisão de Seguros e Fundos de Pensões' : 'IMPIC',
            'official_url' => $url,
            'title' => $title,
            'published_at' => '2025-05-27',
            'document_type' => 'Norma Regulamentar',
            'official_identifier' => 'Norma Regulamentar n.º 4/2025-R',
            'checksum' => str_repeat('a', 64),
            'chunk_count' => 1,
        ]);
        $document->chunks()->create([
            'chunk_index' => 0,
            'content' => 'Excerto com conteúdo regulatório oficial e proveniência.',
            'token_estimate' => 12,
            'embedding' => $embedding,
        ]);

        return $document;
    }
}
