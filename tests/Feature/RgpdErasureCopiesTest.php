<?php

namespace Tests\Feature;

use App\Http\Controllers\LeadController;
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
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesProcessEmailFixtures;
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
    use MakesProcessEmailFixtures, RefreshDatabase;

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

    public function test_an_enquiry_through_another_agent_or_without_agent_is_anonymised_too(): void
    {
        $ceo = $this->userWithRole('CEO');
        $agent = $this->userWithRole('RealEstateAgent');
        $otherAgent = $this->userWithRole('RealEstateAgent');
        $lead = LeadCaptureService::captureFromRealEstate($this->realEstateLead($agent));
        $viaOtherAgent = $this->realEstateLead($otherAgent);
        $this->assertSame($lead->id, LeadCaptureService::captureFromRealEstate($viaOtherAgent)->id);
        $noAgent = $this->realEstateLead($agent);
        $noAgent->update(['agent_id' => null]);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        foreach ([$viaOtherAgent->id, $noAgent->id] as $id) {
            $this->assertNull(DB::table('real_estate_leads')->where('id', $id)->value('email'));
        }
    }

    public function test_a_contact_or_link_of_another_lead_keeps_its_real_estate_row(): void
    {
        $ceo = $this->userWithRole('CEO');
        $agent = $this->userWithRole('RealEstateAgent');
        $lead = Lead::create(['name' => 'Pessoa Sintética', 'email' => 'lf100644@invalid.example', 'owner_id' => $ceo->id,
            'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);
        $linkedRow = $this->realEstateLead($agent);
        Lead::create(['name' => 'Outra Sintética', 'email' => 'outra100644@invalid.example', 'real_estate_lead_id' => $linkedRow->id, 'owner_id' => $ceo->id,
            'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);
        $sharedRow = $this->realEstateLead($agent);
        $sharedRow->update(['email' => 'partilhado100644@invalid.example', 'phone' => '918880644']);
        $sharing = Lead::create(['name' => 'Com Partilha', 'email' => 'partilhado100644@invalid.example', 'owner_id' => $ceo->id,
            'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);
        Lead::create(['name' => 'Com Partilha Dois', 'email' => 'partilhado100644@invalid.example', 'owner_id' => $ceo->id,
            'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();
        $this->actingAs($ceo)->delete(route('leads.destroy', $sharing->id))->assertRedirect();

        $this->assertDatabaseHas('real_estate_leads', ['id' => $linkedRow->id, 'email' => 'lf100644@invalid.example']);
        $this->assertDatabaseHas('real_estate_leads', ['id' => $sharedRow->id, 'email' => 'partilhado100644@invalid.example']);
    }

    private const PERSONAL = ['name', 'email', 'phone', 'notes', 'ip_address', 'user_agent'];

    /** Pedido de outra pessoa que o dedupe junta à lead da pessoa A. */
    private function mergedEnquiry(User $agent, Lead $lead, array $overrides): RealEstateLead
    {
        $row = $this->realEstateLead($agent);
        $row->update($overrides);
        $this->assertSame($lead->id, LeadCaptureService::captureFromRealEstate($row)->id, 'o dedupe devia juntar o pedido à lead de A');

        return $row;
    }

    private function assertKept(RealEstateLead $row): void
    {
        $now = DB::table('real_estate_leads')->where('id', $row->id)->first();
        foreach (self::PERSONAL as $column) {
            $this->assertSame($row->{$column}, $now->{$column}, "real_estate_leads.{$column} de outra pessoa foi apagado.");
        }
        $this->assertNull($now->erased_at);
    }

    private function assertErased(int $id): void
    {
        $row = DB::table('real_estate_leads')->where('id', $id)->first();
        foreach (self::PERSONAL as $column) {
            $this->assertNull($row->{$column}, "real_estate_leads.{$column} ficou com dados da pessoa apagada.");
        }
        $this->assertNotNull($row->erased_at);
    }

    private function assertFlagged(int $leadId, int $rowId): void
    {
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => str_contains($message, 'LF-100644: pedidos imobiliários')
            && ($context['lead_id'] ?? null) === $leadId && in_array($rowId, $context['real_estate_lead_ids'] ?? [], true))->once();
    }

    /** Revisão #65 (MEDIUM): o mesmo telefone não prova que é a mesma pessoa. */
    public function test_another_person_sharing_only_the_phone_keeps_their_enquiry(): void
    {
        Log::spy();
        $ceo = $this->userWithRole('CEO');
        $agent = $this->userWithRole('RealEstateAgent');
        $own = $this->realEstateLead($agent);
        $lead = LeadCaptureService::captureFromRealEstate($own);
        $other = $this->mergedEnquiry($agent, $lead, ['name' => 'Outra Pessoa', 'email' => 'outra100644@invalid.example', 'notes' => 'Nota de B']);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        $this->assertErased($own->id);
        $this->assertKept($other);
        $this->assertFlagged($lead->id, $other->id);
    }

    /**
     * Um pedido não ligado à lead só sai com dois identificadores iguais (um
     * deles um contacto) e nenhum diferente; senão fica e é sinalizado.
     */
    public static function unlinkedEnquiries(): array
    {
        return [
            'telefone e nome, sem email' => [['email' => null], true],
            'email e nome, sem telefone' => [['phone' => null], true],
            'telefone, sem email, outro nome' => [['email' => null, 'name' => 'Outra Pessoa'], false],
            'telefone, sem email nem nome' => [['email' => null, 'name' => null], false],
            'email partilhado, outro telefone' => [['phone' => '918880644'], false],
            'email partilhado, sem telefone, outro nome' => [['phone' => null, 'name' => 'Outra Pessoa'], false],
            'email partilhado, sem telefone nem nome' => [['phone' => null, 'name' => null], false],
            // Revisão t3y 17/11: o mesmo email E telefone com o nome completado não é outra pessoa.
            'nome completado, o mesmo email e telefone' => [['name' => 'Pessoa Sintética Silva'], true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unlinkedEnquiries')]
    public function test_an_unlinked_enquiry_needs_two_agreeing_identifiers_and_no_conflict(array $overrides, bool $erased): void
    {
        Log::spy();
        $ceo = $this->userWithRole('CEO');
        $agent = $this->userWithRole('RealEstateAgent');
        $lead = LeadCaptureService::captureFromRealEstate($this->realEstateLead($agent));
        $row = $this->mergedEnquiry($agent, $lead, $overrides);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        if ($erased) {
            $this->assertErased($row->id);
        } else {
            $this->assertKept($row);
            $this->assertFlagged($lead->id, $row->id);
        }
    }

    /**
     * Revisão #80 — a ligação não prova a identidade: com o nome e o email da
     * lead corrigidos à mão, o pedido ligado já não coincide e fica para
     * confirmação (antes saía sempre).
     */
    public function test_the_linked_enquiry_is_kept_for_review_when_its_contacts_differ_from_the_lead(): void
    {
        Log::spy();
        $ceo = $this->userWithRole('CEO');
        $agent = $this->userWithRole('RealEstateAgent');
        $own = $this->realEstateLead($agent);
        $lead = LeadCaptureService::captureFromRealEstate($own);
        $lead->update(['name' => 'Nome Corrigido', 'email' => 'corrigido100644@invalid.example']);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        $this->assertKept($own);
        $this->assertFlagged($lead->id, $own->id);
    }

    /**
     * Revisão t3y 17/11 (#916) — o pedido do tracker do site (Api\RealEstateLeadController:
     * sem nome, email nem telefone, só IP e user agent) ligado à lead sai com ela.
     * O dedupe só liga por um contacto partilhado, por isso este pedido nasceu com a lead.
     */
    public function test_the_linked_tracker_enquiry_without_contacts_is_erased_with_its_lead(): void
    {
        Log::spy();
        $ceo = $this->userWithRole('CEO');
        $agent = $this->userWithRole('RealEstateAgent');
        $tracker = $this->realEstateLead($agent);
        $tracker->update(['name' => null, 'email' => null, 'phone' => null, 'notes' => null]);
        $lead = LeadCaptureService::captureFromRealEstate($tracker);
        $this->assertSame($tracker->id, (int) $lead->fresh()->real_estate_lead_id, 'o pedido do tracker devia ficar ligado à lead');

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        $this->assertErased($tracker->id);
    }

    /** Lead de A sem pedido ligado (formulário do site), com o contacto de A. */
    private function unlinkedLeadOfA(): Lead
    {
        return LeadCaptureService::capture(['source' => 'centro_lf', 'interest' => 'seguro',
            'name' => 'Pessoa Sintética', 'email' => 'lf100644@invalid.example', 'phone' => '919990644']);
    }

    /** O dedupe junta o pedido à lead de A e liga-o (real_estate_lead_id). */
    private function linkedEnquiry(User $agent, Lead $lead, array $overrides): RealEstateLead
    {
        $row = $this->mergedEnquiry($agent, $lead, $overrides);
        $this->assertSame($row->id, (int) $lead->fresh()->real_estate_lead_id, 'o dedupe devia ligar o pedido à lead de A');

        return $row;
    }

    /** Revisão #80 (reprodução do revisor): só o telefone de B coincide com A. */
    public function test_another_persons_enquiry_linked_by_phone_only_is_kept(): void
    {
        Log::spy();
        $ceo = $this->userWithRole('CEO');
        $agent = $this->userWithRole('RealEstateAgent');
        $lead = $this->unlinkedLeadOfA();
        $other = $this->linkedEnquiry($agent, $lead, ['name' => 'Outra Pessoa', 'email' => 'outra100644@invalid.example', 'notes' => 'Nota de B']);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        $this->assertKept($other);
        $this->assertFlagged($lead->id, $other->id);
    }

    /**
     * Revisão #80 — o pedido ligado passa pelo critério dos não ligados: dois
     * identificadores iguais (um deles um contacto) e nenhum diferente. Com
     * campos em falta, a ausência não conta como prova: só o telefone, ou só
     * o email, fica para confirmação.
     */
    public static function linkedEnquiries(): array
    {
        return [
            'o próprio pedido de A' => [[], true],
            'só o email diferente' => [['email' => 'outra100644@invalid.example'], false],
            'só o nome diferente' => [['name' => 'Outra Pessoa'], false],
            'só o telefone diferente' => [['phone' => '918880644'], false],
            'telefone e nome, sem email' => [['email' => null], true],
            'email e nome, sem telefone' => [['phone' => null], true],
            'só o telefone, sem email nem nome' => [['email' => null, 'name' => null], false],
            'só o email, sem telefone nem nome' => [['phone' => null, 'name' => null], false],
            // Revisão t3y 17/11: um nome completado ou abreviado com o mesmo email E
            // telefone é a mesma pessoa; com um só contacto continua a ficar.
            'nome completado, o mesmo email e telefone' => [['name' => 'Pessoa Sintética Silva'], true],
            'nome abreviado, o mesmo email e telefone' => [['name' => 'Pessoa'], true],
            'nome completado, só o telefone' => [['email' => null, 'name' => 'Pessoa Sintética Silva'], false],
            // t3y: palavras parecidas não são o mesmo nome («Ana» / «Anabela»): fica para confirmar.
            'nome parecido mas outro (Pessoa/Pessoal), o mesmo email e telefone' => [['name' => 'Pessoal'], false],
            'nome parecido mas outro (Pessoal Sintética), o mesmo email e telefone' => [['name' => 'Pessoal Sintética'], false],
            // Revisão 17/11 (B): o mesmo email e telefone de uma casa não chega se o
            // primeiro nome não coincide: só o apelido, ou outro nome com o de A dentro.
            'só o apelido de A, o mesmo email e telefone' => [['name' => 'Sintética'], false],
            'outro primeiro nome com o nome de A dentro, o mesmo email e telefone' => [['name' => 'Maria Pessoa Sintética'], false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('linkedEnquiries')]
    public function test_a_linked_enquiry_needs_two_agreeing_identifiers_and_no_conflict(array $overrides, bool $erased): void
    {
        Log::spy();
        $ceo = $this->userWithRole('CEO');
        $agent = $this->userWithRole('RealEstateAgent');
        $lead = $this->unlinkedLeadOfA();
        $row = $this->linkedEnquiry($agent, $lead, $overrides);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        if ($erased) {
            $this->assertErased($row->id);
        } else {
            $this->assertKept($row);
            $this->assertFlagged($lead->id, $row->id);
        }
    }

    /**
     * Revisão #80 — o dedupe enchia os campos vazios da lead de A com os de B
     * (risco residual: sem nome nem email, A ficava com a identidade de B e o
     * pedido de B saía). Desde o LF-100637 na main (#917), um match só pelo
     * telefone já não enche nada: A fica sem o email de B e o pedido de B fica
     * para confirmação nos dois casos.
     */
    public static function enrichedLeads(): array
    {
        return [
            'A sem email' => [['name' => 'Pessoa Sintética'], false],
            'A sem nome nem email' => [['name' => 'Sem nome'], false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('enrichedLeads')]
    public function test_an_enquiry_whose_contacts_the_dedupe_copied_into_the_lead(array $leadOfA, bool $erased): void
    {
        Log::spy();
        $ceo = $this->userWithRole('CEO');
        $agent = $this->userWithRole('RealEstateAgent');
        $lead = Lead::create($leadOfA + ['source' => 'centro_lf', 'phone' => '919990644', 'interest' => 'seguro', 'status' => 'novo']);
        $other = $this->linkedEnquiry($agent, $lead, ['name' => 'Outra Pessoa', 'email' => 'outra100644@invalid.example']);
        $this->assertNull($lead->fresh()->email, 'um match só pelo telefone não enche o email de A (LF-100637)');

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        if ($erased) {
            $this->assertErased($other->id);
        } else {
            $this->assertKept($other);
            $this->assertFlagged($lead->id, $other->id);
        }
    }

    /** Revisão #80 — nem a repetição nem o apagamento de outra lead com o telefone X apagam o pedido de B. */
    public function test_a_repeated_erasure_or_another_lead_with_the_phone_keeps_the_linked_enquiry_of_b(): void
    {
        Log::spy();
        $ceo = $this->userWithRole('CEO');
        $agent = $this->userWithRole('RealEstateAgent');
        $lead = $this->unlinkedLeadOfA();
        $other = $this->linkedEnquiry($agent, $lead, ['name' => 'Outra Pessoa', 'email' => 'outra100644@invalid.example']);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();
        (new \ReflectionMethod(LeadController::class, 'anonymiseRealEstateSource'))->invoke(app(LeadController::class), $lead);
        $later = LeadCaptureService::capture(['source' => 'centro_lf', 'interest' => 'seguro',
            'name' => 'Terceira Pessoa', 'email' => 'terceira100644@invalid.example', 'phone' => '919990644']);
        $this->assertNotSame($lead->id, $later->id);
        $this->actingAs($ceo)->delete(route('leads.destroy', $later->id))->assertRedirect();

        $this->assertKept($other);
        RealEstateLead::find($other->id)->update(['name' => 'Outra Pessoa Editada']);
        $this->assertDatabaseHas('real_estate_leads', ['id' => $other->id, 'name' => 'Outra Pessoa Editada', 'erased_at' => null]);
    }

    /** O mida:reconcile-erasures recusa transações: ver MidaLeadErasureReconcileTest. */
    public function test_a_repeated_erasure_keeps_the_other_person_and_the_fence(): void
    {
        Log::spy();
        $ceo = $this->userWithRole('CEO');
        $agent = $this->userWithRole('RealEstateAgent');
        $own = $this->realEstateLead($agent);
        $lead = LeadCaptureService::captureFromRealEstate($own);
        $other = $this->mergedEnquiry($agent, $lead, ['name' => 'Outra Pessoa', 'email' => 'outra100644@invalid.example']);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();
        $erasedAt = DB::table('real_estate_leads')->where('id', $own->id)->value('erased_at');
        $this->travel(5)->minutes();
        (new \ReflectionMethod(LeadController::class, 'anonymiseRealEstateSource'))->invoke(app(LeadController::class), $lead);

        $this->assertErased($own->id);
        $this->assertSame($erasedAt, DB::table('real_estate_leads')->where('id', $own->id)->value('erased_at'));
        $this->assertKept($other);
        // O pedido de B continua editável e sem a marca: não ficou atrás do trigger.
        RealEstateLead::find($other->id)->update(['name' => 'Outra Pessoa Editada']);
        $this->assertDatabaseHas('real_estate_leads', ['id' => $other->id, 'name' => 'Outra Pessoa Editada', 'erased_at' => null]);
    }

    private function leadReadBy(User $reader, array $attributes): Lead
    {
        $lead = Lead::create($attributes + ['owner_id' => $reader->id, 'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);
        $chat = MidaConversation::create(['user_id' => $reader->id, 'title' => 'Leads da semana']);
        MidaMessage::create(['conversation_id' => $chat->id, 'role' => 'assistant', 'content' => 'Lida.', 'tool_calls' => [
            'tool_evidence' => [app(MidaToolEvidence::class)->captureRow('list_leads', ['id' => $lead->id, 'name' => $lead->name], [], $reader)],
            'tool_lead_ids' => [$lead->id],
        ]]);

        return $lead;
    }

    public function test_a_phone_another_lead_still_has_keeps_the_memory(): void
    {
        $ceo = $this->userWithRole('CEO');
        $lead = $this->leadReadBy($ceo, ['name' => 'Pessoa Sintética', 'phone' => '919990644']);
        $this->leadReadBy($ceo, ['name' => 'Familiar Sintético', 'phone' => '+351 919 990 644']);
        $memory = MidaMemory::create(['user_id' => $ceo->id, 'key' => 'familia', 'value' => 'Ligar ao 919990644 para o Familiar']);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        $this->assertDatabaseHas('mida_memories', ['id' => $memory->id]);
    }

    public function test_a_contact_a_staff_member_has_keeps_their_memory(): void
    {
        $ceo = $this->userWithRole('CEO');
        $staff = User::factory()->create(['email' => 'staff100644@invalid.example', 'phone_number' => '919 990 645']);
        $lead = $this->leadReadBy($ceo, ['name' => 'Pessoa Sintética', 'email' => 'STAFF100644@invalid.example', 'phone' => '919990645']);
        $byEmail = MidaMemory::create(['user_id' => $staff->id, 'key' => 'email', 'value' => 'O meu email é staff100644@invalid.example']);
        $byPhone = MidaMemory::create(['user_id' => $staff->id, 'key' => 'phone', 'value' => 'O meu telefone é 919990645']);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        $this->assertDatabaseHas('mida_memories', ['id' => $byEmail->id]);
        $this->assertDatabaseHas('mida_memories', ['id' => $byPhone->id]);
    }

    public function test_a_contact_or_name_a_process_holder_has_keeps_the_memory(): void
    {
        $this->setUpProcessEmail();
        $ceo = $this->userWithRole('CEO');
        [, $holder] = $this->creditProcess($ceo, 'LF-100644-H', 'Titular Sintético');
        $holder->forceFill(['email' => 'titular100644@invalid.example', 'phone_number' => '919 990 646'])->save();
        $lead = $this->leadReadBy($ceo, ['name' => 'Titular Sintético', 'email' => 'titular100644@invalid.example', 'phone' => '919990646']);
        $byEmail = MidaMemory::create(['user_id' => $ceo->id, 'key' => 'email', 'value' => 'Escrever a titular100644@invalid.example']);
        $byPhone = MidaMemory::create(['user_id' => $ceo->id, 'key' => 'phone', 'value' => 'Ligar ao 919990646']);
        $byName = MidaMemory::create(['user_id' => $ceo->id, 'key' => 'nome', 'value' => 'Falar com o Titular Sintético']);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        foreach ([$byEmail, $byPhone, $byName] as $memory) {
            $this->assertDatabaseHas('mida_memories', ['id' => $memory->id]);
        }
    }

    public function test_a_name_inside_a_longer_name_keeps_the_memory(): void
    {
        $ceo = $this->userWithRole('CEO');
        $lead = $this->leadReadBy($ceo, ['name' => 'Ana Silva']);
        $longer = MidaMemory::create(['user_id' => $ceo->id, 'key' => 'a', 'value' => 'Falar com Ana Silva Costa amanhã']);
        $particle = MidaMemory::create(['user_id' => $ceo->id, 'key' => 'b', 'value' => 'Falar com Ana Silva da Costa amanhã']);
        $prefixed = MidaMemory::create(['user_id' => $ceo->id, 'key' => 'c', 'value' => 'Falar com Maria Ana Silva amanhã']);
        $whole = MidaMemory::create(['user_id' => $ceo->id, 'key' => 'd', 'value' => 'Falar com Ana Silva amanhã']);
        // LF-100644 (F5): em minúsculas não se distingue «ana silva amanhã» de
        // «ana silva costa»; a memória fica e vai para confirmação.
        $lower = MidaMemory::create(['user_id' => $ceo->id, 'key' => 'e', 'value' => 'falar com ana silva amanhã']);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        foreach ([$longer, $particle, $prefixed, $lower] as $memory) {
            $this->assertDatabaseHas('mida_memories', ['id' => $memory->id]);
        }
        $this->assertDatabaseMissing('mida_memories', ['id' => $whole->id]);
        $review = json_decode((string) \Illuminate\Support\Facades\DB::table('lead_deletions')->where('lead_id', $lead->id)->value('mida_memory_review_ids'), true);
        $this->assertEqualsCanonicalizing([$longer->id, $particle->id, $prefixed->id, $lower->id], $review);
    }

    public function test_a_placeholder_or_shared_name_deletes_no_memory(): void
    {
        $ceo = $this->userWithRole('CEO');
        Lead::create(['name' => 'nome repetido', 'owner_id' => $ceo->id, 'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);
        foreach ([Lead::PLACEHOLDER_NAME, 'Interesse imobiliário', 'Nome Repetido'] as $i => $name) {
            $lead = $this->leadReadBy($ceo, ['name' => $name, 'phone' => '91999070'.$i]);
            $memory = MidaMemory::create(['user_id' => $ceo->id, 'key' => 'nome'.$i, 'value' => "Nota sobre {$name} e mais nada"]);

            $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

            $this->assertDatabaseHas('mida_memories', ['id' => $memory->id]);
        }
    }

    public function test_a_unique_name_deletes_the_memory_of_who_read_the_lead_only(): void
    {
        $ceo = $this->userWithRole('CEO');
        $other = $this->userWithRole('CEO');
        $lead = $this->leadReadBy($ceo, ['name' => 'Pessoa Sintética']);
        $reader = MidaMemory::create(['user_id' => $ceo->id, 'key' => 'nome', 'value' => 'Nota sobre Pessoa Sintética']);
        $homonym = MidaMemory::create(['user_id' => $other->id, 'key' => 'nome', 'value' => 'Nota sobre Pessoa Sintética']);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        $this->assertDatabaseMissing('mida_memories', ['id' => $reader->id]);
        $this->assertDatabaseHas('mida_memories', ['id' => $homonym->id]);
    }

    /** O estado da memória vive na ligação separada: lê-se por outra, fora da transação do teste. */
    private function memoryLifecycle(int $memoryId): ?object
    {
        config(['database.connections.lf100644_probe' => config('database.connections.'.config('database.default'))]);
        try {
            return DB::connection('lf100644_probe')->table('mida_memory_lifecycles')->where('memory_id', $memoryId)->first();
        } finally {
            DB::purge('lf100644_probe');
        }
    }

    public function test_a_rolled_back_erasure_leaves_the_memory_alive_and_not_revoked(): void
    {
        $ceo = $this->userWithRole('CEO');
        $lead = Lead::create(['name' => 'Pessoa Sintética', 'phone' => '919990644', 'owner_id' => $ceo->id,
            'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);
        $memory = MidaMemory::create(['user_id' => $ceo->id, 'key' => 'contacto', 'value' => 'Ligar ao 919990644']);
        $chat = MidaConversation::create(['user_id' => $ceo->id, 'title' => 'Leads da semana']);
        $message = MidaMessage::create(['conversation_id' => $chat->id, 'role' => 'assistant', 'content' => 'A Pessoa Sintética tem o telefone 919990644.', 'tool_calls' => [
            'tool_evidence' => [app(MidaToolEvidence::class)->captureRow('list_leads', ['id' => $lead->id, 'name' => $lead->name], [], $ceo)],
            'tool_lead_ids' => [$lead->id],
        ]]);
        Lead::deleting(function () {
            throw new \RuntimeException('Falha sintética a meio do apagamento.');
        });

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertServerError();

        $this->assertDatabaseHas('leads', ['id' => $lead->id]);
        $this->assertDatabaseHas('mida_memories', ['id' => $memory->id]);
        $this->assertNull($this->memoryLifecycle($memory->id));
        $this->assertSame('A Pessoa Sintética tem o telefone 919990644.', DB::table('mida_messages')->where('id', $message->id)->value('content'));
        $this->assertDatabaseMissing('lead_deletions', ['lead_id' => $lead->id]);
    }

    public function test_a_committed_erasure_revokes_the_memory_it_deletes(): void
    {
        $ceo = $this->userWithRole('CEO');
        $lead = Lead::create(['name' => 'Pessoa Sintética', 'phone' => '919990644', 'owner_id' => $ceo->id,
            'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);
        $memory = MidaMemory::create(['user_id' => $ceo->id, 'key' => 'contacto', 'value' => 'Ligar ao 919990644']);

        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id))->assertRedirect();

        $this->assertDatabaseMissing('mida_memories', ['id' => $memory->id]);
        $this->assertTrue((bool) $this->memoryLifecycle($memory->id)?->revoked);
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

    public function test_a_mida_turn_saved_during_the_erasure_is_purged_after_the_commit(): void
    {
        $ceo = $this->userWithRole('CEO');
        $lead = Lead::create(['name' => 'Pessoa Sintética', 'phone' => '919990644', 'owner_id' => $ceo->id,
            'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal']);
        $receipt = app(MidaToolEvidence::class)->captureRow('list_leads', ['id' => $lead->id, 'name' => $lead->name], [], $ceo);
        $chat = MidaConversation::create(['user_id' => $ceo->id, 'title' => 'Leads da semana']);

        // Um turno validado com a lead ainda de pé grava durante o apagamento.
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
