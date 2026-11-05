<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyEmailHistory;
use App\Models\CandidateNote;
use App\Models\House;
use App\Models\Lead;
use App\Models\LeadDeletion;
use App\Models\MidaConversation;
use App\Models\MidaMemory;
use App\Models\MidaMessage;
use App\Models\RealEstateLead;
use App\Models\User;
use App\Services\LeadCaptureService;
use App\Services\Mida\MidaToolEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100644 — o apagamento RGPD não pode deixar cópias da pessoa:
 *  - a lead imobiliária de origem (real_estate_leads) da lead apagada no
 *    Centro de Leads (auditoria run 2, #21);
 *  - o texto das conversas da Mida que leram a lead (#49);
 *  - as notas de entrevista e o histórico de emails do candidato apagado,
 *    mesmo sem cascata da base de dados (MyISAM em dev, #37).
 */
class RgpdErasureCopiesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        foreach (['CEO', 'RealEstateAgent'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $user->assignRole($roleName);

        return $user;
    }

    private function realEstateLead(User $agent): RealEstateLead
    {
        $house = House::create([
            'title' => 'Casa sintética', 'listing_type' => 'buy', 'location' => 'Rua Teste 1',
            'city' => 'Braga', 'property_type' => 'apartment', 'price' => 250000,
            'bedrooms' => 3, 'bathrooms' => 2, 'area' => 120, 'agent_id' => $agent->id, 'is_active' => true,
        ]);

        return RealEstateLead::create([
            'house_id' => $house->id, 'agent_id' => $agent->id,
            'name' => 'Pessoa Sintética', 'email' => 'lf100644@invalid.example', 'phone' => '919990644',
            'inquiry_date' => now()->toDateString(), 'status' => 'interested', 'notes' => 'Nota sintética',
            'ip_address' => '192.0.2.10', 'user_agent' => 'SyntheticAgent/1.0',
        ]);
    }

    public function test_erasing_a_lead_anonymises_its_real_estate_source_row(): void
    {
        $ceo = $this->userWithRole('CEO');
        $agent = $this->userWithRole('RealEstateAgent');
        $rel = $this->realEstateLead($agent);
        $lead = LeadCaptureService::captureFromRealEstate($rel);
        $this->assertSame($rel->id, (int) $lead->real_estate_lead_id);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        $this->assertDatabaseHas(LeadDeletion::class, ['lead_id' => $lead->id]);
        $row = DB::table('real_estate_leads')->where('id', $rel->id)->first();
        $this->assertNotNull($row, 'A linha fica (estatística do agente), sem a pessoa.');
        foreach (['name', 'email', 'phone', 'notes', 'ip_address', 'user_agent'] as $column) {
            $this->assertNull($row->{$column}, "real_estate_leads.{$column} ficou com dados da pessoa apagada.");
        }
    }

    public function test_erasing_a_lead_keeps_unrelated_real_estate_rows(): void
    {
        $ceo = $this->userWithRole('CEO');
        $agent = $this->userWithRole('RealEstateAgent');
        $lead = LeadCaptureService::captureFromRealEstate($this->realEstateLead($agent));
        $other = $this->realEstateLead($agent);
        $other->update(['email' => 'outra100644@invalid.example', 'phone' => '918880644']);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        $this->assertDatabaseHas('real_estate_leads', ['id' => $other->id, 'email' => 'outra100644@invalid.example']);
    }

    public function test_a_second_enquiry_merged_into_the_lead_is_anonymised_too(): void
    {
        $ceo = $this->userWithRole('CEO');
        $agent = $this->userWithRole('RealEstateAgent');
        $first = $this->realEstateLead($agent);
        $lead = LeadCaptureService::captureFromRealEstate($first);
        // Segundo pedido da mesma pessoa (telefone escrito de outra forma):
        // junta-se à lead por email/telefone e a linha dele não fica ligada.
        $second = $this->realEstateLead($agent);
        $second->update(['phone' => '+351 919 990 644']);
        $this->assertSame($lead->id, LeadCaptureService::captureFromRealEstate($second)->id);
        $this->assertSame($first->id, (int) $lead->fresh()->real_estate_lead_id);
        $stranger = RealEstateLead::create(['house_id' => $first->house_id, 'agent_id' => $agent->id,
            'name' => 'Outra Pessoa', 'email' => 'outra100644@invalid.example', 'phone' => '918880644',
            'inquiry_date' => now()->toDateString(), 'status' => 'interested']);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        foreach ([$first->id, $second->id] as $id) {
            $row = DB::table('real_estate_leads')->where('id', $id)->first();
            $this->assertNull($row->email);
            $this->assertNull($row->phone);
            $this->assertNull($row->name);
        }
        $this->assertDatabaseHas('real_estate_leads', ['id' => $stranger->id, 'email' => 'outra100644@invalid.example', 'name' => 'Outra Pessoa']);
    }

    public function test_erasing_a_lead_deletes_the_mida_memories_that_name_it(): void
    {
        $ceo = $this->userWithRole('CEO');
        $lead = Lead::create(['name' => 'Pessoa Sintética', 'phone' => '919990644', 'email' => 'lf100644@invalid.example',
            'owner_id' => $ceo->id, 'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);
        $byPhone = MidaMemory::create(['user_id' => $ceo->id, 'key' => 'contacto', 'value' => 'Ligar ao 919990644 na sexta']);
        $byEmail = MidaMemory::create(['user_id' => $ceo->id, 'key' => 'email', 'value' => 'Escrever a lf100644@invalid.example']);
        $spaced = MidaMemory::create(['user_id' => $ceo->id, 'key' => 'contacto2', 'value' => 'Telefone 919 990 644']);
        $keep = MidaMemory::create(['user_id' => $ceo->id, 'key' => 'format', 'value' => 'Responde com frases curtas']);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        $this->assertDatabaseMissing('mida_memories', ['id' => $byPhone->id]);
        $this->assertDatabaseMissing('mida_memories', ['id' => $byEmail->id]);
        $this->assertDatabaseMissing('mida_memories', ['id' => $spaced->id]);
        $this->assertDatabaseHas('mida_memories', ['id' => $keep->id]);
    }

    public function test_erasing_a_lead_purges_the_mida_text_that_read_it(): void
    {
        $ceo = $this->userWithRole('CEO');
        $lead = Lead::create(['name' => 'Pessoa Sintética', 'phone' => '919990644', 'owner_id' => $ceo->id,
            'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);
        $other = Lead::create(['name' => 'Outra Sintética', 'owner_id' => $ceo->id,
            'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);

        $evidence = app(MidaToolEvidence::class);
        $receipt = fn (Lead $l) => $evidence->captureRow('list_leads', ['id' => $l->id, 'name' => $l->name], [], $ceo);
        $chat = MidaConversation::create(['user_id' => $ceo->id, 'title' => 'Leads da semana']);
        $about = MidaMessage::create(['conversation_id' => $chat->id, 'role' => 'assistant',
            'content' => 'A Pessoa Sintética tem o telefone 919990644.',
            'tool_calls' => ['tool_evidence' => [$receipt($lead)], 'tool_lead_ids' => [$lead->id]]]);
        $otherChat = MidaConversation::create(['user_id' => $ceo->id, 'title' => 'Outra conversa']);
        $unrelated = MidaMessage::create(['conversation_id' => $otherChat->id, 'role' => 'assistant',
            'content' => 'A Outra Sintética não tem telefone.',
            'tool_calls' => ['tool_evidence' => [$receipt($other)], 'tool_lead_ids' => [$other->id]]]);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        // Sem abrir a conversa: o texto sai da base de dados, não só do ecrã.
        $stored = DB::table('mida_messages')->where('id', $about->id)->first();
        $this->assertStringNotContainsString('919990644', (string) $stored->content);
        $this->assertNotContains($lead->id, array_map('intval', json_decode((string) $stored->tool_calls, true)['tool_lead_ids'] ?? []));
        $this->assertSame('A Outra Sintética não tem telefone.', DB::table('mida_messages')->where('id', $unrelated->id)->value('content'));
        $this->assertSame('Outra conversa', DB::table('mida_conversations')->where('id', $otherChat->id)->value('title'));
    }

    public function test_a_mida_turn_saved_after_the_first_scan_is_purged_after_the_commit(): void
    {
        $ceo = $this->userWithRole('CEO');
        $lead = Lead::create(['name' => 'Pessoa Sintética', 'phone' => '919990644', 'owner_id' => $ceo->id,
            'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);
        $receipt = app(MidaToolEvidence::class)->captureRow('list_leads', ['id' => $lead->id, 'name' => $lead->name], [], $ceo);
        $chat = MidaConversation::create(['user_id' => $ceo->id, 'title' => 'Leads da semana']);

        // Um turno validado com a lead ainda de pé grava já depois da primeira passagem.
        $late = null;
        Lead::deleted(function () use (&$late, $chat, $lead, $receipt) {
            $late = MidaMessage::create(['conversation_id' => $chat->id, 'role' => 'assistant',
                'content' => 'O telefone é 919990644.',
                'tool_calls' => ['tool_evidence' => [$receipt], 'tool_lead_ids' => [$lead->id]]]);
        });

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        $this->assertNotNull($late);
        $this->assertSame('Removido', DB::table('mida_messages')->where('id', $late->id)->value('content'));
    }

    public function test_deleting_a_candidate_removes_notes_and_email_history_without_a_db_cascade(): void
    {
        $ceo = $this->userWithRole('CEO');
        $candidate = AcademyCandidate::create([
            'nome_completo' => 'Candidata Sintética', 'email' => 'cand100644@invalid.example',
            'contacto' => '910000644', 'status' => 'pending',
        ]);
        CandidateNote::create(['candidate_id' => $candidate->id, 'user_id' => $ceo->id, 'note' => 'Nota de entrevista sintética']);
        AcademyEmailHistory::create(['candidate_id' => $candidate->id, 'email_type' => '1st_email', 'sent_at' => now(), 'sent_by' => $ceo->id]);

        // Em MyISAM não há chave estrangeira: sem verificação de FKs o InnoDB
        // também não faz a cascata, que é o que o apagamento não pode supor.
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            $this->actingAs($ceo)->delete(route('academy.candidates.destroy', $candidate->id))->assertRedirect();
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $this->assertDatabaseMissing('academy_candidates', ['id' => $candidate->id]);
        $this->assertSame(0, DB::table('candidate_notes')->where('candidate_id', $candidate->id)->count());
        $this->assertSame(0, DB::table('academy_email_history')->where('candidate_id', $candidate->id)->count());
    }
}
