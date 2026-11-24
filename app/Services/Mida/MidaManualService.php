<?php

namespace App\Services\Mida;

use App\Models\ManualArticle;
use App\Models\ManualArticleChunk;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Semantic retrieval over the user-manual articles for Mida.
 *
 * Mirrors {@see MidaKnowledgeService}: the corpus is tiny (a manual, not a
 * document library), so we embed the query and brute-force cosine similarity in
 * PHP rather than standing up a vector database. Retrieval is ROLE-FILTERED — a
 * chunk is only considered if its article is general or shares a role with the
 * asking user, so the manual honours the same visibility model as the UI.
 *
 * All embedding calls are guarded: if Mida is disabled or an embedding request
 * throws, these methods degrade gracefully (reindex becomes a no-op, search
 * returns []) — indexing must never break an article save, and a lookup must
 * never break a Mida conversation.
 */
class MidaManualService
{
    public function __construct(
        private readonly MidaEmbedder $embedder,
        private readonly MidaDocumentChunker $chunker,
    ) {}

    /**
     * (Re)build the retrieval chunks for a single article.
     *
     * Published + included articles are chunked, embedded and stored. Anything
     * unpublished or excluded from Mida has its chunks deleted so it can never
     * be retrieved. Never throws.
     */
    public function reindexArticle(ManualArticle $article): void
    {
        // Excluded / unpublished content must never be retrievable.
        if (! $article->isPublished() || ! $article->include_in_mida) {
            $this->removeArticle($article->id);

            return;
        }

        // Can't embed without Mida wired up — leave existing chunks untouched.
        if (! $this->enabled()) {
            return;
        }

        try {
            $chunks = $this->buildChunks($article);

            if ($chunks === []) {
                $this->removeArticle($article->id);

                return;
            }

            $vectors = $this->embedder->embed(array_map(fn ($c) => $c['embed_text'], $chunks));

            DB::transaction(function () use ($article, $chunks, $vectors) {
                // Replace chunks wholesale — simplest correct re-indexing.
                ManualArticleChunk::where('article_id', $article->id)->delete();

                foreach ($chunks as $i => $chunk) {
                    ManualArticleChunk::create([
                        'article_id' => $article->id,
                        'chunk_index' => $i,
                        'heading' => $chunk['heading'],
                        'content' => $chunk['content'],
                        'token_estimate' => $this->chunker->estimateTokens($chunk['content']),
                        'embedding' => $vectors[$i] ?? null,
                    ]);
                }
            });
        } catch (Throwable $e) {
            Log::warning('MidaManualService::reindexArticle failed', [
                'article_id' => $article->id,
                'error_class' => $e::class,
            ]);
        }
    }

    /** Delete an article's chunks (on delete, unpublish or Mida exclusion). Never throws. */
    public function removeArticle(int $articleId): void
    {
        try {
            ManualArticleChunk::where('article_id', $articleId)->delete();
        } catch (Throwable $e) {
            Log::warning('MidaManualService::removeArticle failed', [
                'article_id' => $articleId,
                'error_class' => $e::class,
            ]);
        }
    }

    /**
     * Re-index every published + included article. Returns a small summary.
     *
     * @return array{articles: int, indexed: int, chunks: int}
     */
    public function reindexAll(): array
    {
        $articles = ManualArticle::query()
            ->where('status', 'published')
            ->where('include_in_mida', true)
            ->get();

        $indexed = 0;
        $chunks = 0;

        foreach ($articles as $article) {
            $this->reindexArticle($article);

            $count = ManualArticleChunk::where('article_id', $article->id)->count();
            if ($count > 0) {
                $indexed++;
                $chunks += $count;
            }
        }

        return [
            'articles' => $articles->count(),
            'indexed' => $indexed,
            'chunks' => $chunks,
        ];
    }

