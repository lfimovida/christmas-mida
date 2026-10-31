<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Models\MidaDataSource;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaInternalSearchService;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

class MidaInternalSourceRevocationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private MidaDataSource $source;

    private ?\Closure $duringLookup = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.mida.enabled' => true]);
        Http::preventStrayRequests();
        Role::findOrCreate('CEO', 'web');
        $this->owner = User::factory()->create(['email' => 'internal-revocation@synthetic.test']);
        $this->owner->assignRole('CEO');
        $this->source = MidaDataSource::create(['key' => 'synthetic-internal', 'name' => 'Synthetic internal', 'type' => 'internal_document', 'enabled' => true]);
        $document = $this->source->documents()->create(['title' => 'Synthetic policy', 'filename' => 'synthetic.pdf', 'path' => 'synthetic.pdf', 'checksum' => str_repeat('a', 64), 'status' => 'success']);
        $document->chunks()->create(['chunk_index' => 0, 'content' => 'SYNTHETIC_INTERNAL_BYTES', 'embedding' => [1.0]]);
        $search = Mockery::mock(MidaInternalSearchService::class);
        $search->shouldReceive('availability')->andReturn(['status' => 'ready', 'disabled_sources' => []]);
        $search->shouldReceive('search')->once()->andReturnUsing(function () use ($document) {
            if ($this->duringLookup !== null) {
                ($this->duringLookup)();
            }

            return [['source_id' => $this->source->id, 'document_id' => $document->id, 'excerpt' => 'SYNTHETIC_INTERNAL_BYTES']];
        });
        $this->app->instance(MidaInternalSearchService::class, $search);
    }

    public static function changes(): array
    {
        return [['disable', false], ['remove', false], ['disable', true], ['remove', true]];
    }

    private function revoke(string $change): void
    {
        if ($change === 'disable') {
            $this->source->update(['enabled' => false]);
        } else {
            $this->source->documents()->firstOrFail()->delete();
        }
    }

    public function test_source_changed_during_lookup_cannot_authorize_a_stale_result(): void
    {
        $this->duringLookup = fn () => $this->revoke('disable');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('O contexto da Mida deixou de estar disponível.');
        app(MidaToolRegistry::class)->executeForChat('search_internal_docs', ['query' => 'Synthetic policy'], $this->owner);
    }

    #[DataProvider('changes')]
    public function test_revocation_during_synthesis_blocks_emission_and_persistence(string $change, bool $stream): void
    {
        $provider = new class(fn () => $this->revoke($change)) extends MidaFakeProvider
        {
            private int $calls = 0;

            public function __construct(private \Closure $revoke) {}

            public function chat(array $messages, array $tools = []): array
            {
                if (++$this->calls === 2) {
                    ($this->revoke)();
                }

                return parent::chat($messages, $tools);
            }
        };
        $provider->willCallTool('search_internal_docs', ['query' => 'Synthetic policy'])->willAnswer('SYNTHETIC_INTERNAL_BYTES');
        $this->app->instance(MidaProvider::class, $provider);
        $chat = MidaConversation::create(['user_id' => $this->owner->id, 'title' => 'Nova conversa']);
        $deltas = [];
        $answer = null;
        try {
            $service = app(MidaChatService::class);
            $answer = $stream
                ? $service->stream($chat, $this->owner, 'Explica a política interna.', function ($event, $data) use (&$deltas) {
                    if ($event === 'delta') {
                        $deltas[] = $data['text'];
                    }
                })
                : $service->send($chat, $this->owner, 'Explica a política interna.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('O contexto da Mida deixou de estar disponível.', $exception->getMessage());
        }
        if ($answer !== null) {
            $this->assertStringNotContainsString('SYNTHETIC_INTERNAL_BYTES', $answer->content);
        }
        $this->assertCount(2, $provider->requests);
        $this->assertStringNotContainsString('SYNTHETIC_INTERNAL_BYTES', implode('', $deltas));
        $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'SYNTHETIC_INTERNAL_BYTES']);
        $this->assertDatabaseMissing('mida_messages', ['content' => 'SYNTHETIC_INTERNAL_BYTES']);
        Http::assertNothingSent();
    }

    #[DataProvider('changes')]
    public function test_revoked_source_is_not_read_from_persisted_history(string $change, bool $unused): void
    {
        $provider = (new MidaFakeProvider)->willCallTool('search_internal_docs', ['query' => 'Synthetic policy'])->willAnswer('SYNTHETIC_INTERNAL_BYTES');
        $this->app->instance(MidaProvider::class, $provider);
        $chat = MidaConversation::create(['user_id' => $this->owner->id, 'title' => 'Nova conversa']);
        $answer = app(MidaChatService::class)->send($chat, $this->owner, 'Explica a política interna.');
        $this->assertStringContainsString('SYNTHETIC_INTERNAL_BYTES', $answer->content);
        $this->revoke($change);
        $this->assertStringNotContainsString('SYNTHETIC_INTERNAL_BYTES', $answer->fresh()->content);
        $next = (new MidaFakeProvider)->willAnswer('Resposta geral.');
        $this->app->instance(MidaProvider::class, $next);
        app(MidaChatService::class)->send($chat, $this->owner, 'Explica a resposta anterior.');
        $this->assertStringNotContainsString('SYNTHETIC_INTERNAL_BYTES', json_encode($next->request(0)));
        Http::assertNothingSent();
    }
}
