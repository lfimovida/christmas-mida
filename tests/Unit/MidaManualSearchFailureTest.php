<?php

namespace Tests\Unit;

use App\Models\ManualArticle;
use App\Models\ManualArticleChunk;
use App\Services\Mida\MidaDocumentChunker;
use App\Services\Mida\MidaEmbedder;
use App\Services\Mida\MidaManualService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class MidaManualSearchFailureTest extends TestCase
{
    use RefreshDatabase;

    public function test_embedding_failure_is_explicit_for_tickets_but_default_callers_still_degrade_gracefully(): void
    {
        Http::preventStrayRequests();
        config(['services.mida.enabled' => true]);
        $article = ManualArticle::create(['slug' => 'manual-transport', 'title' => 'Manual', 'category' => 'Geral',
            'body' => 'Informação documental para testar a falha de pesquisa.', 'status' => 'published', 'include_in_mida' => true, 'is_general' => true]);
        ManualArticleChunk::create(['article_id' => $article->id, 'chunk_index' => 0, 'content' => $article->body,
            'token_estimate' => 10, 'embedding' => [1, 0]]);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embedOne')->twice()->andThrow(new RuntimeException('offline transport failed'));
        $manual = new MidaManualService($embedder, new MidaDocumentChunker);
        $this->assertSame([], $manual->search('financiamento', ['Consultant']));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('offline transport failed');
        $manual->search('financiamento', ['Consultant'], 4, 0.5, throwOnFailure: true);
    }
}