    /**
     * Return the top-k most relevant manual passages for a query, restricted to
     * articles the user may see (general, or sharing one of $userRoleNames).
     * Tickets opt into exceptions to distinguish an outage from missing documentation.
     *
     * @param  list<string>  $userRoleNames  Spatie role names of the asking user.
     * @return list<array{title: string, slug: string, seed_slug: ?string, content: string, score: float, citation: string}>
     */
    public function search(string $query, array $userRoleNames = [], ?int $topK = null, ?float $minScore = null, bool $throwOnFailure = false): array
    {
        $query = trim($query);
        if ($query === '' || ! $this->enabled()) {
            return [];
        }

        $topK = $topK ?? (int) config('services.mida.manual.top_k', 4);
        $minScore = $minScore ?? (float) config('services.mida.manual.min_score', 0.25);
        $roleNames = array_values(array_filter($userRoleNames));
        $chunks = ManualArticleChunk::with('article.roles')
            ->whereNotNull('embedding')
            // Defence in depth: never surface a chunk whose article has since
            // been unpublished or excluded (stale rows from before Mida off).
            ->whereHas('article', fn ($q) => $q
                ->where('status', 'published')
                ->where('include_in_mida', true))
            ->get()
            ->filter(function (ManualArticleChunk $chunk) use ($roleNames) {
                $article = $chunk->article;
                if (! $article) {
                    return false;
                }
                if ($article->is_general || array_intersect(ManualArticle::PRIVILEGED_ROLES, $roleNames) !== []) {
                    return true;
                }

                return array_intersect($article->roles->pluck('name')->all(), $roleNames) !== [];
            });
        if ($chunks->isEmpty()) {
            return [];
        }

        try {
            // LF-101135 — the tickets' auto-answer ($throwOnFailure) never takes the
            // keyword path: it must tell an outage apart from missing documentation.
            $queryVector = $throwOnFailure
                ? $this->embedder->embedOne($query)
                : MidaKeywordSearch::queryVector($this->embedder, $query, 'user_manual');
        } catch (Throwable $e) {
            if ($throwOnFailure) {
                throw $e;
            }

            return [];
        }

        if ($queryVector === []) {
            return [];
        }
        $keyword = $queryVector === null;
        $queryNorm = $keyword ? 1.0 : $this->norm($queryVector);
        if ($queryNorm == 0.0) {
            return [];
        }
        if ($keyword) {
            $minScore = MidaKeywordSearch::minScore();
        }

        return $chunks
            ->map(function (ManualArticleChunk $chunk) use ($queryVector, $queryNorm, $keyword, $query) {
                $article = $chunk->article;
                $score = $keyword
                    ? MidaKeywordSearch::score($query, $article->title.' '.$chunk->content)
                    : $this->cosine($queryVector, $queryNorm, $chunk->embedding ?? []);

                return [
                    'title' => $article->title,
                    'slug' => $article->slug,
                    // LF-1553 — a chave estável do artigo (o admin pode mudar o slug).
                    'seed_slug' => $article->seed_slug,
                    'content' => $chunk->content,
                    'score' => $score,
                    'citation' => 'Manual: '.$article->title,
                ] + ($keyword ? ['match' => MidaKeywordSearch::MATCH] : []);
            })
            ->filter(fn (array $r) => $r['score'] >= $minScore)
            ->sortByDesc('score')
            ->take($topK)
            ->values()
            ->all();
    }

    // --------------------------------------------------------------- HELPERS --

    /**
     * Chunk an article for retrieval. The body (markdown) is fed through the
     * shared heading-aware chunker; the title + summary are prepended to each
     * chunk's EMBEDDING text (not its stored content) so short passages stay
     * findable while the returned text stays clean for display/citation.
     *
     * @return list<array{heading: ?string, content: string, embed_text: string}>
     */
    private function buildChunks(ManualArticle $article): array
    {
        $title = trim((string) $article->title);
        $summary = trim((string) ($article->summary ?? ''));
        $body = trim((string) ($article->body ?? ''));

        $context = trim($title.($summary !== '' ? "\n".$summary : ''));

        // No body: index the title + summary as a single chunk.
        if ($body === '') {
            if ($context === '') {
                return [];
            }

            return [[
                'heading' => $title !== '' ? $title : null,
                'content' => $context,
                'embed_text' => $context,
            ]];
        }

        // LF-100457: the PDF chunker does not know markdown headings, so the manual
        // went in as blind 1400-char windows. Behind MIDA_MANUAL_MARKDOWN_SECTIONS
        // (off by default; re-index with `php artisan mida:ingest-manual` after
        // switching it either way) each heading section is its own passage.
        $raw = config('services.mida.manual.markdown_sections')
            ? (new MidaManualMarkdownSplitter)->split($body)
            : $this->chunker->chunk($body);

        // The chunker drops passages under its 40-char floor; a short manual
        // body would otherwise vanish. Fall back to a single raw chunk.
        if ($raw === []) {
            $raw = [['heading' => null, 'content' => $body]];
        }

        return array_map(function (array $c) use ($context) {
            $heading = $c['heading'] ?? null;
            $embed = trim(
                $context."\n"
                .($heading ? $heading."\n" : '')
                .$c['content']
            );

            return [
                'heading' => $heading,
                'content' => $c['content'],
                'embed_text' => $embed,
            ];
        }, $raw);
    }

    private function enabled(): bool
    {
        return (bool) config('services.mida.enabled');
    }

    private function cosine(array $queryVector, float $queryNorm, array $vector): float
    {
        if ($vector === []) {
            return 0.0;
        }

        $dot = 0.0;
        foreach ($queryVector as $i => $q) {
            $dot += $q * ($vector[$i] ?? 0.0);
        }

        $norm = $this->norm($vector);
        if ($norm == 0.0) {
            return 0.0;
        }

        return $dot / ($queryNorm * $norm);
    }

    private function norm(array $vector): float
    {
        $sum = 0.0;
        foreach ($vector as $v) {
            $sum += $v * $v;
        }

        return sqrt($sum);
    }
}
