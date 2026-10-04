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
