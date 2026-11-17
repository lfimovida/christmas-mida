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
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100551 — o link público do pedido de documentos (docs_request_token) de
 * um processo fechado (Escriturado, Cancelado, Descontinuado) já não mostra a
 * página com os titulares nem serve os ficheiros que o cliente enviou — o
 * Cartão de Cidadão incluído —, nem deixa apagá-los. Uma etapa aberta para lá
 * da fase documental continua a abrir; «Recusado RGPD» continua a ser 404.
 */
class PublicDocsClosedLinkTest extends TestCase
{
    use RefreshDatabase;

    private const CLOSED = ['Cancelado', 'Descontinuado', 'Escriturado'];

    /** Etapas abertas em que o cliente ainda precisa do link (ver o card). */
    private const OPEN = ['Documentos requisitados', 'Documentos em validação', 'Documentos Aprovados', 'Banco Selecionado'];

    /** Tudo o que a página de um processo aberto leva do processo (show()). */
    private const PROCESS_PROPS = [
        'financingType', 'awaitingRgpd', 'awaitingRgpdHolders', 'isSubmitted', 'isApproved', 'analysisClosed',
        'rejectionPending', 'canSubmit', 'hasPending', 'ccMissing', 'submittedAtFormatted', 'approvedAtFormatted',
        'advancedByTeam', 'rejectionNote', 'rejectedAtFormatted', 'firstHolder', 'hasSecondHolder', 'holderCount',
        'holderNouns', 'requiredDocuments', 'propertyRequest',
    ];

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

