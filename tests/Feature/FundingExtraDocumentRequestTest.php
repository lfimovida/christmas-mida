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
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use App\Notifications\FundingAdditionalDocsRequestNotification;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * LF-1101 — «Outros documentos»: a gestora acrescenta a um processo pedidos de
 * documentos OPCIONAIS com o título que escreve. Aparecem na página do cliente
 * como campos opcionais (nunca bloqueiam a submissão nem entram nos lembretes),
 * o que lá se carrega entra no painel e no ciclo de validação, e o cliente
 * recebe UM email por gravação, pela chave funding_additional_docs_request de
 * Definições de Email.
 */
class FundingExtraDocumentRequestTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Notification::fake();
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->creditManager = User::factory()->create(['is_interno' => true]);
        $this->creditManager->assignRole('CreditManager');
    }

    private function makeProcess(bool $linkSent = true, bool $signed = true): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id'   => 2,
            'proposal_status_id'   => $status->id,
            'creator_id'           => $this->creditManager->id,
            'stage'                => 'Documentos requisitados',
            'priority'             => 'media',
            'number'               => 'TST-' . uniqid(),
            'docs_request_token'   => $linkSent ? Str::random(64) : null,
            'docs_request_sent_at' => $linkSent ? now()->subDay() : null,
        ]);
        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);
        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Ana Ferreira',
            'email'               => 'ana@cliente.test',
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();
        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email'      => $holder->email,
            'client_name'       => $holder->name,
            'token'             => Str::random(48),
            'sent_at'           => now()->subDays(2),
            'signed_at'         => $signed ? now()->subDay() : null,
        ])->save();

        return $proposal->fresh();
    }

    /** O CC (frente e verso) dado na criação: a submissão exige-o. */
    private function ccOnFile(Proposal $proposal): void
    {
        $proposal->loadProposalDetails();
        $holder = $proposal->proposalDetails->accountHolders()->first();
        foreach (['front', 'back'] as $side) {
            (new Document())->forceFill([
                'name' => "cc_{$side}.pdf", 'path' => 'id/' . uniqid() . '.pdf', 'size' => 10,
                'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
                'document_type' => 'cc', 'identity_document_type' => 'cc', 'document_side' => $side, 'cc_side' => $side,
                'is_sensitive' => true, 'encrypted' => true, 'created_by' => $this->creditManager->id,
            ])->save();
        }
    }

    private function store(Proposal $proposal, array $titles, bool $notify = true, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->creditManager)
            ->post(route('process.docs.extra-requests.store', ['proposalId' => $proposal->id]), [
                'titles' => $titles,
                'notify' => $notify,
            ]);
    }

    private function extras(Proposal $proposal)
    {
        return FundingRequiredDocument::query()->extrasFor($proposal->id)->get();
    }

    // ——— A gestora cria ———

    public function test_the_gc_creates_several_requests_and_the_client_gets_one_email_with_all_titles(): void
    {
        $proposal = $this->makeProcess();

        $this->store($proposal, ['CV', '  Relatório   de contas ', 'cv', ''])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $extras = $this->extras($proposal);
        $this->assertSame(['CV', 'Relatório de contas'], $extras->pluck('title')->all(), 'limpos e sem repetidos');
        foreach ($extras as $extra) {
            $this->assertFalse((bool) $extra->is_required, 'opcional');
            $this->assertFalse((bool) $extra->is_per_holder);
            $this->assertSame($this->creditManager->id, $extra->created_by, 'auditoria de quem criou');
            $this->assertSame(FundingRequiredDocument::EXTRA_LIST_TYPE, $extra->financing_type);
        }
        $this->assertTrue(ProposalStatusHistory::where('proposal_id', $proposal->id)
            ->where('description', 'like', 'Pedido de documentos adicionais%' . $this->creditManager->name . '%')->exists());

        Notification::assertSentOnDemandTimes(FundingAdditionalDocsRequestNotification::class, 1);
        Notification::assertSentOnDemand(FundingAdditionalDocsRequestNotification::class, function ($notification, $channels, $notifiable) use ($proposal) {
            $html = (string) $notification->toMail($notifiable)->render();

            return in_array('ana@cliente.test', (array) ($notifiable->routes['mail'] ?? []), true)
                && str_contains($html, 'A sua gestora solicitou documentação adicional')
                && str_contains($html, 'CV')
                && str_contains($html, 'Relatório de contas')
                && str_contains($html, route('public.docs.show', ['token' => $proposal->docs_request_token]));
        });
    }

    public function test_the_email_is_gated_by_its_email_setting(): void
    {
        $type = EmailNotificationType::where('key', 'funding_additional_docs_request')->firstOrFail();
        EmailNotificationSetting::where('email_notification_type_id', $type->id)->update(['is_enabled' => false]);
        $proposal = $this->makeProcess();

        $this->store($proposal, ['CV'])->assertSessionHas('warning');

        $this->assertCount(1, $this->extras($proposal), 'o pedido fica, só o email não sai');
        Notification::assertNothingSent();
    }

    public function test_without_notify_or_before_the_link_no_email_goes_out(): void
    {
        $proposal = $this->makeProcess();
        $this->store($proposal, ['CV'], notify: false)->assertSessionHasNoErrors();

        $early = $this->makeProcess(linkSent: false);
        $this->store($early, ['CV'])->assertSessionHasNoErrors();

        $this->assertCount(1, $this->extras($early));
        Notification::assertNothingSent();
    }

    public function test_titles_are_limited_and_the_role_is_checked(): void
    {
        $proposal = $this->makeProcess();

        $this->store($proposal, [str_repeat('a', 121)])->assertSessionHasErrors('titles.0');
        $this->store($proposal, array_fill(0, 11, 'x'))->assertSessionHasErrors('titles');

        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');
        $proposal->forceFill(['creator_id' => $consultant->id])->save();
        $this->store($proposal, ['CV'], as: $consultant)->assertForbidden();

        $this->assertCount(0, $this->extras($proposal));
    }

    public function test_requests_are_refused_once_the_documentation_is_approved(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill(['docs_approved_at' => now(), 'docs_submitted_at' => now()])->save();

        $this->store($proposal, ['CV'])->assertSessionHasErrors('extra_requests');
        $this->assertCount(0, $this->extras($proposal));
    }

    // ——— A página do cliente ———

    public function test_the_client_page_shows_them_as_optional_and_only_on_their_process(): void
    {
        $proposal = $this->makeProcess();
        $other = $this->makeProcess();
        $this->store($proposal, ['CV'], notify: false);

        $this->get(route('public.docs.show', ['token' => $proposal->docs_request_token]))
            ->assertInertia(function (AssertableInertia $page) {
                $extra = collect($page->toArray()['props']['requiredDocuments'])->firstWhere('title', 'CV');
                $this->assertNotNull($extra);
                $this->assertFalse($extra['is_required']);
                $this->assertFalse($extra['is_cc']);
                // LF-1814: the page tells a manual request from a catalogue one.
                $this->assertTrue($extra['is_team_written']);
                $catalogue = collect($page->toArray()['props']['requiredDocuments'])->where('title', '!=', 'CV');
                $this->assertNotEmpty($catalogue);
                $catalogue->each(fn ($doc) => $this->assertFalse($doc['is_team_written'], $doc['title']));
            });
        $this->get(route('public.docs.show', ['token' => $other->docs_request_token]))
            ->assertInertia(function (AssertableInertia $page) {
                $this->assertNull(collect($page->toArray()['props']['requiredDocuments'])->firstWhere('title', 'CV'));
            });

        // Nunca nos lembretes nem na contagem do que falta.
        $this->assertNotContains('CV', array_column($proposal->fresh()->fundingMissingDocumentSlots(false), 'title'));
    }

    public function test_the_client_uploads_into_it_and_it_enters_the_validation_cycle(): void
    {
        $proposal = $this->makeProcess();
        $other = $this->makeProcess();
        $this->store($proposal, ['CV'], notify: false);
        $extra = $this->extras($proposal)->first();
        $this->ccOnFile($proposal);
        $before = $proposal->fresh()->fundingDocumentSlotSummary();

        // O pedido de outro processo não é deste link.
        $this->post(route('public.docs.upload', ['token' => $other->docs_request_token]), [
            'required_document_id' => $extra->id,
            'file'                 => UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors('required_document_id');

        $this->post(route('public.docs.upload', ['token' => $proposal->docs_request_token]), [
            'required_document_id' => $extra->id,
            'file'                 => UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $doc = Document::where('funding_required_document_id', $extra->id)->firstOrFail();
        $this->assertSame($proposal->id, $doc->proposal_id);
        $this->assertTrue((bool) $doc->encrypted);
        $this->assertSame($before, $proposal->fresh()->fundingDocumentSlotSummary(), 'não conta para os obrigatórios');

        // Só o opcional basta para submeter (há algo novo), sem bloquear nada.
        $this->post(route('public.docs.submit', ['token' => $proposal->docs_request_token]))
            ->assertSessionDoesntHaveErrors('submit');
        $this->assertNotNull($doc->fresh()->submitted_at);

        $summary = $proposal->fresh()->fundingValidationSummary();
        $this->assertSame(3, $summary['total'], 'frente e verso do CC + o CV');
        $this->assertSame(3, $summary['pending'], 'o CV também espera pelo veredicto da gestora');
    }

    public function test_the_staff_panel_lists_it_as_a_category(): void
    {
        $proposal = $this->makeProcess();
        $this->store($proposal, ['CV'], notify: false);

        $response = $this->actingAs($this->creditManager)->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();
        $props = $response->viewData('page')['props'];
        $this->assertContains('CV', array_column($props['sharedRequiredDocuments'], 'title'));
        $panel = $props['proposal']['docsRequest']['extra_requests'];
        $this->assertSame('CV', $panel['items'][0]['title']);
        $this->assertSame($this->creditManager->name, $panel['items'][0]['created_by_name']);
        $this->assertTrue($panel['can_manage']);
    }

    // ——— Renomear e remover ———

    public function test_rename_and_remove_while_empty_but_not_with_files(): void
    {
        $proposal = $this->makeProcess();
        $this->store($proposal, ['CV', 'Relatório'], notify: false);
        [$cv, $report] = $this->extras($proposal)->all();

        $this->actingAs($this->creditManager)
            ->patch(route('process.docs.extra-requests.update', ['proposalId' => $proposal->id, 'requestId' => $cv->id]), ['title' => 'Curriculum'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Curriculum', $cv->fresh()->title);

        $this->post(route('public.docs.upload', ['token' => $proposal->docs_request_token]), [
            'required_document_id' => $cv->id,
            'file'                 => UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->creditManager)
            ->delete(route('process.docs.extra-requests.destroy', ['proposalId' => $proposal->id, 'requestId' => $cv->id]))
            ->assertSessionHasErrors('extra_requests');
        $this->assertNotNull($cv->fresh(), 'com ficheiros não se remove');

        $this->actingAs($this->creditManager)
            ->delete(route('process.docs.extra-requests.destroy', ['proposalId' => $proposal->id, 'requestId' => $report->id]))
            ->assertSessionHasNoErrors();
        $this->assertNull($report->fresh());

        // O pedido de outro processo não se mexe por este.
        $other = $this->makeProcess();
        $this->actingAs($this->creditManager)
            ->patch(route('process.docs.extra-requests.update', ['proposalId' => $other->id, 'requestId' => $cv->id]), ['title' => 'X'])
            ->assertNotFound();
    }

    // ——— RGPD ———

    public function test_the_client_cannot_upload_while_the_rgpd_is_pending(): void
    {
        $proposal = $this->makeProcess(signed: false);
        $this->store($proposal, ['CV'], notify: true);
        $extra = $this->extras($proposal)->first();

        Notification::assertNothingSent();
        $this->post(route('public.docs.upload', ['token' => $proposal->docs_request_token]), [
            'required_document_id' => $extra->id,
            'file'                 => UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors('file');
        $this->assertSame(0, Document::where('proposal_id', $proposal->id)->count());
    }
}
