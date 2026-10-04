<?php

namespace Tests\Feature;

use App\Mail\ProcessDocumentsToBanksMail;
use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\GeneralSetting;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Services\ProcessClientEmailService;
use App\Services\PropertyDocumentRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\MakesPropertyDocsProcesses;
use Tests\TestCase;

/**
 * LF-1460 — a secção «Imóvel» da página por token (/docs/{token}), o que a
 * equipa vê e faz com os ficheiros (detalhe, envio ao banco, email ao
 * cliente), o lembrete dos 30 dias e o estado «Avaliação pedida».
 *
 * O ponto que a secção tem de provar: é OUTRO pedido. Abre depois de a
 * análise estar aprovada, aceita só as suas linhas, e nada do que lá entra
 * mexe no ciclo docs_* nem na etapa.
 */
class DocsPropertySectionTest extends TestCase
{
    use MakesPropertyDocsProcesses;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Meio-dia de Lisboa, longe de qualquer fronteira de dia (como o DocsReminderTest).
        Carbon::setTestNow(Carbon::parse('2026-10-05 12:00', Proposal::DOCS_WINDOW_TIMEZONE)->setTimezone(config('app.timezone')));
        $this->setUpPropertyDocs();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // -- A página do cliente ------------------------------------------------

    public function test_the_page_has_no_property_section_before_the_request(): void
    {
        $proposal = $this->makeProcess(stage: 'Banco Selecionado');

        $props = $this->get(route('public.docs.show', ['token' => $proposal->docs_request_token]))
            ->assertOk()->viewData('page')['props'];

        $this->assertNull($props['propertyRequest']);
    }

    public function test_after_the_request_the_page_shows_the_six_slots_and_takes_a_file_with_the_analysis_approved(): void
    {
        $proposal = $this->requested();
        $before = $proposal->only(['stage', 'docs_request_sent_at', 'docs_submitted_at', 'docs_approved_at']);

        $props = $this->get(route('public.docs.show', ['token' => $proposal->docs_request_token]))
            ->assertOk()->viewData('page')['props'];
        $this->assertTrue($props['isApproved']);
        $this->assertTrue($props['propertyRequest']['canUpload']);
        $this->assertSame($this->propertySlots()->pluck('title')->all(), collect($props['propertyRequest']['slots'])->pluck('title')->all());
        // As linhas da análise continuam a ser só as da análise.
        $this->assertEmpty(array_intersect(
            $this->propertySlots()->pluck('id')->all(),
            collect($props['requiredDocuments'])->pluck('id')->all()
        ));

        $plantas = $this->slot('Plantas do Imóvel');
        $this->upload($proposal, $plantas)->assertSessionHasNoErrors();

        $doc = Document::where('proposal_id', $proposal->id)->where('funding_required_document_id', $plantas->id)->first();
        $this->assertNotNull($doc);
        $this->assertNull($doc->account_holder_id);
        // Publicado de imediato (sem «por submeter»), e por isso invisível ao
        // «Submeter documentos» da análise.
        $this->assertNotNull($doc->submitted_at);
        $this->assertFalse($proposal->fresh()->hasPendingFundingUploads());
        $this->assertEquals($before, $proposal->fresh()->only(array_keys($before)));
    }

    public function test_once_approved_the_page_takes_files_only_into_the_property_slots(): void
    {
        $proposal = $this->requested();
        $analysisSlot = FundingRequiredDocument::forType('Nova Aquisição')->where('is_per_holder', true)->first()
            ?? FundingRequiredDocument::forType('Crédito Pessoal')->where('is_per_holder', true)->first();
        $holderId = $proposal->proposalDetails()->first()->accountHolders()->value('id');

        $this->post(route('public.docs.upload', ['token' => $proposal->docs_request_token]), [
            'required_document_id' => $analysisSlot->id,
            'account_holder_id'    => $holderId,
            'file'                 => UploadedFile::fake()->create('recibo.pdf', 20, 'application/pdf'),
        ])->assertSessionHasErrors('file');

        $this->assertSame(0, Document::where('proposal_id', $proposal->id)->count());
    }

    public function test_the_property_section_refuses_files_before_the_request(): void
    {
        $proposal = $this->makeProcess(stage: 'Banco Selecionado');

        $this->upload($proposal, $this->slot('CPCV'))->assertSessionHasErrors('file');
        $this->assertSame(0, Document::where('proposal_id', $proposal->id)->count());
    }

