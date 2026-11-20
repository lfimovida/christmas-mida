<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BankFine;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Mida\MidaSystemPrompt;
use App\Services\Mida\MidaToolRegistry;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MidaDocumentReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private int $requirementOrder = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->manager = $this->user('CreditManager');
    }

    private function user(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role);
        return $user;
    }

    private function process(string $stage = 'Documentos Aprovados'): Proposal
    {
        $status = ProposalStatus::where('slug', 'mida-doc-review')->first()
            ?? ProposalStatus::forceCreate(['slug' => 'mida-doc-review', 'name' => 'Revisão documental', 'business_sector_id' => 2]);
        $proposal = Proposal::create(['business_sector_id' => 2, 'proposal_status_id' => $status->id,
            'creator_id' => $this->manager->id, 'stage' => $stage, 'priority' => 'media']);
        $funding = FundingProposal::create(['proposal_id' => $proposal->id,
            'financing_type' => 'TestReview', 'requested_capital' => 100000]);
        AccountHolder::forceCreate(['funding_proposal_id' => $funding->id,
            'name' => 'Titular Um', 'email' => 'one@example.test', 'phone_number' => '912345678', 'first_holder' => true]);
        return $proposal;
    }

    private function holder(Proposal $proposal): AccountHolder
    {
        return AccountHolder::where('funding_proposal_id', FundingProposal::where('proposal_id', $proposal->id)->value('id'))->firstOrFail();
    }

    private function requirement(string $title, array $attributes = []): FundingRequiredDocument
    {
        return FundingRequiredDocument::create($attributes + ['financing_type' => 'TestReview',
            'title' => $title, 'is_required' => true, 'is_per_holder' => false, 'order' => ++$this->requirementOrder]);
    }

    private function document(Proposal $proposal, ?FundingRequiredDocument $req, array $attributes = []): Document
    {
        return Document::forceCreate($attributes + ['proposal_id' => $proposal->id,
            'funding_required_document_id' => $req?->id, 'name' => 'ficheiro.pdf',
            'path' => 'test/document.pdf', 'document_type' => 'funding_required',
            'submitted_at' => now(), 'review_status' => 'pending']);
    }

    private function fine(Proposal $proposal, string $bank = 'CGD', array $attributes = []): BankFine
    {
        return BankFine::create($attributes + ['proposal_id' => $proposal->id,
            'bank_name' => $bank, 'path' => 'test/fine.pdf']);
    }

    private function column(Proposal $proposal, string $bank, array $attributes = []): FundingSimulationMap
    {
        return FundingSimulationMap::create($attributes + ['proposal_id' => $proposal->id,
            'bank_name' => $bank, 'scenario_index' => 0, 'prestacao' => '350']);
    }

    private function toolResult(int $id, ?User $user = null): array
    {
        $result = app(MidaToolRegistry::class)->execute('get_process_documents_status', ['process_id' => $id], $user ?? $this->manager);
        return [$result['ok'], json_decode($result['content'], true, 512, JSON_THROW_ON_ERROR)];
    }

    private function review(Proposal $proposal, ?User $user = null): array
    {
        [$ok, $payload] = $this->toolResult($proposal->id, $user);
        $this->assertTrue($ok, json_encode($payload));
        return $payload;
    }

    public function test_complete_checklist_is_approved_with_explicit_empty_other_states(): void
    {
        $p = $this->process();
        $this->document($p, $this->requirement('IRS'), ['review_status' => 'approved']);
        $data = $this->review($p);
        $this->assertSame(1, $data['slots_total']);
        $this->assertSame(1, $data['slots_filled']);
        foreach (['missing_documents', 'pending_documents', 'rejected_documents'] as $key) {
            $this->assertSame([], $data[$key]);
        }
        $this->assertCount(1, $data['approved_documents']);
        $this->assertSame('approved', $data['checklist'][0]['category_status']);
        $this->assertSame(0, $data['other_documents_count']);
    }

    public function test_four_states_and_internal_uploads_follow_panel_verdicts(): void
    {
        $p = $this->process();
        $this->requirement('Em falta');
        foreach (['pending', 'rejected', 'approved'] as $status) {
            $this->document($p, $this->requirement($status), ['review_status' => $status]);
        }
        $this->document($p, $this->requirement('Interno'), ['created_by' => $this->manager->id, 'review_status' => 'rejected']);
        $data = $this->review($p);
        $this->assertSame(['Em falta'], $data['missing_documents']);
        $this->assertSame(4, $data['slots_filled']);
        $this->assertCount(1, $data['pending_documents']);
        $this->assertCount(1, $data['rejected_documents']);
        $this->assertCount(2, $data['approved_documents']);
        $this->assertSame(['nao_submetido', 'pending', 'rejected', 'approved', 'approved'], array_column($data['checklist'], 'category_status'));
        $this->assertSame('internal_upload', $data['approved_documents'][1]['status_origin']);
    }

    public function test_category_verdicts_match_the_actual_process_panel_payload(): void
    {
        $p = $this->process();
        $this->requirement('Em falta');
        foreach (['pending', 'rejected', 'approved'] as $status) {
            $this->document($p, $this->requirement($status), ['review_status' => $status]);
        }
        $response = $this->actingAs($this->manager)->get('/processos/detalhe/'.$p->id);
        $response->assertOk();
        $panel = $response->viewData('page')['props']['sharedRequiredDocuments'];
        $this->assertSame(array_column($panel, 'category_status'), array_column($this->review($p)['checklist'], 'category_status'));
    }

    public function test_multiple_files_rejected_wins_and_optional_missing_is_not_required(): void
    {
        $p = $this->process();
        $req = $this->requirement('Recibos');
        foreach (['approved', 'pending', 'rejected'] as $status) {
            $this->document($p, $req, ['review_status' => $status]);
        }
        $this->requirement('Opcional', ['is_required' => false]);
        $data = $this->review($p);
        $this->assertSame('rejected', $data['checklist'][0]['category_status']);
        $this->assertSame(1, $data['slots_total']);
        $this->assertSame([], $data['missing_documents']);
        $this->assertSame('nao_submetido', $data['checklist'][1]['category_status']);
    }

    public function test_two_holders_and_shared_requirement_are_distinguished(): void
    {
        $p = $this->process();
        $first = $this->holder($p);
        $second = AccountHolder::forceCreate(['funding_proposal_id' => $first->funding_proposal_id,
            'name' => 'Titular Dois', 'email' => 'two@example.test', 'phone_number' => '912345679', 'first_holder' => false]);
        $req = $this->requirement('IRS', ['is_per_holder' => true]);
        $this->document($p, $req, ['account_holder_id' => $first->id, 'review_status' => 'approved']);
        $this->document($p, $this->requirement('Escritura'), ['review_status' => 'approved']);
        $data = $this->review($p);
        $this->assertSame(['IRS — Titular Dois'], $data['missing_documents']);
        $this->assertSame(3, $data['slots_total']);
        $this->assertSame([$first->id, $second->id, null], array_column($data['checklist'], 'account_holder_id'));
    }

    public function test_drafts_and_purged_files_do_not_fill_or_enter_review(): void
    {
        $p = $this->process();
        $req = $this->requirement('IRS');
        $this->document($p, $req, ['submitted_at' => null]);
        $this->document($p, $req, ['purged_at' => now(), 'review_status' => 'approved']);
        $data = $this->review($p);
        $this->assertSame(['IRS'], $data['missing_documents']);
        $this->assertSame([], $data['checklist'][0]['files']);
        $this->assertSame([], $data['approved_documents']);
        $this->assertSame([], $data['pending_documents']);
    }

    public function test_creation_cc_counts_but_passport_and_purged_identity_do_not(): void
    {
        $p = $this->process();
        $holder = $this->holder($p);
        $this->requirement('Cartão de Cidadão', ['is_per_holder' => true]);
        $identity = ['account_holder_id' => $holder->id, 'document_type' => 'cc',
            'is_sensitive' => true, 'submitted_at' => null, 'review_status' => 'approved'];
        $this->document($p, null, $identity + ['identity_document_type' => 'passport']);
        $this->document($p, null, $identity + ['identity_document_type' => 'cc', 'purged_at' => now()]);
        $this->assertSame(['Cartão de Cidadão — Titular Um'], $this->review($p)['missing_documents']);
        $this->document($p, null, $identity + ['identity_document_type' => null, 'document_side' => 'front']);
        $data = $this->review($p);
        $this->assertSame([], $data['missing_documents']);
        $this->assertCount(1, $data['approved_documents']);
        $this->assertSame('Cartão de Cidadão (frente)', $data['approved_documents'][0]['label']);
    }

    public function test_cc_also_linked_to_a_staff_slot_keeps_the_identity_verdict_shown_by_the_panel(): void
    {
        $p = $this->process();
        $req = $this->requirement('Cartão de Cidadão', ['is_per_holder' => true]);
        $this->document($p, $req, ['account_holder_id' => $this->holder($p)->id,
            'document_type' => 'cc', 'identity_document_type' => 'cc', 'is_sensitive' => true,
            'created_by' => $this->manager->id, 'review_status' => 'pending']);
        $data = $this->review($p);
        $this->assertSame('pending', $data['checklist'][0]['category_status']);
        $this->assertCount(1, $data['pending_documents']);
        $this->assertSame([], $data['approved_documents']);
    }

    public function test_other_documents_matches_holder_attachments_and_staff_slots_without_duplicates(): void
    {
        $p = $this->process();
        $p->update(['docs_submitted_at' => now()]);
        $holder = $this->holder($p);
        $req = $this->requirement('IRS', ['is_per_holder' => true]);
        $this->document($p, $req, ['account_holder_id' => $holder->id, 'created_by' => $this->manager->id]);
        $this->document($p, null, ['account_holder_id' => $holder->id, 'document_type' => 'other']);
        $this->document($p, null, ['account_holder_id' => $holder->id, 'purged_at' => now()]);
        $obsolete = $this->requirement('Antigo', ['financing_type' => 'Tipo Antigo']);
        $this->document($p, $obsolete, ['account_holder_id' => $holder->id]);
        $this->document($p, $obsolete, ['account_holder_id' => $holder->id, 'submitted_at' => null]);
        $this->document($p, null, ['account_holder_id' => $holder->id, 'document_type' => 'cc']);
        // Top-level legacy payload is not rendered in the UI's Other Documents list.
        $this->document($p, null, ['document_type' => 'other']);
        $this->assertSame(3, $this->review($p)['other_documents_count']);
    }

    public function test_all_twenty_five_missing_requirements_and_legacy_type_fallback_are_returned(): void
    {
        $p = $this->process();
        for ($i = 1; $i <= 25; $i++) {
            $this->requirement('Documento '.$i);
        }
        $this->assertCount(25, $this->review($p)['missing_documents']);
        FundingProposal::where('proposal_id', $p->id)->update(['financing_type' => 'Tipo antigo']);
        $this->requirement('Legacy', ['financing_type' => 'Crédito Pessoal']);
        $this->assertSame(['Legacy'], $this->review($p)['missing_documents']);
    }

    public function test_fines_count_by_bank_scenario_and_missing_fine_only_for_offers(): void
    {
        $p = $this->process();
        $this->fine($p, 'Caixa Geral de Depósitos', ['scenario_type' => 'mista']);
        $this->column($p, 'CGD', ['scenario_type' => 'mista']);
        $this->column($p, 'BPI', ['scenario_type' => 'mista']);
        $this->column($p, 'BCP ATUAL', ['scenario_type' => 'mista']);
        $this->column($p, 'Santander', ['scenario_type' => 'mista', 'prestacao' => null, 'mensalidade' => '100000']);
        $data = $this->review($p)['fines'];
        $this->assertSame(1, $data['total']);
        $this->assertSame([['bank' => 'Caixa Geral de Depósitos', 'scenario_type' => 'mista', 'count' => 1]], $data['by_bank_scenario']);
        $this->assertSame([['bank' => 'CGD', 'has_valid_fine' => true], ['bank' => 'BPI', 'has_valid_fine' => false]], $data['scenarios'][0]['banks']);
        $this->assertSame([['bank' => 'BPI', 'scenario_index' => 0, 'scenario_type' => 'mista']], $data['missing']);
    }

    public function test_extra_offer_deleted_purged_moved_or_wrong_scenario_does_not_borrow_another_fine(): void
    {
        $p = $this->process();
        $main = $this->fine($p, 'CGD', ['scenario_type' => 'mista']);
        $offer = $this->fine($p, 'CGD', ['scenario_type' => 'mista', 'offer_label' => 'CGD – Obras']);
        $this->column($p, 'CGD', ['scenario_type' => 'mista', 'source_bank_fine_id' => $main->id]);
        $this->column($p, 'CGD – Obras', ['scenario_type' => 'mista', 'source_bank_fine_id' => $offer->id]);
        $this->column($p, 'CGD', ['scenario_index' => 1, 'scenario_type' => 'fixa']);
        $data = $this->review($p)['fines'];
        $this->assertSame(2, $data['by_bank_scenario'][0]['count']);
        $this->assertTrue($data['scenarios'][0]['banks'][1]['has_valid_fine']);
        $this->assertFalse($data['scenarios'][1]['banks'][0]['has_valid_fine']);
        $offer->update(['bank_name' => 'BPI', 'offer_label' => 'BPI – Obras']);
        $this->assertFalse($this->review($p)['fines']['scenarios'][0]['banks'][1]['has_valid_fine']);
        $offer->update(['purged_at' => now()]);
        $this->assertSame(1, $this->review($p)['fines']['total']);
        $offer->delete();
        $this->assertFalse($this->review($p)['fines']['scenarios'][0]['banks'][1]['has_valid_fine']);
    }

    public function test_orphaned_bare_bank_does_not_become_valid_from_name_fallback(): void
    {
        $p = $this->process();
        $gone = $this->fine($p);
        $this->column($p, 'CGD', ['source_bank_fine_id' => $gone->id]);
        $gone->delete();
        $this->fine($p);
        $data = $this->review($p)['fines'];
        $this->assertSame(1, $data['total']);
        $this->assertFalse($data['scenarios'][0]['banks'][0]['has_valid_fine']);
        $this->assertCount(1, $data['missing']);
    }

    public function test_hidden_sections_are_explicit_and_terminal_map_visibility_matches_panel(): void
    {
        $p = $this->process('RGPD enviado');
        $this->fine($p);
        $data = $this->review($p);
        $this->assertFalse($data['other_documents_available']);
        $this->assertFalse($data['documents_available']);
        $this->assertNull($data['slots_total']);
        $this->assertNull($data['other_documents_count']);
        $this->assertFalse($data['fines']['applicable']);
        $this->assertSame(0, $data['fines']['total']);
        $p->update(['stage' => 'Escriturado']);
        $this->assertFalse($this->review($p)['fines']['applicable']);
        $this->column($p, 'CGD');
        $this->assertTrue($this->review($p)['fines']['applicable']);
    }

    public function test_credit_team_manager_has_assignment_scope_not_supervisor_scope(): void
    {
        $p = $this->process();
        $gc = $this->user('CreditTeamManager', ['is_interno' => false]);
        $this->assertFalse($this->toolResult($p->id, $gc)[0]);
        $p->update(['credit_manager_id' => $gc->id]);
        $this->review($p, $gc);
        $lookup = app(MidaToolRegistry::class)->execute('get_process', ['id' => $p->id], $gc);
        $this->assertTrue($lookup['ok'], 'A gestora tem de conseguir resolver o processo antes da revisão.');
        $registry = app(MidaToolRegistry::class);
        $list = json_decode($registry->execute('list_processes', [], $gc)['content'], true);
        $this->assertSame([$p->id], array_column($list['processes'], 'id'));
        $p->update(['credit_manager_id' => null, 'creator_id' => $gc->id]);
        $this->review($p, $gc);
        $p->update(['creator_id' => $this->manager->id, 'assigned_id' => $gc->id]);
        $this->review($p, $gc);
        $p->update(['assigned_id' => null]);
        $this->manager->update(['supervisor_id' => $gc->id]);
        $this->assertFalse($this->toolResult($p->id, $gc)[0]);
        $this->assertFalse($registry->execute('get_process', ['id' => $p->id], $gc)['ok']);
        $list = json_decode($registry->execute('list_processes', [], $gc)['content'], true);
        $this->assertSame([], $list['processes']);
    }

    /**
     * LF-100271 — as gestoras dizem o NÚMERO do processo («5011», «GC 5011»,
     * «LFS.09.011»), não o id interno. A revisão encontra-o pelo número, dentro
     * do âmbito, e a conversa fica ligada ao processo RESOLVIDO (RGPD).
     */
    public function test_process_is_found_by_its_number_within_scope_and_linked_for_rgpd(): void
    {
        $p = $this->process();
        $p->forceFill(['number' => 'LFS.09.011'])->save();
        $digits = $this->process();
        $digits->forceFill(['number' => (string) ($digits->id + 90000)])->save();
        $registry = app(MidaToolRegistry::class);
        $ask = fn (array $args, ?User $user = null) => $registry->execute('get_process_documents_status', $args, $user ?? $this->manager);
        $resolved = fn (array $result) => $result['ok'] ? json_decode($result['content'], true)['process_id'] : null;

        // Âncora: pelo id interno continua a funcionar.
        $this->assertSame($p->id, $resolved($ask(['process_id' => $p->id])));

        foreach (['LFS.09.011', 'lfs.09.011', 'GC LFS.09.011', 'processo nº LFS.09.011', 'LFS.09.011.'] as $said) {
            $result = $ask(['process_number' => $said]);
            $this->assertSame($p->id, $resolved($result), $said);
            $this->assertSame([$p->id], MidaToolRegistry::proposalsTouched('get_process_documents_status', ['process_number' => $said], $result), $said);
        }
        // O rótulo que a própria plataforma imprime usa o sinal de grau: «Processo N° GC 5011».
        foreach (['GC ' . $digits->number, 'Processo N° GC ' . $digits->number, 'n.º ' . $digits->number, '#' . $digits->number,
            'Processo nº: ' . $digits->number] as $said) {
            $this->assertSame($digits->id, $resolved($ask(['process_number' => $said])), $said);
        }
        // O número dito no campo do id (o modelo nem sempre escolhe o campo certo).
        $result = $ask(['process_id' => (int) $digits->number]);
        $this->assertSame($digits->id, $resolved($result));
        $this->assertSame([$digits->id], MidaToolRegistry::proposalsTouched('get_process_documents_status', ['process_id' => (int) $digits->number], $result));

        // Fora do âmbito, pelo número: igual a pelo id.
        $gc = $this->user('CreditTeamManager', ['is_interno' => false]);
        $this->assertFalse($ask(['process_number' => 'LFS.09.011'], $gc)['ok']);

        // Um número igual ao id de outro processo: o campo usado decide, sem recusa.
        $clash = $this->process();
        $clash->forceFill(['number' => (string) $p->id])->save();
        $this->assertSame($clash->id, $resolved($ask(['process_number' => (string) $p->id])));
        $this->assertSame($p->id, $resolved($ask(['process_id' => $p->id])));

        // Um processo FORA do âmbito com esse número não entra na pesquisa: o
        // processo do âmbito continua a ser encontrado pelo id, sem oráculo.
        $gcOwn = $this->process();
        $gcOwn->update(['credit_manager_id' => $gc->id]);
        $outside = $this->process();
        $outside->forceFill(['number' => (string) $gcOwn->id])->save();
        $this->assertSame($gcOwn->id, $resolved($ask(['process_number' => (string) $gcOwn->id], $gc)));

        // O mesmo pelo lado do id: um processo fora do âmbito cujo ID é o número
        // de um processo do âmbito não pode ganhar a pesquisa por id.
        $gcNumbered = $this->process();
        $gcNumbered->update(['credit_manager_id' => $gc->id]);
        $gcNumbered->forceFill(['number' => (string) $outside->id])->save();
        $this->assertSame($gcNumbered->id, $resolved($ask(['process_id' => $outside->id], $gc)));
    }

    /**
     * LF-100271 — o get_process e o get_fine_summary também aceitam o número,
     * pelo mesmo resolvedor, cada um no âmbito que já tinha.
     */
    public function test_get_process_and_fine_summary_also_find_the_process_by_number(): void
    {
        $p = $this->process();
        $p->forceFill(['number' => 'LFS.09.012'])->save();
        $registry = app(MidaToolRegistry::class);

        foreach (['get_process' => 'id', 'get_fine_summary' => 'process_id'] as $tool => $idField) {
            // Âncora: pelo id interno continua a funcionar.
            $this->assertTrue($registry->execute($tool, [$idField => $p->id], $this->manager)['ok'], $tool);

            foreach (['LFS.09.012', 'GC LFS.09.012', 'Processo nº: LFS.09.012'] as $said) {
                $result = $registry->execute($tool, ['process_number' => $said], $this->manager);
                $this->assertTrue($result['ok'], "{$tool} {$said}");
                $this->assertSame($p->id, json_decode($result['content'], true)['process_id'], "{$tool} {$said}");
                $this->assertSame([$p->id], MidaToolRegistry::proposalsTouched($tool, ['process_number' => $said], $result), "{$tool} {$said}");
            }
        }

        // O âmbito do get_fine_summary: os papéis que vêem FINEs vêem todos os
        // processos de CRÉDITO, e só esses. Um processo de seguros com o mesmo
        // tipo de número não entra, nem pelo número nem pelo id.
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);
        $insurance = Proposal::create(['business_sector_id' => 1, 'proposal_status_id' => $p->proposal_status_id,
            'creator_id' => $this->manager->id, 'stage' => 'Novo', 'priority' => 'media']);
        $insurance->forceFill(['number' => 'LFS.09.099'])->save();
        $this->assertFalse($registry->execute('get_fine_summary', ['process_number' => 'LFS.09.099'], $this->manager)['ok']);
        $this->assertFalse($registry->execute('get_fine_summary', ['process_id' => $insurance->id], $this->manager)['ok']);

        // O âmbito de cada ferramenta mantém-se: um Consultor que não criou nem
        // tem o processo atribuído não o encontra pelo número.
        $consultant = $this->user('Consultant');
        $this->assertFalse($registry->execute('get_process', ['process_number' => 'LFS.09.012'], $consultant)['ok']);
        $p->update(['assigned_id' => $consultant->id]);
        $this->assertTrue($registry->execute('get_process', ['process_number' => 'LFS.09.012'], $consultant)['ok']);
    }

    public function test_a_secondary_regional_role_reads_and_annotates_what_the_platform_offers(): void
    {
        // A secondary regional role: the Mida gives what the platform gives him.
        $director = $this->user('TeamDirector', ['is_interno' => true]);
        $director->assignRole('NorthCoordinator');
        $child = $this->user('TeamDirector', ['supervisor_id' => $director->id]);
        $this->manager->update(['supervisor_id' => $child->id]);
        // Two levels below the director (via $child): since LF-100264 inside a
        // TeamDirector's READ scope (his whole structure), still outside his
        // WRITE scope (the directs).
        $secondLevel = $this->process();
        $insideOldScope = $this->process();
        $insideOldScope->update(['creator_id' => $child->id]);
        // And one outside his structure altogether.
        $outsideStructure = $this->process();
        $outsideStructure->update(['creator_id' => $this->user('Consultant')->id]);
        $registry = app(MidaToolRegistry::class);

        // Documentary review follows the platform: since LF-100446 a TeamDirector
        // gets no credit documents (is_interno no longer decides); unrelated
        // tools keep the TeamDirector's own scope — the regional role adds nothing.
        $this->assertFalse($this->toolResult($secondLevel->id, $director)[0]);
        $list = json_decode($registry->execute('list_processes', [], $director)['content'], true);
        $listed = array_column($list['processes'], 'id');
        sort($listed);
        $expected = [$insideOldScope->id, $secondLevel->id];
        sort($expected);
        $this->assertSame($expected, $listed);
        $this->assertFalse($registry->execute('get_process', ['id' => $outsideStructure->id], $director)['ok']);
        $pipeline = json_decode($registry->execute('get_process_pipeline_counts', [], $director)['content'], true);
        $this->assertSame(2, $pipeline['total']);
        // Writing follows canEditProposal (LF-100350; this test pinned the old
        // Mida scope on purpose in LF-100316): the platform lets a director who
        // is also a regional coordinator edit his whole structure
        // (RegionalCoordinators::teamMembers), so the Mida previews the note
        // on the second level — and still nothing outside the structure.
        $this->assertTrue($registry->execute('add_process_note', [
            'process_id' => $secondLevel->id, 'note' => 'Pré-visualização', 'dry_run' => true,
        ], $director)['ok']);
        $this->assertFalse($registry->execute('add_process_note', [
            'process_id' => $outsideStructure->id, 'note' => 'Não deve gravar', 'dry_run' => true,
        ], $director)['ok']);
        $this->assertSame(0, DB::table('process_notes')->where('proposal_id', $secondLevel->id)->count());
    }

    public function test_internal_structure_and_self_only_roles_match_platform_scope(): void
    {
        // LF-100446: por cargo, nunca pelo is_interno — cada caso com a caixa a 1 e a 0.
        foreach ([true, false] as $interno) {
            $p = $this->process();
            $director = $this->user('TeamDirector', ['is_interno' => $interno]);
            $child = $this->user('Consultant', ['supervisor_id' => $director->id]);
            $p->update(['creator_id' => $child->id]);
            $this->assertFalse($this->toolResult($p->id, $director)[0], 'a rede comercial não revê o crédito');
            $admin = $this->user('AdministrativeCoordinator', ['is_interno' => $interno]);
            $this->assertFalse($this->toolResult($p->id, $admin)[0]);
            $p->update(['assigned_id' => $admin->id]);
            $this->review($p, $admin);
            foreach (['CEO', 'FinancialDirector'] as $role) {
                $this->review($p, $this->user($role, ['is_interno' => $interno]));
            }
            $this->assertFalse($this->toolResult($p->id, $this->user('OperationsDirector', ['is_interno' => $interno]))[0]);
        }
    }

    public function test_ui_hidden_profiles_are_denied_even_if_internal_and_own_the_process(): void
    {
        $p = $this->process();
        foreach (['Consultant', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator', 'Trainee', 'SuperAdmin'] as $role) {
            $user = $this->user($role, ['is_interno' => true]);
            $p->update(['creator_id' => $user->id]);
            [$ok, $data] = $this->toolResult($p->id, $user);
            $this->assertFalse($ok, $role);
            $this->assertArrayNotHasKey('process', $data);
            $names = array_column(array_column(app(MidaToolRegistry::class)->definitionsForUser($user), 'function'), 'name');
            $this->assertNotContains('get_process_documents_status', $names, $role);
        }
    }

    public function test_first_role_non_credit_and_inexistent_processes_do_not_leak(): void
    {
        $p = $this->process();
        $user = $this->user('Consultant', ['is_interno' => true]);
        $user->assignRole('CreditManager');
        $this->assertSame('Consultant', $user->getRoleNames()->first());
        $this->assertFalse($this->toolResult($p->id, $user)[0]);
        $this->assertFalse($this->toolResult(999999)[0]);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);
        DB::table('proposals')->where('id', $p->id)->update(['business_sector_id' => 1]);
        $this->assertFalse($this->toolResult($p->id)[0]);
    }

    public function test_withdrawal_is_denied_by_terminal_stage_and_live_consent_record(): void
    {
        $p = $this->process();
        $p->update(['stage' => 'Recusado RGPD']);
        [$ok, $data] = $this->toolResult($p->id);
        $this->assertFalse($ok);
        $this->assertArrayNotHasKey('process', $data);
        $p->update(['stage' => 'Documentos Aprovados']);
        ProposalRgpdConsent::forceCreate(['proposal_id' => $p->id,
            'account_holder_id' => $this->holder($p)->id, 'token' => 'review-withdrawn',
            'client_name' => 'Titular Um', 'client_email' => 'one@example.test',
            'sent_at' => now()->subDays(2), 'signed_at' => now()->subDay(), 'rejected_at' => now()]);
        $this->assertFalse($this->toolResult($p->id)[0]);
    }

    public function test_metadata_only_and_prompt_requires_explicit_read_only_request(): void
    {
        $p = $this->process();
        $this->document($p, $this->requirement('IRS'), ['review_status' => 'approved']);
        $data = $this->review($p);
        $this->assertSame(['id', 'label', 'status', 'status_origin'], array_keys($data['checklist'][0]['files'][0]));
        $this->assertStringContainsString('sem análise do conteúdo', $data['note']);
        $this->assertStringNotContainsString('test/document.pdf', json_encode($data));
        $prompt = MidaSystemPrompt::build($this->manager, []);
        $this->assertStringContainsString('Só consulte get_process_documents_status quando o utilizador pedir', $prompt);
        $this->assertStringContainsString('Nunca afirme que analisou ou validou o conteúdo', $prompt);
        $this->assertNotContains('get_process_documents_status', app(MidaToolRegistry::class)->availableWriteTools($this->manager));
    }

    public function test_document_and_fine_queries_do_not_grow_with_holders_files_or_scenarios(): void
    {
        $p = $this->process();
        $req = $this->requirement('IRS', ['is_per_holder' => true]);
        $first = $this->holder($p);
        $this->document($p, $req, ['account_holder_id' => $first->id]);
        $this->fine($p);
        $this->column($p, 'CGD');
        $count = function () use ($p) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->review($p);
            $queries = DB::getQueryLog();
            DB::disableQueryLog();
            return count(array_filter($queries, fn ($q) => preg_match('/from `(documents|bank_fines)`/i', $q['query'])));
        };
        $before = $count();
        for ($i = 1; $i <= 8; $i++) {
            $holder = AccountHolder::forceCreate(['funding_proposal_id' => $first->funding_proposal_id, 'name' => 'Extra '.$i,
                'email' => 'extra'.$i.'@example.test', 'phone_number' => '912345678', 'first_holder' => false]);
            $this->document($p, $req, ['account_holder_id' => $holder->id]);
            $this->fine($p, 'BPI', ['scenario_type' => 'fixa']);
            $this->column($p, 'BPI', ['scenario_index' => $i, 'scenario_type' => 'fixa']);
        }
        $this->assertSame(2, $before);
        $this->assertSame($before, $count());
    }

    /**
     * LF-100541 — o get_fine_summary lia chaves de topo («tan», «prestacao»…)
     * que um cenário guardado não tem: os valores estão em extracted[*].value.
     * Grava-se uma FINE com a forma real (FineFieldMapper::normalize) e a Mida
     * tem de receber os números, cenário a cenário.
     */
    public function test_fine_summary_returns_the_values_of_each_stored_scenario(): void
    {
        $p = $this->process();
        $field = fn ($value) => ['value' => $value, 'confidence' => 0.95];
        $normalized = app(\App\Services\Fine\FineFieldMapper::class)->normalize([
            'mutuante_nome' => $field('Banco Santander Totta'),
            'valor_imovel' => $field('250.000,00 €'),
            'cenarios' => [
                ['tipo_cenario' => $field('fixa'), 'montante_credito' => $field('200.000,00 €'),
                    'prazo_meses' => $field('360'), 'tipo_taxa' => $field('fixa'), 'tan' => $field('3,1%'),
                    'prestacao' => $field('854,21 €')],
                ['tipo_cenario' => $field('variavel'), 'montante_credito' => $field('200.000,00 €'),
                    'prazo_meses' => $field('360'), 'tipo_taxa' => $field('variável'), 'indexante' => $field('Euribor 12M'),
                    'spread' => $field('0,85%'), 'tan' => $field('3,05%'), 'prestacao' => $field('848,02 €')],
                ['tipo_cenario' => $field('mista'), 'montante_credito' => $field('200.000,00 €'),
                    'prazo_meses' => $field('360'), 'tipo_taxa' => $field('mista'), 'taxa_fixa_meses' => $field('24'),
                    'taxa_fixa_taxa' => $field('2,6%'), 'indexante' => $field('Euribor 6M'),
                    'spread' => $field('0,9%'), 'tan' => $field('2,6%'), 'prestacao' => $field('801,47 €')],
            ],
        ]);
        \App\Models\FineExtraction::create(['proposal_id' => $p->id, 'bank_name' => 'Santander',
            'original_filename' => 'fine.pdf', 'status' => 'completed',
            'extracted' => $normalized['extracted'], 'confidence' => $normalized['confidence'],
            'mapped' => $normalized['mapped'], 'scenarios' => $normalized['scenarios']]);

        $result = app(MidaToolRegistry::class)->execute('get_fine_summary', ['process_id' => $p->id], $this->manager);
        $this->assertTrue($result['ok']);
        $summary = json_decode($result['content'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $summary['returned']);
        $extraction = $summary['extractions'][0];
        $this->assertNotNull($extraction['valor_imovel']);
        $this->assertEquals($normalized['extracted']['valor_imovel']['value'], $extraction['valor_imovel']);

        $this->assertCount(3, $extraction['scenarios']);
        foreach ($normalized['scenarios'] as $i => $stored) {
            $got = $extraction['scenarios'][$i];
            $this->assertSame($stored['type'], $got['type']);
            $this->assertSame($stored['label'], $got['label']);
            foreach (['montante_credito', 'prazo_meses', 'tan', 'prestacao'] as $key) {
                $this->assertNotNull($got[$key], "cenário {$i}: {$key}");
                $this->assertEquals($stored['extracted'][$key]['value'], $got[$key], "cenário {$i}: {$key}");
            }
        }
        $this->assertNotNull($extraction['scenarios'][1]['spread']);
        $this->assertNotEquals($extraction['scenarios'][0]['tan'], $extraction['scenarios'][1]['tan']);

        // LF-100541 (sequência do #700): a FINE «mista» só se explica com o
        // período fixo, a taxa desse período e o indexante que vem depois.
        $mixed = $extraction['scenarios'][2];
        foreach (['taxa_fixa_meses', 'taxa_fixa_taxa', 'indexante', 'spread'] as $key) {
            $this->assertNotNull($mixed[$key] ?? null, "cenário misto: {$key}");
            $this->assertEquals($normalized['scenarios'][2]['extracted'][$key]['value'], $mixed[$key], "cenário misto: {$key}");
        }
        $this->assertEquals(24, $mixed['taxa_fixa_meses']);
        $this->assertNotNull($extraction['scenarios'][1]['indexante'] ?? null);
        $this->assertNull($extraction['scenarios'][0]['taxa_fixa_meses']);
    }
}
