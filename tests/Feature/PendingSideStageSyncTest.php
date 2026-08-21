<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * "Etapa lateral não atualiza sem F5" (reunião 2026-08-21).
 *
 * O cartão lateral "De que lado estão as pendências?" segue a etapa
 * (Proposal::STAGE_TO_PENDING_SIDE). O frontend passou a espelhar essa etapa
 * optimista (currentStage) usando o mesmo mapa, servido como prop
 * `stagePendingSideMap`, para o cartão atualizar de imediato ao gravar — em vez
 * de esperar pela resposta lenta do update-stage-detail (que envia emails de
 * notificação antes do redirect()->back()).
 *
 * Estes testes fixam o CONTRATO do servidor que o frontend espelha: gravar uma
 * mudança de etapa realmente atualiza pending_side conforme o mapa; um pin
 * manual e as etapas terminais mantêm o lado congelado.
 */
class PendingSideStageSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake(); // update-stage-detail dispara notificações de email

        Role::findOrCreate('CEO', 'web');
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function ceo(): User
    {
        $user = User::factory()->create();
        $user->assignRole('CEO');
        return $user;
    }

    private function makeProposal(User $creator, string $stage, ?string $manualSide = null): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = new Proposal();
        $proposal->business_sector_id = 2;
        $proposal->proposal_status_id = $status->id;
        $proposal->creator_id = $creator->id;
        $proposal->priority = 'media';
        if ($manualSide !== null) {
            $proposal->pending_side = $manualSide;
            $proposal->pending_side_manual = true;
        }
        $proposal->stage = $stage;
        $proposal->save();

        return $proposal->refresh();
    }

    /** O mapa cobre todas as etapas do fluxo, com terminais a null (lado congelado). */
    public function test_stage_pending_side_map_matches_expected_contract(): void
    {
        $map = Proposal::STAGE_TO_PENDING_SIDE;

        $this->assertSame('Cliente', $map['RGPD enviado']);
        $this->assertSame('GC', $map['Documentos Aprovados']);
        $this->assertSame('Banco', $map['Simulação banco']);
        $this->assertSame('Cliente', $map['Simulação de Bancos Enviada']);
        $this->assertNull($map['Escriturado']);
        $this->assertNull($map['Cancelado']);
        $this->assertNull($map['Descontinuado']);
    }

    /** Gravar (via modelo) uma nova etapa realinha automaticamente pending_side. */
    public function test_saving_new_stage_auto_syncs_pending_side(): void
    {
        $proposal = $this->makeProposal($this->ceo(), 'Documentos Aprovados');
        $this->assertSame('GC', $proposal->pending_side);

        $proposal->stage = 'Simulação banco';
        $proposal->save();

        $this->assertSame('Banco', $proposal->refresh()->pending_side);
    }

    /** O endpoint update-stage-detail persiste a nova etapa E o novo pending_side. */
    public function test_update_stage_from_detail_refreshes_pending_side(): void
    {
        $ceo = $this->ceo();
        $proposal = $this->makeProposal($ceo, 'Documentos Aprovados');
        $this->assertSame('GC', $proposal->pending_side);

        $response = $this->actingAs($ceo)->patch(
            route('process.update-stage-detail', ['id' => $proposal->id]),
            ['stage' => 'Simulação de Bancos Enviada', 'notes' => '']
        );

        $response->assertRedirect();
        $fresh = $proposal->refresh();
        $this->assertSame('Simulação de Bancos Enviada', $fresh->stage);
        // Este é exactamente o valor que o cartão lateral tem de mostrar após
        // gravar — o frontend passa a mostrá-lo de imediato (optimista) e o
        // servidor confirma-o aqui.
        $this->assertSame('Cliente', $fresh->pending_side);
    }

    /** Um pin manual nunca é mexido por uma mudança de etapa. */
    public function test_manual_pin_is_frozen_across_stage_change(): void
    {
        $ceo = $this->ceo();
        $proposal = $this->makeProposal($ceo, 'Documentos Aprovados', manualSide: 'Cliente');
        $this->assertTrue((bool) $proposal->pending_side_manual);
        $this->assertSame('Cliente', $proposal->pending_side);

        $this->actingAs($ceo)->patch(
            route('process.update-stage-detail', ['id' => $proposal->id]),
            ['stage' => 'Simulação banco', 'notes' => '']
        )->assertRedirect();

        $fresh = $proposal->refresh();
        $this->assertSame('Simulação banco', $fresh->stage);
        $this->assertSame('Cliente', $fresh->pending_side); // congelado
        $this->assertTrue((bool) $fresh->pending_side_manual);
    }

    /** Etapa terminal (mapa null) congela o lado no valor que já tinha. */
    public function test_terminal_stage_freezes_pending_side(): void
    {
        $proposal = $this->makeProposal($this->ceo(), 'Banco Selecionado');
        $this->assertSame('Banco', $proposal->pending_side);

        // Directo no modelo (o endpoint exige documentação para Escriturado).
        $proposal->stage = 'Cancelado';
        $proposal->save();

        $this->assertSame('Banco', $proposal->refresh()->pending_side); // congelado
    }
}