    public function test_the_property_section_refuses_files_on_a_closed_process(): void
    {
        $proposal = $this->requested(['stage' => 'Descontinuado']);

        $this->upload($proposal, $this->slot('CPCV'))->assertSessionHasErrors('file');
        $this->post(route('public.docs.property-submit', ['token' => $proposal->docs_request_token]))
            ->assertSessionHasErrors('property_submit');
        $this->assertSame(0, Document::where('proposal_id', $proposal->id)->count());
    }

    public function test_the_property_section_refuses_files_while_a_holder_has_not_signed_the_rgpd(): void
    {
        $proposal = $this->makeProcess(stage: 'Banco Selecionado', consentSigned: false);
        $proposal->forceFill(['property_docs_requested_at' => now()])->save();

        $this->upload($proposal->fresh(), $this->slot('CPCV'))->assertSessionHasErrors('file');
        $this->assertSame(0, Document::where('proposal_id', $proposal->id)->count());
    }

    public function test_the_client_can_remove_his_own_property_file_but_not_one_the_team_filed(): void
    {
        $proposal = $this->requested();
        $mine = $this->propertyFile($proposal, $this->slot('CPCV'));
        $team = $this->propertyFile($proposal, $this->slot('Caderneta Predial'), ['created_by' => $this->creditManager->id]);

        $this->delete(route('public.docs.delete', ['token' => $proposal->docs_request_token]), ['document_id' => $mine->id])
            ->assertSessionHasNoErrors();
        $this->delete(route('public.docs.delete', ['token' => $proposal->docs_request_token]), ['document_id' => $team->id])
            ->assertSessionHasErrors('file');

        $this->assertNull(Document::find($mine->id));
        $this->assertNotNull(Document::find($team->id));
    }

