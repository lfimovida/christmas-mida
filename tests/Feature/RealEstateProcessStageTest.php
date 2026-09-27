<?php

namespace Tests\Feature;

use App\Models\RealEstateProcess;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-1166 — mudança de etapa (o mesmo endpoint serve o arrastar do cartão e
 * o GUARDAR do detalhe): histórico com quem/quando, pendência automática com
 * override manual, terminais só para quem fecha, e o portão F2 — nada passa
 * de «Angariação do Imóvel» sem RGPD assinado e contrato carregado.
 */
class RealEstateProcessStageTest extends TestCase
{
    use RefreshDatabase;
    use MakesRealEstateProcesses;

    private User $consultant;
    private User $manager;
    private RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        $this->consultant = $this->userWithRole('Consultant', $this->userWithRole('TeamDirector'));
        $this->manager = $this->userWithRole('RealEstateManager');
        $this->process = $this->makeProcess($this->consultant);
    }

    private function moveTo(User $user, string $stage, array $extra = [])
    {
        return $this->actingAs($user)
            ->from(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->patch(route('real-estate.process.update-stage', ['id' => $this->process->id]), ['stage' => $stage] + $extra);
    }

    public function test_the_consultant_moves_his_process_and_the_history_and_pending_side_follow(): void
    {
        $this->moveTo($this->consultant, 'Angariação do Imóvel', ['notes' => 'Reunião marcada'])->assertSessionHasNoErrors();

        $this->process->refresh();
        $this->assertSame('Angariação do Imóvel', $this->process->stage);
        $this->assertSame('Proprietário', $this->process->pending_side, 'em angariação a bola é do proprietário');

        $this->assertDatabaseHas('real_estate_process_stage_histories', [
            'real_estate_process_id' => $this->process->id,
            'user_id' => $this->consultant->id,
            'from_stage' => 'Novo',
            'to_stage' => 'Angariação do Imóvel',
            'description' => 'Reunião marcada',
        ]);
    }

    public function test_json_clients_get_json_and_drag_and_drop_uses_the_same_endpoint(): void
    {
        $this->actingAs($this->consultant)
            ->patchJson(route('real-estate.process.update-stage', ['id' => $this->process->id]), ['stage' => 'Angariação do Imóvel'])
            ->assertOk()
            ->assertJson(['success' => true, 'stage' => 'Angariação do Imóvel']);
    }

    public function test_the_gate_blocks_everything_past_angariacao_until_rgpd_and_contract_exist(): void
    {
        $response = $this->moveTo($this->consultant, 'Marketing do Imóvel');
        $response->assertSessionHasErrors('stage');
        $this->assertStringContainsString('consentimento RGPD', session('errors')->first('stage'));
        // One thing at a time, in order. The gate still demands both — the
        // blocked move above proves it — but the message names only what is
        // actually next: before the consent the contract is not pending yet.
        $this->assertStringNotContainsString('contrato de angariação', session('errors')->first('stage'));
        $this->assertSame('Novo', $this->process->fresh()->stage);

        $this->signRgpd($this->process);
        $this->moveTo($this->consultant, 'Requisição de Documentos do Imóvel')->assertSessionHasErrors('stage');
        $this->assertStringNotContainsString('consentimento RGPD', session('errors')->first('stage'));
        $this->assertStringContainsString('contrato de angariação', session('errors')->first('stage'));

        $this->registerContract($this->process);
        $this->moveTo($this->consultant, 'Requisição de Documentos do Imóvel')->assertSessionHasNoErrors();
        $this->assertSame('Requisição de Documentos do Imóvel', $this->process->fresh()->stage);
    }

    public function test_the_gate_answers_422_to_json_clients(): void
    {
        $this->actingAs($this->consultant)
            ->patchJson(route('real-estate.process.update-stage', ['id' => $this->process->id]), ['stage' => 'CPCV'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['stage']);
    }

    public function test_the_gate_does_not_apply_to_angariacao_or_to_closing(): void
    {
        $this->moveTo($this->consultant, 'Angariação do Imóvel')->assertSessionHasNoErrors();
        // Fechar nunca exige RGPD/contrato — só o papel certo.
        $this->moveTo($this->manager, 'Não Qualificado')->assertSessionHasNoErrors();
        $this->assertSame('Não Qualificado', $this->process->fresh()->stage);
        $this->assertNotNull($this->process->fresh()->closed_at);
    }

    public function test_only_the_real_estate_manager_or_ceo_can_close_a_process(): void
    {
        $this->signRgpd($this->process);
        $this->registerContract($this->process);

        foreach (['Escriturado', 'Não Qualificado', 'Recusado', 'Expirado'] as $terminal) {
            $this->moveTo($this->consultant, $terminal)->assertForbidden();
        }
        $this->assertSame('Novo', $this->process->fresh()->stage);

        $this->moveTo($this->manager, 'Escriturado')->assertSessionHasNoErrors();
        $fresh = $this->process->fresh();
        $this->assertSame('Escriturado', $fresh->stage);
        $this->assertNotNull($fresh->escriturado_at);
        $this->assertNotNull($fresh->closed_at);
        $this->assertTrue($fresh->isCompleted());

        // Fechado: o consultor já não mexe, o gestor reabre.
        $this->moveTo($this->consultant, 'CPCV')->assertForbidden();
        $this->moveTo($this->manager, 'CPCV')->assertSessionHasNoErrors();
        $fresh = $this->process->fresh();
        $this->assertNull($fresh->escriturado_at);
        $this->assertNull($fresh->closed_at);
    }

    public function test_the_escriturados_group_counts_the_closed_process(): void
    {
        $this->process->forceFill(['stage' => 'Escriturado', 'escriturado_at' => now(), 'closed_at' => now()])->save();

        $this->actingAs($this->consultant)->get(route('real-estate.processes'))
            ->assertInertia(fn ($page) => $page
                ->where('completed.escriturados', 1)
                ->where('priorities.media', 0, 'processos fechados não contam nas prioridades'));

        $this->actingAs($this->consultant)->get(route('real-estate.process.completed', ['status' => 'escriturados']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('title', 'Escriturados'));
    }

    public function test_a_manual_pending_side_survives_stage_changes_until_reset_to_auto(): void
    {
        $this->actingAs($this->consultant)
            ->patch(route('real-estate.process.update-pending-side', ['id' => $this->process->id]), ['pending_side' => 'LF'])
            ->assertSessionHasNoErrors();

        $this->assertSame('LF', $this->process->fresh()->pending_side);
        $this->assertTrue($this->process->fresh()->pending_side_manual);

        $this->moveTo($this->consultant, 'Angariação do Imóvel');
        $this->assertSame('LF', $this->process->fresh()->pending_side, 'o pino manual vence a etapa');

        $this->actingAs($this->consultant)
            ->patch(route('real-estate.process.update-pending-side', ['id' => $this->process->id]), ['pending_side' => 'Auto']);
        $fresh = $this->process->fresh();
        $this->assertFalse($fresh->pending_side_manual);
        $this->assertSame('Proprietário', $fresh->pending_side, 'voltou a seguir a etapa');
    }

    public function test_priority_changes_are_validated_and_scoped(): void
    {
        $this->actingAs($this->consultant)
            ->patch(route('real-estate.process.update-priority', ['id' => $this->process->id]), ['priority' => 'muito_alta'])
            ->assertSessionHasNoErrors();
        $this->assertSame('muito_alta', $this->process->fresh()->priority);

        $this->actingAs($this->consultant)
            ->patchJson(route('real-estate.process.update-priority', ['id' => $this->process->id]), ['priority' => 'urgente'])
            ->assertStatus(422);

        $stranger = $this->userWithRole('Consultant');
        $this->actingAs($stranger)
            ->patch(route('real-estate.process.update-priority', ['id' => $this->process->id]), ['priority' => 'baixa'])
            ->assertNotFound();
    }

    public function test_view_only_roles_cannot_change_anything(): void
    {
        foreach (['OperationsDirector', 'FinancialDirector'] as $role) {
            $this->moveTo($this->userWithRole($role), 'Angariação do Imóvel')->assertForbidden();
        }
    }

    public function test_the_detail_exposes_the_gate_reason_and_the_constants(): void
    {
        $this->actingAs($this->consultant)->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn ($page) => $page
                ->component('RealEstateProcesses/Detail')
                ->where('process.gate_block_reason', fn ($r) => str_contains($r, 'RGPD'))
                ->where('constants.stagesBehindGate', RealEstateProcess::stagesBehindGate())
                ->where('constants.terminalStages', ['Não Qualificado', 'Recusado', 'Expirado'])
                ->where('permissions.canClose', false)
                ->where('permissions.canEditStage', true));
    }
}
