<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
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
        // Este ficheiro testa o mapa etapa → pending_side, não o RGPD. O fixture
        // é uma proposta nua (sem detalhes nem titulares), que hoje o portão RGPD
        // bloqueia por não ter consentimentos — marcá-la como anterior ao fluxo
        // mantém o teste focado no que lhe interessa em vez de montar um fluxo
        // de consentimentos que não exercita.
        $proposal->rgpd_consent_flow_exempt = true;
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

    /**
     * FIX 1 (test gap): prova que showDetail entrega mesmo a prop
     * `stagePendingSideMap` de que o frontend depende — com os valores certos.
     * Se a ligação da prop no controlador for removida, este teste falha.
     */
    public function test_show_detail_delivers_stage_pending_side_map_prop(): void
    {
        // showDetail percorre muitos papéis (ProcessAssignmentService); o RolesSeeder
        // garante que existem todos — Role::findOrCreate('CEO') do setUp não chega.
        $this->withoutVite();
        $this->seed(RolesSeeder::class);

        $ceo = $this->ceo();
        // requested_capital tem de existir, senão showDetail rebenta (500) ao ler
        // proposalDetails->accountHolders.
        $proposal = $this->makeProposal($ceo, 'Simulação banco');
        $funding = new FundingProposal();
        $funding->proposal_id = $proposal->id;
        $funding->requested_capital = 100000;
        $funding->save();

        $this->actingAs($ceo)
            ->get(route('process.detail', ['processId' => $proposal->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('ProcessManagement/Detail')
                ->where('stagePendingSideMap.Simulação banco', 'Banco')
                ->where('stagePendingSideMap.Escriturado', null)
            );
    }

    /**
     * FIX 2 (MED-4): um avanço de etapa em SQL cru (a prática de produção — sem
     * terminal, edições via phpMyAdmin) contorna o hook booted()->saving(), pelo
     * que a coluna pending_side fica DESATUALIZADA. O cartão lateral já deriva o
     * lado da etapa (stagePendingSideMap[stage]); a Mida lia a coluna crua, logo
     * divergiam. Agora ambos usam Proposal::effectivePendingSide(), pelo que
     * relatam o MESMO lado mesmo após um avanço em SQL cru.
     */
    public function test_raw_sql_stage_advance_does_not_diverge_card_and_mida(): void
    {
        $ceo = $this->ceo();
        $proposal = $this->makeProposal($ceo, 'Documentos Aprovados');
        $this->assertSame('GC', $proposal->pending_side); // hook alinhou na criação

        // Avanço em SQL cru: contorna Eloquent, logo o hook saving() NÃO corre.
        DB::table('proposals')->where('id', $proposal->id)->update(['stage' => 'Simulação banco']);

        // A coluna crua ficou obsoleta (ainda 'GC')...
        $this->assertSame('GC', $proposal->fresh()->pending_side);

        // ...mas a derivação partilhada dá o lado certo da nova etapa ('Banco'),
        // que é o que o cartão lateral mostra (deriva de stagePendingSideMap).
        $this->assertSame('Banco', $proposal->fresh()->effectivePendingSide());

        // E a Mida, agora apontada à mesma derivação, relata o mesmo 'Banco'
        // (antes devolvia a coluna crua 'GC' -> divergência com o cartão).
        $registry = app(MidaToolRegistry::class);
        $result = $registry->execute('get_process', ['id' => $proposal->id], $ceo);
        $this->assertTrue($result['ok']);
        $payload = json_decode($result['content'], true);
        $this->assertSame('Banco', $payload['pending_side']);
    }

    /** Um pin manual continua a ser respeitado pela derivação partilhada (não deriva da etapa). */
    public function test_effective_pending_side_respects_manual_pin(): void
    {
        $proposal = $this->makeProposal($this->ceo(), 'Simulação banco', manualSide: 'Cliente');
        // Etapa mapeia para 'Banco', mas o pin manual vale: fica 'Cliente'.
        $this->assertSame('Cliente', $proposal->effectivePendingSide());
    }
}
