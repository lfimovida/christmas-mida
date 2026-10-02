<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * LF-100450: «Reenviar pedido de docs» puxava para «Documentos requisitados» um
 * processo que já ia em «Simulação de Bancos Enviada» (LFS.04.002, 01/10), com o
 * cliente a receber o pedido outra vez e a janela de 30 dias a recomeçar.
 * Só o primeiro envio muda a etapa; o reenvio deixa etapa, docs_request_sent_at
 * e pending_side em paz, e devolver o processo é uma escolha explícita.
 */
class ResendDocsRequestKeepsStageTest extends TestCase
{
    use RefreshDatabase;

    private const WINDOW_START = '2026-09-01 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        foreach (['funding_documents_request', 'funding_stage_changed'] as $key) {
            $type = EmailNotificationType::where('key', $key)->first();
            if ($type) {
                EmailNotificationSetting::updateOrCreate(
                    ['email_notification_type_id' => $type->id],
                    ['is_enabled' => true, 'channel' => 'both', 'recipient_type' => 'user_related', 'user_related_field' => 'form_email']
                );
            }
        }
    }

    /** @return array{0: Proposal, 1: User} */
    private function makeProcess(string $stage): array
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first()
            ?? tap((new ProposalStatus())->forceFill([
                'slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2,
            ]))->save();
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();

        $manager = tap(User::factory()->create(['name' => 'Gestora Teste']))->assignRole('CreditManager');

        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $status->id,
            'creator_id' => $manager->id, 'stage' => $stage,
            'priority' => 'media', 'number' => '9450',
        ]);
        $proposal->forceFill([
            'docs_request_token'   => str_repeat('a', 64),
            'docs_request_sent_at' => self::WINDOW_START,
        ])->save();

        $details = FundingProposal::create([
            'proposal_id' => $proposal->id, 'financing_type' => 'Nova Aquisição', 'requested_capital' => 100000,
        ]);
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id, 'name' => 'Joana Martins',
            'email' => 'joana@teste.pt', 'phone_number' => '912345678', 'nif' => '245678913',
            'first_holder' => true,
        ]);
        $holder->save();
        ProposalRgpdConsent::create([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
            'client_name' => $holder->name, 'client_email' => $holder->email,
            'sent_at' => now(), 'signed_at' => now(),
        ]);

        return [$proposal->fresh(), $manager];
    }

    private function resend(Proposal $proposal, User $by, array $payload = [])
    {
        return $this->actingAs($by)->post(
            route('process.docs-request.resend', ['proposalId' => $proposal->id]),
            $payload
        );
    }

    private function histories(Proposal $proposal): array
    {
        return ProposalStatusHistory::where('proposal_id', $proposal->id)->pluck('description')->all();
    }

    /** Past stages that carry a pending_side different from «Documentos requisitados» (Cliente). */
    public static function pastStages(): array
    {
        return [
            'Documentos em validação'     => ['Documentos em validação', 'GC'],
            'Simulação banco'             => ['Simulação banco', 'Banco'],
            'Simulação de Bancos Enviada' => ['Simulação de Bancos Enviada', 'Cliente'],
            'Banco Selecionado'           => ['Banco Selecionado', 'Banco'],
            'Crédito Aprovado'            => ['Crédito Aprovado', 'GC'],
            'Escrituras Agendada'         => ['Escrituras Agendada', 'Banco'],
        ];
    }

    // ---- first send advances ------------------------------------------------

    /** @dataProvider firstSendStages */
    public function test_the_first_send_still_advances_to_documentos_requisitados(string $stage): void
    {
        [$proposal, $manager] = $this->makeProcess($stage);
        $proposal->forceFill(['docs_request_sent_at' => null])->save();

        \App\Services\FundingDocumentRequestService::dispatch($proposal->fresh());

        $fresh = $proposal->fresh();
        $this->assertSame('Documentos requisitados', $fresh->stage);
        $this->assertNotNull($fresh->docs_request_sent_at);
        $this->assertContains('Todos os titulares aceitaram o RGPD; pedido de documentos enviado.', $this->histories($proposal));
        $this->assertNotContains('Pedido de documentos reenviado', $this->histories($proposal));
    }

    public static function firstSendStages(): array
    {
        return ['Novo' => ['Novo'], 'RGPD enviado' => ['RGPD enviado'], 'RGPD Submetido' => ['RGPD Submetido']];
    }

    // ---- resend in Documentos requisitados ----------------------------------

    public function test_a_resend_in_documentos_requisitados_changes_nothing_but_the_email(): void
    {
        [$proposal, $manager] = $this->makeProcess('Documentos requisitados');

        $this->resend($proposal, $manager)->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertSame('Documentos requisitados', $fresh->stage);
        $this->assertSame(self::WINDOW_START, $fresh->docs_request_sent_at->format('Y-m-d H:i:s'));
        $this->assertContains('Pedido de documentos reenviado', $this->histories($proposal));
        $this->assertNotContains('Todos os titulares aceitaram o RGPD; pedido de documentos enviado.', $this->histories($proposal));
    }

    // ---- resend past the stage ----------------------------------------------

    /** @dataProvider pastStages */
    public function test_the_default_resend_past_the_stage_keeps_stage_window_and_pending_side(string $stage, string $side): void
    {
        [$proposal, $manager] = $this->makeProcess($stage);
        // Anchor: the discriminating pending_side really is what the stage maps to.
        $this->assertSame($side, $proposal->pending_side);

        $this->resend($proposal, $manager)->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertSame($stage, $fresh->stage);
        $this->assertSame($side, $fresh->pending_side);
        $this->assertSame(self::WINDOW_START, $fresh->docs_request_sent_at->format('Y-m-d H:i:s'));
        $this->assertContains('Pedido de documentos reenviado', $this->histories($proposal));
        $this->assertNotContains('Todos os titulares aceitaram o RGPD; pedido de documentos enviado.', $this->histories($proposal));
        $this->assertEmpty(array_filter($this->histories($proposal), fn ($d) => str_starts_with($d, 'Processo devolvido')));
    }

    /** @dataProvider pastStages */
    public function test_an_explicit_false_choice_is_the_same_as_the_default(string $stage, string $side): void
    {
        [$proposal, $manager] = $this->makeProcess($stage);

        $this->resend($proposal, $manager, ['return_to_docs_requested' => false])->assertSessionHasNoErrors();

        $this->assertSame($stage, $proposal->fresh()->stage);
    }

    /** @dataProvider pastStages */
    public function test_the_deliberate_return_moves_the_stage_restarts_the_window_and_records_who(string $stage, string $side): void
    {
        [$proposal, $manager] = $this->makeProcess($stage);

        $this->resend($proposal, $manager, ['return_to_docs_requested' => true])->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertSame('Documentos requisitados', $fresh->stage);
        $this->assertSame('Cliente', $fresh->pending_side);
        $this->assertTrue($fresh->docs_request_sent_at->gt(\Illuminate\Support\Carbon::parse(self::WINDOW_START)));
        $this->assertContains('Pedido de documentos reenviado', $this->histories($proposal));
        $this->assertContains('Processo devolvido a Documentos requisitados por Gestora Teste', $this->histories($proposal));
    }

    public function test_the_return_choice_is_ignored_while_the_process_is_not_past_the_stage(): void
    {
        [$proposal, $manager] = $this->makeProcess('Documentos requisitados');

        $this->resend($proposal, $manager, ['return_to_docs_requested' => true])->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertSame(self::WINDOW_START, $fresh->docs_request_sent_at->format('Y-m-d H:i:s'));
        $this->assertEmpty(array_filter($this->histories($proposal), fn ($d) => str_starts_with($d, 'Processo devolvido')));
    }

    public function test_a_closed_process_is_never_returned(): void
    {
        [$proposal, $manager] = $this->makeProcess('Cancelado');

        $this->resend($proposal, $manager, ['return_to_docs_requested' => true]);

        $this->assertSame('Cancelado', $proposal->fresh()->stage);
    }

    // ---- what the page is told ----------------------------------------------

    public function test_only_the_stages_past_the_request_ask_the_question(): void
    {
        foreach (['Novo', 'RGPD enviado', 'RGPD Submetido', 'Documentos requisitados', 'Cancelado', 'Escriturado'] as $stage) {
            $this->assertFalse(Proposal::stageIsPastDocsRequested($stage), $stage);
        }
        foreach (array_keys(self::pastStages()) as $stage) {
            $this->assertTrue(Proposal::stageIsPastDocsRequested($stage), $stage);
        }
    }

    // ---- the staff «pedir consentimento» path is not this path ---------------

    public function test_asking_for_rgpd_consent_again_does_not_touch_the_stage_of_an_advanced_process(): void
    {
        [$proposal, $manager] = $this->makeProcess('Simulação de Bancos Enviada');
        $holder = AccountHolder::first();
        // A pending (unsigned) consent so the resend is accepted.
        ProposalRgpdConsent::where('proposal_id', $proposal->id)->update(['superseded_at' => now()]);

        $this->actingAs($manager)->post(route('process.holder.rgpd-resend', [
            'proposalId' => $proposal->id, 'holderId' => $holder->id,
        ]));

        $this->assertSame('Simulação de Bancos Enviada', $proposal->fresh()->stage);
    }

    public function test_a_consultant_cannot_use_the_return_choice(): void
    {
        [$proposal, $manager] = $this->makeProcess('Simulação de Bancos Enviada');
        $consultant = tap(User::factory()->create())->assignRole('Consultant');
        $proposal->forceFill(['creator_id' => $consultant->id])->save();

        // Anchor: the plain resend is allowed for him.
        $this->resend($proposal, $consultant)->assertSessionHasNoErrors();
        $this->assertSame('Simulação de Bancos Enviada', $proposal->fresh()->stage);

        $this->resend($proposal, $consultant, ['return_to_docs_requested' => true])->assertForbidden();
        $this->assertSame('Simulação de Bancos Enviada', $proposal->fresh()->stage);
    }

    public function test_a_closed_process_gets_no_resend_at_all(): void
    {
        [$proposal, $manager] = $this->makeProcess('Cancelado');

        $this->resend($proposal, $manager)->assertSessionHasErrors('docs_resend');
        $this->assertNotContains('Pedido de documentos reenviado', $this->histories($proposal));
    }

    public function test_the_type_change_resend_returns_the_stage_only_when_it_reopens_the_upload(): void
    {
        [$proposal, $manager] = $this->makeProcess('Simulação de Bancos Enviada');
        $url = route('process.docs-request.resend-type-change', ['proposalId' => $proposal->id]);

        // Nothing submitted: a type change is a resend, the stage stays.
        $this->actingAs($manager)->post($url, ['old_financing_type' => 'Crédito Pessoal']);
        $this->assertSame('Simulação de Bancos Enviada', $proposal->fresh()->stage);

        // Documents were submitted and approved: the upload reopens, so the process goes back.
        $proposal->forceFill(['docs_submitted_at' => now(), 'docs_approved_at' => now()])->save();
        $this->actingAs($manager)->post($url, ['old_financing_type' => 'Crédito Pessoal']);
        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);
    }
}
