<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\ScheduledBankSend;
use App\Models\User;
use App\Services\FundingDocumentRequestService;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LF-1097 — a GC invalida um documento JÁ VALIDADO com o processo em etapa
 * avançada (pós-aprovação, até às etapas terminais exclusive).
 *
 * A ação reutiliza a semântica de FundingDocumentRequestService::reject():
 * limpa docs_approved_at (o gate que tranca os uploads do cliente), reabre a
 * janela de 30 dias, devolve o processo a "Documentos requisitados" e envia o
 * MESMO email agregado de devolução (gated por funding_documents_rejected).
 * A ressubmissão do cliente volta a pôr o processo em "Documentos em
 * validação" (LF-100088).
 */
class DocsInvalidateValidatedDocTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    /** Gestora de Crédito a quem o processo está atribuído (credit_manager_id). */
    private User $ownerGc;

    /** Outra Gestora de Crédito, sem qualquer ligação ao processo. */
    private User $otherGc;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');

        // O par owner/other é o que torna o âmbito por processo observável: o
        // CreditManager é autoridade GLOBAL e canManageDocsValidation() devolve
        // true antes sequer de chegar a proposalAssignedToGc(). Só com duas
        // CreditTeamManager — uma atribuída, outra não — é que esse ramo corre.
        $this->ownerGc = User::factory()->create();
        $this->ownerGc->assignRole('CreditTeamManager');

        $this->otherGc = User::factory()->create();
        $this->otherGc->assignRole('CreditTeamManager');
    }

    // ——— Fixtures ———

    /**
     * Processo com a documentação aprovada e já em etapa avançada: um documento
     * submetido e aprovado por slot obrigatório, docs_approved_at carimbado.
     */
    private function makeApprovedProcess(string $stage = 'Simulação de Bancos Enviada', ?User $gc = null): Proposal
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

        // Com uma GC atribuída, o criador é um consultor à parte: assim o
        // vínculo ao processo é SÓ o credit_manager_id, e proposalAssignedToGc()
        // não passa por acaso pelo ramo creator_id/assigned_id.
        $creator = $this->creditManager;
        if ($gc) {
            $creator = User::factory()->create();
            $creator->assignRole('Consultant');
        }

        $proposal = Proposal::create([
            'business_sector_id'   => 2,
            'proposal_status_id'   => $status->id,
            'creator_id'           => $creator->id,
            'credit_manager_id'    => $gc?->id,
            'stage'                => $stage,
            'priority'             => 'media',
            'docs_request_token'   => Str::random(64),
            'docs_request_sent_at' => now()->subDays(20),
            'docs_submitted_at'    => now()->subDays(10),
            'docs_approved_at'     => now()->subDays(9),
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'João Silva',
            'email'               => 'joao@teste.pt',
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();

        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'  => $proposal->id,
            'client_email' => 'joao@teste.pt',
            'client_name'  => 'João Silva',
            'token'        => Str::random(48),
            'sent_at'      => now()->subDays(25),
            'signed_at'    => now()->subDays(25),
        ])->save();

        // Todos os slots obrigatórios preenchidos, submetidos e APROVADOS —
        // exatamente o estado em que finalizeDocsValidation aprovou o ciclo.
        $holder = $details->accountHolders()->first();
        foreach ($this->requirements() as $req) {
            if ($req->title === 'Cartão de Cidadão') {
                $this->approvedUpload($proposal, $req, $holder, 'front');
                $this->approvedUpload($proposal, $req, $holder, 'back');
                continue;
            }
            $this->approvedUpload($proposal, $req, $req->is_per_holder ? $holder : null);
        }

        return $proposal->fresh();
    }

    private function requirements()
    {
        return FundingRequiredDocument::forType('Crédito Pessoal')
            ->where('is_required', true)->orderBy('order')->get();
    }

    private function approvedUpload(
        Proposal $proposal,
        FundingRequiredDocument $req,
        ?AccountHolder $holder,
        ?string $side = null
    ): Document {
        $doc = new Document();
        $doc->forceFill([
            'proposal_id'                  => $proposal->id,
            'account_holder_id'            => $holder?->id,
            'funding_required_document_id' => $req->id,
            'name'                         => $req->title . ($side ? "-{$side}" : '') . '.pdf',
            'path'                         => 'proposals/' . $proposal->id . '/req/' . uniqid() . '.pdf',
            'document_type'                => 'funding_required',
            'document_side'                => $side,
            'is_sensitive'                 => true,
            'encrypted'                    => true,
            'submitted_at'                 => now()->subDays(10),
            'review_status'                => 'approved',
            'reviewed_at'                  => now()->subDays(9),
            'reviewed_by'                  => $this->creditManager->id,
        ])->save();

        return $doc->fresh();
    }

    private function anyApprovedDoc(Proposal $proposal): Document
    {
        return Document::where('proposal_id', $proposal->id)
            ->where('review_status', 'approved')
            ->whereNotNull('funding_required_document_id')
            ->whereNull('document_side')
            ->firstOrFail();
    }

    private function invalidate(Proposal $proposal, Document $doc, string $note = 'O documento está desatualizado — falta a versão mais recente.')
    {
        return $this->actingAs($this->creditManager)
            ->post("/processos/{$proposal->id}/docs/invalidar", [
                'document_id' => $doc->id,
                'note'        => $note,
            ]);
    }

    // ——— Caminho feliz ———

    public function test_invalidating_a_validated_doc_reopens_the_cycle(): void
    {
        $proposal = $this->makeApprovedProcess();
        $doc = $this->anyApprovedDoc($proposal);
        $oldWindowStart = $proposal->docs_request_sent_at;

        $this->invalidate($proposal, $doc)->assertSessionHasNoErrors();

        $proposal = $proposal->fresh();
        $doc = $doc->fresh();

        // O processo regressa a "Documentos requisitados" pelo caminho
        // sancionado do serviço (as etapas de docs são AUTO_MANAGED).
        $this->assertSame('Documentos requisitados', $proposal->stage);

        // A aprovação cai — é o gate que volta a abrir os uploads do cliente
        // (DocumentUploadController recusa tudo com docs_approved_at != null).
        $this->assertNull($proposal->docs_approved_at);
        $this->assertNull($proposal->docs_submitted_at);

        // Janela de 30 dias reaberta: o relógio recomeça agora.
        $this->assertTrue($proposal->docs_request_sent_at->gt($oldWindowStart));
        $this->assertTrue($proposal->docs_request_sent_at->gt(now()->subMinute()));

        // Veredicto por documento: rejeitado, com autor e nota.
        $this->assertSame('rejected', $doc->review_status);
        $this->assertSame($this->creditManager->id, $doc->reviewed_by);
        $this->assertStringContainsString('desatualizado', (string) $doc->review_note);

        // O MESMO email agregado de devolução, gated por funding_documents_rejected.
        $this->assertSame(
            1,
            ProposalEmailLog::where('proposal_id', $proposal->id)
                ->where('email_type_key', 'funding_documents_rejected')->count(),
            'O cliente tem de receber o email agregado de devolução.'
        );

        // A nota agregada guardada no processo identifica o documento.
        $this->assertStringContainsString('desatualizado', (string) $proposal->docs_last_rejection_note);
        $this->assertSame($this->creditManager->id, $proposal->docs_last_rejection_by_user_id);

        // Auditoria dedicada: quem invalidou, quando e que documento.
        $this->assertTrue(
            ProposalStatusHistory::where('proposal_id', $proposal->id)
                ->where('user_id', $this->creditManager->id)
                ->where('description', 'like', 'Documento validado invalidado após aprovação:%')
                ->exists(),
            'Tem de ficar registado quem invalidou e que documento.'
        );
    }

    public function test_resubmission_after_invalidation_returns_to_validation_stage(): void
    {
        // LF-100088 — o regresso a "Documentos em validação" quando o cliente
        // ressubmete funciona por timestamps; a invalidação não pode parti-lo.
        $proposal = $this->makeApprovedProcess();
        $this->invalidate($proposal, $this->anyApprovedDoc($proposal))->assertSessionHasNoErrors();
        $proposal = $proposal->fresh();

        // O cliente corrige o documento (novo upload, ainda não publicado) e
        // volta a carregar em "Submeter documentos".
        $proposal->loadProposalDetails();
        $holder = $proposal->proposalDetails->accountHolders()->first();
        $req = $this->requirements()->firstWhere('is_per_holder', true)
            ?? $this->requirements()->first();
        (new Document())->forceFill([
            'proposal_id'                  => $proposal->id,
            'account_holder_id'            => $req->is_per_holder ? $holder->id : null,
            'funding_required_document_id' => $req->id,
            'name'                         => 'corrigido.pdf',
            'path'                         => 'proposals/' . $proposal->id . '/req/' . uniqid() . '.pdf',
            'document_type'                => 'funding_required',
            'is_sensitive'                 => true,
            'encrypted'                    => true,
            'submitted_at'                 => null,
        ])->save();

        $this->assertTrue(FundingDocumentRequestService::submitForReview($proposal->fresh()));
        $this->assertSame('Documentos em validação', $proposal->fresh()->stage);
    }

    // ——— Recusas ———

    public function test_a_consultant_cannot_invalidate(): void
    {
        $proposal = $this->makeApprovedProcess();
        $doc = $this->anyApprovedDoc($proposal);

        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        $this->actingAs($consultant)
            ->post("/processos/{$proposal->id}/docs/invalidar", [
                'document_id' => $doc->id,
                'note'        => 'Tentativa sem permissão.',
            ])->assertForbidden();

        $this->assertSame('approved', $doc->fresh()->review_status);
        $this->assertNotNull($proposal->fresh()->docs_approved_at);
    }

    /**
     * A GC A QUEM O PROCESSO ESTÁ ATRIBUÍDO invalida — é o caso de uso da
     * feature. Sem este teste, a recusa abaixo passaria à mesma com a
     * autorização toda em baixo (recusar tudo também dá 403).
     */
    public function test_the_assigned_gc_can_invalidate_on_her_own_process(): void
    {
        $proposal = $this->makeApprovedProcess('Simulação de Bancos Enviada', $this->ownerGc);
        $doc = $this->anyApprovedDoc($proposal);

        $this->actingAs($this->ownerGc)
            ->post("/processos/{$proposal->id}/docs/invalidar", [
                'document_id' => $doc->id,
                'note'        => 'A certidão permanente está caducada — envie a atualizada.',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('rejected', $doc->fresh()->review_status);
        $this->assertSame($this->ownerGc->id, $doc->fresh()->reviewed_by);
        $this->assertNull($proposal->fresh()->docs_approved_at);
        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);
    }

    /**
     * O ramo que NENHUM teste executava: uma CreditTeamManager de outra equipa.
     *
     * `canManageDocsValidation()` devolve true de imediato para
     * CreditManager/CEO (autoridade global) — com só esses no fixture,
     * `proposalAssignedToGc()` nunca chega a correr e apagá-lo não partia nada.
     *
     * O que está em jogo não é uma leitura indevida: invalidar envia ao cliente
     * o email de "documentos devolvidos", recua a etapa para «Documentos
     * requisitados» e REABRE o relógio de 30 dias do cancelamento automático —
     * ou seja, um ator errado põe a contagem decrescente a correr no cliente de
     * outra pessoa.
     */
    public function test_a_gc_from_another_team_cannot_invalidate(): void
    {
        $proposal = $this->makeApprovedProcess('Simulação de Bancos Enviada', $this->ownerGc);
        $doc = $this->anyApprovedDoc($proposal);
        $windowStart = $proposal->docs_request_sent_at;

        $this->actingAs($this->otherGc)
            ->post("/processos/{$proposal->id}/docs/invalidar", [
                'document_id' => $doc->id,
                'note'        => 'Tentativa a partir de outra equipa.',
            ])->assertForbidden();

        $proposal = $proposal->fresh();

        // Nada do ciclo documental se mexeu…
        $this->assertSame('approved', $doc->fresh()->review_status);
        $this->assertNotNull($proposal->docs_approved_at);
        $this->assertSame('Simulação de Bancos Enviada', $proposal->stage);

        // …o relógio dos 30 dias NÃO recomeçou…
        $this->assertTrue(
            $proposal->docs_request_sent_at->eq($windowStart),
            'A janela de 30 dias não pode ser reaberta por quem não gere o processo.'
        );

        // …e o cliente não recebeu email nenhum.
        $this->assertSame(
            0,
            ProposalEmailLog::where('proposal_id', $proposal->id)
                ->where('email_type_key', 'funding_documents_rejected')->count(),
            'Uma recusa de autorização não pode notificar o cliente.'
        );
    }

    public function test_terminal_stages_refuse_the_invalidation(): void
    {
        foreach (['Escriturado', 'Cancelado', 'Descontinuado'] as $stage) {
            $proposal = $this->makeApprovedProcess($stage);
            $doc = $this->anyApprovedDoc($proposal);

            $this->invalidate($proposal, $doc)
                ->assertSessionHasErrors('docs_invalidate');

            $this->assertSame($stage, $proposal->fresh()->stage, "Etapa {$stage} não pode reabrir o ciclo.");
            $this->assertSame('approved', $doc->fresh()->review_status);
            $this->assertNotNull($proposal->fresh()->docs_approved_at);
        }
    }

    /**
     * «Recusado RGPD» (LF-100200): o processo foi expurgado a pedido do
     * titular. Reabrir o ciclo reescrevia o review_note e mandava-lhe a nota —
     * recusa 403, relida debaixo do bloqueio, sem email nem mudança.
     */
    public function test_a_process_withdrawn_from_rgpd_refuses_the_invalidation(): void
    {
        $proposal = $this->makeApprovedProcess('Recusado RGPD');
        $doc = $this->anyApprovedDoc($proposal);

        $this->invalidate($proposal, $doc)->assertForbidden();

        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
        $this->assertSame('approved', $doc->fresh()->review_status);
        $this->assertNull($doc->fresh()->review_note);
        $this->assertSame(0, \App\Models\ProposalEmailLog::where('proposal_id', $proposal->id)->where('email_type_key', 'funding_documents_rejected')->count());
    }

    public function test_the_note_is_mandatory(): void
    {
        $proposal = $this->makeApprovedProcess();
        $doc = $this->anyApprovedDoc($proposal);

        $this->actingAs($this->creditManager)
            ->post("/processos/{$proposal->id}/docs/invalidar", [
                'document_id' => $doc->id,
                'note'        => '',
            ])->assertSessionHasErrors('note');

        $this->assertSame('approved', $doc->fresh()->review_status);
        $this->assertSame('Simulação de Bancos Enviada', $proposal->fresh()->stage);
    }

    public function test_before_approval_the_normal_reject_path_applies(): void
    {
        $proposal = $this->makeApprovedProcess();
        $proposal->forceFill(['docs_approved_at' => null, 'stage' => 'Documentos em validação'])->save();
        $doc = $this->anyApprovedDoc($proposal);

        $this->invalidate($proposal, $doc)->assertSessionHasErrors('docs_invalidate');

        $this->assertSame('approved', $doc->fresh()->review_status);
        $this->assertSame('Documentos em validação', $proposal->fresh()->stage);
    }

    // ——— A etapa descartada (LF-1097, revisão) ———

    /**
     * A probe da revisão: um processo cujo crédito o BANCO já aprovou não pode
     * ser cancelado pelo cron por causa de uma correção documental pedida pela
     * própria GC. Antes da correção, a invalidação repunha o processo na pista
     * do docs:check-expired e ao dia 31 o cliente recebia um "Processo
     * Cancelado — Documentos não recebidos".
     */
    public function test_a_bank_approved_process_is_never_auto_cancelled_after_an_invalidation(): void
    {
        $proposal = $this->makeApprovedProcess('Crédito Aprovado');
        $this->invalidate($proposal, $this->anyApprovedDoc($proposal))->assertSessionHasNoErrors();

        $proposal = $proposal->fresh();
        $this->assertSame('Documentos requisitados', $proposal->stage);
        // A etapa descartada fica registada na coluna — é o que tira o processo
        // da pista do cancelamento e o que approve() vai repor.
        $this->assertSame('Crédito Aprovado', $proposal->docs_stage_before_invalidation);

        // Dia 31 da janela reaberta: o cron corre exatamente como em produção.
        $this->travelLisbonDays(31);
        $this->assertSame(31, $proposal->fresh()->docsWindowDay(), 'o teste só diz algo se chegar mesmo ao dia 31');
        $this->artisan('docs:check-expired')->assertExitCode(0);

        $proposal = $proposal->fresh();
        $this->assertSame('Documentos requisitados', $proposal->stage, 'O cron não pode cancelar um processo com crédito aprovado.');
        $this->assertSame(
            0,
            ProposalEmailLog::where('proposal_id', $proposal->id)
                ->where('email_type_key', 'funding_documents_expired')->count(),
            'O cliente não pode receber "Processo Cancelado" com o crédito aprovado pelo banco.'
        );

        $this->travelBack();
    }

    /**
     * O reverso da mesma moeda: a invalidação a partir de "Documentos
     * Aprovados" NÃO desliga o cancelamento automático. O processo continua
     * legitimamente dentro da fase documental e nada foi ganho ao funil.
     *
     * O relógio é fixado (LF-100415, seguimento). O teste fazia
     * travel(31)->days() a partir de "agora": 31 × 24 h. A janela conta dias
     * de CALENDÁRIO em Lisboa (Proposal::docsWindowDay), e quando esses 31 dias
     * atravessam o fim da hora de verão (25/10/2026) a partir da primeira hora
     * do dia em Lisboa, 31 × 24 h acabam às 23h do dia 30 — ainda dentro do
     * prazo. Foi o que o pôs vermelho em main a 01/10 perto da meia-noite. A
     * regra está certa (o cliente tem 30 dias de calendário); a aritmética do
     * teste é que não. Por isso: dois arranques fixos, um deles exatamente o
     * caso que falhou, e a viagem é em dias de calendário de Lisboa.
     *
     * @dataProvider fixedStarts
     */
    public function test_an_invalidation_from_the_docs_phase_still_expires_normally(string $start): void
    {
        $tz = \App\Models\Proposal::DOCS_WINDOW_TIMEZONE;
        // Os instantes são ditos em Lisboa, mas o relógio do teste tem de
        // correr no fuso da aplicação: com um testNow em Lisboa, o Carbon lê
        // os datetime da base (gravados no fuso da aplicação) como se fossem
        // de Lisboa, e desloca-os uma hora.
        $at = fn (\Illuminate\Support\Carbon $lisbon) => $lisbon->copy()->setTimezone(config('app.timezone'));
        $t0 = \Illuminate\Support\Carbon::parse($start, $tz);
        $this->travelTo($at($t0));

        $proposal = $this->makeApprovedProcess('Documentos Aprovados');
        $this->invalidate($proposal, $this->anyApprovedDoc($proposal))->assertSessionHasNoErrors();

        $proposal = $proposal->fresh();
        $this->assertNull($proposal->docs_stage_before_invalidation);

        // Âncora: no último dia do prazo (dia 30) ainda não se cancela.
        $this->travelTo($at($t0->copy()->addDays(30)));
        $this->artisan('docs:check-expired')->assertExitCode(0);
        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);

        // No dia seguinte (dia 31 de calendário em Lisboa), cancela.
        $this->travelTo($at($t0->copy()->addDays(31)));
        $this->artisan('docs:check-expired')->assertExitCode(0);
        $this->assertSame('Cancelado', $proposal->fresh()->stage);

        $this->travelBack();
    }

    public static function fixedStarts(): array
    {
        return [
            'meio do dia, sem mudança de hora' => ['2026-06-10 12:00'],
            // O caso que falhou: 00:30 de 01/10 em Lisboa, e o prazo atravessa
            // o fim da hora de verão (25/10).
            'meia-noite e meia, atravessa a hora de inverno' => ['2026-10-01 00:30'],
            // E a hora de verão (29/03): aqui 31 dias de calendário são 31 × 24 h
            // menos uma hora — apanha uma regra que contasse períodos de 24 h.
            'meio do dia, atravessa a hora de verão'         => ['2026-03-10 12:00'],
        ];
    }

    /** A etapa descartada é reposta quando a documentação corrigida é aprovada. */
    public function test_reapproval_restores_the_stage_the_process_was_at(): void
    {
        $proposal = $this->makeApprovedProcess('Crédito Aprovado');
        $this->invalidate($proposal, $this->anyApprovedDoc($proposal))->assertSessionHasNoErrors();

        // O cliente corrige e ressubmete.
        $proposal = $proposal->fresh();
        $proposal->forceFill(['docs_submitted_at' => now()])->save();
        Document::where('proposal_id', $proposal->id)
            ->update(['review_status' => 'approved', 'submitted_at' => now()]);

        $this->assertTrue(FundingDocumentRequestService::approve($proposal->fresh(), $this->creditManager));

        $proposal = $proposal->fresh();
        $this->assertSame('Crédito Aprovado', $proposal->stage, 'A posição no funil tem de voltar.');
        $this->assertNotNull($proposal->docs_approved_at);
        $this->assertNull($proposal->docs_stage_before_invalidation, 'A memória é consumida na reaprovação.');

        $this->assertTrue(
            ProposalStatusHistory::where('proposal_id', $proposal->id)
                ->where('description', 'like', '%Etapa reposta em «Crédito Aprovado»%')
                ->exists(),
            'A reposição da etapa tem de ficar no histórico.'
        );
    }

    /**
     * The restore only applies while the process is still where the
     * invalidation left it. A stage set by hand afterwards is the more recent
     * decision: approve() keeps it and only drops the memo — neither the old
     * stage nor "Documentos Aprovados" may overwrite it.
     */
    public function test_a_manual_stage_change_after_the_invalidation_is_kept_on_reapproval(): void
    {
        $proposal = $this->makeApprovedProcess('Simulação de Bancos Enviada');
        $this->invalidate($proposal, $this->anyApprovedDoc($proposal))->assertSessionHasNoErrors();

        $proposal = $proposal->fresh();
        $proposal->forceFill(['stage' => 'Crédito Aprovado', 'docs_submitted_at' => now()])->save();
        Document::where('proposal_id', $proposal->id)
            ->update(['review_status' => 'approved', 'submitted_at' => now()]);

        $this->assertSame('Crédito Aprovado', FundingDocumentRequestService::stageAfterApproval($proposal->fresh()));
        $this->assertTrue(FundingDocumentRequestService::approve($proposal->fresh(), $this->creditManager));

        $proposal = $proposal->fresh();
        $this->assertSame('Crédito Aprovado', $proposal->stage, 'The manual decision must survive the approval.');
        $this->assertNotNull($proposal->docs_approved_at);
        $this->assertNull($proposal->docs_stage_before_invalidation);
        $this->assertTrue(
            ProposalStatusHistory::where('proposal_id', $proposal->id)
                ->where('description', 'like', '%Etapa mantida em «Crédito Aprovado»%')
                ->exists()
        );
    }

    /**
     * The client can pick a bank on the public page while the cycle is
     * reopened, but the choice only advances from the simulation stages.
     * Restoring "Simulação de Bancos Enviada" with a bank already chosen would
     * park the process there, so the approval lands on "Banco Selecionado".
     */
    public function test_a_bank_chosen_while_the_cycle_was_reopened_lands_on_banco_selecionado(): void
    {
        $proposal = $this->makeApprovedProcess('Simulação de Bancos Enviada');
        $this->invalidate($proposal, $this->anyApprovedDoc($proposal))->assertSessionHasNoErrors();

        $proposal = $proposal->fresh();
        $proposal->forceFill([
            'selected_bank_name' => 'CGD',
            'stage'              => 'Documentos em validação',
            'docs_submitted_at'  => now(),
        ])->save();
        Document::where('proposal_id', $proposal->id)
            ->update(['review_status' => 'approved', 'submitted_at' => now()]);

        $this->assertTrue(FundingDocumentRequestService::approve($proposal->fresh(), $this->creditManager));

        $proposal = $proposal->fresh();
        $this->assertSame('Banco Selecionado', $proposal->stage);
        $this->assertTrue(
            ProposalStatusHistory::where('proposal_id', $proposal->id)
                ->where('description', 'like', '%Etapa reposta em «Banco Selecionado» (o cliente escolheu o banco%')
                ->exists()
        );
    }

    /** Without a bank choice the stored simulation stage comes back as is. */
    public function test_stage_after_approval_without_memo_or_bank_choice(): void
    {
        $proposal = $this->makeApprovedProcess('Simulação de Bancos Enviada');
        $proposal->forceFill(['docs_approved_at' => null, 'stage' => 'Documentos em validação'])->save();
        $this->assertSame('Documentos Aprovados', FundingDocumentRequestService::stageAfterApproval($proposal->fresh()));

        $proposal->forceFill(['docs_stage_before_invalidation' => 'Simulação de Bancos Enviada'])->save();
        $this->assertSame('Simulação de Bancos Enviada', FundingDocumentRequestService::stageAfterApproval($proposal->fresh()));
    }

    // ——— Scheduled bank sends ———

    /**
     * A bank send scheduled while the documentation was approved carries the
     * document being invalidated, and the cron does not look at the approval.
     * The invalidation cancels it (the card with its cancel button is hidden
     * from then on) and says so; sends that already went out are untouched.
     */
    public function test_invalidating_cancels_the_pending_bank_sends(): void
    {
        $proposal = $this->makeApprovedProcess('Simulação de Bancos Enviada');
        $doc = $this->anyApprovedDoc($proposal);

        $send = fn (array $overrides) => ScheduledBankSend::create($overrides + [
            'proposal_id'  => $proposal->id,
            'note'         => 'Segue a documentação do cliente.',
            'subject'      => 'Documentação do processo',
            'recipients'   => [['bank_name' => 'CGD', 'email' => 'gestor@cgd.test']],
            'document_ids' => [$doc->id],
            'attachments'  => [],
            'created_by'   => $this->creditManager->id,
        ]);
        $pending = $send(['status' => 'pending', 'scheduled_at' => now()->addDay()]);
        $alreadySent = $send(['status' => 'sent', 'scheduled_at' => now()->subDay(), 'sent_at' => now()->subDay()]);

        $this->invalidate($proposal, $doc)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'O envio agendado aos bancos foi cancelado'));

        $this->assertSame('cancelled', $pending->fresh()->status);
        $this->assertSame('sent', $alreadySent->fresh()->status);

        // The scheduled time arrives: nothing goes to the bank.
        $this->travel(2)->days();
        $this->artisan('banks:send-scheduled')->assertExitCode(0);
        $this->travelBack();

        $this->assertSame('cancelled', $pending->fresh()->status);
        $this->assertTrue(
            ProposalStatusHistory::where('proposal_id', $proposal->id)
                ->where('description', 'like', '%Envios agendados aos bancos cancelados: 1%')
                ->exists()
        );
    }

    public function test_without_pending_bank_sends_the_flash_says_nothing_about_them(): void
    {
        $proposal = $this->makeApprovedProcess('Crédito Aprovado');

        $this->invalidate($proposal, $this->anyApprovedDoc($proposal))
            ->assertSessionHas('success', fn ($m) => !str_contains($m, 'agendado'));
    }

    // ——— A second document while the devolution is open ———

    /**
     * After an invalidation the GC finds a second approved document wrong. The
     * "Invalidar" action stays available: the document joins the correction
     * list and the devolution email goes out again with both notes. Stage,
     * 30-day window and the stored stage do not move.
     */
    public function test_a_second_document_can_be_invalidated_while_the_devolution_is_open(): void
    {
        $proposal = $this->makeApprovedProcess('Crédito Aprovado');
        $first = $this->anyApprovedDoc($proposal);
        $this->invalidate($proposal, $first, 'A declaração está desatualizada.')->assertSessionHasNoErrors();

        $reopened = $proposal->fresh();
        $second = Document::where('proposal_id', $proposal->id)
            ->where('review_status', 'approved')
            ->whereNotNull('funding_required_document_id')
            ->whereNull('document_side')
            ->where('id', '!=', $first->id)
            ->firstOrFail();

        $this->travel(1)->hours();
        $this->invalidate($proposal, $second, 'O documento está ilegível.')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'recebeu de novo o email de devolução'));
        $this->travelBack();

        $after = $proposal->fresh();
        $this->assertSame('rejected', $second->fresh()->review_status);
        $this->assertSame('Documentos requisitados', $after->stage);
        $this->assertSame('Crédito Aprovado', $after->docs_stage_before_invalidation);
        $this->assertEquals($reopened->docs_request_sent_at, $after->docs_request_sent_at, 'The 30-day window must not restart.');
        $this->assertStringContainsString('A declaração está desatualizada.', (string) $after->docs_last_rejection_note);
        $this->assertStringContainsString('O documento está ilegível.', (string) $after->docs_last_rejection_note);
        $this->assertSame(
            2,
            ProposalEmailLog::where('proposal_id', $proposal->id)
                ->where('email_type_key', 'funding_documents_rejected')->count()
        );
        $this->assertTrue(
            ProposalStatusHistory::where('proposal_id', $proposal->id)
                ->where('description', 'like', 'Documento validado invalidado com a devolução em curso:%')
                ->exists()
        );
        // The panel's devolution history is built from these rows: the resent
        // devolution must be the newest one, carrying both notes.
        $latestReturn = ProposalStatusHistory::where('proposal_id', $proposal->id)
            ->where('description', 'like', 'Documentação rejeitada%')
            ->orderByDesc('id')
            ->first();
        $this->assertStringContainsString('O documento está ilegível.', (string) $latestReturn?->description);
        $this->assertStringContainsString('A declaração está desatualizada.', (string) $latestReturn?->description);
    }

    /** With a submission waiting for validation the normal reject path still applies. */
    public function test_a_pending_submission_still_refuses_the_invalidation(): void
    {
        $proposal = $this->makeApprovedProcess('Crédito Aprovado');
        $first = $this->anyApprovedDoc($proposal);
        $this->invalidate($proposal, $first)->assertSessionHasNoErrors();

        // The client resubmits: the documentation is waiting for validation.
        $proposal->fresh()->forceFill(['docs_submitted_at' => now(), 'stage' => 'Documentos em validação'])->save();
        $second = Document::where('proposal_id', $proposal->id)
            ->where('review_status', 'approved')
            ->whereNotNull('funding_required_document_id')
            ->whereNull('document_side')
            ->firstOrFail();

        $this->invalidate($proposal, $second)->assertSessionHasErrors('docs_invalidate');
        $this->assertSame('approved', $second->fresh()->review_status);
    }

    // ——— Resending the devolution ———

    /**
     * After an invalidation the GC may find a second bad document. "Rejeitar
     * Seleção" only records the verdict, so the resend has to rebuild the note
     * from every document rejected now — otherwise the client only ever hears
     * about the first one.
     */
    public function test_resending_the_devolution_names_every_document_rejected_since(): void
    {
        $proposal = $this->makeApprovedProcess('Crédito Aprovado');
        $first = $this->anyApprovedDoc($proposal);
        $this->invalidate($proposal, $first, 'A declaração está desatualizada.')->assertSessionHasNoErrors();

        $second = Document::where('proposal_id', $proposal->id)
            ->where('review_status', 'approved')
            ->whereNotNull('funding_required_document_id')
            ->whereNull('document_side')
            ->where('id', '!=', $first->id)
            ->firstOrFail();

        $this->actingAs($this->creditManager)
            ->post("/processos/{$proposal->id}/docs/reject-selected", [
                'document_ids' => [$second->id],
                'notes'        => [$second->id => 'O documento está ilegível.'],
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->creditManager)
            ->post("/processos/{$proposal->id}/docs/reenviar-devolucao")
            ->assertSessionHasNoErrors();

        $note = (string) $proposal->fresh()->docs_last_rejection_note;
        $this->assertStringContainsString('A declaração está desatualizada.', $note);
        $this->assertStringContainsString('O documento está ilegível.', $note);
    }

    /** O histórico nomeia a etapa perdida — sem isso não há prova do funil. */
    public function test_the_history_names_the_discarded_stage(): void
    {
        $proposal = $this->makeApprovedProcess('Crédito Aprovado');
        $this->invalidate($proposal, $this->anyApprovedDoc($proposal))->assertSessionHasNoErrors();

        $this->assertTrue(
            ProposalStatusHistory::where('proposal_id', $proposal->id)
                ->where('description', 'like', '%Etapa no momento da invalidação: «Crédito Aprovado»%')
                ->exists(),
            'O histórico tem de dizer de que etapa o processo caiu.'
        );
    }

    // ——— A mensagem de confirmação ———

    public function test_the_flash_promises_a_notification_only_when_one_was_sent(): void
    {
        $proposal = $this->makeApprovedProcess('Crédito Aprovado');

        $this->invalidate($proposal, $this->anyApprovedDoc($proposal))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'cliente foi notificado')
                && str_contains($m, '«Crédito Aprovado» será reposta'));
    }

    public function test_the_flash_warns_when_the_client_could_not_be_emailed(): void
    {
        // A coluna email é NOT NULL — lixo lá dentro é realista, e é
        // exatamente o caso em que a GC não pode ficar à espera de resposta.
        $proposal = $this->makeApprovedProcess();
        $proposal->loadProposalDetails();
        $proposal->proposalDetails->accountHolders()->first()
            ->forceFill(['email' => 'sem-email'])->save();

        $this->invalidate($proposal, $this->anyApprovedDoc($proposal))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'não foi possível notificar o cliente'));

        $this->assertSame(
            0,
            ProposalEmailLog::where('proposal_id', $proposal->id)
                ->where('email_type_key', 'funding_documents_rejected')->count()
        );
    }

    /**
     * Avança N dias de CALENDÁRIO em Lisboa — o que a janela da documentação
     * conta (Proposal::docsWindowDay) — e não N × 24 h. Perto da meia-noite,
     * com o fim da hora de verão pelo meio, travel(31)->days() acabava no dia
     * 30 de calendário (LF-100415, seguimento).
     */
    private function travelLisbonDays(int $days): void
    {
        $this->travelTo(now()->setTimezone(Proposal::DOCS_WINDOW_TIMEZONE)->addDays($days)->setTimezone(config('app.timezone')));
    }
}
