<?php

namespace Tests\Feature\Mida;

use App\Models\GeneralSetting;
use App\Models\ManualArticle;
use App\Models\ManualArticleChunk;
use App\Models\MidaMessage;
use App\Models\Role as AppRole;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaEmbedder;
use App\Services\Mida\MidaManualService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

/**
 * LF-1954 (André 23/11) — reopening a conversation from the history lost the
 * earlier messages. Every deploy runs `mida:ingest-manual` (docker/entrypoint.sh),
 * which deletes and recreates every manual chunk. The receipt of a
 * search_user_manual turn was a hash over the whole manual INCLUDING those
 * chunk rows (ids, embeddings, timestamps), so after any deploy every turn
 * answered from the manual failed validation on the next read and was erased
 * for good («Removido»). The receipt now follows what the user was shown:
 * the articles' content and who may read them, not how they are indexed.
 */
class MidaHistoryAfterManualReindexTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private ManualArticle $article;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.mida.enabled', true);
        Role::findOrCreate('Consultant', 'web');
        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], ['value' => json_encode(['Consultant']), 'type' => 'json']);
        $this->owner = User::factory()->create();
        $this->owner->assignRole('Consultant');

        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embedOne')->andReturn([1.0, 0.0]);
        $embedder->shouldReceive('embed')->andReturnUsing(fn (array $inputs) => array_map(fn () => [1.0, 0.0], $inputs));
        $this->app->instance(MidaEmbedder::class, $embedder);

        $this->article = ManualArticle::create(['slug' => 'lf1954-propostas', 'title' => 'Rever propostas', 'category' => 'Geral',
            'body' => 'Em «Rever Propostas» vê as propostas de seguros por emitir.', 'status' => 'published', 'include_in_mida' => true, 'is_general' => true]);
        ManualArticleChunk::create(['article_id' => $this->article->id, 'chunk_index' => 0, 'content' => $this->article->body,
            'token_estimate' => 10, 'embedding' => [1.0, 0.0]]);
    }

    /** A typed turn, then a turn Mida answered from the manual (Francisco's 23/11 conversation). */
    private function conversationWithAManualTurn(): int
    {
        $provider = (new MidaFakeProvider())
            ->willAnswer('Bom dia, em que posso ajudar?')
            ->willCallTool('search_user_manual', ['query' => 'propostas por emitir'])
            ->willAnswer('Abra «Rever Propostas».');
        $this->app->instance(MidaProvider::class, $provider);

        $id = $this->actingAs($this->owner)->postJson('/web-api/mida/conversations')->assertCreated()->json('conversation.id');
        $this->postJson("/web-api/mida/conversations/{$id}/messages", ['message' => 'Bom dia'])->assertOk();
        $this->postJson("/web-api/mida/conversations/{$id}/messages", ['message' => 'as propostas que estamos a emitir'])->assertOk();
        $this->assertNotSame([], MidaMessage::where('conversation_id', $id)->where('role', 'assistant')->latest('id')->firstOrFail()->tool_calls['tool_evidence'] ?? [],
            'the manual turn carries a source receipt (otherwise this test proves nothing)');

        return $id;
    }

    private function reopened(int $id): array
    {
        return array_column($this->actingAs($this->owner)->getJson("/web-api/mida/conversations/{$id}")->assertOk()->json('messages'), 'content');
    }

    private const SHOWN = ['Bom dia', 'Bom dia, em que posso ajudar?', 'as propostas que estamos a emitir', 'Abra «Rever Propostas».'];

    public function test_a_deploy_reindex_of_the_manual_keeps_the_conversation(): void
    {
        $id = $this->conversationWithAManualTurn();
        $this->assertSame(self::SHOWN, $this->reopened($id));

        // What docker/entrypoint.sh does on every deploy.
        $this->artisan('mida:ingest-manual')->assertSuccessful();
        $this->assertNotSame([], ManualArticleChunk::pluck('id')->all());

        $this->assertSame(self::SHOWN, $this->reopened($id));
        $this->assertSame(0, MidaMessage::where('conversation_id', $id)->where('content', 'Removido')->count(), 'nothing erased in the database');
    }

    public function test_chunk_and_timestamp_churn_alone_keeps_the_conversation(): void
    {
        $id = $this->conversationWithAManualTurn();
        ManualArticleChunk::query()->update(['embedding' => json_encode([0.0, 1.0]), 'updated_at' => now()->addMinute()]);
        DB::table('manual_articles')->update(['updated_at' => now()->addMinute(), 'order' => 7]);

        $this->assertSame(self::SHOWN, $this->reopened($id));
    }

    public function test_an_article_taken_away_from_the_role_still_removes_what_it_answered(): void
    {
        // A role-restricted article the Consultant may read when the turn runs.
        $consultant = AppRole::findByName('Consultant', 'web');
        DB::table('manual_articles')->where('id', $this->article->id)->update(['is_general' => false]);
        DB::table('manual_article_role')->insert(['article_id' => $this->article->id, 'role_id' => $consultant->id]);
        $id = $this->conversationWithAManualTurn();
        // The guard the receipt exists for: the source is no longer this user's to read.
        $director = AppRole::findOrCreate('TeamDirector', 'web');
        DB::table('manual_article_role')->where('article_id', $this->article->id)->update(['role_id' => $director->id]);

        $shown = $this->reopened($id);
        $this->assertSame(['Bom dia', 'Bom dia, em que posso ajudar?'], array_slice($shown, 0, 2), 'the typed turn is untouched');
        $this->assertNotContains('Abra «Rever Propostas».', $shown);
    }

    public function test_an_edited_article_still_invalidates_what_it_answered(): void
    {
        $id = $this->conversationWithAManualTurn();
        DB::table('manual_articles')->where('id', $this->article->id)->update(['body' => 'Texto novo do artigo.']);

        $this->assertNotContains('Abra «Rever Propostas».', $this->reopened($id));
    }

    public function test_a_receipt_from_before_the_fix_survives_the_deploy_that_ships_it(): void
    {
        $id = $this->conversationWithAManualTurn();
        // Rewrite the manual turn's receipts as the old code wrote them: no stamp
        // version, digest over whole rows (chunks included).
        foreach (MidaMessage::where('conversation_id', $id)->get() as $message) {
            $meta = $message->tool_calls ?? [];
            $meta['tool_evidence'] = array_map(function (string $receipt): string {
                $payload = json_decode(Crypt::decryptString($receipt), true);
                if (($payload['kind'] ?? null) === 'manual') {
                    unset($payload['stamp']);
                    $payload['digest'] = hash('sha256', 'old whole-row stamp');
                }

                return Crypt::encryptString(json_encode($payload));
            }, $meta['tool_evidence'] ?? []);
            DB::table('mida_messages')->where('id', $message->id)->update(['tool_calls' => json_encode($meta)]);
        }

        $this->artisan('mida:ingest-manual')->assertSuccessful();
        $this->assertSame(self::SHOWN, $this->reopened($id));
    }
}
