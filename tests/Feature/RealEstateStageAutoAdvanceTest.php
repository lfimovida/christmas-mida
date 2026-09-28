<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\PropertyRequiredDocument;
use App\Models\RealEstateProcess;
use App\Models\RealEstateRgpdConsent;
use App\Models\User;
use App\Services\DocumentStorageService;
use App\Services\RealEstateStageAutoAdvance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * As etapas iniciais avançam sozinhas até ao marketing — LF-100242.
 *
 * Requisito do Francisco (18/09): da abertura ao marketing não há decisão a
 * tomar, só acontecimentos. O que estes testes prendem é tanto o que avança
 * como **onde para** e **o que nunca acontece sozinho**.
 */
class RealEstateStageAutoAdvanceTest extends TestCase
{
    use RefreshDatabase;
    use MakesRealEstateProcesses;

    private User $consultant;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Notification::fake();
        Storage::fake(DocumentStorageService::DISK);

        $this->consultant = $this->userWithRole('Consultant');
        $this->manager = $this->userWithRole('RealEstateManager');
    }

    private function completeChecklist(RealEstateProcess $process): void
    {
        foreach (PropertyRequiredDocument::forProperty($process->house) as $item) {
            Document::create([
                'name' => 'doc.pdf',
                'path' => 'real-estate-processes/' . $process->id . '/documentos-imovel/' . $item->id . '.pdf',
                'size' => 10,
                'url' => '',
                'is_public' => false,
                'document_type' => RealEstateProcess::PROPERTY_DOCUMENT_TYPE,
                'real_estate_process_id' => $process->id,
                'property_required_document_id' => $item->id,
                'created_by' => $this->consultant->id,
                // A consultant upload counts straight away (only the owner's
                // wait for validation) — as the controller stores it.
                'review_status' => 'approved',
            ]);
        }

        // LF-100383 — «everything done» now includes someone having pressed
        // «Concluir e aprovar»: that is what closes the documents stage.
        $process->forceFill(['property_docs_approved_at' => now()])->save();
    }

    public function test_sending_the_rgpd_request_moves_the_process_out_of_novo(): void
    {
        $process = $this->makeProcess($this->consultant);
        $this->assertSame('Novo', $process->stage);

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.send-rgpd', ['id' => $process->id]))
            ->assertSessionHasNoErrors();

        $this->assertSame('Consentimento RGPD', $process->fresh()->stage);
        $this->assertDatabaseHas('real_estate_process_stage_histories', [
            'real_estate_process_id' => $process->id,
            'from_stage' => 'Novo',
            'to_stage' => 'Consentimento RGPD',
            'trigger_type' => 'auto',
            'user_id' => null,
        ]);
    }

    public function test_the_gate_closing_carries_the_process_to_the_document_request(): void
    {
        $process = $this->makeProcess($this->consultant, ['stage' => 'Angariação do Imóvel']);
        $this->signRgpd($process);

        $this->actingAs($this->consultant)->post(
            route('real-estate.process.save-contract', ['id' => $process->id]),
            [
                'listing_contract_type' => 'exclusivo',
                'listing_commission_pct' => 5,
                'listing_contract_starts_at' => '2026-09-22',
                'listing_contract_ends_at' => '2027-03-22',
                'file' => UploadedFile::fake()->create('contrato.pdf', 50, 'application/pdf'),
            ]
        )->assertSessionHasNoErrors();

        $this->assertSame('Requisição de Documentos do Imóvel', $process->fresh()->stage);
    }

    public function test_concluding_the_documents_carries_the_process_to_marketing_and_stops_there(): void
    {
        $process = $this->makeProcess($this->consultant, ['stage' => 'Requisição de Documentos do Imóvel']);
        $this->signRgpd($process);
        $this->registerContract($process);
        // Seeded straight into the stage: send the owner's link, as entering it does.
        \App\Models\RealEstatePropertyDocsRequest::dispatchForProcess($process);

        $items = PropertyRequiredDocument::forProperty($process->house);
        $last = $items->pop();

        foreach ($items as $item) {
            $this->actingAs($this->consultant)->post(
                route('real-estate.process.upload-property-document', ['id' => $process->id]),
                ['property_required_document_id' => $item->id, 'file' => UploadedFile::fake()->create('d.pdf', 10, 'application/pdf')]
            );
        }

        // Falta um: ainda não se mexe.
        $this->assertSame('Requisição de Documentos do Imóvel', $process->fresh()->stage);

        $this->actingAs($this->consultant)->post(
            route('real-estate.process.upload-property-document', ['id' => $process->id]),
            ['property_required_document_id' => $last->id, 'file' => UploadedFile::fake()->create('d.pdf', 10, 'application/pdf')]
        )->assertSessionHasNoErrors();

        // LF-100383 — the last document no longer moves it on its own…
        $this->assertSame('Requisição de Documentos do Imóvel', $process->fresh()->stage);

        // …«Concluir e aprovar» does, and the funnel stops at marketing.
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.finalize-property-documents', ['id' => $process->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame('Marketing do Imóvel', $process->fresh()->stage);
    }

    public function test_the_funnel_never_advances_by_itself_past_marketing(): void
    {
        $process = $this->makeProcess($this->consultant, ['stage' => 'Marketing do Imóvel']);
        $this->signRgpd($process);
        $this->registerContract($process);
        $this->completeChecklist($process);

        $this->assertSame([], RealEstateStageAutoAdvance::evaluate($process->fresh()));
        $this->assertSame('Marketing do Imóvel', $process->fresh()->stage);
    }

    public function test_a_process_opened_with_everything_done_walks_the_whole_way_in_one_go(): void
    {
        $process = $this->makeProcess($this->consultant);
        $this->signRgpd($process);
        $this->registerContract($process);
        $this->completeChecklist($process);

        $moved = RealEstateStageAutoAdvance::evaluate($process->fresh());

        // Quatro saltos, um por acontecimento: pedido enviado, assinado,
        // contrato registado, checklist completa. Um salto directo de «Novo»
        // para «Marketing» passaria esta asserção se ela contasse só o destino.
        $this->assertSame(
            ['Consentimento RGPD', 'Angariação do Imóvel', 'Requisição de Documentos do Imóvel', 'Marketing do Imóvel'],
            $moved
        );
        // Um passo por linha de histórico — o caminho todo fica visível.
        $this->assertSame(4, $process->stageHistories()->where('trigger_type', 'auto')->count());
    }

    public function test_a_manual_advance_is_recorded_as_manual(): void
    {
        $process = $this->makeProcess($this->consultant);

        $this->actingAs($this->consultant)
            ->patch(route('real-estate.process.update-stage', ['id' => $process->id]), ['stage' => 'Angariação do Imóvel'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('real_estate_process_stage_histories', [
            'real_estate_process_id' => $process->id,
            'to_stage' => 'Angariação do Imóvel',
            'trigger_type' => 'manual',
            'user_id' => $this->consultant->id,
        ]);
    }

    public function test_going_back_by_hand_switches_the_automatism_off(): void
    {
        $process = $this->makeProcess($this->consultant, ['stage' => 'Requisição de Documentos do Imóvel']);
        $this->signRgpd($process);
        $this->registerContract($process);
        // Seeded straight into the stage: send the owner's link, as entering it does.
        \App\Models\RealEstatePropertyDocsRequest::dispatchForProcess($process);
        $this->completeChecklist($process);

        // Recuar por causa de um documento rejeitado: sem o interruptor, o
        // processo voltava para a frente no instante seguinte.
        $this->actingAs($this->manager)
            ->patch(route('real-estate.process.update-stage', ['id' => $process->id]), ['stage' => 'Angariação do Imóvel'])
            ->assertSessionHasNoErrors();

        $fresh = $process->fresh();
        $this->assertSame('Angariação do Imóvel', $fresh->stage);
        $this->assertFalse((bool) $fresh->auto_advance_enabled);

        // E continua parado, mesmo com tudo entregue.
        $this->assertSame([], RealEstateStageAutoAdvance::evaluate($fresh));
        $this->assertSame('Angariação do Imóvel', $process->fresh()->stage);
    }

    public function test_switching_the_automatism_back_on_resumes_the_funnel(): void
    {
        $process = $this->makeProcess($this->consultant, ['stage' => 'Angariação do Imóvel', 'auto_advance_enabled' => false]);
        $this->signRgpd($process);
        $this->registerContract($process);
        $this->completeChecklist($process);

        $this->actingAs($this->manager)
            ->patch(route('real-estate.process.update-auto-advance', ['id' => $process->id]), ['auto_advance_enabled' => true])
            ->assertSessionHasNoErrors();

        $this->assertSame('Marketing do Imóvel', $process->fresh()->stage);
    }

    public function test_a_closed_process_never_advances_by_itself(): void
    {
        $process = $this->makeProcess($this->consultant, ['stage' => 'Recusado', 'closed_at' => now()]);
        $this->signRgpd($process);
        $this->registerContract($process);
        $this->completeChecklist($process);

        $this->assertSame([], RealEstateStageAutoAdvance::evaluate($process->fresh()));
        $this->assertSame('Recusado', $process->fresh()->stage);
    }

    public function test_a_refused_consent_does_not_push_a_reopened_process_forward(): void
    {
        $process = $this->makeProcess($this->consultant);
        $consent = $this->sendPendingRgpd($process);
        $consent->update(['rejected_at' => now(), 'rejected_ip' => '127.0.0.1']);
        $process->forceFill(['stage' => 'Recusado', 'closed_at' => now()])->save();

        $this->actingAs($this->manager)
            ->patch(route('real-estate.process.update-stage', ['id' => $process->id]), ['stage' => 'Novo'])
            ->assertSessionHasNoErrors();

        // O pedido recusado foi substituído: já não conta como «pedido vivo».
        $this->assertSame('Novo', $process->fresh()->stage);
        $this->assertNotNull(RealEstateRgpdConsent::sole()->superseded_at);
    }

    public function test_deleting_a_document_never_pulls_the_process_back(): void
    {
        $process = $this->makeProcess($this->consultant, ['stage' => 'Requisição de Documentos do Imóvel']);
        $this->signRgpd($process);
        $this->registerContract($process);
        // Seeded straight into the stage: send the owner's link, as entering it does.
        \App\Models\RealEstatePropertyDocsRequest::dispatchForProcess($process);

        foreach (PropertyRequiredDocument::forProperty($process->house) as $item) {
            $this->actingAs($this->consultant)->post(
                route('real-estate.process.upload-property-document', ['id' => $process->id]),
                ['property_required_document_id' => $item->id, 'file' => UploadedFile::fake()->create('d.pdf', 10, 'application/pdf')]
            );
        }
        $this->actingAs($this->consultant)->post(route('real-estate.process.finalize-property-documents', ['id' => $process->id]));
        $this->assertSame('Marketing do Imóvel', $process->fresh()->stage);

        $document = Document::whereNotNull('property_required_document_id')->first();
        $this->actingAs($this->consultant)
            ->delete(route('real-estate.process.delete-property-document', ['id' => $process->id, 'documentId' => $document->id]))
            ->assertSessionHasNoErrors();

        // Pergunta em aberto para a L&F; por agora o processo fica onde está.
        $this->assertSame('Marketing do Imóvel', $process->fresh()->stage);
    }

    /**
     * A etapa «Consentimento RGPD» existe para separar dois estados que ambos
     * esperam pelo proprietário mas se chateiam de maneira diferente: à espera
     * da assinatura, e assinado mas à espera do contrato. Antes eram a mesma
     * linha do funil e o contador não dizia o que fazer a seguir.
     */
    public function test_waiting_for_the_signature_is_a_stage_of_its_own(): void
    {
        $process = $this->makeProcess($this->consultant);

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.send-rgpd', ['id' => $process->id]))
            ->assertSessionHasNoErrors();

        $process->refresh();

        // Enviar o pedido não pode, por si só, chegar a «Angariação».
        $this->assertSame('Consentimento RGPD', $process->stage);
        $this->assertSame('Proprietário', $process->effectivePendingSide());

        // E assinar move-o, num salto só.
        $this->signRgpd($process);
        $moved = RealEstateStageAutoAdvance::evaluate($process->fresh());

        $this->assertSame(['Angariação do Imóvel'], $moved);
        $this->assertSame('Angariação do Imóvel', $process->fresh()->stage);

        // O portão continua a exigir os dois: sem contrato não passa daqui.
        $this->assertNotNull($process->fresh()->gateBlockReason());
    }

    public function test_the_detail_says_what_the_process_is_waiting_for(): void
    {
        $process = $this->makeProcess($this->consultant);

        $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->assertInertia(fn ($page) => $page
                ->where('process.auto_advance.enabled', true)
                ->where('process.auto_advance.stop_stage', 'Marketing do Imóvel')
                ->where('process.auto_advance.pending_reason', 'Assim que o pedido de RGPD for enviado ao proprietário, o processo avança sozinho para «Consentimento RGPD».'));
    }
}
