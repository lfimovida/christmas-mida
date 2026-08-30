<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100155 — o mesmo defeito de ProposalsController::reviewInsuranceProposalPost
 * existia, linha por linha, em reviewFundingProposalPost: "notes" validado como
 * `nullable|string` e depois lido sem `?? null` ao gravar o histórico, enquanto
 * as três leituras seguintes (notificações) já tinham a guarda.
 *
 * Mudar o estado de um processo de crédito sem escrever notas dava
 * `Undefined array key "notes"` → 500.
 */
class FundingStatusChangeWithoutNotesTest extends TestCase
{
    use RefreshDatabase;

    private function creditManager(): User
    {
        Role::findOrCreate('CreditManager', 'web');

        $user = User::factory()->create();
        $user->assignRole('CreditManager');

        return $user;
    }

    /**
     * ProposalStatus é guarded — insere-se direto.
     */
    private function makeStatus(string $name, string $slug): ProposalStatus
    {
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $id = DB::table('proposal_statuses')->insertGetId([
            'name'               => $name,
            'slug'               => $slug,
            'business_sector_id' => 2,
        ]);

        return ProposalStatus::findOrFail($id);
    }

    private function fundingProposal(ProposalStatus $status): Proposal
    {
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        return Proposal::create([
            'number'             => 'LFS.01.001',
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => User::factory()->create()->id,
        ]);
    }

    /**
     * Sem a chave "notes" no payload — o que o painel envia quando a caixa de
     * notas fica por tocar.
     */
    public function test_changing_a_funding_status_without_notes_succeeds(): void
    {
        Notification::fake();
        $this->withoutExceptionHandling();

        $current = $this->makeStatus('Novo', 'funding-new');
        $next    = $this->makeStatus('Documentos requisitados', 'funding-documents-requested');
        $proposal = $this->fundingProposal($current);

        $payload = ['new_status' => $next->id];
        $this->assertArrayNotHasKey('notes', $payload);

        $this->actingAs($this->creditManager())->post(
            route('proposal.review-funding-specific-post', ['id' => $proposal->id]),
            $payload
        )->assertRedirect();

        $this->assertSame($next->id, $proposal->fresh()->proposal_status_id);

        $history = $proposal->fresh()->proposalStatusHistory()->latest('id')->first();
        $this->assertNotNull($history, 'A mudança de estado tem de deixar linha no histórico.');
        $this->assertSame($next->id, $history->proposal_status_id);
        $this->assertNull($history->description);
    }

    public function test_changing_a_funding_status_with_notes_stores_them(): void
    {
        Notification::fake();
        $this->withoutExceptionHandling();

        $current = $this->makeStatus('Novo', 'funding-new');
        $next    = $this->makeStatus('Documentos requisitados', 'funding-documents-requested');
        $proposal = $this->fundingProposal($current);

        $this->actingAs($this->creditManager())->post(
            route('proposal.review-funding-specific-post', ['id' => $proposal->id]),
            [
                'new_status' => $next->id,
                'notes'      => 'Faltam os recibos de vencimento.',
            ]
        )->assertRedirect();

        $history = $proposal->fresh()->proposalStatusHistory()->latest('id')->first();
        $this->assertNotNull($history);
        $this->assertSame('Faltam os recibos de vencimento.', $history->description);
    }
}
