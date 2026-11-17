<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Models\MidaMemory;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaOpaqueLegacyTest extends TestCase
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

    public function test_legacy_rows_are_redacted_only_when_memory_provenance_makes_them_ambiguous(): void
    {
        $user = $this->staff('CEO', 'opaque-legacy@synthetic.test');
        [$proposal, , $consent] = $this->creditProcess($user, 'LF-OPAQUE-901', 'Synthetic Holder Alpha');
        [$otherProposal] = $this->creditProcess($user, 'LF-OPAQUE-902', 'Synthetic Holder Beta');
        $otherOwner = $this->staff('Consultant', 'opaque-other@synthetic.test');
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $otherChat = MidaConversation::create(['user_id' => $otherOwner->id, 'title' => 'Other owner']);
        $memory = MidaMemory::create(['user_id' => $user->id, 'key' => 'opaque_note', 'value' => 'LF-OPAQUE-901 preference', 'source' => 'stated']);
        $generalMemory = MidaMemory::create(['user_id' => $user->id, 'key' => 'style', 'value' => 'Respostas curtas.', 'source' => 'stated']);
        $memoryId = $memory->id;
        $anchor = $chat->messages()->create(['role' => 'assistant', 'content' => 'memory anchor LF-OPAQUE-901',
            'tool_calls' => ['memory_ids' => [$memoryId]]]);
        $opaque = $chat->messages()->create(['role' => 'user', 'content' => 'PRIVATE_OPAQUE_LEGACY']);
        $independent = $chat->messages()->create(['role' => 'assistant', 'content' => 'KNOWN_INDEPENDENT',
            'tool_calls' => ['memory_ids' => []]]);
        $linked = $chat->messages()->create(['role' => 'assistant', 'content' => 'LINKED_OTHER_PROCESS']);
        DB::table('mida_message_proposals')->insert(['mida_message_id' => $linked->id, 'proposal_id' => $otherProposal->id]);
        $otherOpaque = $otherChat->messages()->create(['role' => 'assistant', 'content' => 'OTHER_OWNER_OPAQUE']);

        $plan = RgpdConsentWithdrawalService::midaPurgePlan($proposal);
        $this->assertContains($opaque->id, $plan['message_ids']);
        $this->assertNotContains($independent->id, $plan['message_ids']);
        $this->assertNotContains($linked->id, $plan['message_ids']);

        RgpdConsentWithdrawalService::withdraw($consent, $consent->client_nif, Request::create('/', 'POST'));
        $this->assertSame('Removido', DB::table('mida_messages')->where('id', $opaque->id)->value('content'));
        $this->assertSame('KNOWN_INDEPENDENT', DB::table('mida_messages')->where('id', $independent->id)->value('content'));
        $this->assertSame('LINKED_OTHER_PROCESS', DB::table('mida_messages')->where('id', $linked->id)->value('content'));
        $this->assertSame('OTHER_OWNER_OPAQUE', DB::table('mida_messages')->where('id', $otherOpaque->id)->value('content'));
        $this->assertSame('Removido', DB::table('mida_messages')->where('id', $anchor->id)->value('content'));
        $this->assertDatabaseMissing('mida_memories', ['id' => $memoryId]);
        $this->assertDatabaseHas('mida_memories', ['id' => $generalMemory->id, 'value' => 'Respostas curtas.']);

        // A retry remains idempotent and cannot resurrect the original bytes.
        RgpdConsentWithdrawalService::purgeMidaMessages($proposal->fresh(), $consent->fresh());
        $this->assertSame('Removido', DB::table('mida_messages')->where('id', $opaque->id)->value('content'));
    }
}
