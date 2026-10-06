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
 *
 * LF-1460 (#535, revisão A): para lá da fase documental (Documentos Aprovados
 * em diante) a página do cliente tem a análise fechada, por isso «Reenviar
 * apenas» é recusado e só «Reenviar e devolver» sai. Os testes do reenvio
 * simples passaram a usar «Documentos em validação» quando o que provam não é
 * a etapa em si.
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
            'docs_request_token'   => \Illuminate\Support\Str::random(64),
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

        // LF-1460 (#535): para lá da fase documental «Reenviar apenas» é
        // recusado (o link levaria a uma secção da análise fechada); a regra
        // deste ficheiro — a etapa nunca se mexe num reenvio — continua.
        $closed = $proposal->analysisDocsClosedByStage();
        $response = $this->resend($proposal, $manager);
        $closed
            ? $response->assertSessionHasErrors(['docs_resend' => Proposal::ANALYSIS_CLOSED_RESEND_REFUSAL])
            : $response->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertSame($stage, $fresh->stage);
        $this->assertSame($side, $fresh->pending_side);
        $this->assertSame(self::WINDOW_START, $fresh->docs_request_sent_at->format('Y-m-d H:i:s'));
        $closed
            ? $this->assertNotContains('Pedido de documentos reenviado', $this->histories($proposal))
            : $this->assertContains('Pedido de documentos reenviado', $this->histories($proposal));
        $this->assertNotContains('Todos os titulares aceitaram o RGPD; pedido de documentos enviado.', $this->histories($proposal));
        $this->assertEmpty(array_filter($this->histories($proposal), fn ($d) => str_starts_with($d, 'Processo devolvido')));
    }

    /** @dataProvider pastStages */
    public function test_an_explicit_false_choice_is_the_same_as_the_default(string $stage, string $side): void
    {
        [$proposal, $manager] = $this->makeProcess($stage);

        $response = $this->resend($proposal, $manager, ['return_to_docs_requested' => false]);
        // LF-1460: o mesmo que o default — recusado para lá da fase documental.
        $proposal->analysisDocsClosedByStage()
            ? $response->assertSessionHasErrors('docs_resend')
            : $response->assertSessionHasNoErrors();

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

    public function test_a_consultant_cannot_use_the_return_choice(): void
    {
        [$proposal, $manager] = $this->makeProcess('Documentos em validação');
        $consultant = tap(User::factory()->create())->assignRole('Consultant');
        $proposal->forceFill(['creator_id' => $consultant->id])->save();

        // Anchor: the plain resend is allowed for him.
        $this->resend($proposal, $consultant)->assertSessionHasNoErrors();
        $this->assertSame('Documentos em validação', $proposal->fresh()->stage);

        $this->resend($proposal, $consultant, ['return_to_docs_requested' => true])->assertForbidden();
        $this->assertSame('Documentos em validação', $proposal->fresh()->stage);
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

    public function test_a_resend_after_a_failed_send_restarts_the_window_but_not_the_stage(): void
    {
        [$proposal, $manager] = $this->makeProcess('Documentos requisitados');
        $proposal->forceFill(['docs_request_send_failed' => true])->save();

        $this->resend($proposal, $manager)->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertSame('Documentos requisitados', $fresh->stage);
        $this->assertTrue($fresh->docs_request_sent_at->gt(\Illuminate\Support\Carbon::parse(self::WINDOW_START)));
        $this->assertFalse((bool) $fresh->docs_request_send_failed);
    }

    public function test_the_type_change_resend_restarts_the_window_without_moving_the_stage(): void
    {
        [$proposal, $manager] = $this->makeProcess('Documentos em validação');

        $this->actingAs($manager)->post(
            route('process.docs-request.resend-type-change', ['proposalId' => $proposal->id]),
            ['old_financing_type' => 'Crédito Pessoal']
        );

        $fresh = $proposal->fresh();
        $this->assertSame('Documentos em validação', $fresh->stage);
        $this->assertTrue($fresh->docs_request_sent_at->gt(\Illuminate\Support\Carbon::parse(self::WINDOW_START)));
    }

    public function test_the_type_change_resend_refuses_a_closed_process(): void
    {
        [$proposal, $manager] = $this->makeProcess('Cancelado');

        $this->actingAs($manager)->post(
            route('process.docs-request.resend-type-change', ['proposalId' => $proposal->id]),
            ['old_financing_type' => 'Crédito Pessoal']
        )->assertSessionHasErrors('docs_resend');
    }

    public function test_the_page_asks_the_question_only_past_the_stage_and_only_with_the_stage_permission(): void
    {
        $ask = function (string $stage, bool $consultant = false) {
            [$proposal, $manager] = $this->makeProcess($stage);
            $user = $manager;
            if ($consultant) {
                $user = tap(User::factory()->create())->assignRole('Consultant');
                $proposal->forceFill(['creator_id' => $user->id])->save();
            }
            $value = null;
            $this->actingAs($user)->get(route('process.detail', ['processId' => $proposal->id]))
                ->assertOk()
                ->assertInertia(function ($page) use (&$value) {
                    $value = $page->toArray()['props']['proposal']['docsRequest']['resend_asks_stage'] ?? 'missing';
                });
            return $value;
        };

        $this->assertTrue($ask('Simulação de Bancos Enviada'));
        $this->assertFalse($ask('Documentos requisitados'));
        $this->assertNotTrue($ask('Simulação de Bancos Enviada', consultant: true));
    }

    /** Every stage of the funnel, open or closed. */
    public static function everyStage(): array
    {
        $out = [];
        // The three pre-request stages are the FIRST send and advance by design.
        foreach (array_diff(array_keys(Proposal::STAGE_TO_PENDING_SIDE), Proposal::BEFORE_DOCS_REQUEST_STAGES) as $stage) {
            $out[$stage] = [$stage];
        }
        return $out;
    }

    /** @dataProvider everyStage */
    public function test_no_stage_is_ever_moved_by_a_plain_resend(string $stage): void
    {
        [$proposal, $manager] = $this->makeProcess($stage);

        $this->resend($proposal, $manager);

        $fresh = $proposal->fresh();
        $this->assertSame($stage, $fresh->stage);
        $this->assertSame(self::WINDOW_START, $fresh->docs_request_sent_at->format('Y-m-d H:i:s'));
        // Anchor: the open stages really did send; the closed ones were refused.
        $sent = in_array('Pedido de documentos reenviado', $this->histories($proposal), true);
        // LF-1460: para lá da fase documental o reenvio simples é recusado.
        $this->assertSame(!in_array($stage, Proposal::CLOSED_STAGES, true) && !$proposal->analysisDocsClosedByStage(), $sent);
    }

    /** @dataProvider closedStages */
    public function test_a_closed_stage_refuses_both_choices(string $stage): void
    {
        [$proposal, $manager] = $this->makeProcess($stage);

        // Recusado RGPD is already locked (403) by the edit guard; the others by the closed-stage refusal.
        foreach ([[], ['return_to_docs_requested' => true]] as $payload) {
            $response = $this->resend($proposal, $manager, $payload);
            $this->assertTrue($response->status() === 403 || $response->getSession()?->has('errors'), $stage);
        }
        $this->assertSame($stage, $proposal->fresh()->stage);
        $this->assertSame([], $this->histories($proposal));
    }

    public static function closedStages(): array
    {
        return array_combine(Proposal::CLOSED_STAGES, array_map(fn ($s) => [$s], Proposal::CLOSED_STAGES));
    }

    public function test_an_external_consultant_owner_resends_without_moving_the_stage_and_cannot_return(): void
    {
        [$proposal] = $this->makeProcess('Documentos em validação');
        $external = tap(User::factory()->create(['is_interno' => false]))->assignRole('Consultant');
        $proposal->forceFill(['creator_id' => $external->id])->save();

        $this->resend($proposal, $external)->assertSessionHasNoErrors();
        $this->resend($proposal, $external, ['return_to_docs_requested' => true])->assertForbidden();
        $this->assertSame('Documentos em validação', $proposal->fresh()->stage);
    }

    public function test_a_team_director_resends_in_his_team_without_moving_the_stage_and_may_return(): void
    {
        [$proposal] = $this->makeProcess('Documentos em validação');
        $director = tap(User::factory()->create())->assignRole('TeamDirector');
        $member = tap(User::factory()->create(['supervisor_id' => $director->id]))->assignRole('Consultant');
        $proposal->forceFill(['creator_id' => $member->id])->save();

        $this->resend($proposal, $director)->assertSessionHasNoErrors();
        $this->assertSame('Documentos em validação', $proposal->fresh()->stage);
        $this->assertContains('Pedido de documentos reenviado', $this->histories($proposal));

        // Same right as changing the stage by hand: his team's process.
        $this->resend($proposal, $director, ['return_to_docs_requested' => true])->assertSessionHasNoErrors();
        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);
    }

    public function test_a_team_director_cannot_resend_outside_his_team(): void
    {
        [$proposal] = $this->makeProcess('Simulação de Bancos Enviada');
        $director = tap(User::factory()->create())->assignRole('TeamDirector');

        $this->resend($proposal, $director)->assertForbidden();
        $this->assertSame('Simulação de Bancos Enviada', $proposal->fresh()->stage);
    }

    public function test_a_plain_resend_sends_no_stage_notification_and_a_return_sends_one(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        [$proposal, $manager] = $this->makeProcess('Documentos em validação');
        // The creator is the stage notification's recipient and the actor is left out of it.
        $proposal->forceFill(['creator_id' => User::factory()->create()->id])->save();
        EmailNotificationSetting::where('email_notification_type_id', EmailNotificationType::where('key', 'funding_stage_changed')->value('id'))
            ->update(['recipient_type' => 'user_related', 'user_related_field' => 'creator_id']);
        $class = (new \ReflectionMethod(\App\Services\EmailNotificationService::class, 'getNotificationClass'))
            ->invoke(null, 'funding_stage_changed');
        $requestClass = (new \ReflectionMethod(\App\Services\EmailNotificationService::class, 'getNotificationClass'))
            ->invoke(null, 'funding_documents_request');

        // Anchor: the request notification itself is observable.
        $this->resend($proposal, $manager);
        // sentNotifications(): [notifiable class][id][notification class][] => [...]
        $count = function (string $wanted) {
            $n = 0;
            foreach (\Illuminate\Support\Facades\Notification::sentNotifications() as $byId) {
                foreach ($byId as $byClass) {
                    $n += count($byClass[$wanted] ?? []);
                }
            }
            return $n;
        };
        $this->assertGreaterThan(0, $count($requestClass), "anchor req ".$requestClass);
        $stageSent = fn () => $count($class);
        $this->assertSame(0, $stageSent());

        $this->resend($proposal, $manager, ['return_to_docs_requested' => true]);
        $this->assertGreaterThan(0, $stageSent(), "return ".$class);
    }

    public function test_a_return_from_a_bank_stage_keeps_the_process_off_the_auto_cancel_track(): void
    {
        [$proposal, $manager] = $this->makeProcess('Banco Selecionado');

        $this->resend($proposal, $manager, ['return_to_docs_requested' => true])->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertSame('Documentos requisitados', $fresh->stage);
        $this->assertSame('Banco Selecionado', $fresh->docs_stage_before_invalidation);
        $fresh->loadProposalDetails();
        $this->assertFalse($fresh->docsWindowExpires());
    }

    public function test_a_return_from_validation_stays_on_the_ordinary_track(): void
    {
        [$proposal, $manager] = $this->makeProcess('Documentos em validação');

        $this->resend($proposal, $manager, ['return_to_docs_requested' => true])->assertSessionHasNoErrors();

        $this->assertNull($proposal->fresh()->docs_stage_before_invalidation);
    }

    private function schedule(Proposal $proposal, User $by): \App\Models\ScheduledBankSend
    {
        return \App\Models\ScheduledBankSend::create([
            'proposal_id' => $proposal->id, 'note' => 'Agendado', 'scheduled_at' => now()->subMinute(),
            'recipients' => [['bank_name' => 'BPI', 'email' => 'gestor@bpi-teste.pt']],
            'document_ids' => [], 'status' => 'pending', 'created_by' => $by->id,
        ]);
    }

    public function test_a_return_fails_the_pending_bank_sends_and_the_command_sends_nothing(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        [$proposal, $manager] = $this->makeProcess('Banco Selecionado');
        $send = $this->schedule($proposal, $manager);

        $this->resend($proposal, $manager, ['return_to_docs_requested' => true])->assertSessionHasNoErrors();

        $fresh = $send->fresh();
        $this->assertSame('failed', $fresh->status);
        $this->assertStringContainsString('devolvido a Documentos requisitados', $fresh->error);
        $this->assertNull($fresh->attachments);
        $this->assertTrue(collect($this->histories($proposal))->contains(fn ($d) => str_contains($d, 'envio agendado aos bancos foi cancelado')));

        $this->artisan('banks:send-scheduled')->assertSuccessful();
        \Illuminate\Support\Facades\Mail::assertNothingSent();
    }

    public function test_resend_only_keeps_the_pending_bank_sends(): void
    {
        [$proposal, $manager] = $this->makeProcess('Documentos em validação');
        $send = $this->schedule($proposal, $manager);

        $this->resend($proposal, $manager)->assertSessionHasNoErrors();

        $this->assertSame('pending', $send->fresh()->status);
    }

    /** @dataProvider docsPhaseStages */
    public function test_the_command_never_sends_a_dossier_while_the_process_is_in_the_docs_phase(string $stage): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        [$proposal, $manager] = $this->makeProcess($stage);
        $send = $this->schedule($proposal, $manager);

        $this->artisan('banks:send-scheduled')->assertSuccessful();

        \Illuminate\Support\Facades\Mail::assertNothingSent();
        $this->assertSame('failed', $send->fresh()->status);
    }

    /** @dataProvider bankStages */
    public function test_each_bank_stage_return_cancels_the_pending_send_and_writes_the_history_line(string $stage): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        [$proposal, $manager] = $this->makeProcess($stage);
        $send = $this->schedule($proposal, $manager);

        $this->resend($proposal, $manager, ['return_to_docs_requested' => true])->assertSessionHasNoErrors();

        $this->assertSame('failed', $send->fresh()->status);
        $this->assertTrue(collect($this->histories($proposal))->contains(fn ($d) => str_contains($d, 'envio agendado aos bancos foi cancelado')));
        $this->assertCount(1, array_filter($this->histories($proposal), fn ($d) => stripos($d, 'agendado') !== false && stripos($d, 'cancelado') !== false), 'uma linha por devolução');
        $this->artisan('banks:send-scheduled')->assertSuccessful();
        \Illuminate\Support\Facades\Mail::assertNothingSent();
    }

    public static function bankStages(): array
    {
        return ['Simulação banco' => ['Simulação banco'], 'Simulação de Bancos Enviada' => ['Simulação de Bancos Enviada'], 'Banco Selecionado' => ['Banco Selecionado']];
    }

    public function test_the_type_change_reopen_cancels_the_pending_send(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        [$proposal, $manager] = $this->makeProcess('Simulação de Bancos Enviada');
        $send = $this->schedule($proposal, $manager);
        $proposal->forceFill(['docs_submitted_at' => now(), 'docs_approved_at' => now()])->save();

        $this->actingAs($manager)->post(
            route('process.docs-request.resend-type-change', ['proposalId' => $proposal->id]),
            ['old_financing_type' => 'Crédito Pessoal']
        );

        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);
        $this->assertSame('failed', $send->fresh()->status);
        $this->artisan('banks:send-scheduled')->assertSuccessful();
        \Illuminate\Support\Facades\Mail::assertNothingSent();
    }

    public function test_a_type_change_that_does_not_reopen_keeps_the_pending_send(): void
    {
        [$proposal, $manager] = $this->makeProcess('Simulação de Bancos Enviada');
        $send = $this->schedule($proposal, $manager);

        $this->actingAs($manager)->post(
            route('process.docs-request.resend-type-change', ['proposalId' => $proposal->id]),
            ['old_financing_type' => 'Crédito Pessoal']
        );

        $this->assertSame('pending', $send->fresh()->status);
    }

    public function test_the_dispatch_guard_refuses_and_logs_when_the_stage_was_moved_back_behind_the_app(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        [$proposal, $manager] = $this->makeProcess('Simulação banco');
        $send = $this->schedule($proposal, $manager);
        \Illuminate\Support\Facades\DB::table('proposals')->where('id', $proposal->id)->update(['stage' => 'Documentos requisitados']);

        $this->artisan('banks:send-scheduled')->assertSuccessful();

        \Illuminate\Support\Facades\Mail::assertNothingSent();
        $this->assertSame('failed', $send->fresh()->status);
        $this->assertTrue(collect($this->histories($proposal))->contains(fn ($d) => str_contains($d, 'Envio agendado recusado')));
    }

    private function moveStage(Proposal $proposal, User $by, string $stage, string $mode): void
    {
        $route = $mode === 'detail' ? 'process.update-stage-detail' : 'process.update-stage';
        $this->actingAs($by)->patch(route($route, ['id' => $proposal->id]), ['stage' => $stage]);
    }

    /** @dataProvider rollbackStages */
    public function test_a_manual_move_back_before_the_bank_phase_cancels_the_pending_send(string $from, string $to): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        foreach (['updateStage', 'detail'] as $mode) {
            [$proposal, $manager] = $this->makeProcess($from);
            $send = $this->schedule($proposal, $manager);
            $this->moveStage($proposal, $manager, $to, $mode);
            $this->assertSame($to, $proposal->fresh()->stage, $mode);
            $this->assertSame('failed', $send->fresh()->status, $mode);
            $this->assertStringContainsString('etapa recuada', $send->fresh()->error);
        }
        \Illuminate\Support\Facades\Mail::assertNothingSent();
    }

    public static function rollbackStages(): array
    {
        return ['Banco Selecionado -> RGPD Submetido' => ['Banco Selecionado', 'RGPD Submetido'], 'Simulação de Bancos Enviada -> RGPD Submetido' => ['Simulação de Bancos Enviada', 'RGPD Submetido']];
    }

    public function test_a_manual_move_forward_or_within_the_bank_phase_keeps_the_pending_send(): void
    {
        [$proposal, $manager] = $this->makeProcess('Simulação banco');
        $send = $this->schedule($proposal, $manager);
        $this->moveStage($proposal, $manager, 'Banco Selecionado', 'updateStage');
        $this->assertSame('pending', $send->fresh()->status);
    }

    public static function docsPhaseStages(): array
    {
        return ['Documentos requisitados' => ['Documentos requisitados'], 'Documentos em validação' => ['Documentos em validação'], 'Novo' => ['Novo']];
    }

    // ---- LF-100493: devolver a partir da fase do banco só pela gestão de crédito ----

    public static function teamRoles(): array
    {
        return [['TeamDirector'], ['Coordinator']];
    }

    public static function bankPhaseStages(): array
    {
        return [
            ['Simulação banco'], ['Simulação de Bancos Enviada'], ['Banco Selecionado'],
            ['Crédito Aprovado'], ['Escrituras Agendada'],
        ];
    }

    /** A bank-phase process of the actor's team, docs approved. */
    private function bankTeamProcess(string $stage, string $role): array
    {
        [$proposal] = $this->makeProcess($stage);
        $actor = tap(User::factory()->create(['is_interno' => true]))->assignRole($role);
        $owner = tap(User::factory()->create(['is_interno' => true, 'supervisor_id' => $actor->id]))->assignRole('Consultant');
        $proposal->forceFill([
            'creator_id' => $owner->id, 'docs_submitted_at' => now(), 'docs_approved_at' => now(),
        ])->save();

        return [$proposal->fresh(), $actor];
    }

    private function untouched(Proposal $proposal): array
    {
        $fresh = $proposal->fresh();

        return [
            $fresh->stage, (string) $fresh->docs_approved_at, (string) $fresh->docs_submitted_at,
            (string) $fresh->docs_request_sent_at, $this->histories($proposal),
            \App\Models\ProposalEmailLog::where('proposal_id', $proposal->id)->count(),
        ];
    }

    /** @dataProvider teamRoles */
    public function test_team_roles_cannot_return_from_any_bank_stage_and_nothing_is_written(string $role): void
    {
        foreach (array_column(self::bankPhaseStages(), 0) as $stage) {
            [$proposal, $actor] = $this->bankTeamProcess($stage, $role);
            $before = $this->untouched($proposal);
            $this->assertNotNull($proposal->docs_approved_at);

            $this->resend($proposal, $actor, ['return_to_docs_requested' => true])
                ->assertSessionHasErrors(['docs_resend' => \App\Http\Controllers\ProcessManagementController::RESEND_RETURN_BANK_STAGE_REFUSAL]);

            $this->assertSame($before, $this->untouched($proposal), $stage);
        }
    }

    /** @dataProvider bankPhaseStages */
    public function test_the_credit_manager_still_returns_from_each_bank_stage(string $stage): void
    {
        [$proposal, $manager] = $this->makeProcess($stage);

        $this->resend($proposal, $manager, ['return_to_docs_requested' => true])->assertSessionHasNoErrors();

        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);
    }

    /** @dataProvider teamRoles */
    public function test_team_roles_still_resend_without_returning_from_a_bank_stage(string $role): void
    {
        // Reenviar sem devolver não mudou: a recusa nova não lhe toca.
        [$proposal, $actor] = $this->bankTeamProcess('Simulação banco', $role);
        $proposal->forceFill(['docs_submitted_at' => null, 'docs_approved_at' => null])->save();

        $this->resend($proposal, $actor);

        $errors = session('errors') ? session('errors')->getBag('default')->all() : [];
        $this->assertNotContains(\App\Http\Controllers\ProcessManagementController::RESEND_RETURN_BANK_STAGE_REFUSAL, $errors);
        $this->assertSame('Simulação banco', $proposal->fresh()->stage);
    }

    public function test_the_page_does_not_offer_the_return_choice_to_roles_the_platform_refuses(): void
    {
        $ask = function (Proposal $proposal, User $by) {
            $value = 'missing';
            $this->actingAs($by)->get(route('process.detail', ['processId' => $proposal->id]))
                ->assertOk()
                ->assertInertia(function ($page) use (&$value) {
                    $value = $page->toArray()['props']['proposal']['docsRequest']['resend_asks_stage'] ?? 'missing';
                });

            return $value;
        };

        // Um papel que VÊ documentos (lição LOW-1 do #555: TeamDirector/Coordinator
        // recebem docsRequest null e a asserção não protegia nada). Hoje nenhum
        // papel vê documentos E tem o direito de etapa sem ser da gestão de crédito,
        // por isso a prop é defensiva: aqui prova-se que o bloco existe (premissa)
        // e que a pergunta não é oferecida; a recusa do servidor é o teste de cima.
        $viewer = tap(User::factory()->create(['is_interno' => true]))->assignRole('AdministrativeCoordinator');
        [$early] = $this->makeProcess('Documentos em validação');
        $early->forceFill(['creator_id' => $viewer->id])->save();
        $this->actingAs($viewer)->get(route('process.detail', ['processId' => $early->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $this->assertIsArray($page->toArray()['props']['proposal']['docsRequest'] ?? null));

        [$proposal, $manager] = $this->makeProcess('Simulação banco');
        $proposal->forceFill(['creator_id' => $viewer->id])->save();
        $this->assertTrue($ask($proposal, $manager), 'a gestão de crédito vê a pergunta');
        $this->assertFalse($ask($proposal, $viewer), 'quem a plataforma recusa não vê a opção');
    }
}
