<?php

namespace Tests\Feature\Mida;

use App\Models\GeneralSetting;
use App\Models\MidaConversation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MidaConversationTitleBatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_history_titles_keep_quarantine_and_owner_isolation_with_constant_query_count(): void
    {
        Role::findOrCreate('Consultant', 'web');
        $owner = User::factory()->create();
        $owner->assignRole('Consultant');
        $other = User::factory()->create();
        config(['services.mida.enabled' => true]);
        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], ['value' => '["Consultant"]', 'type' => 'json']);
        $expected = [];
        foreach (['safe', 'empty', 'opaque', 'process', 'memory', 'evidence'] as $kind) {
            for ($i = 0; $i < 8; $i++) {
                $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => $kind.' private title '.$i]);
                $meta = match ($kind) {
                    'opaque' => null,
                    'memory' => ['memory_ids' => [41]],
                    'evidence' => ['memory_ids' => [], 'tool_evidence' => ['opaque-receipt']],
                    default => ['memory_ids' => [], 'tool_evidence' => []],
                };
                if ($kind !== 'empty') {
                    $message = $chat->messages()->create(['role' => 'user', 'content' => 'Synthetic content', 'tool_calls' => $meta]);
                    if ($kind === 'process') {
                        DB::table('mida_message_proposals')->insert(['mida_message_id' => $message->id, 'proposal_id' => 424242]);
                    }
                }
                $expected[$chat->id] = $chat->title;
            }
        }
        $foreign = MidaConversation::create(['user_id' => $other->id, 'title' => 'FOREIGN_TITLE']);
        $this->actingAs($owner);
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $response = $this->getJson('/web-api/mida/conversations')->assertOk();
        $rows = $response->json('conversations');
        $this->assertCount(48, $rows);
        $this->assertNotContains($foreign->id, array_column($rows, 'id'));
        foreach ($rows as $row) {
            $this->assertSame($expected[$row['id']], $row['title']);
            $this->assertSame(['id', 'title', 'updated_at'], array_keys($row));
        }
        $titleQueries = array_filter($queries, fn ($sql) => str_contains($sql, 'mida_messages') || str_contains($sql, 'mida_message_proposals'));
        $this->assertCount(1, $titleQueries, 'Title provenance must be evaluated in the conversation query, not per row.');
        $this->assertStringContainsString('safe private title', json_encode($rows));
        $this->assertStringNotContainsString('opaque private title', json_encode($rows));
        $this->assertStringNotContainsString('FOREIGN_TITLE', json_encode($rows));
    }
}
