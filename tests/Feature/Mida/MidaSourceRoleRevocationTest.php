<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\Contracts\MidaStreamingProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaToolRegistry;
use App\Support\ProcessManagementAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

class MidaSourceRoleRevocationTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['process_email.enabled' => false]);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Storage::fake('private');
        Storage::fake('public');
    }

    public function test_document_history_is_hidden_after_document_permission_is_lost_while_process_remains_readable(): void
    {
        $owner = $this->staff('CEO', 'document-role-history@synthetic.test');
        [$proposal] = $this->creditProcess($owner, 'LF-ROLE-DOCUMENT', 'Synthetic Role Holder');
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Nova conversa']);
        $provider = (new MidaFakeProvider)
            ->willCallTool('get_process_documents_status', ['process_id' => $proposal->id])
            ->willAnswer('PRIVATE_DOCUMENT_SYNTHESIS');
        $this->app->instance(MidaProvider::class, $provider);
        $answer = app(MidaChatService::class)->send($chat, $owner, 'Rever os documentos deste processo.');
        $this->assertStringContainsString('PRIVATE_DOCUMENT_SYNTHESIS', $answer->content);
        $this->assertDatabaseHas('mida_message_proposals', ['mida_message_id' => $answer->id, 'proposal_id' => $proposal->id]);
        $this->assertNotEmpty($answer->tool_calls['source_role']);

        $owner->syncRoles('OperationsDirector');
        $owner = $owner->fresh(['roles']);
        $this->assertTrue(app(MidaToolRegistry::class)->canReadProcess($owner, $proposal->id));
        $this->assertFalse(ProcessManagementAccess::canViewDocuments($owner, $proposal));
        $this->assertStringNotContainsString('PRIVATE_DOCUMENT_SYNTHESIS', $answer->content);
        $this->assertStringNotContainsString('PRIVATE_DOCUMENT_SYNTHESIS', $answer->fresh()->content);

        $next = (new MidaFakeProvider)->willAnswer('GENERAL_ANSWER');
        $this->app->instance(MidaProvider::class, $next);
        app(MidaChatService::class)->send($chat, $owner, 'Explica a resposta anterior.');
        $this->assertStringNotContainsString('PRIVATE_DOCUMENT_SYNTHESIS', json_encode($next->request(0)));
        $newRead = app(MidaToolRegistry::class)->execute('get_process', ['id' => $proposal->id], $owner);
        $this->assertTrue($newRead['ok'], 'New reads allowed by the new role must remain possible.');
    }

    public static function modes(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('modes')]
    public function test_role_revocation_during_document_synthesis_cannot_emit_or_persist_late_bytes(bool $stream): void
    {
        $owner = $this->staff('CEO', 'document-role-turn@synthetic.test');
        [$proposal] = $this->creditProcess($owner, 'LF-ROLE-IN-FLIGHT', 'Synthetic Turn Holder');
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Nova conversa']);
        $provider = new class($proposal->id, fn () => $owner->syncRoles('OperationsDirector')) implements MidaStreamingProvider
        {
            public int $calls = 0;

            public function __construct(private int $id, private \Closure $revoke) {}

            public function name(): string
            {
                return 'role-revocation-fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                if (++$this->calls === 1) {
                    return ['content' => '', 'tool_calls' => [['id' => 'docs', 'name' => 'get_process_documents_status', 'arguments' => json_encode(['process_id' => $this->id])]], 'finish_reason' => 'tool_calls', 'total_tokens' => 1];
                }
                ($this->revoke)();

                return ['content' => 'LATE_PRIVATE_DOCUMENT_BYTES', 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
            }

            public function chatStream(array $messages, array $tools, callable $onDelta): array
            {
                $response = $this->chat($messages, $tools);
                if ($response['content'] !== '') {
                    $onDelta($response['content']);
                }

                return $response;
            }
        };
        $this->app->instance(MidaProvider::class, $provider);
        $deltas = [];
        try {
            $service = app(MidaChatService::class);
            $answer = $stream
                ? $service->stream($chat, $owner, 'Rever os documentos.', function ($event, $data) use (&$deltas) {
                    if ($event === 'delta') {
                        $deltas[] = $data['text'];
                    }
                })
                : $service->send($chat, $owner, 'Rever os documentos.');
            $this->assertStringNotContainsString('LATE_PRIVATE_DOCUMENT_BYTES', $answer->content);
        } catch (\RuntimeException $exception) {
            $this->assertSame('O contexto da Mida deixou de estar disponível.', $exception->getMessage());
            $this->assertStringNotContainsString('LATE_PRIVATE_DOCUMENT_BYTES', $exception->getMessage());
        }
        $this->assertSame(2, $provider->calls);
        $this->assertStringNotContainsString('LATE_PRIVATE_DOCUMENT_BYTES', implode('', $deltas));
        $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'LATE_PRIVATE_DOCUMENT_BYTES']);
        $this->assertDatabaseMissing('mida_messages', ['content' => 'LATE_PRIVATE_DOCUMENT_BYTES']);
    }

    public function test_business_role_revocation_blocks_own_process_instead_of_falling_back_to_team_scope(): void
    {
        $owner = $this->staff('CEO', 'business-role@synthetic.test');
        [$proposal] = $this->creditProcess($owner, 'LF-ROLE-OWN', 'Synthetic Own Holder');
        $registry = app(MidaToolRegistry::class);
        $this->assertTrue($registry->canReadProcess($owner, $proposal->id));
        \Spatie\Permission\Models\Role::findOrCreate(\App\Support\VisualDesignerAccess::ROLE, 'web');
        $owner->syncRoles(\App\Support\VisualDesignerAccess::ROLE);
        $owner = $owner->fresh(['roles']);
        $this->assertFalse($registry->canReadProcess($owner, $proposal->id));
        $this->assertSame([], $registry->readableProcessIds($owner, [$proposal->id]));
        $this->assertFalse($registry->execute('get_process', ['id' => $proposal->id], $owner)['ok']);
    }
}
