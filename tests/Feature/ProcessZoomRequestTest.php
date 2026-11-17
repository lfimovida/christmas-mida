<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\ProcessNote;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1478 (fase 1) — «Chamada Zoom» / «Relatório Zoom» registam o pedido como
 * nota interna de texto fixo; a autorização é a de «Criar nota».
 */
class ProcessZoomRequestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        foreach (['CEO', 'CreditManager', 'Consultant', 'SuperAdmin'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        (new \Database\Seeders\EmailNotificationTypesSeeder())->run();
    }

    private function user(string $role): User
    {
        $u = User::factory()->create();
        $u->assignRole($role);
        return $u;
    }

    private function proposal(User $creator, ?User $assignee = null): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2])->save();
        }
        $p = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => $creator->id,
            'assigned_id' => $assignee?->id,
            'stage' => 'Novo',
            'priority' => 'media',
        ]);
        $f = new FundingProposal();
        $f->forceFill(['proposal_id' => $p->id, 'requested_capital' => 100000])->save();
        $h = new AccountHolder();
        $h->forceFill([
            'name' => 'Cliente Teste', 'birth_date' => '1980-01-01', 'email' => 'cliente@exemplo.pt',
            'phone_number' => '910000000', 'funding_proposal_id' => $f->id, 'first_holder' => true,
        ])->save();
        return $p;
    }

    public function test_authorised_user_registers_fixed_internal_notes(): void
    {
        Mail::fake();
        $gc = $this->user('CreditManager');
        $p = $this->proposal($gc, $gc);

        $this->actingAs($gc)->postJson("/processos/{$p->id}/zoom-pedido", ['kind' => 'call'])->assertSuccessful();
        $this->actingAs($gc)->postJson("/processos/{$p->id}/zoom-pedido", ['kind' => 'report'])->assertSuccessful();

        $notes = ProcessNote::where('proposal_id', $p->id)->orderBy('id')->get();
        $this->assertCount(2, $notes);
        $this->assertSame("Reunião Zoom pedida por {$gc->name}", $notes[0]->note);
        $this->assertSame("Relatório Zoom pedido por {$gc->name}", $notes[1]->note);
        foreach ($notes as $n) {
            $this->assertNull($n->assigned_to, 'sem destinatários: interna');
            $this->assertEmpty($n->delivery_channels, 'sem canais');
            $this->assertNull($n->recipient_holder_id);
            $this->assertSame($gc->id, $n->user_id);
        }
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_unknown_kind_is_rejected_and_nothing_is_written(): void
    {
        $gc = $this->user('CreditManager');
        $p = $this->proposal($gc, $gc);

        $this->actingAs($gc)->postJson("/processos/{$p->id}/zoom-pedido", ['kind' => 'x'])->assertStatus(422);
        $this->assertSame(0, ProcessNote::where('proposal_id', $p->id)->count());
    }

    public function test_unauthorised_user_gets_the_same_answer_as_the_note_endpoint(): void
    {
        $owner = $this->user('Consultant');
        $stranger = $this->user('Consultant');
        $p = $this->proposal($owner, $owner);

        $note = $this->actingAs($stranger)->postJson("/processos/{$p->id}/notes", ['note' => 'x']);
        $zoom = $this->actingAs($stranger)->postJson("/processos/{$p->id}/zoom-pedido", ['kind' => 'call']);

        $this->assertSame($note->getStatusCode(), $zoom->getStatusCode());
        $this->assertContains($zoom->getStatusCode(), [403, 404]);
        $this->assertSame(0, ProcessNote::where('proposal_id', $p->id)->count());
    }

    public function test_a_process_with_rgpd_consent_withdrawn_refuses_the_request_like_a_refused_note(): void
    {
        $gc = $this->user('CreditManager');
        $p = $this->proposal($gc, $gc);
        \Illuminate\Support\Facades\DB::table('proposals')->where('id', $p->id)->update(['stage' => 'Recusado RGPD']);

        $refusedNote = $this->actingAs($gc)->postJson("/processos/{$p->id}/notes", ['note' => 'x', 'assigned_to' => 'cliente']);
        $zoom = $this->actingAs($gc)->postJson("/processos/{$p->id}/zoom-pedido", ['kind' => 'call']);

        $refusedNote->assertStatus(403);
        $zoom->assertStatus(403);
        $this->assertSame($refusedNote->headers->get('X-Refusal-Reason'), $zoom->headers->get('X-Refusal-Reason'));
        $this->assertSame(0, ProcessNote::where('proposal_id', $p->id)->count());
    }
}
