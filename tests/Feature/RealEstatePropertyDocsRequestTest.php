<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\PropertyRequiredDocument;
use App\Models\RealEstateProcess;
use App\Models\RealEstatePropertyDocsRequest;
use App\Models\User;
use App\Notifications\RealEstatePropertyDocumentRejectedNotification;
use App\Notifications\RealEstatePropertyDocumentsRequestNotification;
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

        $this->ownerUpload($token, $row->id)->assertRedirect();

        $doc = $this->ownerFile($row->id);
        $this->assertSame('pending', $doc->review_status);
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
        $this->ownerUpload($token, $row->id);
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
            $this->ownerUpload($token, $row->id);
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
        $this->ownerUpload($request->token, $row->id);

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
    }

    public function test_a_rejection_needs_a_reason(): void
    {
        $token = $this->enterDocumentsStage()->token;
        $row = $this->rows()->first();
        $this->ownerUpload($token, $row->id);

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
        $this->ownerUpload($request->token, $rows[0]->id);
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
}