    public function test_sending_to_the_gc_records_it_and_notifies_the_team_without_moving_anything(): void
    {
        $proposal = $this->requested();
        $before = $proposal->only(['stage', 'docs_submitted_at', 'docs_approved_at']);

        // Nada carregado: recusado.
        $this->post(route('public.docs.property-submit', ['token' => $proposal->docs_request_token]))
            ->assertSessionHasErrors('property_submit');

        $this->propertyFile($proposal, $this->slot('Plantas do Imóvel'));
        $this->post(route('public.docs.property-submit', ['token' => $proposal->docs_request_token]))
            ->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertNotNull($fresh->property_docs_submitted_at);
        $this->assertEquals($before, $fresh->only(array_keys($before)));
        $this->assertTrue(ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'funding_property_documents_submitted')
            ->where('recipient_email', 'super.gc@lfimovida.pt')->exists());
    }

    // -- O lado da equipa ---------------------------------------------------

    public function test_the_detail_lists_the_files_under_the_property_card(): void
    {
        $proposal = $this->requested();
        $doc = $this->propertyFile($proposal, $this->slot('Certidão Permanente'));

        $page = $this->actingAs($this->creditManager)
            ->get(route('process.detail', ['processId' => $proposal->id]))
            ->assertOk()->viewData('page')['props'];
        $card = $this->findKey($page, 'propertyDocsRequest');

        $this->assertNotNull($card);
        $row = collect($card['slots'])->firstWhere('title', 'Certidão Permanente');
        $this->assertSame([$doc->id], array_column($row['files'], 'id'));
        $this->assertTrue($card['can_request']);
        $this->assertTrue($card['can_remind']);
        $this->assertContains('Plantas do Imóvel', $card['missing_documents']);
        $this->assertNotContains('CPCV', $card['missing_documents']);
    }

    public function test_a_consultant_does_not_get_the_property_card(): void
    {
        $proposal = $this->requested();
        $consultant = $this->user('Consultant');
        $proposal->forceFill(['creator_id' => $consultant->id])->save();

        $response = $this->actingAs($consultant)->get(route('process.detail', ['processId' => $proposal->id]));
        if ($response->status() === 200) {
            $this->assertNull($this->findKey($response->viewData('page')['props'], 'propertyDocsRequest'));
        } else {
            $this->assertContains($response->status(), [302, 403, 404]);
        }
    }

    public function test_the_property_files_go_to_the_bank_under_imovel(): void
    {
        $proposal = $this->requested();
        $doc = $this->propertyFile($proposal, $this->slot('Plantas do Imóvel'));
        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Segue a documentação do imóvel para pedirem a avaliação.',
                'recipients'   => [['bank_name' => 'CGD', 'email' => 'gestor@cgd-teste.pt', 'gestor_nome' => 'Gestor CGD']],
                'document_ids' => [$doc->id],
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->hasTo('gestor@cgd-teste.pt'));
        $log = ProposalEmailLog::where('proposal_id', $proposal->id)->where('email_type_key', 'documents_sent_to_bank')->firstOrFail();
        $this->assertSame(['Imóvel · Plantas do Imóvel'], $log->context['document_categories']);
    }

    public function test_the_property_files_are_attachable_to_the_client_email(): void
    {
        $proposal = $this->requested();
        $doc = $this->propertyFile($proposal, $this->slot('CPCV'));

        $attachable = ProcessClientEmailService::attachableDocuments($this->creditManager, $proposal);

        $this->assertContains($doc->id, $attachable->pluck('id')->all());
        $this->assertSame('CPCV', ProcessClientEmailService::documentLabel($attachable->firstWhere('id', $doc->id)));
    }

    public function test_a_financing_type_change_never_deletes_the_property_files(): void
    {
        $proposal = $this->requested();
        $doc = $this->propertyFile($proposal, $this->slot('Caderneta Predial'));

        $this->actingAs($this->creditManager)
            ->post(route('process.docs-request.resend-type-change', ['proposalId' => $proposal->id]), [
                'old_financing_type' => 'Transferência',
            ]);

        $this->assertNotNull(Document::find($doc->id));
        $this->assertSame($this->slot('Caderneta Predial')->id, Document::find($doc->id)->funding_required_document_id);
    }

    // -- Lembretes ----------------------------------------------------------

    public function test_the_reminder_goes_on_day_30_once_with_only_the_missing_documents(): void
    {
        $proposal = $this->requested(['property_docs_requested_at' => now()->subDays(30)]);
        $this->propertyFile($proposal, $this->slot('Plantas do Imóvel'));

        $this->assertSame(1, $this->runReminders($proposal));
        $this->assertSame(1, $this->runReminders($proposal)); // a mesma chave não volta a sair

        $log = ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'funding_property_documents_reminder')->first();
        $this->assertSame('ana.ferreira@cliente.test', $log->recipient_email);
        $this->assertSame(['Licença de Utilização', 'Certificado Energético', 'Certidão Permanente', 'Caderneta Predial'],
            PropertyDocumentRequestService::missingRequired($proposal->fresh()));
    }

    public function test_no_reminder_before_day_30(): void
    {
        $proposal = $this->requested(['property_docs_requested_at' => now()->subDays(29)]);

        $this->assertSame(0, $this->runReminders($proposal));
    }

    public function test_no_reminder_when_nothing_required_is_missing(): void
    {
        $proposal = $this->requested(['property_docs_requested_at' => now()->subDays(30)]);
        foreach ($this->propertySlots()->where('is_required', true) as $slot) {
            $this->propertyFile($proposal, $slot);
        }

        // O CPCV (opcional) em falta não conta.
        $this->assertSame(0, $this->runReminders($proposal));
    }

    public function test_no_reminder_on_a_closed_process_or_with_the_rgpd_unsigned(): void
    {
        $closed = $this->requested(['property_docs_requested_at' => now()->subDays(30), 'stage' => 'Cancelado']);
        $this->assertSame(0, $this->runReminders($closed));

        $pending = $this->makeProcess(stage: 'Banco Selecionado', consentSigned: false);
        $pending->forceFill(['property_docs_requested_at' => now()->subDays(30)])->save();
        $this->assertSame(0, $this->runReminders($pending));
    }

    public function test_the_gc_can_remind_the_client_once_a_day(): void
    {
        $proposal = $this->requested();

        $this->actingAs($this->creditManager)
            ->post(route('process.property-docs.reminder', ['proposalId' => $proposal->id]))
            ->assertSessionHas('success');
        $this->actingAs($this->creditManager)
            ->post(route('process.property-docs.reminder', ['proposalId' => $proposal->id]))
            ->assertSessionHasErrors('property_docs');

        $this->assertSame(1, ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'funding_property_documents_reminder')->count());

        $this->actingAs($this->user('Consultant'))
            ->post(route('process.property-docs.reminder', ['proposalId' => $proposal->id]))
            ->assertForbidden();
    }

    // -- «Avaliação pedida em <data>» ---------------------------------------

    public function test_the_gc_marks_the_valuation_requested_without_moving_the_stage(): void
    {
        $proposal = $this->requested();

        $this->actingAs($this->creditManager)
            ->post(route('process.property-docs.valuation', ['proposalId' => $proposal->id]), ['requested' => true])
            ->assertSessionHas('success');

        $fresh = $proposal->fresh();
        $this->assertTrue($fresh->property_valuation_requested_at->isToday());
        $this->assertSame($this->creditManager->id, $fresh->property_valuation_requested_by);
        $this->assertSame('Banco Selecionado', $fresh->stage);

        $this->actingAs($this->creditManager)
            ->post(route('process.property-docs.valuation', ['proposalId' => $proposal->id]), ['requested' => false]);
        $this->assertNull($proposal->fresh()->property_valuation_requested_at);
    }

    public function test_the_valuation_is_marked_only_in_banco_selecionado_and_only_by_the_credit_management(): void
    {
        $other = $this->requested(['stage' => 'Crédito Aprovado']);
        $this->actingAs($this->creditManager)
            ->post(route('process.property-docs.valuation', ['proposalId' => $other->id]), ['requested' => true])
            ->assertSessionHasErrors('property_valuation');
        $this->assertNull($other->fresh()->property_valuation_requested_at);

        $proposal = $this->requested();
        $this->actingAs($this->user('Consultant'))
            ->post(route('process.property-docs.valuation', ['proposalId' => $proposal->id]), ['requested' => true])
            ->assertForbidden();
        $this->assertNull($proposal->fresh()->property_valuation_requested_at);
    }

    // -- Administração ------------------------------------------------------

    public function test_the_admin_switch_and_list_keep_the_property_rows_apart(): void
    {
        $ceo = $this->user('CEO');

        $this->actingAs($ceo)->post(route('admin.required-documents.property-auto'), ['enabled' => false])
            ->assertSessionHasNoErrors();
        $this->assertFalse(PropertyDocumentRequestService::autoRequestEnabled());

        $props = $this->actingAs($ceo)->get(route('admin.required-documents.index'))->assertOk()->viewData('page')['props'];
        $this->assertFalse($props['fundingProperty']['autoRequest']);
        $this->assertSame(6, count($props['fundingProperty']['group']['items']));
        $this->assertNotContains('*', array_column($props['funding']['groups'], 'type'));

        // Guardar a lista do imóvel: tira o CPCV, junta um documento — fica com a chave.
        $items = collect($props['fundingProperty']['group']['items'])
            ->reject(fn ($i) => $i['title'] === 'CPCV')
            ->map(fn ($i) => ['id' => $i['id'], 'title' => $i['title'], 'subtitle' => $i['subtitle'], 'is_required' => $i['is_required']])
            ->push(['id' => null, 'title' => 'Ficha Técnica de Habitação', 'subtitle' => null, 'is_required' => false])
            ->values()->all();
        $this->actingAs($ceo)->post(route('admin.required-documents.update'), ['list' => 'funding_property', 'type' => 'ignorado', 'items' => $items])
            ->assertSessionHasNoErrors();

        $titles = $this->propertySlots()->pluck('title')->all();
        $this->assertNotContains('CPCV', $titles);
        $this->assertContains('Ficha Técnica de Habitação', $titles);
        $this->assertTrue($this->propertySlots()->every(fn ($s) => $s->financing_type === '*' && ! $s->is_per_holder));

        // A lista de um tipo de financiamento não pode reescrever o '*'.
        $this->actingAs($ceo)->post(route('admin.required-documents.update'), ['list' => 'funding', 'type' => '*', 'items' => []])
            ->assertSessionHasErrors('type');
        $this->assertCount(6, $this->propertySlots());
    }

    // -- Revisões A e B do #535 ---------------------------------------------

    /**
     * MED (revisão A): um processo antigo sem token, com a análise nunca
     * aprovada, ganha o token no pedido do imóvel. A secção da análise não pode
     * ficar aberta: um «Submeter» dali puxava «Banco Selecionado» para trás.
     */
    public function test_a_legacy_process_without_token_keeps_the_analysis_section_read_only(): void
    {
        $proposal = $this->makeProcess(stage: 'Banco Selecionado', attributes: [
            'selected_bank_name' => 'CGD', 'bank_selected_at' => now(),
            'docs_request_token' => null, 'docs_request_sent_at' => null, 'docs_submitted_at' => null, 'docs_approved_at' => null,
        ]);

        $this->actingAs($this->creditManager)
            ->post(route('process.property-docs.request', ['proposalId' => $proposal->id]))
            ->assertSessionHas('success');
        $proposal = $proposal->fresh();
        $this->assertNotNull($proposal->docs_request_token);
        auth()->logout();

        $this->assertAnalysisSectionClosed($proposal, 'Banco Selecionado');

        // A secção do imóvel continua a aceitar.
        $this->upload($proposal, $this->slot('CPCV'))->assertSessionHasNoErrors();
    }

    /** MED (revisão A): a gestora avançou o processo à mão sem a documentação aprovada. */
    public function test_a_process_moved_forward_by_hand_keeps_the_analysis_section_read_only(): void
    {
        $proposal = $this->makeProcess(stage: 'Simulação banco', attributes: [
            'docs_submitted_at' => null, 'docs_approved_at' => null,
        ]);

        $this->assertAnalysisSectionClosed($proposal, 'Simulação banco');
    }

    /** LOW-1 (revisão A): um ficheiro do imóvel por validar não trava «Avançar sem submissão». */
    public function test_property_files_never_hold_the_staff_advance_open(): void
    {
        $proposal = $this->requested();
        $this->propertyFile($proposal, $this->slot('CPCV'), ['review_status' => 'pending']);

        $open = new \ReflectionMethod(\App\Services\FundingDocumentRequestService::class, 'clientDocumentsStillOpen');
        $this->assertCount(0, $open->invoke(null, $proposal));

        // Âncora: um ficheiro da análise no mesmo estado conta.
        Document::create([
            'proposal_id' => $proposal->id, 'funding_required_document_id' => FundingRequiredDocument::forType('Crédito Pessoal')->first()->id,
            'name' => 'recibo.pdf', 'path' => 'x/recibo.pdf', 'submitted_at' => now(), 'review_status' => 'pending',
        ]);
        $this->assertCount(1, $open->invoke(null, $proposal));
    }

    /** LOW-1 (revisão A): nem a contagem «por validar» da Mida. */
    public function test_property_files_never_inflate_the_mida_pending_count(): void
    {
        $proposal = $this->requested();
        $this->propertyFile($proposal, $this->slot('CPCV'), ['review_status' => 'pending']);

        $digest = new \ReflectionMethod(\App\Services\MidaDigest\MidaDigestService::class, 'processDocuments');
        $service = app(\App\Services\MidaDigest\MidaDigestService::class);
        $this->assertNull($digest->invoke($service, $this->creditManager));

        Document::create([
            'proposal_id' => $proposal->id, 'funding_required_document_id' => FundingRequiredDocument::forType('Crédito Pessoal')->first()->id,
            'name' => 'recibo.pdf', 'path' => 'x/recibo.pdf', 'submitted_at' => now(), 'review_status' => 'pending',
        ]);
        $this->assertSame('Há 1 documento por validar nos seus processos de crédito.', $digest->invoke($service, $this->creditManager)['text']);
    }

    /**
     * LOW-1: os filtros `whereNull('submitted_at')` ficam (defesa): o upload do
     * cliente publica logo, mas um ficheiro do imóvel sem submitted_at (outra
     * via de escrita, hoje ou amanhã) nunca pode acender «Submeter» da análise.
     */
    public function test_an_unpublished_property_file_is_never_a_pending_analysis_upload(): void
    {
        $proposal = $this->requested();
        $this->propertyFile($proposal, $this->slot('CPCV'), ['submitted_at' => null]);

        $this->assertFalse($proposal->fresh()->hasPendingFundingUploads());
    }

    /** LOW-2 (revisão A): o que seguiu para o banco já não se apaga da página. */
    public function test_a_property_file_sent_to_a_bank_cannot_be_removed_by_the_client(): void
    {
        $proposal = $this->requested();
        $doc = $this->propertyFile($proposal, $this->slot('Plantas do Imóvel'));
        $analysis = Document::create([
            'proposal_id' => $proposal->id,
            'funding_required_document_id' => FundingRequiredDocument::forType('Crédito Pessoal')->first()->id,
            'name' => 'recibo.pdf', 'path' => 'x/recibo.pdf', 'submitted_at' => now(), 'review_status' => 'pending',
        ]);
        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note' => 'Avaliação', 'recipients' => [['bank_name' => 'CGD', 'email' => 'gestor@cgd-teste.pt']],
                'document_ids' => [$doc->id],
            ])->assertSessionHas('success');
        auth()->logout();

        $this->delete(route('public.docs.delete', ['token' => $proposal->docs_request_token]), ['document_id' => $doc->id])
            ->assertSessionHasErrors(['file' => 'Este ficheiro já seguiu para o banco e não pode ser removido. Se houver um engano, fala com a tua gestora.']);
        $this->assertNotNull(Document::find($doc->id));
        // Só os do imóvel: o veredicto de um documento da análise não é mexido por um envio.
        $this->assertSame('pending', $analysis->fresh()->review_status);
    }

    /** LOW-3 (revisão A): o «Lembrar cliente» e o cron do dia 30 partilham a chave do dia. */
    public function test_a_manual_reminder_on_day_30_means_the_cron_sends_nothing_more(): void
    {
        $proposal = $this->requested(['property_docs_requested_at' => now()->subDays(30)]);

        $this->actingAs($this->creditManager)
            ->post(route('process.property-docs.reminder', ['proposalId' => $proposal->id]))
            ->assertSessionHas('success');

        $this->assertSame(1, $this->runReminders($proposal));
    }

    /** MED-1 (revisão B): avaliação marcada, ou para lá de Banco Selecionado — sem lembretes. */
    public function test_no_reminder_once_the_valuation_is_marked_or_past_banco_selecionado(): void
    {
        $marked = $this->requested(['property_docs_requested_at' => now()->subDays(30), 'property_valuation_requested_at' => now()->subDay()]);
        $this->assertSame(0, $this->runReminders($marked));
        $this->actingAs($this->creditManager)
            ->post(route('process.property-docs.reminder', ['proposalId' => $marked->id]))
            ->assertSessionHasErrors('property_docs');

        $approved = $this->requested(['property_docs_requested_at' => now()->subDays(30), 'stage' => 'Crédito Aprovado']);
        $this->assertSame(0, $this->runReminders($approved));
        $this->actingAs($this->creditManager)
            ->post(route('process.property-docs.reminder', ['proposalId' => $approved->id]))
            ->assertSessionHasErrors('property_docs');

        $this->assertSame(0, ProposalEmailLog::where('email_type_key', 'funding_property_documents_reminder')->count());
    }

    /** MED-2 (revisão B): a gestora arquiva o documento que recebeu por email — conta como recebido. */
    public function test_the_gc_files_a_property_document_and_it_counts_as_received(): void
    {
        $proposal = $this->requested();
        $caderneta = $this->slot('Caderneta Predial');

        $this->actingAs($this->creditManager)
            ->post(route('process.property-docs.upload', ['proposalId' => $proposal->id]), [
                'required_document_id' => $caderneta->id,
                'file' => UploadedFile::fake()->create('caderneta.pdf', 30, 'application/pdf'),
            ])->assertSessionHas('success');

        $doc = Document::where('proposal_id', $proposal->id)->where('funding_required_document_id', $caderneta->id)->first();
        $this->assertNotNull($doc);
        $this->assertSame($this->creditManager->id, (int) $doc->created_by);
        $this->assertNotContains('Caderneta Predial', PropertyDocumentRequestService::missingRequired($proposal->fresh()));
        $this->assertSame('Banco Selecionado', $proposal->fresh()->stage);

        // Uma linha da análise não entra por aqui; o Consultor não carrega.
        $this->actingAs($this->creditManager)
            ->post(route('process.property-docs.upload', ['proposalId' => $proposal->id]), [
                'required_document_id' => FundingRequiredDocument::forType('Crédito Pessoal')->first()->id,
                'file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'),
            ])->assertSessionHasErrors('property_docs');
        $this->actingAs($this->user('Consultant'))
            ->post(route('process.property-docs.upload', ['proposalId' => $proposal->id]), [
                'required_document_id' => $caderneta->id,
                'file' => UploadedFile::fake()->create('y.pdf', 10, 'application/pdf'),
            ])->assertForbidden();
        $this->assertSame(1, Document::where('proposal_id', $proposal->id)->count());
    }

    /** Revisão B: a data da avaliação é editável, nunca no futuro. */
    public function test_the_valuation_date_can_be_set_but_not_in_the_future(): void
    {
        $proposal = $this->requested();

        $this->actingAs($this->creditManager)
            ->post(route('process.property-docs.valuation', ['proposalId' => $proposal->id]), ['requested' => true, 'requested_on' => now()->addDays(2)->toDateString()])
            ->assertSessionHasErrors('requested_on');
        $this->assertNull($proposal->fresh()->property_valuation_requested_at);

        $this->actingAs($this->creditManager)
            ->post(route('process.property-docs.valuation', ['proposalId' => $proposal->id]), ['requested' => true, 'requested_on' => '2026-10-01'])
            ->assertSessionHas('success');
        $this->assertSame('2026-10-01', $proposal->fresh()->property_valuation_requested_at->copy()->setTimezone(Proposal::DOCS_WINDOW_TIMEZONE)->toDateString());
    }

    /** Ronda 3 (revisão A): «Reenviar apenas» para lá da fase documental é recusado. */
    public function test_a_resend_only_past_the_documents_phase_is_refused(): void
    {
        $proposal = $this->makeProcess(stage: 'Simulação banco', attributes: ['docs_submitted_at' => null, 'docs_approved_at' => null]);

        $this->actingAs($this->creditManager)
            ->post(route('process.docs-request.resend', ['proposalId' => $proposal->id]), ['return_to_docs_requested' => false])
            ->assertSessionHasErrors(['docs_resend' => Proposal::ANALYSIS_CLOSED_RESEND_REFUSAL]);

        $this->assertSame('Simulação banco', $proposal->fresh()->stage);
        $this->assertFalse(ProposalEmailLog::where('proposal_id', $proposal->id)->where('email_type_key', 'funding_documents_request')->exists());
    }

    /** Ronda 3 (revisão A): o caminho de reabertura — devolver abre de novo a secção da análise. */
    public function test_resending_and_returning_reopens_the_analysis_section(): void
    {
        $proposal = $this->makeProcess(stage: 'Simulação banco', attributes: ['docs_submitted_at' => null, 'docs_approved_at' => null]);

        $this->actingAs($this->creditManager)
            ->post(route('process.docs-request.resend', ['proposalId' => $proposal->id]), ['return_to_docs_requested' => true])
            ->assertSessionHasNoErrors();
        auth()->logout();

        $fresh = $proposal->fresh();
        $this->assertSame('Documentos requisitados', $fresh->stage);
        $props = $this->get(route('public.docs.show', ['token' => $fresh->docs_request_token]))->assertOk()->viewData('page')['props'];
        $this->assertFalse($props['analysisClosed']);

        $analysisSlot = FundingRequiredDocument::forType('Crédito Pessoal')->where('is_per_holder', true)->first();
        $holderId = $fresh->proposalDetails()->first()->accountHolders()->value('id');
        $this->post(route('public.docs.upload', ['token' => $fresh->docs_request_token]), [
            'required_document_id' => $analysisSlot->id,
            'account_holder_id'    => $holderId,
            'file'                 => UploadedFile::fake()->create('recibo.pdf', 20, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $this->assertTrue($fresh->fresh()->hasPendingFundingUploads());
    }

    /** Ronda 3 (revisão A): mudar o tipo para lá da fase documental, sem nada a reabrir, não manda o link. */
    public function test_a_type_change_past_the_documents_phase_does_not_send_a_closed_link(): void
    {
        $proposal = $this->makeProcess(stage: 'Simulação banco', attributes: ['docs_submitted_at' => null, 'docs_approved_at' => null]);

        $this->actingAs($this->creditManager)
            ->post(route('process.docs-request.resend-type-change', ['proposalId' => $proposal->id]), ['old_financing_type' => 'Transferência'])
            ->assertSessionHas('warning');

        $this->assertSame('Simulação banco', $proposal->fresh()->stage);
        $this->assertFalse(ProposalEmailLog::where('proposal_id', $proposal->id)->where('email_type_key', 'funding_documents_request')->exists());
    }

    /** Ronda 3: e com a documentação aprovada, a mudança de tipo reabre (devolve) — a secção volta a abrir. */
    public function test_a_type_change_with_approved_docs_reopens_the_analysis_section(): void
    {
        $proposal = $this->makeProcess(stage: 'Simulação banco');

        $this->actingAs($this->creditManager)
            ->post(route('process.docs-request.resend-type-change', ['proposalId' => $proposal->id]), ['old_financing_type' => 'Transferência'])
            ->assertSessionHasNoErrors();
        auth()->logout();

        $fresh = $proposal->fresh();
        $this->assertSame('Documentos requisitados', $fresh->stage);
        $this->assertFalse($fresh->analysisDocsClosedByStage());
    }

    private function assertAnalysisSectionClosed(Proposal $proposal, string $stage): void
    {
        $props = $this->get(route('public.docs.show', ['token' => $proposal->docs_request_token]))->assertOk()->viewData('page')['props'];
        $this->assertTrue($props['analysisClosed']);
        $this->assertFalse($props['canSubmit']);

        $analysisSlot = FundingRequiredDocument::forType('Crédito Pessoal')->where('is_per_holder', true)->first();
        $holderId = $proposal->proposalDetails()->first()->accountHolders()->value('id');
        $this->post(route('public.docs.upload', ['token' => $proposal->docs_request_token]), [
            'required_document_id' => $analysisSlot->id,
            'account_holder_id'    => $holderId,
            'file'                 => UploadedFile::fake()->create('recibo.pdf', 20, 'application/pdf'),
        ])->assertSessionHasErrors('file');

        // Mesmo com um ficheiro da análise já lá (por submeter), «Submeter» recusa.
        Document::create([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holderId,
            'funding_required_document_id' => $analysisSlot->id, 'name' => 'r.pdf', 'path' => 'x/r.pdf',
        ]);
        $this->post(route('public.docs.submit', ['token' => $proposal->docs_request_token]))
            ->assertSessionHasErrors('submit');

        $fresh = $proposal->fresh();
        $this->assertSame($stage, $fresh->stage);
        $this->assertNull($fresh->docs_submitted_at);
        $this->assertFalse(ProposalEmailLog::where('proposal_id', $proposal->id)->where('email_type_key', 'funding_documents_submitted')->exists());
    }

    // -----------------------------------------------------------------

    private function requested(array $attributes = []): Proposal
    {
        $proposal = $this->makeProcess(stage: 'Banco Selecionado', attributes: ['selected_bank_name' => 'CGD', 'bank_selected_at' => now()]);
        $proposal->forceFill($attributes + ['property_docs_requested_at' => now()->subDay()])->save();

        return $proposal->fresh();
    }

    private function slot(string $title): FundingRequiredDocument
    {
        return $this->propertySlots()->firstWhere('title', $title);
    }

    private function upload(Proposal $proposal, FundingRequiredDocument $slot)
    {
        return $this->post(route('public.docs.upload', ['token' => $proposal->docs_request_token]), [
            'required_document_id' => $slot->id,
            'file'                 => UploadedFile::fake()->create('documento.pdf', 20, 'application/pdf'),
        ]);
    }

    private function runReminders(Proposal $proposal): int
    {
        Artisan::call('reminders:credit-process', ['--proposal' => $proposal->id]);

        return ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'funding_property_documents_reminder')
            ->count();
    }

    /** Procura uma chave em qualquer nível das props do Inertia. */
    private function findKey($node, string $key)
    {
        if ($node instanceof \Illuminate\Contracts\Support\Arrayable) {
            $node = $node->toArray();
        }
        if (! is_array($node)) {
            return null;
        }
        if (array_key_exists($key, $node)) {
            return $node[$key];
        }
        foreach ($node as $child) {
            if (is_array($child) || $child instanceof \Illuminate\Contracts\Support\Arrayable) {
                $found = $this->findKey($child, $key);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }
}
