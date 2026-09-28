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

    public function test_an_accepted_row_is_closed_to_the_owner(): void
    {
        $token = $this->enterDocumentsStage()->token;
        $row = $this->rows()->first();
        $this->ownerSends($token, $row->id);
        $this->actingAs($this->consultant)->post(route('real-estate.process.approve-property-document', ['id' => $this->process->id, 'documentId' => $this->ownerFile($row->id)->id]));

        $this->ownerUpload($token, $row->id)->assertSessionHasErrors('file');
        $this->assertSame(1, $this->process->propertyDocuments()->where('property_required_document_id', $row->id)->count());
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

    public function test_approving_counts_and_the_last_approval_moves_to_marketing(): void
    {
        $token = $this->enterDocumentsStage()->token;
        $rows = $this->rows();

        foreach ($rows as $i => $row) {
            $this->ownerSends($token, $row->id);
            $this->actingAs($this->consultant)
                ->post(route('real-estate.process.approve-property-document', ['id' => $this->process->id, 'documentId' => $this->ownerFile($row->id)->id]))
                ->assertSessionHasNoErrors();

            if ($i < $rows->count() - 1) {
                $this->assertSame(RealEstatePropertyDocsRequest::STAGE, $this->process->fresh()->stage);
            }
        }

        $this->assertSame('Marketing do Imóvel', $this->process->fresh()->stage);
    }

    public function test_rejecting_tells_the_owner_why_and_lets_him_send_again(): void
    {
        $request = $this->enterDocumentsStage();
        $row = $this->rows()->first();
        $this->ownerSends($request->token, $row->id);

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.reject-property-document', ['id' => $this->process->id, 'documentId' => $this->ownerFile($row->id)->id]), ['note' => 'A fotografia está desfocada.'])
            ->assertSessionHasNoErrors();

        Notification::assertSentOnDemand(RealEstatePropertyDocumentRejectedNotification::class, function ($n) use ($request, $row) {
            $data = $n->logData();

            return $data['note'] === 'A fotografia está desfocada.'
                && $data['document_title'] === $row->title
                && $data['upload_url'] === $request->publicUrl();
        });

        $this->get(route('public.real-estate-property-docs.show', ['token' => $request->token]))
            ->assertInertia(fn ($page) => $page
                ->where('documents.0.state', 'rejected')
                ->where('documents.0.rejectionNote', 'A fotografia está desfocada.'));

        // Sending again replaces the rejected file.
        $this->ownerUpload($request->token, $row->id)->assertRedirect();
        $this->assertSame(1, $this->process->propertyDocuments()->where('property_required_document_id', $row->id)->count());
        $this->assertSame('pending', $this->ownerFile($row->id)->review_status);
        $this->assertNull($this->ownerFile($row->id)->submitted_at, 'sent again = a new draft until he submits');
    }

    public function test_a_rejection_needs_a_reason(): void
    {
        $token = $this->enterDocumentsStage()->token;
        $row = $this->rows()->first();
        $this->ownerSends($token, $row->id);

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.reject-property-document', ['id' => $this->process->id, 'documentId' => $this->ownerFile($row->id)->id]), ['note' => ''])
            ->assertSessionHasErrors('note');
        $this->assertSame('pending', $this->ownerFile($row->id)->review_status);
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
        $this->actingAs($this->consultant)->post(
            route('real-estate.process.reject-property-document', ['id' => $this->process->id, 'documentId' => $this->ownerFile($rows[0]->id)->id]),
            ['note' => 'Ilegível.']
        );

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

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.approve-property-document', ['id' => $this->process->id, 'documentId' => $doc->id]))
            ->assertNotFound();
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.reject-property-document', ['id' => $this->process->id, 'documentId' => $doc->id]), ['note' => 'Não serve.'])
            ->assertNotFound();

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
}
