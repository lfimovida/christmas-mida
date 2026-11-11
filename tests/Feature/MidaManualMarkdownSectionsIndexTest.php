<?php

namespace Tests\Feature;

use App\Models\ManualArticle;
use App\Models\ManualArticleChunk;
use App\Services\Mida\MidaDocumentChunker;
use App\Services\Mida\MidaEmbedder;
use App\Services\Mida\MidaManualService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * LF-100457: with MIDA_MANUAL_MARKDOWN_SECTIONS on, the manual index holds one
 * passage per heading section (with its heading in the embedded text); off, it
 * is exactly the old PDF-chunker index.
 */
class MidaManualMarkdownSectionsIndexTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $embedded = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.mida.enabled' => true]);
    }

    public function test_switch_on_indexes_one_passage_per_heading_section(): void
    {
        config(['services.mida.manual.markdown_sections' => true]);
        $article = $this->article();

        $this->service()->reindexArticle($article);

        $chunks = ManualArticleChunk::where('article_id', $article->id)->orderBy('chunk_index')->get();
        $this->assertSame(['Fluxo resumido', 'Navegar no painel › Por Prioridade'], $chunks->pluck('heading')->all());
        $this->assertSame('Alta, Média e Baixa. Os processos fechados não entram nestas listas.', $chunks[1]->content);
        // Title + summary + heading path go into the embedded text, not the stored content.
        $this->assertSame("Processos de Crédito\nO painel dos processos\nNavegar no painel › Por Prioridade\n".$chunks[1]->content, $this->embedded[1]);
        $this->assertNotNull($chunks[1]->embedding);
    }

    public function test_switch_off_keeps_the_old_index(): void
    {
        config(['services.mida.manual.markdown_sections' => false]);
        $article = $this->article();

        $this->service()->reindexArticle($article);

        $expected = (new MidaDocumentChunker)->chunk($article->body);
        $chunks = ManualArticleChunk::where('article_id', $article->id)->orderBy('chunk_index')->get();
        $this->assertSame(array_column($expected, 'content'), $chunks->pluck('content')->all());
        $this->assertSame(array_column($expected, 'heading'), $chunks->pluck('heading')->all());
    }

    public function test_the_switch_defaults_to_off(): void
    {
        $this->assertFalse(config('services.mida.manual.markdown_sections'));
    }

    private function article(): ManualArticle
    {
        return ManualArticle::create(['slug' => 'processos-de-credito', 'title' => 'Processos de Crédito', 'category' => 'Crédito',
            'summary' => 'O painel dos processos',
            'body' => "## Fluxo resumido\n\n```\n Criação do processo\n |\n v (envio do RGPD)\n RGPD enviado\n```\n\n"
                ."## Navegar no painel\n\n### Por Prioridade\n\nAlta, Média e Baixa. Os processos fechados não entram nestas listas.\n",
            'status' => 'published', 'include_in_mida' => true, 'is_general' => true]);
    }

    private function service(): MidaManualService
    {
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embed')->andReturnUsing(function (array $texts) {
            $this->embedded = $texts;

            return array_map(fn () => [0.1, 0.2, 0.3], $texts);
        });

        return new MidaManualService($embedder, new MidaDocumentChunker);
    }
}
