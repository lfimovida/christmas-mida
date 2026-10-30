<?php

namespace Tests\Feature\Mida;

use App\Models\GeneralSetting;
use App\Models\MidaConversation;
use App\Models\MidaMessage;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
            ->assertJsonPath('conversation.title', 'Conversa MIDA');
        $this->assertDatabaseHas('mida_conversations', ['id' => $id, 'title' => 'Renomeada']);
        $this->deleteJson("/web-api/mida/conversations/{$id}")->assertOk();
        $this->assertDatabaseMissing('mida_conversations', ['id' => $id]);
        $this->assertDatabaseMissing('mida_messages', ['id' => $message->id]);
    }

    /**
     * Em dev (dump de produção) as tabelas da Mida são MyISAM: a cascata da
     * migração não existe. Desligar as chaves estrangeiras reproduz isso na DB
     * de testes (InnoDB) — sem esta linha o teste de cima passa pela cascata
     * da base de dados e não pelo código.
     */
    public function test_delete_removes_the_messages_even_without_a_foreign_key_cascade(): void
    {
        $doomed = MidaConversation::create(['user_id' => $this->owner->id, 'title' => 'A apagar']);
        $doomedQuestion = $doomed->messages()->create(['role' => 'user', 'content' => 'Nota do processo do cliente']);
        $doomed->messages()->create(['role' => 'assistant', 'content' => 'Resposta com a nota']);
        $kept = MidaConversation::create(['user_id' => $this->owner->id, 'title' => 'A manter']);
        $keptQuestion = $kept->messages()->create(['role' => 'user', 'content' => 'Pergunta que fica']);
        // As ligações ao processo (LF-100199) também não têm chave estrangeira:
        // `mida_messages` é MyISAM em dev e em produção.
        DB::table('mida_message_proposals')->insert([
            ['mida_message_id' => $doomedQuestion->id, 'proposal_id' => 4242],
            ['mida_message_id' => $keptQuestion->id, 'proposal_id' => 4242],
        ]);

        Schema::disableForeignKeyConstraints();
        try {
            $this->actingAs($this->owner)->deleteJson("/web-api/mida/conversations/{$doomed->id}")->assertOk();
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        // Âncora positiva: a outra conversa da mesma pessoa continua inteira.
        $this->assertSame(['Pergunta que fica'], DB::table('mida_messages')->where('conversation_id', $kept->id)->pluck('content')->all());
        $this->assertSame('Removido', $keptQuestion->fresh()->content, 'Unproven retained bytes must not become publicly readable.');
        $this->assertDatabaseMissing('mida_conversations', ['id' => $doomed->id]);
        $this->assertSame(0, MidaMessage::where('conversation_id', $doomed->id)->count());
        $this->assertSame(
            [$keptQuestion->id],
            DB::table('mida_message_proposals')->where('proposal_id', 4242)->pluck('mida_message_id')->all(),
        );
    }
}
