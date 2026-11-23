<?php

namespace Tests\Feature\Mida;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-1927 — validação do Francisco (19/11): «o meu processo mais recente» abria
 * o processo mas não dizia os documentos em falta nem o próximo passo, como as
 * notas da versão prometiam. get_process passa a trazer next_step e os
 * documentos em falta, com as mesmas portas do get_process_documents_status.
 */
class MidaProcessDetailDigestTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private int $order = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->manager = $this->user('CreditManager');
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function process(string $stage): Proposal
    {
        $status = ProposalStatus::where('slug', 'mida-digest')->first()
            ?? ProposalStatus::forceCreate(['slug' => 'mida-digest', 'name' => 'Resumo', 'business_sector_id' => 2]);
        $proposal = Proposal::create(['business_sector_id' => 2, 'proposal_status_id' => $status->id,
            'creator_id' => $this->manager->id, 'stage' => $stage, 'priority' => 'media']);
        $funding = FundingProposal::create(['proposal_id' => $proposal->id,
            'financing_type' => 'TestDigest', 'requested_capital' => 100000]);
        AccountHolder::forceCreate(['funding_proposal_id' => $funding->id,
            'name' => 'Titular Um', 'email' => 'one@example.test', 'phone_number' => '912345678', 'first_holder' => true]);

        return $proposal;
    }

    private function requirement(string $title): FundingRequiredDocument
    {
        return FundingRequiredDocument::create(['financing_type' => 'TestDigest',
            'title' => $title, 'is_required' => true, 'is_per_holder' => false, 'order' => ++$this->order]);
    }

    private function document(Proposal $proposal, FundingRequiredDocument $req, string $status): void
    {
        Document::forceCreate(['proposal_id' => $proposal->id, 'funding_required_document_id' => $req->id,
            'name' => 'ficheiro.pdf', 'path' => 'test/document.pdf', 'document_type' => 'funding_required',
            'submitted_at' => now(), 'review_status' => $status]);
    }

    private function tool(string $name, array $args, User $user): array
    {
        $result = app(MidaToolRegistry::class)->execute($name, $args, $user);
        $this->assertTrue($result['ok'], $result['content']);

        return json_decode($result['content'], true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_the_detail_says_the_missing_documents_and_the_next_step(): void
    {
        $p = $this->process('Documentos Aprovados');
        $this->requirement('Declaração de IRS');
        $this->document($p, $this->requirement('Recibos de vencimento'), 'pending');
        $this->document($p, $this->requirement('Cartão de Cidadão'), 'approved');

        $detail = $this->tool('get_process', ['which' => 'mais_recente'], $this->manager);

        $this->assertSame($p->id, $detail['process_id']);
        $this->assertSame(['Declaração de IRS'], $detail['missing_documents']);
        $this->assertSame(2, $detail['slots_filled']);
        $this->assertSame(3, $detail['slots_total']);
        $this->assertSame(1, $detail['documents_pending_review']);
        $this->assertSame(MidaToolRegistry::NEXT_STEP_BY_STAGE['Documentos Aprovados'], $detail['next_step']);
        $this->assertArrayHasKey('recent_notes', $detail);

        // One source: the same list the documents tool gives for that process.
        $status = $this->tool('get_process_documents_status', ['process_id' => $p->id], $this->manager);
        $this->assertSame($status['missing_documents'], $detail['missing_documents']);
    }

    public function test_a_role_without_document_review_gets_the_reason_not_the_list(): void
    {
        $p = $this->process('Documentos Aprovados');
        $this->requirement('Declaração de IRS');
        $director = $this->user('OperationsDirector'); // sees every process, no document review

        $detail = $this->tool('get_process', ['id' => $p->id], $director);

        $this->assertNull($detail['missing_documents']);
        $this->assertNotEmpty($detail['documents_note']);
        $this->assertArrayNotHasKey('slots_total', $detail);
        $this->assertStringNotContainsString('Declaração de IRS', json_encode($detail, JSON_UNESCAPED_UNICODE));
        $this->assertSame(MidaToolRegistry::NEXT_STEP_BY_STAGE['Documentos Aprovados'], $detail['next_step']);
    }

    public function test_every_open_stage_has_a_next_step_and_closed_ones_have_none(): void
    {
        foreach (array_keys(Proposal::STAGE_TO_PENDING_SIDE) as $stage) {
            $closed = in_array($stage, Proposal::CLOSED_STAGES, true);
            $this->assertSame(! $closed, isset(MidaToolRegistry::NEXT_STEP_BY_STAGE[$stage]), $stage);
        }

        $done = $this->process('Escriturado');
        $this->assertNull($this->tool('get_process', ['id' => $done->id], $this->manager)['next_step']);
    }

    public function test_the_tool_description_asks_for_the_three_parts(): void
    {
        $defs = array_column(array_column(app(MidaToolRegistry::class)->definitionsForUser($this->manager), 'function'), null, 'name');
        $description = $defs['get_process']['description'];

        foreach (['next_step', 'missing_documents', 'documents_note', 'notas recentes'] as $part) {
            $this->assertStringContainsString($part, $description);
        }
    }
}
