<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalEmailLog;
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
 * LF-100475 (seguimento do LF-100450 / #514): mudar o tipo de financiamento
 * reabre a documentação e devolve o processo a «Documentos requisitados» — uma
 * mudança de etapa. Tem de exigir o mesmo direito que mudar a etapa à mão
 * (canEditProposal('stage')): o Consultor dono do processo não o tem.
 * «Reenviar e devolver» a partir de uma etapa com aprovação tem de limpar
 * docs_approved_at, como a mudança de tipo e a invalidação já fazem.
 */
class TypeChangeReopenStageRightTest extends TestCase
{
    use RefreshDatabase;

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
    private function makeProcess(string $stage, string $creatorRole = 'CreditManager', bool $approved = true): array
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first()
            ?? tap((new ProposalStatus())->forceFill([
                'slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2,
            ]))->save();
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();

        $creator = tap(User::factory()->create(['name' => 'Dono Teste']))->assignRole($creatorRole);

        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $status->id,
            'creator_id' => $creator->id, 'stage' => $stage,
            'priority' => 'media', 'number' => '9475',
        ]);
        $proposal->forceFill([
            'docs_request_token'   => \Illuminate\Support\Str::random(64),
            'docs_request_sent_at' => '2026-09-01 10:00:00',
            'docs_submitted_at'    => $approved ? now() : null,
            'docs_approved_at'     => $approved ? now() : null,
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

        return [$proposal->fresh(), $creator];
    }

    private function typeChange(Proposal $proposal, User $by)
    {
        return $this->actingAs($by)->post(
            route('process.docs-request.resend-type-change', ['proposalId' => $proposal->id]),
            ['old_financing_type' => 'Crédito Pessoal']
        );
    }

    /** Documents on the analysis slots of $type: one per title, holder-keyed where the slot is per holder. */
    private function attachDocs(Proposal $proposal, string $type, array $titles): void
    {
        $holderId = $proposal->proposalDetails()->first()->accountHolders()->first()->id;
        foreach ($titles as $title) {
            $row = FundingRequiredDocument::forType($type)->where('title', $title)->firstOrFail();
            Document::create([
                'proposal_id'                  => $proposal->id,
                'account_holder_id'            => $row->is_per_holder ? $holderId : null,
                'funding_required_document_id' => $row->id,
                'name'                         => $title . '.pdf',
                'path'                         => 'documents/lf100475-' . $row->id . '.pdf',
                'submitted_at'                 => now(),
            ]);
        }
    }

    /** Everything a refusal must leave untouched. */
    private function sideEffects(Proposal $proposal): array
    {
        $fresh = $proposal->fresh();
        $details = $fresh->proposalDetails()->first();

        return [
            'type'       => $details->financing_type,
            'notes'      => $details->notes,
            'stage'      => $fresh->stage,
            'submitted'  => (string) $fresh->docs_submitted_at,
            'approved'   => (string) $fresh->docs_approved_at,
            'sent_at'    => (string) $fresh->docs_request_sent_at,
            'history'    => ProposalStatusHistory::where('proposal_id', $proposal->id)->count(),
            'email_logs' => ProposalEmailLog::where('proposal_id', $proposal->id)->count(),
            'slots'      => Document::where('proposal_id', $proposal->id)->orderBy('id')
                ->get(['id', 'funding_required_document_id', 'account_holder_id'])->toArray(),
        ];
    }

    private function saveType(Proposal $proposal, User $by, string $type, ?string $notes = null)
    {
        return $this->actingAs($by)
            ->withHeader('X-Inertia', 'true')
            ->patch(route('process.update-funding-details', ['id' => $proposal->id]), [
                'financing_type'  => $type,
                'notes'           => $notes,
                'log_type_change' => false,
            ]);
    }

    // ---- (a) Consultor dono ---------------------------------------------------

    public function test_a_consultant_owner_cannot_change_the_type_after_submission_and_nothing_is_written(): void
    {
        [$proposal, $consultant] = $this->makeProcess('Simulação banco', 'Consultant');
        $this->attachDocs($proposal, 'Nova Aquisição', ['Cartão de Cidadão', 'Extratos bancários']);
        $before = $this->sideEffects($proposal);

        $this->saveType($proposal, $consultant, 'Transferência', 'nota nova')
            ->assertSessionHasErrors('financing_type');

        $this->assertStringContainsString('Só a gestão de crédito pode mudar o tipo', session('errors')->first('financing_type'));
        // All-or-nothing: not the type, not the notes of the same save, nothing.
        $this->assertSame($before, $this->sideEffects($proposal));
    }

    public function test_a_consultant_owner_cannot_pull_a_process_back_with_a_direct_resend_post(): void
    {
        [$proposal, $consultant] = $this->makeProcess('Simulação banco', 'Consultant');
        $this->attachDocs($proposal, 'Nova Aquisição', ['Cartão de Cidadão']);
        $before = $this->sideEffects($proposal);

        $this->typeChange($proposal, $consultant)->assertSessionHasErrors('docs_resend');

        $this->assertSame($before, $this->sideEffects($proposal), 'a refusal writes nothing: no history, no email, no re-link');
    }

    public function test_the_consultant_can_still_save_the_card_when_the_type_does_not_change(): void
    {
        [$proposal, $consultant] = $this->makeProcess('Simulação banco', 'Consultant');

        $this->saveType($proposal, $consultant, 'Nova Aquisição', 'só a nota')->assertSessionHasNoErrors();

        $this->assertSame('só a nota', $proposal->fresh()->proposalDetails()->first()->notes);
    }

    public function test_the_detail_page_locks_the_type_with_the_reason_only_for_who_cannot_move_the_stage(): void
    {
        [$proposal, $consultant] = $this->makeProcess('Simulação banco', 'Consultant');
        $manager = tap(User::factory()->create())->assignRole('CreditManager');

        $this->actingAs($consultant)->get("/processos/detalhe/{$proposal->id}")
            ->assertInertia(fn ($page) => $page->where('permissions.financingTypeLockedReason', \App\Http\Controllers\ProcessManagementController::TYPE_CHANGE_BANK_STAGE_REFUSAL));
        $this->actingAs($manager)->get("/processos/detalhe/{$proposal->id}")
            ->assertInertia(fn ($page) => $page->where('permissions.financingTypeLockedReason', null));
    }

    public function test_a_consultant_owner_can_change_the_type_when_nothing_was_submitted(): void
    {
        [$proposal, $consultant] = $this->makeProcess('Simulação banco', 'Consultant', approved: false);

        $this->saveType($proposal, $consultant, 'Transferência')->assertSessionHasNoErrors();

        $this->assertSame('Transferência', $proposal->fresh()->proposalDetails()->first()->financing_type);
    }

    public function test_the_refusal_tells_who_can_do_it(): void
    {
        [$proposal, $consultant] = $this->makeProcess('Simulação banco', 'Consultant');

        $this->typeChange($proposal, $consultant)->assertSessionHasErrors('docs_resend');

        $this->assertStringContainsString('gestão de crédito', session('errors')->first('docs_resend'));
    }

    public function test_a_consultant_owner_can_still_change_the_type_when_nothing_moves_the_stage(): void
    {
        // Documentos requisitados com documentos já submetidos: reabre, mas a etapa é a mesma.
        [$proposal, $consultant] = $this->makeProcess('Documentos requisitados', 'Consultant');
        $this->typeChange($proposal, $consultant)->assertSessionHasNoErrors();
        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);
        $this->assertNull($proposal->fresh()->docs_submitted_at);

        // Nada submetido: reenvio simples, a etapa fica onde está.
        [$other, $consultant2] = $this->makeProcess('Simulação banco', 'Consultant', approved: false);
        $this->typeChange($other, $consultant2)->assertSessionHasNoErrors();
        $this->assertSame('Simulação banco', $other->fresh()->stage);
    }

    // ---- (b) GC atribuída ------------------------------------------------------

    public function test_the_assigned_gc_can_still_reopen_and_move_the_stage_back(): void
    {
        [$proposal] = $this->makeProcess('Simulação banco');
        $gc = tap(User::factory()->create())->assignRole('CreditTeamManager');
        $proposal->forceFill(['assigned_id' => $gc->id])->save();

        $this->typeChange($proposal, $gc)->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertSame('Documentos requisitados', $fresh->stage);
        $this->assertNull($fresh->docs_approved_at);
        $this->assertNull($fresh->docs_submitted_at);
    }

    public function test_the_credit_manager_can_still_reopen(): void
    {
        [$proposal, $manager] = $this->makeProcess('Simulação banco');

        $this->typeChange($proposal, $manager)->assertSessionHasNoErrors();

        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);
    }

    public function test_the_gc_type_change_is_one_flow_type_reopen_relink_and_history(): void
    {
        [$proposal] = $this->makeProcess('Simulação banco');
        $gc = tap(User::factory()->create())->assignRole('CreditTeamManager');
        $proposal->forceFill(['assigned_id' => $gc->id])->save();
        $this->attachDocs($proposal, 'Nova Aquisição', ['Cartão de Cidadão', 'Extratos bancários']);
        $history = ProposalStatusHistory::where('proposal_id', $proposal->id)->count();

        $this->saveType($proposal, $gc, 'Transferência')->assertSessionHasNoErrors();
        $this->actingAs($gc)->post(
            route('process.docs-request.resend-type-change', ['proposalId' => $proposal->id]),
            ['old_financing_type' => 'Nova Aquisição']
        )->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertSame('Documentos requisitados', $fresh->stage);
        $this->assertNull($fresh->docs_submitted_at);
        $this->assertNull($fresh->docs_approved_at);
        $this->assertNull(\App\Services\FundingDocumentRequestService::mismatchedSlotType($fresh), 'every document is on the new list');
        $transferIds = FundingRequiredDocument::forType('Transferência')->pluck('id')->all();
        $this->assertSame(2, Document::where('proposal_id', $proposal->id)->whereIn('funding_required_document_id', $transferIds)->count());
        $this->assertTrue(ProposalStatusHistory::where('proposal_id', $proposal->id)
            ->where('description', 'like', 'Tipo de financiamento alterado de «Nova Aquisição» para «Transferência»%')->exists());
        $this->assertGreaterThan($history, ProposalStatusHistory::where('proposal_id', $proposal->id)->count());
    }

    // ---- (d) reparação do meio-estado (tipo mudado sem reenvio, antes do fix) ----

    /** The prod half-state: type saved as Nova Aquisição, documents still on the Transferência slots, approved. */
    private function makeHalfState(): array
    {
        [$proposal] = $this->makeProcess('Simulação banco');
        $gc = tap(User::factory()->create())->assignRole('CreditTeamManager');
        $proposal->forceFill(['assigned_id' => $gc->id])->save();
        $this->attachDocs($proposal, 'Transferência', ['Cartão de Cidadão', 'Extratos bancários', 'Escritura do imóvel']);

        return [$proposal->fresh(), $gc];
    }

    public function test_the_half_state_is_detected_and_offered_to_the_gc(): void
    {
        [$proposal, $gc] = $this->makeHalfState();

        $this->assertSame('Transferência', \App\Services\FundingDocumentRequestService::mismatchedSlotType($proposal));
        $this->actingAs($gc)->get("/processos/detalhe/{$proposal->id}")
            ->assertInertia(fn ($page) => $page
                ->where('proposal.docsRequest.slots_type_mismatch', 'Transferência')
                ->where('proposal.docsRequest.can_repair_slots', true));
    }

    public function test_a_plain_resend_on_the_half_state_is_refused_without_side_effects_and_names_the_repair(): void
    {
        [$proposal, $gc] = $this->makeHalfState();
        $before = $this->sideEffects($proposal);

        $this->actingAs($gc)->post(route('process.docs-request.resend', ['proposalId' => $proposal->id]))
            ->assertSessionHasErrors('docs_resend');

        $this->assertStringContainsString('Reenviar e devolver', session('errors')->first('docs_resend'));
        $this->assertSame($before, $this->sideEffects($proposal));
    }

    public function test_the_gc_repairs_the_half_state_with_resend_and_return(): void
    {
        [$proposal, $gc] = $this->makeHalfState();
        $history = ProposalStatusHistory::where('proposal_id', $proposal->id)->count();
        $docs = Document::where('proposal_id', $proposal->id)->count();

        $this->actingAs($gc)->post(
            route('process.docs-request.resend', ['proposalId' => $proposal->id]),
            ['return_to_docs_requested' => true]
        )->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertSame('Documentos requisitados', $fresh->stage);
        $this->assertNull($fresh->docs_submitted_at);
        $this->assertNull($fresh->docs_approved_at);
        $this->assertSame('Simulação banco', $fresh->docs_stage_before_invalidation, 'approve() puts it back, as after an invalidation');
        $this->assertNull(\App\Services\FundingDocumentRequestService::mismatchedSlotType($fresh));

        // Shared titles moved to the Nova Aquisição slots; the Transferência-only
        // «Escritura» stays as an attachment with no slot — nothing deleted.
        $this->assertSame($docs, Document::where('proposal_id', $proposal->id)->count());
        $novaIds = FundingRequiredDocument::forType('Nova Aquisição')->pluck('id')->all();
        $this->assertSame(2, Document::where('proposal_id', $proposal->id)->whereIn('funding_required_document_id', $novaIds)->count());
        $this->assertSame(1, Document::where('proposal_id', $proposal->id)->whereNull('funding_required_document_id')->count());

        $this->assertTrue(ProposalStatusHistory::where('proposal_id', $proposal->id)
            ->where('description', 'like', 'Documentos ligados de novo à lista de «Nova Aquisição» (estavam na de «Transferência»%')->exists());
        $this->assertGreaterThan($history, ProposalStatusHistory::where('proposal_id', $proposal->id)->count());
        $this->assertTrue(ProposalEmailLog::where('proposal_id', $proposal->id)->exists(), 'the current list went out to the client');
    }

    public function test_a_consultant_cannot_run_the_repair(): void
    {
        [$proposal] = $this->makeHalfState();
        $consultant = tap(User::factory()->create())->assignRole('Consultant');
        $proposal->forceFill(['creator_id' => $consultant->id])->save();
        $before = $this->sideEffects($proposal);

        $this->actingAs($consultant)->post(
            route('process.docs-request.resend', ['proposalId' => $proposal->id]),
            ['return_to_docs_requested' => true]
        )->assertForbidden();

        $this->assertSame($before, $this->sideEffects($proposal));
    }

    public function test_return_is_refused_when_docs_are_submitted_and_the_slots_already_match_the_type(): void
    {
        [$proposal] = $this->makeProcess('Simulação banco');
        $gc = tap(User::factory()->create())->assignRole('CreditTeamManager');
        $proposal->forceFill(['assigned_id' => $gc->id])->save();
        $this->attachDocs($proposal, 'Nova Aquisição', ['Cartão de Cidadão', 'Extratos bancários']);
        $proposal = $proposal->fresh();
        $this->assertNull(\App\Services\FundingDocumentRequestService::mismatchedSlotType($proposal));
        $before = $this->sideEffects($proposal);

        $this->actingAs($gc)->post(
            route('process.docs-request.resend', ['proposalId' => $proposal->id]),
            ['return_to_docs_requested' => true]
        )->assertSessionHasErrors('docs_resend');

        $this->assertSame($before, $this->sideEffects($proposal), 'no mismatch: nothing to repair, so nothing changes');
    }

    public function test_a_type_change_before_submission_relinks_the_partial_uploads_without_moving_the_stage(): void
    {
        [$proposal, $consultant] = $this->makeProcess('Documentos requisitados', 'Consultant', approved: false);
        $this->attachDocs($proposal, 'Transferência', ['Cartão de Cidadão', 'Extratos bancários']);
        $stageBefore = $proposal->fresh()->stage;
        $emails = ProposalEmailLog::where('proposal_id', $proposal->id)->count();

        $this->saveType($proposal, $consultant, 'Crédito Pessoal')->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertSame('Crédito Pessoal', $fresh->proposalDetails()->first()->financing_type);
        $this->assertSame($stageBefore, $fresh->stage);
        $this->assertNull($fresh->docs_submitted_at);
        $this->assertSame($emails, ProposalEmailLog::where('proposal_id', $proposal->id)->count(), 'no email');
        $this->assertNull(\App\Services\FundingDocumentRequestService::mismatchedSlotType($fresh), 'uploads follow the new type');
        $newIds = FundingRequiredDocument::forType('Crédito Pessoal')->pluck('id')->all();
        $this->assertSame(
            Document::where('proposal_id', $proposal->id)->whereIn('funding_required_document_id', $newIds)->count(),
            Document::where('proposal_id', $proposal->id)->whereNotNull('funding_required_document_id')->count()
        );
        $this->assertSame(2, Document::where('proposal_id', $proposal->id)->count(), 'nothing deleted');
    }

    public function test_the_repair_banner_gives_the_real_reason_when_it_cannot_be_repaired(): void
    {
        [$proposal, $gc] = $this->makeHalfState();
        $proposal->forceFill(['stage' => 'Cancelado'])->save();

        $this->actingAs($gc)->get("/processos/detalhe/{$proposal->id}")->assertInertia(fn ($page) => $page
            ->where('proposal.docsRequest.can_repair_slots', false)
            ->where('proposal.docsRequest.repair_slots_blocked_reason', 'O processo está encerrado.'));
    }

    // ---- (c) «Reenviar e devolver» ----------------------------------------------

    public static function approvedStages(): array
    {
        return [
            'Documentos Aprovados' => ['Documentos Aprovados'],
            'Simulação banco'      => ['Simulação banco'],
            'Crédito Aprovado'     => ['Crédito Aprovado'],
        ];
    }

    /** @dataProvider approvedStages */
    public function test_the_deliberate_return_from_an_approved_stage_clears_the_approval(string $stage): void
    {
        [$proposal, $manager] = $this->makeProcess($stage, 'CreditManager', approved: false);
        $proposal->forceFill(['docs_approved_at' => now()])->save();

        $this->actingAs($manager)->post(
            route('process.docs-request.resend', ['proposalId' => $proposal->id]),
            ['return_to_docs_requested' => true]
        )->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertSame('Documentos requisitados', $fresh->stage);
        $this->assertNull($fresh->docs_approved_at, 'o ciclo reaberto não pode continuar «aprovado»');
    }

    // ---- (d) etapas do banco: só a gestão de crédito (LF-100475, André 06/10) ----

    /** A process of the actor's team: the owner consultant reports to him. */
    private function teamProcess(string $stage, User $actor): Proposal
    {
        [$proposal, $owner] = $this->makeProcess($stage, 'Consultant');
        $owner->forceFill(['supervisor_id' => $actor->id])->save();

        return $proposal->fresh();
    }

    public static function teamRoles(): array
    {
        return [['TeamDirector'], ['Coordinator']];
    }

    /** @dataProvider teamRoles */
    public function test_team_roles_cannot_reopen_by_type_change_from_a_bank_stage(string $role): void
    {
        $actor = tap(User::factory()->create(['is_interno' => true]))->assignRole($role);
        $proposal = $this->teamProcess('Simulação banco', $actor);
        $this->attachDocs($proposal, 'Nova Aquisição', ['Cartão de Cidadão']);
        $before = $this->sideEffects($proposal);

        // Premise: the page tells this role why the selector is locked.
        $this->actingAs($actor)->get("/processos/detalhe/{$proposal->id}")
            ->assertInertia(fn ($page) => $page->where('permissions.financingTypeLockedReason',
                \App\Http\Controllers\ProcessManagementController::TYPE_CHANGE_BANK_STAGE_REFUSAL));

        $this->saveType($proposal, $actor, 'Transferência', 'nota nova')->assertSessionHasErrors('financing_type');
        $this->assertSame('Só a gestão de crédito pode mudar o tipo depois do envio aos bancos', session('errors')->first('financing_type'));
        $this->assertSame($before, $this->sideEffects($proposal));

        $this->typeChange($proposal, $actor)->assertSessionHasErrors('docs_resend');
        $this->assertSame($before, $this->sideEffects($proposal));
    }

    /** @dataProvider teamRoles */
    public function test_a_json_type_change_by_a_team_role_from_a_bank_stage_is_a_422_and_writes_nothing(string $role): void
    {
        $actor = tap(User::factory()->create(['is_interno' => true]))->assignRole($role);
        $proposal = $this->teamProcess('Simulação banco', $actor);
        $before = $this->sideEffects($proposal);

        $this->actingAs($actor)->patchJson(route('process.update-funding-details', ['id' => $proposal->id]),
            ['financing_type' => 'Transferência', 'notes' => 'x'])->assertStatus(422);
        $this->assertSame($before, $this->sideEffects($proposal));
    }

    /** @dataProvider teamRoles */
    public function test_team_roles_keep_todays_rule_before_the_bank_stages(string $role): void
    {
        $actor = tap(User::factory()->create(['is_interno' => true]))->assignRole($role);
        $proposal = $this->teamProcess('Documentos Aprovados', $actor);

        $this->actingAs($actor)->get("/processos/detalhe/{$proposal->id}")
            ->assertInertia(fn ($page) => $page->where('permissions.financingTypeLockedReason', null));
        $this->saveType($proposal, $actor, 'Transferência')->assertSessionHasNoErrors();
        $this->assertSame('Transferência', $proposal->fresh()->proposalDetails()->first()->financing_type);

        $this->typeChange($proposal, $actor)->assertSessionHasNoErrors();
        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);
    }

    public static function creditRoles(): array
    {
        return [['CreditManager'], ['CEO'], ['CreditTeamManager']];
    }

    /** @dataProvider creditRoles */
    public function test_credit_roles_can_reopen_by_type_change_from_a_bank_stage(string $role): void
    {
        [$proposal] = $this->makeProcess('Simulação banco');
        $actor = tap(User::factory()->create(['is_interno' => true]))->assignRole($role);
        if ($role === 'CreditTeamManager') {
            $proposal->forceFill(['assigned_id' => $actor->id])->save();
        }

        $this->saveType($proposal, $actor, 'Transferência')->assertSessionHasNoErrors();
        $this->typeChange($proposal, $actor)->assertSessionHasNoErrors();

        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);
    }

    public function test_a_credit_team_manager_not_assigned_to_the_process_cannot_reopen_from_a_bank_stage(): void
    {
        [$proposal] = $this->makeProcess('Simulação banco');
        $other = tap(User::factory()->create(['is_interno' => true]))->assignRole('CreditTeamManager');
        $before = $this->sideEffects($proposal);

        $this->typeChange($proposal, $other)->assertForbidden();
        $this->assertSame($before, $this->sideEffects($proposal));
    }

    /** @dataProvider teamRoles */
    public function test_team_roles_cannot_reopen_from_banco_selecionado_and_the_approval_stays(string $role): void
    {
        $actor = tap(User::factory()->create(['is_interno' => true]))->assignRole($role);
        $proposal = $this->teamProcess('Banco Selecionado', $actor);
        $this->attachDocs($proposal, 'Nova Aquisição', ['Cartão de Cidadão']);
        $before = $this->sideEffects($proposal);

        $this->saveType($proposal, $actor, 'Transferência', 'nota nova')->assertSessionHasErrors('financing_type');
        $this->assertSame(\App\Http\Controllers\ProcessManagementController::TYPE_CHANGE_BANK_STAGE_REFUSAL, session('errors')->first('financing_type'));
        $this->typeChange($proposal, $actor)->assertSessionHasErrors('docs_resend');

        $this->assertSame($before, $this->sideEffects($proposal));
        $this->assertNotNull($proposal->fresh()->docs_approved_at);
    }

    public function test_the_credit_manager_can_still_reopen_from_banco_selecionado(): void
    {
        [$proposal, $manager] = $this->makeProcess('Banco Selecionado');

        $this->typeChange($proposal, $manager)->assertSessionHasNoErrors();

        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);
    }

    /** @dataProvider teamRoles */
    public function test_team_roles_cannot_run_the_repair_from_the_bank_phase(string $role): void
    {
        [$proposal] = $this->makeHalfState();
        $actor = tap(User::factory()->create(['is_interno' => true]))->assignRole($role);
        $proposal->forceFill(['creator_id' => $actor->id])->save();
        $proposal = $proposal->fresh();
        $before = $this->sideEffects($proposal);

        $this->actingAs($actor)->post(
            route('process.docs-request.resend', ['proposalId' => $proposal->id]),
            ['return_to_docs_requested' => true]
        )->assertSessionHasErrors('docs_resend');

        $this->assertSame(\App\Http\Controllers\ProcessManagementController::TYPE_CHANGE_BANK_STAGE_REFUSAL, session('errors')->first('docs_resend'));
        $this->assertSame($before, $this->sideEffects($proposal));

        // The banner: never offered; where the page carries it, it names the reason.
        $this->actingAs($actor)->get("/processos/detalhe/{$proposal->id}")->assertInertia(function ($page) {
            $docs = $page->toArray()['props']['proposal']['docsRequest'] ?? null;
            $this->assertNotTrue($docs['can_repair_slots'] ?? false);
            if (isset($docs['repair_slots_blocked_reason'])) {
                $this->assertSame(\App\Http\Controllers\ProcessManagementController::TYPE_CHANGE_BANK_STAGE_REFUSAL, $docs['repair_slots_blocked_reason']);
            }
        });
    }

    // ---- LF-100493: «Reenviar e devolver» (sem mudança de tipo) segue a mesma regra ----

    /** @dataProvider teamRoles */
    public function test_team_roles_cannot_resend_and_return_from_a_bank_stage_and_the_approval_stays(string $role): void
    {
        foreach (['Simulação banco', 'Simulação de Bancos Enviada', 'Banco Selecionado', 'Crédito Aprovado', 'Escrituras Agendada'] as $stage) {
            $actor = tap(User::factory()->create(['is_interno' => true]))->assignRole($role);
            $proposal = $this->teamProcess($stage, $actor);
            $before = $this->sideEffects($proposal);

            $this->actingAs($actor)->post(
                route('process.docs-request.resend', ['proposalId' => $proposal->id]),
                ['return_to_docs_requested' => true]
            )->assertSessionHasErrors('docs_resend');

            $this->assertSame(\App\Http\Controllers\ProcessManagementController::RESEND_RETURN_BANK_STAGE_REFUSAL, session('errors')->first('docs_resend'));
            $this->assertSame($before, $this->sideEffects($proposal), $stage);
            $this->assertNotNull($proposal->fresh()->docs_approved_at);
        }
    }

    public function test_the_credit_manager_resends_and_returns_from_a_bank_stage_and_the_approval_is_cleared(): void
    {
        [$proposal, $manager] = $this->makeProcess('Simulação banco');
        $proposal->forceFill(['docs_submitted_at' => null])->save();

        $this->actingAs($manager)->post(
            route('process.docs-request.resend', ['proposalId' => $proposal->id]),
            ['return_to_docs_requested' => true]
        )->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertSame('Documentos requisitados', $fresh->stage);
        $this->assertNull($fresh->docs_approved_at);
    }
}
