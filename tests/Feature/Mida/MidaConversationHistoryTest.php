<?php

namespace Tests\Feature\Mida;

use App\Models\GeneralSetting;
use App\Models\MidaConversation;
use App\Models\MidaMessage;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

class MidaConversationHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.mida.enabled', true);
        Role::findOrCreate('Consultant', 'web');
        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], [
            'value' => json_encode(['Consultant']),
            'type' => 'json',
        ]);

        $this->owner = User::factory()->create();
        $this->owner->assignRole('Consultant');
        $this->other = User::factory()->create();
        $this->other->assignRole('Consultant');
    }

    public function test_history_lists_only_own_conversations_by_recent_activity_without_a_fifty_item_cutoff(): void
    {
        $ids = [];
        for ($i = 0; $i < 52; $i++) {
            $conversation = MidaConversation::create(['user_id' => $this->owner->id, 'title' => "Conversa {$i}"]);
            $conversation->forceFill(['updated_at' => now()->subMinutes(52 - $i)])->save();
            $ids[] = $conversation->id;
        }
        $foreign = MidaConversation::create(['user_id' => $this->other->id, 'title' => 'Privada']);

        $response = $this->actingAs($this->owner)->getJson('/web-api/mida/conversations')->assertOk();
        $listed = array_column($response->json('conversations'), 'id');

        $this->assertSame(array_reverse($ids), $listed);
        $this->assertNotContains($foreign->id, $listed);
    }

    public function test_a_created_conversation_can_be_reopened_and_continued_with_its_history(): void
    {
        $provider = (new MidaFakeProvider())->willAnswer('Primeira resposta')->willAnswer('Segunda resposta')->willAnswer('Resposta da Academia');
        $this->app->instance(MidaProvider::class, $provider);

        $id = $this->actingAs($this->owner)
            ->postJson('/web-api/mida/conversations')
            ->assertCreated()
            ->json('conversation.id');

        $this->postJson("/web-api/mida/conversations/{$id}/messages", ['message' => 'Primeira pergunta'])
            ->assertOk()
            ->assertJsonPath('conversation.title', 'Primeira pergunta');

        $this->getJson("/web-api/mida/conversations/{$id}")
            ->assertOk()
            ->assertJsonCount(2, 'messages')
            ->assertJsonPath('messages.0.content', 'Primeira pergunta')
            ->assertJsonPath('messages.1.content', 'Primeira resposta');

        $this->postJson("/web-api/mida/conversations/{$id}/messages", ['message' => 'Continuação'])
            ->assertOk();

        $this->assertSame($id, MidaMessage::where('content', 'Continuação')->firstOrFail()->conversation_id);
        $this->assertCount(4, $this->getJson("/web-api/mida/conversations/{$id}")->json('messages'));
        $this->assertContains(['role' => 'user', 'content' => 'Primeira pergunta'], $provider->request(1)['messages']);
        $this->assertContains(['role' => 'assistant', 'content' => 'Primeira resposta'], $provider->request(1)['messages']);

        $academyId = $this->postJson('/web-api/mida/conversations')->assertCreated()->json('conversation.id');
        $this->postJson("/web-api/mida/conversations/{$academyId}/messages", [
            'message' => '[Contexto: o formando está na Academia L&F — módulo Seguros] Como funciona a cobertura?',
        ])->assertOk()->assertJsonPath('conversation.title', 'Como funciona a cobertura?');
        $this->assertContains([
            'role' => 'user',
            'content' => '[Contexto: o formando está na Academia L&F — módulo Seguros] Como funciona a cobertura?',
        ], $provider->request(2)['messages']);
    }

    public function test_only_the_owner_can_open_send_rename_or_delete_and_delete_cascades_messages(): void
    {
        $conversation = MidaConversation::create(['user_id' => $this->owner->id, 'title' => 'Original']);
        $message = $conversation->messages()->create(['role' => 'user', 'content' => 'Segredo']);
        $id = $conversation->id;

        $this->actingAs($this->other)->getJson('/web-api/mida/conversations')->assertJsonCount(0, 'conversations');
        $this->getJson("/web-api/mida/conversations/{$id}")->assertForbidden();
        $this->postJson("/web-api/mida/conversations/{$id}/messages", ['message' => 'Intrusão'])->assertForbidden();
        $this->postJson("/web-api/mida/conversations/{$id}/messages/stream", ['message' => 'Intrusão'])->assertForbidden();
        $this->putJson("/web-api/mida/conversations/{$id}/title", ['title' => 'Alterado'])->assertForbidden();
        $this->deleteJson("/web-api/mida/conversations/{$id}")->assertForbidden();
        $this->assertDatabaseHas('mida_conversations', ['id' => $id, 'title' => 'Original']);

        $this->actingAs($this->owner)
            ->putJson("/web-api/mida/conversations/{$id}/title", ['title' => 'Renomeada'])
            ->assertOk()
            ->assertJsonPath('conversation.title', 'Renomeada');
        $this->deleteJson("/web-api/mida/conversations/{$id}")->assertOk();
        $this->assertDatabaseMissing('mida_conversations', ['id' => $id]);
        $this->assertDatabaseMissing('mida_messages', ['id' => $message->id]);
    }
}
