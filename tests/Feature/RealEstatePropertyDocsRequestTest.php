<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\PropertyRequiredDocument;
use App\Models\RealEstateProcess;
use App\Models\RealEstatePropertyDocsRequest;
use App\Models\User;
use App\Notifications\RealEstatePropertyDocumentRejectedNotification;
use App\Notifications\RealEstatePropertyDocumentsRequestNotification;
use App\Notifications\RealEstatePropertyDocumentsSubmittedNotification;
use App\Services\DocumentStorageService;
use App\Services\RealEstateOwnerReminderService;
use App\Services\RealEstateStageAutoAdvance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * The property documents asked from the owner by link (LF-100242, Ricardo
 * 23/09/2026): an email with the link when the process enters «Requisição de
 * Documentos do Imóvel», a public page where he sends them, and the
 * consultant validating each one. Only approved files count, so a wrong file
 * sent by the owner never moves the process to «Marketing do Imóvel» by itself.
 */
class RealEstatePropertyDocsRequestTest extends TestCase
{
    use RefreshDatabase;
    use MakesRealEstateProcesses;

    private User $consultant;

    private RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Storage::fake(DocumentStorageService::DISK);
        Notification::fake();

        $this->consultant = $this->userWithRole('Consultant');
        $this->process = $this->makeProcess($this->consultant, ['stage' => 'Angariação do Imóvel']);
        $this->signRgpd($this->process);
        $this->registerContract($this->process);
    }

    /** Enters the documents stage the way production does: the automatism. */
    private function enterDocumentsStage(): RealEstatePropertyDocsRequest
    {
        RealEstateStageAutoAdvance::evaluate($this->process->fresh());
        $this->assertSame(RealEstatePropertyDocsRequest::STAGE, $this->process->fresh()->stage);

        return RealEstatePropertyDocsRequest::activeFor($this->process);
    }

    private function rows(): \Illuminate\Support\Collection
    {
        return PropertyRequiredDocument::forProperty($this->process->house)->values();
    }

    private function ownerUpload(string $token, int $rowId)
    {
        return $this->post(route('public.real-estate-property-docs.upload', ['token' => $token]), [
            'property_required_document_id' => $rowId,
            'file' => UploadedFile::fake()->create('documento.pdf', 40, 'application/pdf'),
        ]);
    }

    /** «Submeter documentos» on the owner's page. */
    private function ownerSubmit(string $token)
    {
        return $this->post(route('public.real-estate-property-docs.submit', ['token' => $token]));
    }

    /** Upload and submit — what used to be a single step before «Submeter». */
    private function ownerSends(string $token, int $rowId): void
    {
        $this->ownerUpload($token, $rowId)->assertRedirect();
        $this->ownerSubmit($token)->assertSessionHasNoErrors();
    }

    private function ownerFile(int $rowId): Document
    {
        return $this->process->propertyDocuments()
            ->where('property_required_document_id', $rowId)
            ->latest('id')
            ->firstOrFail();
    }

    // ------------------------------------------------------------ the request

    public function test_entering_the_stage_emails_the_owner_the_link_and_the_list(): void
    {
        $request = $this->enterDocumentsStage();

        $this->assertNotNull($request);
        $this->assertNotNull($request->sent_at);
        Notification::assertSentOnDemandTimes(RealEstatePropertyDocumentsRequestNotification::class, 1);
        Notification::assertSentOnDemand(RealEstatePropertyDocumentsRequestNotification::class, function ($n) use ($request) {
            $data = $n->logData();

            return $data['upload_url'] === $request->publicUrl()
                && in_array('Caderneta Predial', $data['documents'], true);
        });
    }

    public function test_a_manual_move_into_the_stage_also_sends_it(): void
    {
        $manager = $this->userWithRole('RealEstateManager');
        $this->process->update(['auto_advance_enabled' => false]);

        $this->actingAs($manager)
            ->patch(route('real-estate.process.update-stage', ['id' => $this->process->id]), ['stage' => RealEstatePropertyDocsRequest::STAGE])
            ->assertSessionHasNoErrors();

        $this->assertNotNull(RealEstatePropertyDocsRequest::activeFor($this->process)?->sent_at);
        Notification::assertSentOnDemandTimes(RealEstatePropertyDocumentsRequestNotification::class, 1);
    }

    public function test_it_is_not_sent_twice_but_the_button_resends_with_the_same_link(): void
    {
        $request = $this->enterDocumentsStage();

        RealEstatePropertyDocsRequest::dispatchIfNotSent($this->process->fresh());
        Notification::assertSentOnDemandTimes(RealEstatePropertyDocumentsRequestNotification::class, 1);

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.request-property-documents', ['id' => $this->process->id]))
            ->assertSessionHasNoErrors();

        Notification::assertSentOnDemandTimes(RealEstatePropertyDocumentsRequestNotification::class, 2);
        $this->assertSame($request->token, RealEstatePropertyDocsRequest::activeFor($this->process)->token);
        $this->assertSame(1, RealEstatePropertyDocsRequest::count());
    }

    // ------------------------------------------------------- the owner uploads

    public function test_what_the_owner_sends_waits_and_does_not_count(): void
    {
        $token = $this->enterDocumentsStage()->token;
        $row = $this->rows()->first();

        $this->ownerSends($token, $row->id);

        $doc = $this->ownerFile($row->id);
        $this->assertSame('pending', $doc->review_status);
        $this->assertNotNull($doc->submitted_at);
        $this->assertNull($doc->created_by);
        $this->assertNull($doc->house_id, 'never house_id: that branch is readable by any agent');
        Storage::disk(DocumentStorageService::DISK)->assertExists($doc->path);

        $process = $this->process->fresh();
        $this->assertSame($this->rows()->count(), $process->propertyDocumentsMissingCount());
        $this->assertSame(1, $process->propertyDocumentsAwaitingReview());
    }

    public function test_the_owner_sending_every_document_does_not_move_the_process(): void
    {
        $token = $this->enterDocumentsStage()->token;

        foreach ($this->rows() as $row) {
            $this->ownerUpload($token, $row->id)->assertRedirect();
        }
        // Uploaded but not submitted: still his to do.
        $this->assertSame('Proprietário', $this->process->fresh()->effectivePendingSide());

        $this->ownerSubmit($token)->assertSessionHasNoErrors();

        $this->assertSame(RealEstatePropertyDocsRequest::STAGE, $this->process->fresh()->stage);
        // With nothing left to send, the ball is the consultant's.
        $this->assertSame('C', $this->process->fresh()->effectivePendingSide());
    }

    public function test_a_row_of_another_checklist_is_refused(): void
    {
        $token = $this->enterDocumentsStage()->token;
        $foreign = PropertyRequiredDocument::create([
            'property_type' => 'Terreno', 'order' => 1, 'title' => 'Levantamento topográfico', 'is_required' => true,
        ]);

        $this->ownerUpload($token, $foreign->id)->assertNotFound();
        $this->assertSame(0, $this->process->propertyDocuments()->count());
    }

    public function test_an_accepted_row_still_takes_another_file_from_the_owner(): void
    {
        // LF-100383 — several files per row, as in credit: an accepted row is
        // not closed (the owner may have a newer certidão); nothing is replaced.
        $token = $this->enterDocumentsStage()->token;
        $row = $this->rows()->first();
        $this->ownerSends($token, $row->id);
        $this->approve([$this->ownerFile($row->id)->id]);

        $this->ownerUpload($token, $row->id)->assertSessionHasNoErrors();
        $this->assertSame(2, $this->process->propertyDocuments()->where('property_required_document_id', $row->id)->count());
    }

    public function test_the_link_closes_once_the_process_leaves_the_stage(): void
    {
        $token = $this->enterDocumentsStage()->token;
        $this->process->update(['stage' => 'Marketing do Imóvel']);

        $this->ownerUpload($token, $this->rows()->first()->id)->assertNotFound();
        $this->get(route('public.real-estate-property-docs.show', ['token' => $token]))
            ->assertInertia(fn ($page) => $page->where('state', 'closed')->where('clientName', null));
    }

    // ------------------------------------------------------ the consultant reviews

    public function test_approving_everything_does_not_move_the_process_only_concluding_does(): void
    {
        $token = $this->enterDocumentsStage()->token;
        $rows = $this->rows();

        foreach ($rows as $row) {
            $this->ownerUpload($token, $row->id)->assertRedirect();
        }
        $this->ownerSubmit($token)->assertSessionHasNoErrors();

        $this->approve($this->process->propertyDocuments()->pluck('id')->all())->assertSessionHasNoErrors();

        // Every row approved, and still in the documents stage: the round is
        // closed by a person, never by the last approval (Ricardo, 28/09/2026).
        $this->assertSame(RealEstatePropertyDocsRequest::STAGE, $this->process->fresh()->stage);
        $this->assertSame('approve', $this->process->fresh()->propertyDocumentsValidationSummary()['ready']);

        $this->finalize()->assertSessionHasNoErrors();

        $fresh = $this->process->fresh();
        $this->assertSame('Marketing do Imóvel', $fresh->stage);
        $this->assertNotNull($fresh->property_docs_approved_at);
        $this->assertSame($this->consultant->id, $fresh->property_docs_approved_by);
        // And the owner's link closes.
        $this->get(route('public.real-estate-property-docs.show', ['token' => $token]))
            ->assertInertia(fn ($page) => $page->where('state', 'closed'));
    }

    public function test_rejections_reach_the_owner_together_on_return_with_one_email(): void
    {
        $request = $this->enterDocumentsStage();
        $rows = $this->rows();
        $this->ownerUpload($request->token, $rows[0]->id);
        $this->ownerUpload($request->token, $rows[1]->id);
        $this->ownerSubmit($request->token);
        $a = $this->ownerFile($rows[0]->id);
        $b = $this->ownerFile($rows[1]->id);

        $this->reject([$a->id, $b->id], [$a->id => 'A fotografia está desfocada.', $b->id => 'Falta a segunda página.'])
            ->assertSessionHasNoErrors();

        // Rejecting emails nobody, and the owner's page does not show it yet.
        Notification::assertSentOnDemandTimes(RealEstatePropertyDocumentRejectedNotification::class, 0);
        $this->get(route('public.real-estate-property-docs.show', ['token' => $request->token]))
            ->assertInertia(fn ($page) => $page
                ->where('documents.0.state', 'waiting')
                ->where('returnNote', null));
        $this->assertSame('return', $this->process->fresh()->propertyDocumentsValidationSummary()['ready']);

        $this->finalize()->assertSessionHasNoErrors();

        Notification::assertSentOnDemandTimes(RealEstatePropertyDocumentRejectedNotification::class, 1);
        Notification::assertSentOnDemand(RealEstatePropertyDocumentRejectedNotification::class, function ($n) use ($request, $rows) {
            $data = $n->logData();

            return count($data['items']) === 2
                && $data['items'][0] === ['title' => $rows[0]->title, 'note' => 'A fotografia está desfocada.']
                && $data['upload_url'] === $request->publicUrl();
        });

        $fresh = $this->process->fresh();
        $this->assertSame(RealEstatePropertyDocsRequest::STAGE, $fresh->stage);
        $this->assertStringContainsString('Falta a segunda página.', $fresh->property_docs_return_note);

        $this->get(route('public.real-estate-property-docs.show', ['token' => $request->token]))
            ->assertInertia(fn ($page) => $page
                ->where('documents.0.state', 'rejected')
                ->where('documents.0.rejectionNote', 'A fotografia está desfocada.')
                ->where('documents.0.files.0.state', 'rejected')
                ->where('documents.0.files.0.canRemove', true)
                ->where('returnNote', $fresh->property_docs_return_note));

        // «Enviar outro» replaces the returned rejection (Ricardo, 28/09/2026):
        // the new file is a draft until he submits, and the rejected one goes.
        $this->ownerUpload($request->token, $rows[0]->id)->assertRedirect();
        $this->assertSame(1, $this->process->propertyDocuments()->where('property_required_document_id', $rows[0]->id)->count());
        $this->assertDatabaseMissing('documents', ['id' => $a->id]);
        $this->assertNull($this->ownerFile($rows[0]->id)->submitted_at, 'sent again = a new draft until he submits');

        // A returned rejection no longer blocks «Concluir»: the row is simply missing.
        $this->assertSame(0, $this->process->fresh()->propertyDocumentsValidationSummary()['rejected']);

        // The card shows the devolution while it is unanswered…
        $round = fn () => $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->viewData('page')['props']['process']['property_documents_round'];
        $this->assertTrue($round()['return_open']);
        $this->assertNotNull($round()['return_note']);

        // …and not once the owner has submitted again (Ricardo, 28/09/2026: the
        // card still said «Devolvidos…» while his page showed nothing to fix).
        $this->travel(1)->minutes();
        $this->ownerSubmit($request->token)->assertSessionHasNoErrors();
        $this->assertFalse($round()['return_open']);
        $this->assertNull($round()['return_note']);
        $this->get(route('public.real-estate-property-docs.show', ['token' => $request->token]))
            ->assertInertia(fn ($page) => $page->where('returnNote', null));
    }

    public function test_a_rejection_needs_a_reason_for_every_document(): void
    {
        $token = $this->enterDocumentsStage()->token;
        $row = $this->rows()->first();
        $this->ownerSends($token, $row->id);
        $file = $this->ownerFile($row->id);

        $this->reject([$file->id], [$file->id => ''])->assertSessionHasErrors();
        $this->reject([$file->id], [])->assertSessionHasErrors();
        $this->assertSame('pending', $file->fresh()->review_status);
    }

    public function test_the_consultants_own_upload_still_counts_straight_away(): void
    {
        $this->enterDocumentsStage();
        $row = $this->rows()->first();

        $this->actingAs($this->consultant)->post(route('real-estate.process.upload-property-document', ['id' => $this->process->id]), [
            'property_required_document_id' => $row->id,
            'file' => UploadedFile::fake()->create('caderneta.pdf', 40, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $this->assertSame($this->rows()->count() - 1, $this->process->fresh()->propertyDocumentsMissingCount());
    }

    // ------------------------------------------------------------ the reminder

    public function test_the_reminder_names_what_is_missing_and_carries_the_link(): void
    {
        $request = $this->enterDocumentsStage();
        $rows = $this->rows();
        $this->ownerSends($request->token, $rows[0]->id);
        $file = $this->ownerFile($rows[0]->id);
        $this->reject([$file->id], [$file->id => 'Ilegível.']);

        // Not returned yet: the reminder does not tell him (the consultant's move).
        $payload = RealEstateOwnerReminderService::payload($this->process->fresh());
        $this->assertNotContains('Voltar a enviar «' . $rows[0]->title . '» — Ilegível.', $payload['pending_items']);

        $this->finalize();
        $payload = RealEstateOwnerReminderService::payload($this->process->fresh());

        $this->assertSame($request->publicUrl(), $payload['documents_url']);
        $this->assertStringContainsString($rows[1]->title, $payload['pending_items'][0]);
        $this->assertStringNotContainsString('pedidos pelo consultor', implode(' ', $payload['pending_items']));
        $this->assertContains('Voltar a enviar «' . $rows[0]->title . '» — Ilegível.', $payload['pending_items']);
    }

    // ------------------------------------------------ «Submeter documentos»

    public function test_a_draft_is_invisible_to_the_consultant_and_cannot_be_reviewed(): void
    {
        $token = $this->enterDocumentsStage()->token;
        $row = $this->rows()->first();
        $this->ownerUpload($token, $row->id)->assertRedirect();

        $doc = $this->ownerFile($row->id);
        $this->assertNull($doc->submitted_at);
        $this->assertSame(0, $this->process->fresh()->propertyDocumentsAwaitingReview());

        $this->approve([$doc->id])->assertSessionHasErrors('property_documents');
        $this->reject([$doc->id], [$doc->id => 'Não serve.'])->assertSessionHasErrors('property_documents');
        $this->assertSame('pending', $doc->fresh()->review_status);

        Notification::assertNotSentTo($this->consultant, RealEstatePropertyDocumentsSubmittedNotification::class);
    }

    public function test_submitting_publishes_the_drafts_and_tells_the_consultant_once(): void
    {
        $token = $this->enterDocumentsStage()->token;
        $rows = $this->rows();
        $this->ownerUpload($token, $rows[0]->id);
        $this->ownerUpload($token, $rows[1]->id);

        $this->ownerSubmit($token)->assertSessionHasNoErrors();

        $this->assertSame(2, $this->process->fresh()->propertyDocumentsAwaitingReview());
        Notification::assertSentToTimes($this->consultant, RealEstatePropertyDocumentsSubmittedNotification::class, 1);
        Notification::assertSentTo($this->consultant, RealEstatePropertyDocumentsSubmittedNotification::class, function ($n) use ($rows) {
            $data = $n->logData();

            return $data['submitted'] === [$rows[0]->title, $rows[1]->title]
                && in_array($rows[2]->title, $data['still_missing'], true)
                && str_contains($data['detail_url'], '/imobiliario/processos/detalhe/' . $this->process->id);
        });
    }

    public function test_nothing_to_submit_is_refused_and_a_new_batch_notifies_again(): void
    {
        $token = $this->enterDocumentsStage()->token;
        $rows = $this->rows();

        $this->ownerSubmit($token)->assertSessionHasErrors('submit');
        Notification::assertNotSentTo($this->consultant, RealEstatePropertyDocumentsSubmittedNotification::class);

        $this->ownerSends($token, $rows[0]->id);
        $this->ownerSubmit($token)->assertSessionHasErrors('submit'); // nothing new
        $this->ownerSends($token, $rows[1]->id);

        Notification::assertSentToTimes($this->consultant, RealEstatePropertyDocumentsSubmittedNotification::class, 2);
    }

    public function test_the_reminder_asks_him_to_submit_what_he_uploaded(): void
    {
        $token = $this->enterDocumentsStage()->token;
        $this->ownerUpload($token, $this->rows()->first()->id);

        $this->assertContains('Submeter os documentos que já carregaste.', $this->process->fresh()->ownerPendingItems());
    }

    public function test_owner_files_sent_before_the_submit_button_stay_visible(): void
    {
        $this->enterDocumentsStage();
        $doc = Document::create([
            'name' => 'antigo.pdf', 'path' => 'x/antigo.pdf', 'size' => 1, 'url' => '', 'is_public' => false,
            'document_type' => RealEstateProcess::PROPERTY_DOCUMENT_TYPE,
            'real_estate_process_id' => $this->process->id,
            'property_required_document_id' => $this->rows()->first()->id,
            'created_by' => null, 'review_status' => 'pending', 'submitted_at' => null,
        ]);

        (require database_path('migrations/2026_09_23_140000_add_property_documents_submitted_notification.php'))->up();

        $this->assertNotNull($doc->fresh()->submitted_at);
        $this->assertSame(1, $this->process->fresh()->propertyDocumentsAwaitingReview());
    }

    // ------------------------------------------ LF-100383 — the credit flow

    public function test_the_owner_sees_the_teams_files_locked_and_can_add_more(): void
    {
        $request = $this->enterDocumentsStage();
        $row = $this->rows()->first();

        $this->actingAs($this->consultant)->post(route('real-estate.process.upload-property-document', ['id' => $this->process->id]), [
            'property_required_document_id' => $row->id,
            'file' => UploadedFile::fake()->create('caderneta-equipa.pdf', 40, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $teamFile = $this->ownerFile($row->id);

        $this->get(route('public.real-estate-property-docs.show', ['token' => $request->token]))
            ->assertInertia(fn ($page) => $page
                ->where('documents.0.state', 'accepted')
                ->where('documents.0.files.0.name', 'caderneta-equipa.pdf')
                ->where('documents.0.files.0.state', 'team')
                ->where('documents.0.files.0.canRemove', false));

        // He cannot remove the team's file, even by calling the route.
        $this->delete(route('public.real-estate-property-docs.delete', ['token' => $request->token, 'documentId' => $teamFile->id]))
            ->assertSessionHasErrors('file');
        $this->assertDatabaseHas('documents', ['id' => $teamFile->id]);

        // But he can add another file on the same row.
        $this->ownerUpload($request->token, $row->id)->assertSessionHasNoErrors();
        $this->assertSame(2, $this->process->propertyDocuments()->where('property_required_document_id', $row->id)->count());
    }

    public function test_the_owner_removes_his_own_draft_or_returned_file_but_never_an_accepted_one(): void
    {
        $request = $this->enterDocumentsStage();
        $rows = $this->rows();

        $this->ownerUpload($request->token, $rows[0]->id);
        $draft = $this->ownerFile($rows[0]->id);
        $this->delete(route('public.real-estate-property-docs.delete', ['token' => $request->token, 'documentId' => $draft->id]))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('documents', ['id' => $draft->id]);

        $this->ownerSends($request->token, $rows[1]->id);
        $accepted = $this->ownerFile($rows[1]->id);
        $this->approve([$accepted->id]);
        $this->delete(route('public.real-estate-property-docs.delete', ['token' => $request->token, 'documentId' => $accepted->id]))
            ->assertSessionHasErrors('file');
        $this->assertDatabaseHas('documents', ['id' => $accepted->id]);
    }

    public function test_concluding_is_refused_while_something_is_pending_or_missing(): void
    {
        $token = $this->enterDocumentsStage()->token;
        $rows = $this->rows();

        $this->finalize()->assertSessionHasErrors('property_documents');

        $this->ownerSends($token, $rows[0]->id);
        $this->finalize()->assertSessionHasErrors('property_documents');
        $this->assertSame(RealEstatePropertyDocsRequest::STAGE, $this->process->fresh()->stage);
        $this->assertNull($this->process->fresh()->property_docs_approved_at);
    }

    public function test_the_teams_files_alone_can_be_concluded(): void
    {
        $this->enterDocumentsStage();

        foreach ($this->rows() as $row) {
            $this->actingAs($this->consultant)->post(route('real-estate.process.upload-property-document', ['id' => $this->process->id]), [
                'property_required_document_id' => $row->id,
                'file' => UploadedFile::fake()->create('doc.pdf', 40, 'application/pdf'),
            ])->assertSessionHasNoErrors();
        }

        // Counted straight away, but nothing moved on its own.
        $this->assertSame(RealEstatePropertyDocsRequest::STAGE, $this->process->fresh()->stage);
        $this->finalize()->assertSessionHasNoErrors();
        $this->assertSame('Marketing do Imóvel', $this->process->fresh()->stage);
    }

    // The owner always goes through the link (Ricardo, 28/09/2026): the team may
    // upload ahead, but the round only closes in the documents stage.

    public function test_concluding_before_the_documents_stage_is_refused_and_emails_nobody(): void
    {
        foreach (['Novo', 'Angariação do Imóvel'] as $stage) {
            $this->process->forceFill(['stage' => $stage])->save();
            $this->teamUploadsEverything();

            $this->finalize()->assertSessionHasErrors('property_documents');

            $this->assertNull($this->process->fresh()->property_docs_approved_at, $stage);
            $this->assertSame($stage, $this->process->fresh()->stage);
        }
        Notification::assertSentOnDemandTimes(\App\Notifications\RealEstatePropertyDocumentsApprovedNotification::class, 0);
    }

    public function test_files_uploaded_ahead_still_send_the_owner_an_open_link(): void
    {
        $this->teamUploadsEverything();
        $this->finalize();

        // Reaching the stage asks the owner and stops there: the link works.
        $request = $this->enterDocumentsStage();
        $this->assertNotNull($request->sent_at);
        $this->assertTrue($request->fresh()->acceptsUploads());
        Notification::assertSentOnDemandTimes(RealEstatePropertyDocumentsRequestNotification::class, 1);

        $this->finalize()->assertSessionHasNoErrors();
        $this->assertSame('Marketing do Imóvel', $this->process->fresh()->stage);
    }

    public function test_concluding_in_the_stage_needs_the_link_to_have_been_sent(): void
    {
        $this->process->forceFill(['owner_email' => 'sem-email'])->save();
        $request = $this->enterDocumentsStage();
        $this->assertNull($request->sent_at);
        $this->teamUploadsEverything();

        $this->finalize()->assertSessionHasErrors('property_documents');
        $this->assertNull($this->process->fresh()->property_docs_approved_at);
        $this->assertFalse($this->process->fresh()->canConcludePropertyDocuments());
    }

    private function teamUploadsEverything(): void
    {
        foreach ($this->rows() as $row) {
            $this->actingAs($this->consultant)->post(route('real-estate.process.upload-property-document', ['id' => $this->process->id]), [
                'property_required_document_id' => $row->id,
                'file' => UploadedFile::fake()->create('doc.pdf', 40, 'application/pdf'),
            ])->assertSessionHasNoErrors();
        }
    }

    public function test_invalidating_in_marketing_goes_back_to_documents_and_forward_again(): void
    {
        $request = $this->enterDocumentsStage();
        $rows = $this->rows();
        foreach ($rows as $row) {
            $this->ownerUpload($request->token, $row->id);
        }
        $this->ownerSubmit($request->token);
        $this->approve($this->process->propertyDocuments()->pluck('id')->all());
        $this->finalize();
        $this->assertSame('Marketing do Imóvel', $this->process->fresh()->stage);
        Notification::fake();

        $file = $this->ownerFile($rows[0]->id);
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.invalidate-property-document', ['id' => $this->process->id, 'documentId' => $file->id]), ['note' => 'A certidão já caducou.'])
            ->assertSessionHasNoErrors();

        $fresh = $this->process->fresh();
        $this->assertSame(RealEstatePropertyDocsRequest::STAGE, $fresh->stage);
        $this->assertNull($fresh->property_docs_approved_at);
        $this->assertSame('rejected', $file->fresh()->review_status);
        $this->assertTrue((bool) $fresh->auto_advance_enabled, 'going back by invalidation must not switch the automatism off');

        // One path to the owner (Ricardo, 28/09/2026): invalidating is a
        // rejection — nothing is emailed until «Devolver ao proprietário».
        Notification::assertSentOnDemandTimes(RealEstatePropertyDocumentRejectedNotification::class, 0);
        $this->assertNull($fresh->property_docs_returned_at);
        $this->assertSame('return', $fresh->propertyDocumentsValidationSummary()['ready']);
        $this->get(route('public.real-estate-property-docs.show', ['token' => $request->token]))
            ->assertInertia(fn ($page) => $page->where('state', 'open')->where('documents.0.state', 'waiting'));

        $this->finalize()->assertSessionHasNoErrors();
        Notification::assertSentOnDemandTimes(RealEstatePropertyDocumentRejectedNotification::class, 1);
        Notification::assertSentOnDemand(RealEstatePropertyDocumentRejectedNotification::class, fn ($n) => $n->logData()['note'] === 'A certidão já caducou.');
        $this->get(route('public.real-estate-property-docs.show', ['token' => $request->token]))
            ->assertInertia(fn ($page) => $page->where('documents.0.state', 'rejected'));

        // The owner sends a new one, the consultant approves and concludes.
        $this->ownerSends($request->token, $rows[0]->id);
        $this->approve([$this->ownerFile($rows[0]->id)->id]);
        $this->finalize()->assertSessionHasNoErrors();
        $this->assertSame('Marketing do Imóvel', $this->process->fresh()->stage);
    }

    public function test_invalidating_is_refused_once_the_property_is_advertised(): void
    {
        $request = $this->enterDocumentsStage();
        $row = $this->rows()->first();
        $this->ownerSends($request->token, $row->id);
        $file = $this->ownerFile($row->id);
        $this->approve([$file->id]);
        $this->process->forceFill(['stage' => 'Anúncio do Imóvel'])->save();

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.invalidate-property-document', ['id' => $this->process->id, 'documentId' => $file->id]), ['note' => 'Já não serve.'])
            ->assertSessionHasErrors('property_documents');

        $this->assertSame('approved', $file->fresh()->review_status);
        $this->assertSame('Anúncio do Imóvel', $this->process->fresh()->stage);
    }

    public function test_deleting_the_only_approved_file_of_a_required_row_reopens_the_round_without_moving_back(): void
    {
        $this->enterDocumentsStage();
        foreach ($this->rows() as $row) {
            $this->actingAs($this->consultant)->post(route('real-estate.process.upload-property-document', ['id' => $this->process->id]), [
                'property_required_document_id' => $row->id,
                'file' => UploadedFile::fake()->create('doc.pdf', 40, 'application/pdf'),
            ]);
        }
        $this->finalize();
        $this->assertSame('Marketing do Imóvel', $this->process->fresh()->stage);

        $file = $this->ownerFile($this->rows()->first()->id);
        $this->actingAs($this->consultant)
            ->delete(route('real-estate.process.delete-property-document', ['id' => $this->process->id, 'documentId' => $file->id]))
            ->assertSessionHasNoErrors();

        $fresh = $this->process->fresh();
        $this->assertNull($fresh->property_docs_approved_at);
        $this->assertSame('Marketing do Imóvel', $fresh->stage);

        // The reopened round closes again right there — the stage guard only
        // stops concluding before «Requisição de Documentos do Imóvel».
        $this->actingAs($this->consultant)->post(route('real-estate.process.upload-property-document', ['id' => $this->process->id]), [
            'property_required_document_id' => $this->rows()->first()->id,
            'file' => UploadedFile::fake()->create('doc.pdf', 40, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $this->finalize()->assertSessionHasNoErrors();
        $this->assertNotNull($this->process->fresh()->property_docs_approved_at);
    }

    public function test_the_submission_notice_goes_to_the_assigned_consultant_else_the_creator_else_the_ceo(): void
    {
        // Ricardo, 28/09/2026: the consultant the card shows — assigned, else
        // who created the process — and the CEO when neither exists.
        $ceo = $this->userWithRole('CEO');
        $creator = $this->userWithRole('Consultant');
        $request = $this->enterDocumentsStage();
        $rows = $this->rows();

        $this->ownerUpload($request->token, $rows[0]->id);
        $this->ownerSubmit($request->token);
        Notification::assertSentToTimes($this->consultant, RealEstatePropertyDocumentsSubmittedNotification::class, 1);

        // No assigned consultant: the creator.
        $this->process->forceFill(['assigned_user_id' => null, 'creator_id' => $creator->id])->save();
        $this->ownerUpload($request->token, $rows[1]->id);
        $this->ownerSubmit($request->token);
        Notification::assertSentToTimes($creator, RealEstatePropertyDocumentsSubmittedNotification::class, 1);
        Notification::assertSentToTimes($this->consultant, RealEstatePropertyDocumentsSubmittedNotification::class, 1);

        // Neither (both users gone): the CEO, so the notice never goes to nobody.
        $this->process->forceFill(['assigned_user_id' => null, 'creator_id' => null])->save();
        $this->ownerUpload($request->token, $rows[2]->id);
        $this->ownerSubmit($request->token);
        Notification::assertSentToTimes($ceo, RealEstatePropertyDocumentsSubmittedNotification::class, 1);
    }

    public function test_concluding_emails_the_owner_once_and_approving_by_selection_does_not(): void
    {
        $request = $this->enterDocumentsStage();
        foreach ($this->rows() as $row) {
            $this->ownerUpload($request->token, $row->id);
        }
        $this->ownerSubmit($request->token);

        $this->approve($this->process->propertyDocuments()->pluck('id')->all());
        Notification::assertSentOnDemandTimes(\App\Notifications\RealEstatePropertyDocumentsApprovedNotification::class, 0);

        $this->finalize()->assertSessionHasNoErrors();

        Notification::assertSentOnDemandTimes(\App\Notifications\RealEstatePropertyDocumentsApprovedNotification::class, 1);
        Notification::assertSentOnDemand(\App\Notifications\RealEstatePropertyDocumentsApprovedNotification::class, function ($n, $channels, $notifiable) {
            return ($notifiable->routes['mail'] ?? null) === $this->process->owner_email
                && $n->logData()['client_name'] === $this->process->owner_name;
        });

        // The email renders (the view exists and takes the data).
        $html = view('emails.notifications.real-estate-property-documents-approved', ['data' => [
            'client_name' => 'Maria', 'property_label' => 'Rua X', 'consultant_name' => 'Ana',
        ]])->render();
        $this->assertStringContainsString('Recebemos e aprovámos todos os documentos', $html);
        $this->assertStringContainsString('Rua X', $html);
    }

    public function test_a_rejection_not_yet_returned_is_kept_when_the_owner_adds_a_file(): void
    {
        $request = $this->enterDocumentsStage();
        $row = $this->rows()->first();
        $this->ownerSends($request->token, $row->id);
        $file = $this->ownerFile($row->id);
        $this->reject([$file->id], [$file->id => 'Ilegível.']);

        // He does not know about it yet (no «Devolver»): his upload adds, and
        // the consultant's rejection stays.
        $this->ownerUpload($request->token, $row->id)->assertRedirect();
        $this->assertDatabaseHas('documents', ['id' => $file->id, 'review_status' => 'rejected']);
        $this->assertSame(2, $this->process->propertyDocuments()->where('property_required_document_id', $row->id)->count());
    }

    public function test_an_extra_file_rejected_on_an_accepted_row_is_informative_only(): void
    {
        // Ricardo, 28/09/2026: the row stays accepted; the extra file neither
        // forces «Devolver» nor blocks «Concluir», and the owner is told there
        // is nothing to do.
        $request = $this->enterDocumentsStage();
        foreach ($this->rows() as $row) {
            $this->actingAs($this->consultant)->post(route('real-estate.process.upload-property-document', ['id' => $this->process->id]), [
                'property_required_document_id' => $row->id,
                'file' => UploadedFile::fake()->create('equipa.pdf', 40, 'application/pdf'),
            ]);
        }
        $first = $this->rows()->first();
        $this->ownerSends($request->token, $first->id);
        $extra = $this->ownerFile($first->id);
        $this->reject([$extra->id], [$extra->id => 'Não era preciso.'])->assertSessionHasNoErrors();

        $summary = $this->process->fresh()->propertyDocumentsValidationSummary();
        $this->assertSame(0, $summary['rejected']);
        $this->assertSame('approve', $summary['ready']);

        $this->get(route('public.real-estate-property-docs.show', ['token' => $request->token]))
            ->assertInertia(fn ($page) => $page
                ->where('documents.0.state', 'accepted')
                ->where('documents.0.rejectionNote', null)
                ->where('documents.0.files.0.state', 'not_needed')
                ->where('documents.0.files.0.note', 'Não era preciso.')
                ->where('documents.0.files.0.canRemove', true));

        $this->finalize()->assertSessionHasNoErrors();
        $this->assertSame('Marketing do Imóvel', $this->process->fresh()->stage);
        Notification::assertSentOnDemandTimes(RealEstatePropertyDocumentRejectedNotification::class, 0);
    }

    // ------------------------------------------------------------- helpers

    private function approve(array $ids)
    {
        return $this->actingAs($this->consultant)
            ->post(route('real-estate.process.approve-property-documents', ['id' => $this->process->id]), ['document_ids' => $ids]);
    }

    private function reject(array $ids, array $notes)
    {
        return $this->actingAs($this->consultant)
            ->post(route('real-estate.process.reject-property-documents', ['id' => $this->process->id]), ['document_ids' => $ids, 'notes' => $notes]);
    }

    private function finalize()
    {
        return $this->actingAs($this->consultant)
            ->post(route('real-estate.process.finalize-property-documents', ['id' => $this->process->id]));
    }
}
