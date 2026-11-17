<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-100373. O URL do detalhe leva o NÚMERO do processo; o id só entra como
 * recurso para links antigos, e nunca por cima de um número igual. Cenário do
 * dia em que os ids chegam a 5001: o processo A (id 6000) tem o número 5001 e o
 * processo B tem o id 5001 (e o número 5300).
 */
class ProcessDetailKeyTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $consultantA;
    private User $consultantB;
    private Proposal $a;
    private Proposal $b;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);

        $this->manager = User::factory()->create();
        $this->manager->assignRole('CreditManager');
        $this->consultantA = User::factory()->create();
        $this->consultantA->assignRole('Consultant');
        $this->consultantB = User::factory()->create();
        $this->consultantB->assignRole('Consultant');

        $this->a = $this->makeProcess($this->consultantA, 6000, '5001');
        $this->b = $this->makeProcess($this->consultantB, 5001, '5300');
    }

    private function makeProcess(User $creator, int $id, string $number): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = new Proposal();
        $proposal->forceFill([
            'id'                 => $id,
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'stage'              => 'RGPD enviado',
            'priority'           => 'media',
        ])->save();
        Proposal::whereKey($id)->update(['number' => $number]);

        FundingProposal::create([
            'proposal_id'       => $id,
            'financing_type'    => 'Nova Aquisição',
            'requested_capital' => 100000,
        ]);

        return $proposal->fresh();
    }

    private function openedId(User $user, string $path): int
    {
        $response = $this->actingAs($user)->get($path);
        $response->assertOk();

        return $response->viewData('page')['props']['proposal']['id'];
    }

    public function test_detail_key_is_the_number_or_the_id_when_there_is_none(): void
    {
        $this->assertSame('5001', $this->a->detailKey());
        Proposal::whereKey($this->a->id)->update(['number' => null]);
        $this->assertSame('6000', $this->a->fresh()->detailKey());
    }

    public function test_number_form_opens_the_process_that_owns_the_number_even_when_another_has_that_id(): void
    {
        $this->assertSame($this->a->id, $this->openedId($this->manager, '/processos/detalhe/5001'));
        $this->assertSame($this->b->id, $this->openedId($this->manager, '/processos/detalhe/5300'));
        $this->assertSame($this->a->id, $this->openedId($this->consultantA, '/processos/detalhe/5001'));
    }

    public function test_legacy_id_form_still_opens_when_no_process_owns_that_number(): void
    {
        $this->assertSame($this->a->id, $this->openedId($this->manager, '/processos/detalhe/6000'));
    }

    public function test_by_id_route_redirects_to_the_canonical_number_url(): void
    {
        $this->actingAs($this->manager)->get('/processos/por-id/5001?from=stage')
            ->assertRedirect('/processos/detalhe/5300?from=stage');
        $this->actingAs($this->manager)->get('/processos/por-id/6000')
            ->assertRedirect('/processos/detalhe/5001');
    }

    public function test_the_id_form_never_reaches_a_process_outside_the_users_scope(): void
    {
        // A consultora de A não vê B: nem pelo id (por-id), nem pelo número de B.
        $this->actingAs($this->consultantA)->get('/processos/por-id/5001')->assertNotFound();
        $this->actingAs($this->consultantA)->get('/processos/detalhe/5300')->assertNotFound();
        // O consultor de B escreve 5001: é o NÚMERO de A (fora do seu âmbito),
        // não o id do seu B — 404 em vez de abrir outro processo.
        $this->actingAs($this->consultantB)->get('/processos/detalhe/5001')->assertNotFound();
        $this->actingAs($this->consultantB)->getJson('/processos/detalhe/5001/estado')->assertNotFound();
        $this->assertSame($this->b->id, $this->openedId($this->consultantB, '/processos/detalhe/5300'));
    }

    /**
     * LF-100571. A link built from a stored number also carries the id it was
     * issued for. If that number now belongs to another process (the original
     * was deleted and the number reused), the page refuses instead of opening
     * somebody else's process.
     */
    public function test_a_number_link_that_carries_another_process_id_is_not_found(): void
    {
        $this->actingAs($this->manager)->get('/processos/detalhe/5001?id=5001')->assertNotFound();
        $this->actingAs($this->manager)->get('/processos/detalhe/5001?id=999')->assertNotFound();
    }

    public function test_a_number_link_with_its_own_id_or_without_one_still_opens(): void
    {
        $this->assertSame($this->a->id, $this->openedId($this->manager, '/processos/detalhe/5001?id=6000'));
        $this->assertSame($this->a->id, $this->openedId($this->manager, '/processos/detalhe/5001'));
        $this->assertSame($this->b->id, $this->openedId($this->consultantB, '/processos/detalhe/5300?id=5001'));
    }

    public function test_the_timeline_is_resolved_by_the_same_key_as_the_detail(): void
    {
        config(['process_timeline.enabled' => true]);

        // A página de B pede a timeline pela chave do URL (o número 5300), não
        // pelo id 5001, que é o número de A.
        $this->actingAs($this->consultantB)->getJson('/processos/detalhe/5300/timeline')->assertOk();
        $this->actingAs($this->consultantB)->getJson('/processos/detalhe/5001/timeline')->assertNotFound();
        $this->actingAs($this->consultantA)->getJson('/processos/detalhe/5001/timeline')->assertOk();
    }

    public function test_the_bank_reminder_escalation_email_links_the_number_url(): void
    {
        $mail = new \App\Mail\BankRemindersEscalationMail(
            mode: 'check',
            processNumber: '5001',
            processId: $this->a->detailKey(),
            outstandingBanks: [],
            daysSent: 3,
        );

        $this->assertStringContainsString('/processos/detalhe/5001"', $mail->render());
    }
}
