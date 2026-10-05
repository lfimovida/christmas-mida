<?php

namespace Tests\Feature\Mida;

use App\Models\MidaDreDocument;
use App\Services\Mida\MidaDreSearchService;
use App\Services\Mida\MidaEmbedder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class MidaDreSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_semantic_search_returns_title_date_official_url_and_excerpt(): void
    {
        $document = MidaDreDocument::create([
            'source_key' => str_repeat('a', 64),
            'publication_channel' => 'DRE',
            'series' => 'II',
            'part' => 'E',
            'document_type' => 'Norma Regulamentar',
            'official_identifier' => 'Norma Regulamentar n.º 6/2024-R',
            'origin_institution' => 'Autoridade de Supervisão de Seguros e Fundos de Pensões',
            'relevance_categories' => ['asf_regulatory_act'],
            'official_url' => 'https://files.diariodarepublica.pt/1s/2026/09/a.pdf',
            'title' => 'Decreto-Lei n.º 188/2026',
            'description' => 'Energia renovável',
            'published_at' => '2026-09-21',
            'checksum' => str_repeat('b', 64),
            'chunk_count' => 1,
        ]);
        $document->chunks()->create([
            'chunk_index' => 0,
            'heading' => 'Artigo 1.º',
            'content' => 'Transposição parcial da diretiva sobre fontes renováveis.',
            'token_estimate' => 12,
            'embedding' => [1.0, 0.0],
        ]);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embedOne')->once()->andReturn([1.0, 0.0]);

        $results = (new MidaDreSearchService($embedder))->search('energia renovável', 5, 0.1);

        $this->assertCount(1, $results);
        $this->assertSame('Decreto-Lei n.º 188/2026', $results[0]['title']);
        $this->assertSame('2026-09-21', $results[0]['published_at']);
        $this->assertSame($document->official_url, $results[0]['official_url']);
        $this->assertSame('DRE', $results[0]['publication_channel']);
        $this->assertSame('II', $results[0]['series']);
        $this->assertSame('E', $results[0]['part']);
        $this->assertSame('Autoridade de Supervisão de Seguros e Fundos de Pensões', $results[0]['origin_institution']);
        $this->assertStringContainsString('fontes renováveis', $results[0]['excerpt']);
    }

    public function test_search_can_be_restricted_to_the_exact_origin_institution(): void
    {
        foreach ([
            ['source_key' => 'a', 'origin' => 'Banco de Portugal', 'title' => 'Aviso do Banco de Portugal n.º 1/2022'],
            ['source_key' => 'b', 'origin' => 'Autoridade de Supervisão de Seguros e Fundos de Pensões', 'title' => 'Norma Regulamentar n.º 6/2024-R'],
        ] as $index => $fixture) {
            $document = MidaDreDocument::create([
                'source_key' => str_repeat($fixture['source_key'], 64),
                'publication_channel' => 'DRE',
                'series' => 'II',
                'part' => 'E',
                'document_type' => $index === 0 ? 'Aviso' : 'Norma Regulamentar',
                'official_identifier' => $fixture['title'],
                'origin_institution' => $fixture['origin'],
                'relevance_categories' => ['regulatory_act'],
                'official_url' => "https://files.diariodarepublica.pt/2s/2024/07/{$index}.pdf",
                'title' => $fixture['title'],
                'published_at' => '2024-07-01',
                'checksum' => str_repeat((string) ($index + 1), 64),
                'chunk_count' => 1,
            ]);
            $document->chunks()->create([
                'chunk_index' => 0,
                'content' => 'Prevenção do branqueamento de capitais e governação.',
                'token_estimate' => 8,
                'embedding' => [1.0, 0.0],
            ]);
        }

        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embedOne')->once()->andReturn([1.0, 0.0]);

        $results = (new MidaDreSearchService($embedder))->search(
            'prevenção do branqueamento',
            5,
            0.1,
            'Banco de Portugal'
        );

        $this->assertCount(1, $results);
        $this->assertSame('Banco de Portugal', $results[0]['origin_institution']);
        $this->assertSame('Aviso do Banco de Portugal n.º 1/2022', $results[0]['title']);
    }

    public function test_exact_unavailable_identifier_returns_nothing_without_embedding(): void
    {
        $document = MidaDreDocument::create([
            'source_key' => str_repeat('c', 64),
            'publication_channel' => 'DRE',
            'series' => 'I',
            'document_type' => 'Decreto-Lei',
            'official_identifier' => 'Decreto-Lei n.º 81-C/2017',
            'origin_institution' => 'Finanças',
            'official_url' => 'https://data.dre.pt/eli/dec-lei/81-c/2017/07/07/p/dre/pt/pdf',
            'title' => 'Decreto-Lei n.º 81-C/2017',
            'published_at' => '2017-07-07',
            'checksum' => str_repeat('d', 64),
            'chunk_count' => 1,
        ]);
        $document->chunks()->create([
            'chunk_index' => 0,
            'content' => 'Regime jurídico dos intermediários de crédito.',
            'token_estimate' => 10,
            'embedding' => [1.0, 0.0],
        ]);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldNotReceive('embedOne');

        $results = (new MidaDreSearchService($embedder))->search('Decreto-Lei n.º 81-B/2017');

        $this->assertSame([], $results);
    }

    public function test_exact_available_identifier_excludes_neighbouring_acts(): void
    {
        foreach (['Lei n.º 82/2017', 'Lei n.º 83/2017'] as $index => $identifier) {
            $document = MidaDreDocument::create([
                'source_key' => str_repeat((string) ($index + 4), 64),
                'publication_channel' => 'DRE',
                'series' => 'I',
                'document_type' => 'Lei',
                'official_identifier' => $identifier,
                'origin_institution' => 'Assembleia da República',
                'official_url' => "https://data.dre.pt/eli/lei/8".($index + 2)."/2017/08/18/p/dre/pt/pdf",
                'title' => $identifier,
                'published_at' => '2017-08-18',
                'checksum' => str_repeat((string) ($index + 6), 64),
                'chunk_count' => 1,
            ]);
            $document->chunks()->create([
                'chunk_index' => 0,
                'content' => 'Texto legal semanticamente semelhante.',
                'token_estimate' => 8,
                'embedding' => [1.0, 0.0],
            ]);
        }
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embedOne')->once()->andReturn([1.0, 0.0]);

        $results = (new MidaDreSearchService($embedder))->search('O que dispõe a Lei n.º 82/2017?', 5, 0.1);

        $this->assertCount(1, $results);
        $this->assertSame('Lei n.º 82/2017', $results[0]['official_identifier']);
    }
}
