<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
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
 * LF-1792 — «Outros documentos» com formulário: a gestora anexa ao pedido um
 * ficheiro modelo (ex.: o RGPD do próprio banco); o cliente descarrega-o na
 * página do token, assina e carrega no mesmo pedido. O ficheiro vive cifrado
 * no disco privado e só sai pelo token DESTE processo ou pela equipa que vê os
 * documentos do processo; o email diz que há formulário, sem o anexar.
 */
class FundingExtraDocumentTemplateTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Storage::fake('public');
        Notification::fake();
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->creditManager = User::factory()->create(['is_interno' => true]);
        $this->creditManager->assignRole('CreditManager');
    }

    private function makeProcess(): Proposal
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
            'docs_request_token'   => Str::random(64),
            'docs_request_sent_at' => now()->subDay(),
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
            'nif'                 => '245678913',
            'first_holder'        => true,
        ])->save();
        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email'      => $holder->email,
            'client_name'       => $holder->name,
            'client_nif'        => '245678913',
            'token'             => Str::random(48),
            'sent_at'           => now()->subDays(2),
            'signed_at'         => now()->subDay(),
        ])->save();

        return $proposal->fresh();
    }

    private function pdf(string $name = 'RGPD Banco.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, self::PDF);
    }

    private function store(Proposal $proposal, array $titles, array $templates = [], bool $notify = false)
    {
        return $this->actingAs($this->creditManager)
            ->post(route('process.docs.extra-requests.store', ['proposalId' => $proposal->id]), [
                'titles'    => $titles,
                'notify'    => $notify,
                'templates' => $templates,
            ]);
    }

    private function extra(Proposal $proposal, string $title): FundingRequiredDocument
    {
        return FundingRequiredDocument::query()->extrasFor($proposal->id)->where('title', $title)->firstOrFail();
    }

    // ——— A gestora anexa ———

    public function test_the_gc_attaches_a_template_on_create_and_it_is_stored_encrypted_on_the_private_disk(): void
    {
        $proposal = $this->makeProcess();

        // Linhas vazias e repetidas caem: o formulário segue o título da sua
        // linha (2), que depois da limpeza é o 2.º pedido.
        $this->store($proposal, ['CV', '', 'RGPD do banco', 'cv'], [2 => $this->pdf()])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertNull($this->extra($proposal, 'CV')->template_path);
        $rgpd = $this->extra($proposal, 'RGPD do banco');
        $this->assertNotNull($rgpd->template_path);
        $this->assertSame('RGPD Banco.pdf', $rgpd->template_name);
        $this->assertStringStartsWith("proposals/{$proposal->id}/extra_templates/req_{$rgpd->id}/", $rgpd->template_path);
        Storage::disk('private')->assertExists($rgpd->template_path);
        Storage::disk('public')->assertMissing($rgpd->template_path);
        $this->assertNotSame(self::PDF, Storage::disk('private')->get($rgpd->template_path), 'guardado cifrado');
    }

    public function test_a_template_that_is_not_pdf_docx_or_image_or_too_big_is_refused(): void
    {
        $proposal = $this->makeProcess();

        // Extensão fora da lista.
        $this->store($proposal, ['RGPD'], [UploadedFile::fake()->createWithContent('x.html', '<script>1</script>')])
            ->assertSessionHasErrors('templates.0');
        // O nome diz PDF, o conteúdo não.
        $this->store($proposal, ['RGPD'], [UploadedFile::fake()->createWithContent('x.pdf', 'isto não é um pdf')])
            ->assertSessionHasErrors('templates.0');
        // O limite é o dos uploads da página do cliente.
        $this->store($proposal, ['RGPD'], [UploadedFile::fake()->create('big.pdf', \App\Http\Controllers\DocumentUploadController::UPLOAD_MAX_KB + 1, 'application/pdf')])
            ->assertSessionHasErrors('templates.0');

        $this->assertSame(0, FundingRequiredDocument::query()->extrasFor($proposal->id)->count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_the_gc_attaches_replaces_and_detaches_a_template_on_an_existing_request(): void
    {
        $proposal = $this->makeProcess();
        $this->store($proposal, ['RGPD do banco']);
        $rgpd = $this->extra($proposal, 'RGPD do banco');
        $route = route('process.docs.extra-requests.template.store', ['proposalId' => $proposal->id, 'requestId' => $rgpd->id]);

        $this->actingAs($this->creditManager)->post($route, ['template' => $this->pdf('v1.pdf')])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $first = $rgpd->fresh()->template_path;
        Storage::disk('private')->assertExists($first);

        $this->actingAs($this->creditManager)->post($route, ['template' => $this->pdf('v2.pdf')])
            ->assertSessionHasNoErrors();
        $second = $rgpd->fresh();
        $this->assertSame('v2.pdf', $second->template_name);
        Storage::disk('private')->assertExists($second->template_path);
        Storage::disk('private')->assertMissing($first);

        $this->actingAs($this->creditManager)
            ->delete(route('process.docs.extra-requests.template.destroy', ['proposalId' => $proposal->id, 'requestId' => $rgpd->id]))
            ->assertSessionHasNoErrors();
        $this->assertNull($rgpd->fresh()->template_path);
        $this->assertNull($rgpd->fresh()->template_name);
        Storage::disk('private')->assertMissing($second->template_path);
    }

    public function test_a_request_of_another_process_cannot_get_a_template_through_this_one(): void
    {
        $proposal = $this->makeProcess();
        $other = $this->makeProcess();
        $this->store($other, ['RGPD']);
        $otherExtra = $this->extra($other, 'RGPD');

        $this->actingAs($this->creditManager)
            ->post(route('process.docs.extra-requests.template.store', ['proposalId' => $proposal->id, 'requestId' => $otherExtra->id]), ['template' => $this->pdf()])
            ->assertNotFound();
        $this->assertNull($otherExtra->fresh()->template_path);
    }

    // ——— O cliente descarrega ———

    public function test_the_client_page_offers_the_download_and_the_valid_token_serves_the_file(): void
    {
        $proposal = $this->makeProcess();
        $this->store($proposal, ['RGPD do banco', 'CV'], [0 => $this->pdf()]);
        $rgpd = $this->extra($proposal, 'RGPD do banco');
        $url = route('public.docs.extra-template', ['token' => $proposal->docs_request_token, 'requestId' => $rgpd->id]);

        $this->get(route('public.docs.show', ['token' => $proposal->docs_request_token]))
            ->assertInertia(function (AssertableInertia $page) use ($url) {
                $docs = collect($page->toArray()['props']['requiredDocuments']);
                $this->assertSame($url, $docs->firstWhere('title', 'RGPD do banco')['template_url']);
                $this->assertSame('RGPD Banco.pdf', $docs->firstWhere('title', 'RGPD do banco')['template_name']);
                $this->assertNull($docs->firstWhere('title', 'CV')['template_url']);
            });

        $response = $this->get($url);
        $response->assertOk();
        $this->assertSame(self::PDF, $response->streamedContent());
        $this->assertStringStartsWith('attachment;', $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function test_an_invalid_token_or_the_token_of_another_process_does_not_serve_it(): void
    {
        $proposal = $this->makeProcess();
        $other = $this->makeProcess();
        $this->store($proposal, ['RGPD do banco'], [$this->pdf()]);
        $rgpd = $this->extra($proposal, 'RGPD do banco');

        $this->get(route('public.docs.extra-template', ['token' => Str::random(64), 'requestId' => $rgpd->id]))
            ->assertNotFound();
        $this->get(route('public.docs.extra-template', ['token' => $other->docs_request_token, 'requestId' => $rgpd->id]))
            ->assertNotFound();

        // Um pedido sem formulário também é 404, e um processo fechado fecha a porta.
        $this->store($proposal, ['CV']);
        $this->get(route('public.docs.extra-template', ['token' => $proposal->docs_request_token, 'requestId' => $this->extra($proposal, 'CV')->id]))
            ->assertNotFound();
        $proposal->forceFill(['stage' => 'Cancelado'])->save();
        $this->get(route('public.docs.extra-template', ['token' => $proposal->docs_request_token, 'requestId' => $rgpd->id]))
            ->assertNotFound();
    }

    // ——— A equipa descarrega ———

    public function test_staff_who_see_the_process_documents_download_it_and_others_do_not(): void
    {
        $proposal = $this->makeProcess();
        $this->store($proposal, ['RGPD do banco'], [$this->pdf()]);
        $rgpd = $this->extra($proposal, 'RGPD do banco');
        $url = route('process.docs.extra-requests.template.show', ['proposalId' => $proposal->id, 'requestId' => $rgpd->id]);

        $response = $this->actingAs($this->creditManager)->get($url);
        $response->assertOk();
        $this->assertSame(self::PDF, $response->streamedContent());

        // Consultor de outro processo: não vê os documentos deste.
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');
        $this->actingAs($consultant)->get($url)->assertForbidden();

        // O pedido tem de ser deste processo.
        $other = $this->makeProcess();
        $this->actingAs($this->creditManager)
            ->get(route('process.docs.extra-requests.template.show', ['proposalId' => $other->id, 'requestId' => $rgpd->id]))
            ->assertNotFound();
    }

    public function test_the_panel_lists_the_template_with_the_staff_link(): void
    {
        $proposal = $this->makeProcess();
        $this->store($proposal, ['RGPD do banco'], [$this->pdf()]);
        $rgpd = $this->extra($proposal, 'RGPD do banco');

        $payload = \App\Services\FundingExtraDocumentRequestService::panelPayload($proposal, true);
        $item = collect($payload['items'])->firstWhere('id', $rgpd->id);
        $this->assertSame('RGPD Banco.pdf', $item['template_name']);
        $this->assertSame(route('process.docs.extra-requests.template.show', ['proposalId' => $proposal->id, 'requestId' => $rgpd->id]), $item['template_url']);
        $this->assertSame(16, $payload['template_max_mb']);
    }

    // ——— O email ———

    public function test_the_email_says_there_is_a_form_and_links_the_page_without_attaching_it(): void
    {
        $proposal = $this->makeProcess();

        $this->store($proposal, ['RGPD do banco', 'CV'], [0 => $this->pdf()], notify: true)
            ->assertSessionHasNoErrors();

        Notification::assertSentOnDemandTimes(FundingAdditionalDocsRequestNotification::class, 1);
        Notification::assertSentOnDemand(FundingAdditionalDocsRequestNotification::class, function ($notification, $channels, $notifiable) use ($proposal) {
            $mail = $notification->toMail($notifiable);
            $html = (string) $mail->render();

            return str_contains($html, 'Descarregar formulário')
                && str_contains($html, 'formulário para descarregar, assinar e carregar')
                && str_contains($html, route('public.docs.show', ['token' => $proposal->docs_request_token]))
                && $mail->attachments === []
                && $mail->rawAttachments === [];
        });
    }

    public function test_the_email_without_a_template_does_not_mention_a_form(): void
    {
        $proposal = $this->makeProcess();
        $this->store($proposal, ['CV'], notify: true);

        Notification::assertSentOnDemand(FundingAdditionalDocsRequestNotification::class, function ($notification, $channels, $notifiable) {
            return ! str_contains((string) $notification->toMail($notifiable)->render(), 'Descarregar formulário');
        });
    }

    // ——— Apagar ———

    public function test_removing_an_empty_request_deletes_its_template_and_one_with_files_keeps_it(): void
    {
        $proposal = $this->makeProcess();
        $this->store($proposal, ['RGPD do banco', 'Mapa'], [0 => $this->pdf(), 1 => $this->pdf('mapa.pdf')]);
        $rgpd = $this->extra($proposal, 'RGPD do banco');
        $mapa = $this->extra($proposal, 'Mapa');

        $this->actingAs($this->creditManager)
            ->delete(route('process.docs.extra-requests.destroy', ['proposalId' => $proposal->id, 'requestId' => $rgpd->id]))
            ->assertSessionHasNoErrors();
        $this->assertNull(FundingRequiredDocument::find($rgpd->id));
        Storage::disk('private')->assertMissing($rgpd->template_path);

        // Com ficheiro do cliente, o pedido não sai — e o formulário também não.
        $this->post(route('public.docs.upload', ['token' => $proposal->docs_request_token]), [
            'required_document_id' => $mapa->id,
            'file'                 => UploadedFile::fake()->create('assinado.pdf', 10, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $this->assertTrue(Document::where('funding_required_document_id', $mapa->id)->exists());
        $this->actingAs($this->creditManager)
            ->delete(route('process.docs.extra-requests.destroy', ['proposalId' => $proposal->id, 'requestId' => $mapa->id]))
            ->assertSessionHasErrors('extra_requests');
        Storage::disk('private')->assertExists($mapa->fresh()->template_path);
    }

    public function test_the_rgpd_withdrawal_deletes_the_template_file_and_its_name(): void
    {
        $proposal = $this->makeProcess();
        $this->store($proposal, ['RGPD da Ana'], [$this->pdf('RGPD Ana Ferreira.pdf')]);
        $rgpd = $this->extra($proposal, 'RGPD da Ana');
        $path = $rgpd->template_path;

        if (! ProposalStatus::where('slug', 'funding-rgpd-rejected')->exists()) {
            (new ProposalStatus())->forceFill(['slug' => 'funding-rgpd-rejected', 'name' => 'Recusado RGPD', 'business_sector_id' => 2])->save();
        }
        $consent = ProposalRgpdConsent::where('proposal_id', $proposal->id)->firstOrFail();
        $result = \App\Services\RgpdConsentWithdrawalService::withdraw($consent, '245678913', \Illuminate\Http\Request::create('/', 'POST'));
        $this->assertNotSame(\App\Services\RgpdConsentWithdrawalService::RESULT_NIF_MISMATCH, $result);

        $row = FundingRequiredDocument::findOrFail($rgpd->id);
        $this->assertNull($row->template_path);
        $this->assertNull($row->template_name);
        Storage::disk('private')->assertMissing($path);
    }

    public function test_a_disk_that_refuses_the_delete_is_reported_not_ignored(): void
    {
        $proposal = $this->makeProcess();
        $this->store($proposal, ['RGPD do banco'], [$this->pdf()]);
        $rgpd = $this->extra($proposal, 'RGPD do banco');

        $disk = \Mockery::mock(Storage::disk('private'))->makePartial();
        $disk->shouldReceive('delete')->andReturn(false);
        Storage::set('private', $disk);
        \Illuminate\Support\Facades\Log::spy();

        $this->assertFalse(\App\Services\FundingExtraDocumentRequestService::deleteTemplateFile($rgpd->template_path, $rgpd->id));
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')
            ->withArgs(fn ($message) => str_contains($message, 'LF-1792'))
            ->once();
    }
}