    /**
     * Um titular com RGPD assinado, link emitido, um recibo carregado num
     * espaço do pedido e o CC dado na criação. Devolve [processo, recibo, CC].
     *
     * @return array{0: Proposal, 1: Document, 2: Document}
     */
    private function process(string $stage): array
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2])->save();
        }
        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $status->id, 'creator_id' => $this->gc->id,
            'credit_manager_id' => $this->gc->id, 'stage' => $stage, 'priority' => 'media',
            'number' => 'C-' . Str::random(6),
            'docs_request_token' => Str::random(64), 'docs_request_sent_at' => now()->subDay(),
        ]);
        $details = FundingProposal::create([
            'proposal_id' => $proposal->id, 'financing_type' => 'Nova Aquisição', 'requested_capital' => 100000,
        ]);
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id, 'name' => 'Joana Fechada', 'email' => 'joana.fechada@invalid.example',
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
        $cc = Document::create([
            'name' => 'cc.pdf', 'path' => 'qa/' . uniqid() . '.pdf', 'size' => 10,
            'account_holder_id' => $holder->id, 'document_type' => 'cc', 'identity_document_type' => 'cc',
            'is_sensitive' => true, 'encrypted' => false,
        ]);
        foreach ([$receipt, $cc] as $doc) {
            Storage::disk('private')->put($doc->path, '%PDF-1.4 Joana Fechada NIF 245678913');
        }

        return [$proposal->fresh(), $receipt, $cc];
    }

    private function viewDoc(Proposal $p, Document $d)
    {
        return $this->get(route('public.docs.view', ['token' => $p->docs_request_token, 'documentId' => $d->id]));
    }

    public function test_a_closed_process_page_says_so_and_carries_nothing_of_the_process(): void
    {
        foreach (self::CLOSED as $stage) {
            [$p] = $this->process($stage);

            $response = $this->get(route('public.docs.show', ['token' => $p->docs_request_token]));
            $response->assertOk();
            $page = $response->viewData('page');
            $this->assertSame('Public/DocumentsRequest', $page['component']);
            // Só o estado — nem titulares, nem lista, nem ligações para os ficheiros.
            $props = $page['props'];
            $this->assertTrue($props['linkUnavailable']);
            foreach (self::PROCESS_PROPS as $key) {
                $this->assertArrayNotHasKey($key, $props, "Em '{$stage}' a página levou '{$key}'.");
            }
            $this->assertStringNotContainsString('Joana Fechada', $response->getContent(), "Em '{$stage}'.");
            $this->assertStringNotContainsString('/ver/', $response->getContent(), "Em '{$stage}'.");
        }
    }

    public function test_a_closed_process_serves_no_document_not_even_the_cc(): void
    {
        foreach (self::CLOSED as $stage) {
            [$p, $receipt, $cc] = $this->process($stage);

            $this->viewDoc($p, $receipt)->assertNotFound();
            $this->viewDoc($p, $cc)->assertNotFound();
        }
    }

    public function test_the_same_link_served_the_files_while_the_process_was_open(): void
    {
        // Âncora: o mesmo processo, o mesmo URL — só a etapa muda.
        [$p, $receipt, $cc] = $this->process('Documentos em validação');
        $this->viewDoc($p, $receipt)->assertOk();
        $this->viewDoc($p, $cc)->assertOk();

        $p->forceFill(['stage' => 'Cancelado'])->save();
        $this->viewDoc($p, $receipt)->assertNotFound();
        $this->viewDoc($p, $cc)->assertNotFound();
    }

    public function test_a_closed_process_does_not_let_the_old_link_delete_files(): void
    {
        foreach (self::CLOSED as $stage) {
            [$p, $receipt, $cc] = $this->process($stage);

            foreach ([$receipt, $cc] as $doc) {
                $this->delete(route('public.docs.delete', ['token' => $p->docs_request_token]), ['document_id' => $doc->id])
                    ->assertSessionHasErrors('file');
                $this->assertNotNull(Document::find($doc->id), "Em '{$stage}' o ficheiro {$doc->name} foi apagado.");
                Storage::disk('private')->assertExists($doc->path);
            }
        }
    }

    public function test_open_stages_keep_the_page_and_the_files(): void
    {
        foreach (self::OPEN as $stage) {
            [$p, $receipt, $cc] = $this->process($stage);

            $response = $this->get(route('public.docs.show', ['token' => $p->docs_request_token]));
            $response->assertOk();
            $props = $response->viewData('page')['props'];
            $this->assertArrayNotHasKey('linkUnavailable', $props, "Em '{$stage}'.");
            // A lista de cima não é vazia de sentido: são os props desta página.
            foreach (self::PROCESS_PROPS as $key) {
                $this->assertArrayHasKey($key, $props, "Em '{$stage}' falta '{$key}'.");
            }
            $this->assertSame('Joana Fechada', $props['firstHolder']['name'], "Em '{$stage}'.");
            $this->viewDoc($p, $receipt)->assertOk();
            $this->viewDoc($p, $cc)->assertOk();
        }
    }

    public function test_an_open_process_still_lets_the_client_remove_his_own_upload(): void
    {
        [$p, $receipt] = $this->process('Documentos requisitados');

        $this->delete(route('public.docs.delete', ['token' => $p->docs_request_token]), ['document_id' => $receipt->id])
            ->assertSessionHasNoErrors();
        $this->assertNull(Document::find($receipt->id));
    }

    /**
     * LF-100724 — o disco recusa apagar: o documento fica (e o ficheiro), e o
     * cliente lê que não saiu, em vez de um «apagado» falso.
     */
    public function test_a_refused_file_delete_tells_the_client_instead_of_claiming_success(): void
    {
        [$p, $receipt] = $this->process('Documentos requisitados');

        $refuses = \Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class)->shouldIgnoreMissing();
        $refuses->shouldReceive('exists')->with($receipt->path)->andReturn(true);
        $refuses->shouldReceive('delete')->with($receipt->path)->andReturn(false);
        Storage::set('private', $refuses);

        $this->delete(route('public.docs.delete', ['token' => $p->docs_request_token]), ['document_id' => $receipt->id])
            ->assertSessionHasErrors('file');
        $this->assertNotNull(Document::find($receipt->id));
    }

    public function test_recusado_rgpd_stays_a_404(): void
    {
        [$p, $receipt, $cc] = $this->process('Recusado RGPD');

        $this->get(route('public.docs.show', ['token' => $p->docs_request_token]))->assertNotFound();
        $this->viewDoc($p, $receipt)->assertNotFound();
        $this->viewDoc($p, $cc)->assertNotFound();
    }
}
