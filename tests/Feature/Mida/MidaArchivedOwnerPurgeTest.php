<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaArchivedOwnerPurgeTest extends TestCase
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

    public static function owners(): array
    {
        return [['Active', 'withdraw'], ['Inactive', 'withdraw'], ['deleted', 'withdraw'],
            ['Active', 'delete'], ['Inactive', 'delete'], ['deleted', 'delete']];
    }

    #[DataProvider('owners')]
    public function test_purge_uses_persisted_text_for_every_owner_state(string $state, string $endpoint): void
    {
        // Production-like orphan conversations can outlive a deleted user.
        DB::statement('CREATE TEMPORARY TABLE mida_conversations (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL, title VARCHAR(255) NULL, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL) ENGINE=MyISAM');
        DB::statement('CREATE TEMPORARY TABLE mida_messages (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, conversation_id BIGINT UNSIGNED NOT NULL, role VARCHAR(32) NOT NULL, content LONGTEXT NULL, content_format VARCHAR(16) NOT NULL DEFAULT "legacy", tokens_used INT NULL, tool_calls LONGTEXT NULL, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL) ENGINE=MyISAM');
        try {
            $actor = $this->staff('CEO', 'actor@synthetic.test');
            $owner = $this->staff('Consultant', 'owner@synthetic.test');
            [$process, , $consent] = $this->creditProcess($actor, 'LF-ARCHIVED-901', 'Synthetic Holder Alpha');
            $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Consulta de processos']);
            $linked = $chat->messages()->create(['role' => 'assistant', 'content' => 'CLIENT_LINKED_PRIVATE']);
            DB::table('mida_message_proposals')->insert(['mida_message_id' => $linked->id, 'proposal_id' => $process->id]);
            $unlinked = $chat->messages()->create(['role' => 'user', 'content' => 'O processo LF-ARCHIVED-901 de Synthetic Holder Alpha tem dívidas.']);
            $independent = $chat->messages()->create(['role' => 'assistant', 'content' => 'Independent workflow guidance.']);
            $otherChat = MidaConversation::create(['user_id' => $actor->id, 'title' => 'Independent title']);
            $homonym = $otherChat->messages()->create(['role' => 'assistant', 'content' => 'Synthetic Holder Alpha na formação interna.']);
            if ($state === 'Inactive') {
                Role::findOrCreate('Inactive', 'web');
                $owner->syncRoles(['Inactive']);
            } elseif ($state === 'deleted') {
                $owner->syncRoles([]);
                DB::table('users')->where('id', $owner->id)->delete();
            }
            if ($endpoint === 'withdraw') {
                RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));
            } else {
                $this->actingAs($actor)->deleteJson(route('process.delete', $process->id))->assertSuccessful();
            }
            foreach ([$linked->id, $unlinked->id] as $id) {
                $this->assertSame('Removido', DB::table('mida_messages')->where('id', $id)->value('content'));
            }
            $this->assertSame('Independent workflow guidance.', DB::table('mida_messages')->where('id', $independent->id)->value('content'));
            $this->assertSame('Synthetic Holder Alpha na formação interna.', DB::table('mida_messages')->where('id', $homonym->id)->value('content'));
            $this->assertSame('Independent title', $otherChat->fresh()->getRawOriginal('title'));
            $this->assertSame('Conversa MIDA', $otherChat->fresh()->title, 'Opaque retained history remains quarantined.');
        } finally {
            DB::statement('DROP TEMPORARY TABLE mida_messages');
            DB::statement('DROP TEMPORARY TABLE mida_conversations');
        }
    }
}
