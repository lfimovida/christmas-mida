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

    /**
     * LF-1818 — «Circular 02/IMPIC/2020» answered with another year's circular:
     * the 2020 chunks never carry the year, so similarity alone ranks the newer
     * circulars first. A document named by its identifier now comes first.
     */
    public function test_a_document_named_by_its_identifier_comes_first_whatever_its_similarity(): void
    {
        $this->document('impic', 'Circular Informativa nº 02/IMPIC/2026/BCFT, de 1 de julho', 'https://www.impic.pt/c2026.pdf', [1.0, 0.0], 'Circular Informativa nº 02/IMPIC/2026/BCFT');
        $this->document('impic', 'Circular Informativa nº 02/IMPIC/2020', 'https://www.impic.pt/c2020.pdf', [0.0, 1.0], 'Circular Informativa nº 02/IMPIC/2020');
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embedOne')->andReturn([1.0, 0.0]);
        $service = new MidaExternalSearchService($embedder);

        $named = $service->search('impic', 'o que diz a Circular 02/IMPIC/2020?', 5, 0.25);
        $this->assertSame('https://www.impic.pt/c2020.pdf', $named[0]['official_url'], 'below min_score, still first');
        $this->assertCount(2, $named);

        $unnamed = $service->search('impic', 'comunicações do setor imobiliário', 5, 0.25);
        $this->assertSame(['https://www.impic.pt/c2026.pdf'], array_column($unnamed, 'official_url'), 'no identifier: similarity and min_score as before');
    }

    /** LF-101012 — «NR 4/2025-R» names a Norma Regulamentar as surely as its full title. */
    public function test_a_norm_named_by_nr_abbreviation_comes_first(): void
    {
        $this->document('asf', 'Norma Regulamentar n.º 6/2026-R', 'https://www.asf.com.pt/nr6.pdf', [1.0, 0.0], 'Norma Regulamentar n.º 6/2026-R');
        $this->document('asf', 'Norma Regulamentar n.º 4/2025-R', 'https://www.asf.com.pt/nr4.pdf', [0.0, 1.0], 'Norma Regulamentar n.º 4/2025-R');
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embedOne')->andReturn([1.0, 0.0]);
        $service = new MidaExternalSearchService($embedder);

        $this->assertSame('https://www.asf.com.pt/nr4.pdf', $service->search('asf', 'o que diz a NR 4/2025-R?', 5, 0.25)[0]['official_url']);
        $this->assertSame(['https://www.asf.com.pt/nr6.pdf'], array_column($service->search('asf', 'o que diz a NR 13/2020-R?', 5, 0.25), 'official_url'));
    }

    private function document(string $source, string $title, string $url, array $embedding, string $identifier = 'Norma Regulamentar n.º 4/2025-R'): MidaExternalDocument
    {
        $document = MidaExternalDocument::create([
            'source' => $source,
            'source_key' => hash('sha256', $url),
            'institution' => $source === 'asf' ? 'Autoridade de Supervisão de Seguros e Fundos de Pensões' : 'IMPIC',
            'official_url' => $url,
            'title' => $title,
            'published_at' => '2025-05-27',
            'document_type' => 'Norma Regulamentar',
            'official_identifier' => $identifier,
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
