<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1835 — «Pedido sem resposta (Network Error)» no upload do link público.
 *
 * O cliente abre um ficheiro já enviado noutro separador («Abrir numa nova
 * aba» → GET /publico/docs/{token}/ver/{id}) e a sessão grava esse endereço
 * como «anterior». O site não manda Referer (Referrer-Policy: no-referrer),
 * por isso o `back()` do upload seguinte mandava o pedido Inertia para o PDF;
 * o Inertia, ao ver um stream (conteúdo "vazio"), fazia outra vez `back()` —
 * para o próprio PDF — e o browser desistia ao fim de 20 redireções (status 0).
 */
class PublicDocsUploadAfterViewTest extends TestCase
{
    use RefreshDatabase;

    private User $gc;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RolesSeeder::class);
        Role::findOrCreate('CreditManager', 'web');
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        Storage::fake('private');
        Storage::fake('public');

        $this->gc = User::factory()->create();
        $this->gc->assignRole('CreditManager');
    }

    /** @return array{0: Proposal, 1: Document, 2: AccountHolder, 3: FundingRequiredDocument} */
    private function process(): array
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2])->save();
        }
        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $status->id, 'creator_id' => $this->gc->id,
            'credit_manager_id' => $this->gc->id, 'stage' => 'Documentos requisitados', 'priority' => 'media',
            'number' => 'C-' . Str::random(6),
            'docs_request_token' => Str::random(64), 'docs_request_sent_at' => now()->subDay(),
        ]);
        $details = FundingProposal::create([
            'proposal_id' => $proposal->id, 'financing_type' => 'Nova Aquisição', 'requested_capital' => 100000,
        ]);
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id, 'name' => 'Rita Upload', 'email' => 'rita.upload@invalid.example',
            'phone_number' => '912345678', 'first_holder' => true,
        ]);
        $holder->save();
        (new ProposalRgpdConsent())->forceFill([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id, 'client_email' => $holder->email,
            'client_name' => $holder->name, 'token' => Str::random(48), 'sent_at' => now()->subDays(2),
            'signed_at' => now()->subDay(),
        ])->save();

        $req = FundingRequiredDocument::forType('Nova Aquisição')->get()->first(fn ($r) => !$r->isCcSlot() && $r->is_per_holder);
        $receipt = Document::create([
            'name' => 'recibo.pdf', 'path' => 'qa/' . uniqid() . '.pdf', 'size' => 10, 'proposal_id' => $proposal->id,
            'account_holder_id' => $holder->id, 'funding_required_document_id' => $req->id,
            'document_type' => 'funding_required', 'is_sensitive' => true,
            'encrypted' => false, 'submitted_at' => null, 'review_status' => 'pending',
        ]);
        Storage::disk('private')->put($receipt->path, '%PDF-1.4 recibo');

        return [$proposal->fresh(), $receipt, $holder, $req];
    }

    /** Cabeçalhos de um pedido Inertia com a versão de assets certa (sem 409 de versão). */
    private function inertiaHeaders(): array
    {
        $version = app(HandleInertiaRequests::class)->version(Request::create('/'));

        return array_filter([
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
            'X-Inertia-Version' => $version,
        ], fn ($v) => $v !== null);
    }

    public function test_upload_after_opening_a_file_in_another_tab_returns_to_the_request_page(): void
    {
        [$p, $receipt, $holder, $req] = $this->process();
        $token = $p->docs_request_token;
        $viewUrl = route('public.docs.view', ['token' => $token, 'documentId' => $receipt->id]);

        // «Abrir numa nova aba»: GET normal, grava o PDF como _previous.url.
        $this->get($viewUrl)->assertOk();
        $this->assertSame($viewUrl, session()->previousUrl(), 'Pré-condição: o PDF ficou como «anterior» na sessão.');

        // O upload, como o Inertia o faz — e sem Referer, como no site.
        $response = $this->withHeaders($this->inertiaHeaders())
            ->post(route('public.docs.upload', ['token' => $token]), [
                'required_document_id' => $req->id,
                'account_holder_id'    => $holder->id,
                'file'                 => UploadedFile::fake()->create('novo.pdf', 50, 'application/pdf'),
            ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('public.docs.show', ['token' => $token]));
    }

    public function test_a_refused_upload_after_viewing_a_file_also_returns_to_the_request_page(): void
    {
        [$p, $receipt] = $this->process();
        $p->forceFill(['docs_approved_at' => now()])->save();
        $token = $p->docs_request_token;

        $this->get(route('public.docs.view', ['token' => $token, 'documentId' => $receipt->id]))->assertOk();

        $this->withHeaders($this->inertiaHeaders())
            ->post(route('public.docs.upload', ['token' => $token]), [])
            ->assertRedirect(route('public.docs.show', ['token' => $token]))
            ->assertSessionHasErrors('file');
    }

    public function test_an_inertia_visit_to_a_streamed_file_does_not_redirect_to_itself(): void
    {
        [$p, $receipt] = $this->process();
        $viewUrl = route('public.docs.view', ['token' => $p->docs_request_token, 'documentId' => $receipt->id]);

        // O PDF fica como «anterior», como depois de o abrir noutro separador.
        $this->get($viewUrl)->assertOk();

        // Antes: 302 → Location: o próprio PDF, em ciclo. Agora: visita normal do browser.
        $response = $this->withHeaders($this->inertiaHeaders())->get($viewUrl);
        $response->assertStatus(409);
        $response->assertHeader('X-Inertia-Location', $viewUrl);
    }

    public function test_a_file_rejected_by_validation_after_viewing_a_file_shows_the_error_on_the_request_page(): void
    {
        [$p, $receipt, $holder, $req] = $this->process();
        $token = $p->docs_request_token;

        $this->get(route('public.docs.view', ['token' => $token, 'documentId' => $receipt->id]))->assertOk();

        // Um .txt chumba na validação: o erro tem de voltar à página do pedido, não ao PDF.
        $this->withHeaders($this->inertiaHeaders())
            ->post(route('public.docs.upload', ['token' => $token]), [
                'required_document_id' => $req->id,
                'account_holder_id'    => $holder->id,
                'file'                 => UploadedFile::fake()->create('notas.txt', 5, 'text/plain'),
            ])
            ->assertRedirect(route('public.docs.show', ['token' => $token]))
            ->assertSessionHasErrors('file');
    }

    public function test_the_upload_throttle_after_viewing_a_file_returns_to_the_request_page(): void
    {
        [$p, $receipt] = $this->process();
        $token = $p->docs_request_token;
        $show = route('public.docs.show', ['token' => $token]);

        $this->get(route('public.docs.view', ['token' => $token, 'documentId' => $receipt->id]))->assertOk();

        // 30 por minuto por token; o 31.º leva o aviso do limite.
        for ($i = 0; $i < 30; $i++) {
            $this->withHeaders($this->inertiaHeaders())->post(route('public.docs.upload', ['token' => $token]), []);
        }
        $this->withHeaders($this->inertiaHeaders())
            ->post(route('public.docs.upload', ['token' => $token]), [])
            ->assertRedirect($show)
            ->assertSessionHasErrors(['file' => 'Está a enviar muitos ficheiros seguidos. Aguarde um minuto e carregue os restantes.']);
    }
}
