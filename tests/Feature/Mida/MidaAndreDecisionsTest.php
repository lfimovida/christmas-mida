<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Models\MidaMemory;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaFragmentStore;
use App\Services\Mida\MidaMemoryService;
use App\Services\Mida\MidaToolEvidence;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

class MidaAndreDecisionsTest extends TestCase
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

    public function test_quarantined_preferences_follow_conversation_erasure_without_crossing_owners(): void
    {
        $owner = $this->staff('CEO', 'retention-owner@synthetic.test');
        $other = $this->staff('CEO', 'retention-other@synthetic.test');
        $old = MidaMemory::create(['user_id' => $owner->id, 'key' => 'opaque', 'value' => 'LEGACY_PRIVATE_BYTES', 'source' => 'stated']);
        $foreign = MidaMemory::create(['user_id' => $other->id, 'key' => 'opaque', 'value' => 'OTHER_OWNER_BYTES', 'source' => 'stated']);
        app(MidaMemoryService::class)->remember($owner, 'presentation', 'Responde com frases curtas', 'stated');
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Nova conversa']);
        $message = $chat->messages()->create(['role' => 'assistant', 'content' => 'LEGACY_PRIVATE_BYTES']);
        $this->assertSame('Removido', $message->content);

        app(MidaFragmentStore::class)->deleteConversation($chat);

        $this->assertDatabaseMissing('mida_memories', ['id' => $old->id]);
        $this->assertDatabaseMissing('mida_messages', ['id' => $message->id]);
        $this->assertDatabaseHas('mida_memories', ['id' => $foreign->id]);
        $this->assertDatabaseHas('mida_memories', ['user_id' => $owner->id, 'key' => 'presentation']);
        $this->assertTrue((bool) DB::connection('mida_lifecycle_gate')->table('mida_memory_lifecycles')->where('memory_id', $old->id)->value('revoked'));
    }

    public static function pageAccess(): array
    {
        return [
            ['CEO', true, 'get_policy', true],
            ['OperationsDirector', true, 'get_policy', false],
            ['Consultant', true, 'get_policy', true],
            ['Consultant', false, 'get_policy', false],
            ['MarketingDirector', true, 'list_leads', false],
            ['CreditManager', false, 'get_process', true],
            ['CreditManager', false, 'list_leads', false],
            ['Consultant', true, 'get_commission_summary', true],
            ['AcademyDirector', false, 'get_commission_summary', false],
            ['NationalCoordinator', true, 'list_at_risk_policies', true],
            ['CEO', true, 'create_lead', true],
        ];
    }

    #[DataProvider('pageAccess')]
    public function test_offer_and_execution_follow_platform_page_access(string $role, bool $insurance, string $tool, bool $allowed): void
    {
        $owner = $this->staff($role, 'tool-page@synthetic.test');
        $owner->forceFill(['can_access_insurance' => $insurance])->save();
        $registry = app(MidaToolRegistry::class);
        $this->assertSame($allowed, $registry->mayUseTool($tool, $owner));
        $names = array_column(array_column($registry->definitionsForUser($owner), 'function'), 'name');
        $this->assertSame($allowed, in_array($tool, $names, true));
        if (! $allowed) {
            $this->assertFalse($registry->execute($tool, [], $owner)['ok']);
        }
        $this->assertTrue($registry->mayUseTool('search_user_manual', $owner));
    }

    public function test_authorized_team_answer_has_receipts_and_is_erased_after_source_change(): void
    {
        $owner = $this->staff('TeamDirector', 'team-owner@synthetic.test');
        $member = $this->staff('Consultant', 'team-member@synthetic.test');
        $member->forceFill(['supervisor_id' => $owner->id, 'name' => 'Synthetic Team Member'])->save();
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Nova conversa']);
        $provider = (new MidaFakeProvider)->willCallTool('list_team_members', [])->willAnswer('PRIVATE_TEAM_SYNTHESIS');
        $this->app->instance(MidaProvider::class, $provider);
        $answer = app(MidaChatService::class)->send($chat, $owner, 'Consulta a minha equipa.');
        $this->assertSame('PRIVATE_TEAM_SYNTHESIS', $answer->content);
        $this->assertNotEmpty($answer->tool_calls['tool_evidence']);
        $this->assertStringNotContainsString('Synthetic Team Member', json_encode($answer->tool_calls));
        $member->forceFill(['supervisor_id' => null])->save();

        $this->assertSame('Removido', $answer->fresh()->content);
        $this->assertDatabaseMissing('mida_messages', ['id' => $answer->id, 'content' => 'PRIVATE_TEAM_SYNTHESIS']);
        $next = (new MidaFakeProvider)->willAnswer('GENERAL_ANSWER');
        $this->app->instance(MidaProvider::class, $next);
        app(MidaChatService::class)->send($chat, $owner->fresh(['roles']), 'Explica a resposta anterior.');
        $this->assertStringNotContainsString('PRIVATE_TEAM_SYNTHESIS', json_encode($next->request(0)));
    }

    public function test_receipt_cannot_cross_owners_or_repeat_a_mutation(): void
    {
        $owner = $this->staff('CEO', 'receipt-owner@synthetic.test');
        $other = $this->staff('CEO', 'receipt-other@synthetic.test');
        $registry = app(MidaToolRegistry::class);
        $result = $registry->executeForChat('create_lead', ['dry_run' => true], $owner);
        $this->assertTrue($result['ok']);
        $this->assertNotEmpty($result['tool_evidence']);
        $evidence = app(MidaToolEvidence::class);
        $this->assertTrue($evidence->valid([$result['tool_evidence']], $owner));
        $this->assertFalse($evidence->valid([$result['tool_evidence']], $other));
        $this->assertFalse($evidence->valid(['model-invented-receipt'], $owner));
        $this->assertSame(0, DB::table('leads')->count());
    }
}
