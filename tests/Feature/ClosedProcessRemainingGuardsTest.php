<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BankFine;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LF-100480 (resto da LF-100472, achados do creditqa de 02/10): quatro guardas
 * que a campanha QA mostrou abertas. Cada teste tem a sua âncora (o caso legítimo
 * continua a funcionar), para a guarda não valer por recusar tudo.
 *
 *  - token RGPD substituído (email do titular alterado) deixa de responder;
 *  - `docs/finalizar` não aprova sem o Cartão de Cidadão (frente e verso) de cada titular;
 *  - o upload público só aceita slots do tipo de financiamento do processo e
 *    exige o titular nos slots por titular;
 *  - a FINE de um banco que não está no Mapa não é servida ao cliente.
 */
class ClosedProcessRemainingGuardsTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');
    }

    // ——— Fixtures ———

    private function makeProcess(string $stage, string $financingType = 'Crédito Pessoal', int $holders = 2, array $attrs = []): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2])->save();
        }

        $proposal = Proposal::create($attrs + [
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->creditManager->id,
            'stage'              => $stage,
            'priority'           => 'media',
            'docs_request_token' => Str::random(64),
            'docs_request_sent_at' => now()->subDays(2),
            'number'             => 'LF100480.' . Str::random(5),
        ]);

        $details = FundingProposal::create([
            'proposal_id' => $proposal->id, 'financing_type' => $financingType, 'requested_capital' => 100000,
        ]);

        for ($i = 0; $i < $holders; $i++) {
            $holder = (new AccountHolder())->forceFill([
                'funding_proposal_id' => $details->id,
                'name'                => $i === 0 ? 'João Silva' : 'Maria Santos',
                'email'               => $i === 0 ? 'joao@teste.pt' : 'maria@teste.pt',
                'phone_number'        => '912345678',
                'first_holder'        => $i === 0,
            ]);
            $holder->save();
            (new ProposalRgpdConsent())->forceFill([
                'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
                'client_email' => $holder->email, 'client_name' => $holder->name,
                'token' => Str::random(48), 'sent_at' => now()->subDays(3), 'signed_at' => now()->subDays(2),
            ])->save();
        }

        return $proposal->fresh();
    }

    private function holders(Proposal $proposal)
    {
        $proposal->loadProposalDetails();

        return $proposal->proposalDetails->accountHolders()->orderByDesc('first_holder')->orderBy('id')->get();
    }

    private function slotUpload(Proposal $proposal, FundingRequiredDocument $req, ?AccountHolder $holder, ?string $side = null): void
    {
        (new Document())->forceFill([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder?->id,
            'funding_required_document_id' => $req->id, 'name' => $req->title . '.pdf',
            'path' => 'proposals/' . $proposal->id . '/req/' . uniqid() . '.pdf',
            'document_type' => 'funding_required', 'document_side' => $side,
            'is_sensitive' => true, 'encrypted' => true, 'submitted_at' => now(),
            'review_status' => 'approved', 'reviewed_at' => now(),
        ])->save();
    }

    /** Todos os slots obrigatórios preenchidos e aprovados, CC frente+verso de cada titular. */
    private function completeApprovedDocs(Proposal $proposal): void
    {
        $holders = $this->holders($proposal);
        foreach (FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')->where('is_required', true)->get() as $req) {
            if ($req->isCcSlot()) {
                foreach ($holders as $holder) {
                    $this->slotUpload($proposal, $req, $holder, 'front');
                    $this->slotUpload($proposal, $req, $holder, 'back');
                }
            } elseif ($req->is_per_holder) {
                foreach ($holders as $holder) {
                    $this->slotUpload($proposal, $req, $holder);
                }
            } else {
                $this->slotUpload($proposal, $req, null);
            }
        }
    }

    private function transport(): ArrayTransport
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        return $transport;
    }

    // ——— Item 2 · token RGPD substituído ———

    public function test_a_superseded_rgpd_token_stops_answering_and_the_new_one_works(): void
    {
        $proposal = $this->makeProcess('RGPD enviado', 'Crédito Pessoal', 1);
        $holder = $this->holders($proposal)->first();
        $consent = ProposalRgpdConsent::where('proposal_id', $proposal->id)->firstOrFail();
        $consent->forceFill(['signed_at' => null])->save();

        // âncora: o token vivo mostra o formulário
        $this->get(route('public.rgpd.show', ['token' => $consent->token]))->assertOk();

        // O titular muda de email / o pedido é reenviado: a linha antiga fica substituída
        // (ProcessManagementController, edição do titular) e nasce uma nova com outro token.
        $consent->forceFill(['superseded_at' => now()])->save();
        $new = (new ProposalRgpdConsent())->forceFill([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
            'client_email' => 'novo.email@teste.pt', 'client_name' => $holder->name,
            'token' => Str::random(48), 'sent_at' => now(),
        ]);
        $new->save();

        $this->get(route('public.rgpd.show', ['token' => $consent->token]))->assertNotFound();
        $this->post(route('public.rgpd.accept', ['token' => $consent->token]), [])->assertNotFound();
        $this->post(route('public.rgpd.reject', ['token' => $consent->token]), [])->assertNotFound();
        $this->post(route('public.rgpd.whatsapp', ['token' => $consent->token]), [])->assertNotFound();

        $this->get(route('public.rgpd.show', ['token' => $new->token]))->assertOk();
    }

    public function test_a_signed_consent_keeps_answering_even_if_marked_superseded(): void
    {
        // Só se substituem pedidos por assinar: um consentimento já dado (e a sua
        // retirada) nunca fica inalcançável.
        $proposal = $this->makeProcess('Documentos requisitados', 'Crédito Pessoal', 1);
        $consent = ProposalRgpdConsent::where('proposal_id', $proposal->id)->firstOrFail();
        $consent->forceFill(['superseded_at' => now()])->save();

        $this->get(route('public.rgpd.show', ['token' => $consent->token]))->assertOk();
    }

    // ——— Item 3 · docs/finalizar sem Cartão de Cidadão ———

    public function test_finalize_refuses_to_approve_without_the_cc_of_every_holder(): void
    {
        $proposal = $this->makeProcess('Documentos em validação', 'Crédito Pessoal', 2, ['docs_submitted_at' => now()->subDay()]);
        $this->completeApprovedDocs($proposal);
        $second = $this->holders($proposal)->last();
        // falta a frente do CC do 2.º titular
        Document::where('account_holder_id', $second->id)->where('document_side', 'front')->delete();
        $this->transport()->flush();

        $res = $this->actingAs($this->creditManager)->post("/processos/{$proposal->id}/docs/finalizar");

        $res->assertSessionHasErrors('docs_validate');
        $this->assertStringContainsString('Cartão de Cidadão', (string) session('errors')->first('docs_validate'));
        $fresh = $proposal->fresh();
        $this->assertSame('Documentos em validação', $fresh->stage);
        $this->assertNull($fresh->docs_approved_at);
        $this->assertCount(0, $this->transport()->messages(), 'saiu «Documentação validada» sem o CC');
    }

    public function test_finalize_still_approves_when_every_holder_has_the_cc(): void
    {
        $proposal = $this->makeProcess('Documentos em validação', 'Crédito Pessoal', 2, ['docs_submitted_at' => now()->subDay()]);
        $this->completeApprovedDocs($proposal);

        $this->actingAs($this->creditManager)->post("/processos/{$proposal->id}/docs/finalizar")->assertSessionHasNoErrors();

        $this->assertNotNull($proposal->fresh()->docs_approved_at);
        $this->assertSame('Documentos Aprovados', $proposal->fresh()->stage);
    }

    // ——— Item 4 · slot de outro tipo / por titular sem titular ———

    private function publicUpload(Proposal $proposal, FundingRequiredDocument $req, ?int $holderId, ?string $side = null)
    {
        return $this->post("/publico/docs/{$proposal->docs_request_token}/upload", [
            'required_document_id' => $req->id,
            'account_holder_id'    => $holderId,
            'cc_side'              => $side,
            'file'                 => UploadedFile::fake()->create('doc.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json']);
    }

    public function test_public_upload_refuses_a_slot_of_another_financing_type(): void
    {
        Storage::fake('private');
        $proposal = $this->makeProcess('Documentos requisitados', 'Crédito Pessoal', 1);
        $holder = $this->holders($proposal)->first();
        $own = FundingRequiredDocument::forType('Crédito Pessoal')->where('is_per_holder', true)->where('kind', '!=', FundingRequiredDocument::KIND_PROPERTY)->firstOrFail();
        $ownIds = FundingRequiredDocument::forType('Crédito Pessoal')->pluck('id');
        $foreign = FundingRequiredDocument::where('financing_type', '!=', 'Crédito Pessoal')->whereNotIn('id', $ownIds)
            ->where('kind', '!=', FundingRequiredDocument::KIND_PROPERTY)->firstOrFail();

        // âncora: o slot do próprio tipo aceita
        $this->publicUpload($proposal, $own, $holder->id)->assertRedirect()->assertSessionHasNoErrors();
        $before = Document::where('proposal_id', $proposal->id)->count();

        $this->publicUpload($proposal, $foreign, $holder->id)->assertStatus(422);
        $this->assertSame($before, Document::where('proposal_id', $proposal->id)->count(), 'ficheiro arquivado num slot de outro tipo');
    }

    public function test_public_upload_refuses_a_per_holder_slot_without_the_holder(): void
    {
        Storage::fake('private');
        $proposal = $this->makeProcess('Documentos requisitados', 'Crédito Pessoal', 1);
        $cc = FundingRequiredDocument::forType('Crédito Pessoal')->ccSlot()->firstOrFail();
        $before = Document::where('proposal_id', $proposal->id)->count();

        $this->publicUpload($proposal, $cc, null, 'front')->assertStatus(422);
        $this->assertSame($before, Document::where('proposal_id', $proposal->id)->count());
    }

    // ——— Item 5 · FINE de um banco que o Mapa não oferece ———

    private function makeBankChoice(): Proposal
    {
        $proposal = $this->makeProcess('Simulação de Bancos Enviada', 'Nova Aquisição', 1, [
            'rgpd_consent_flow_exempt' => true,
            'bank_choice_token' => 'lf100480-' . Str::random(48),
            'bank_choice_sent_at' => now(),
            'bank_choice_scenario_index' => 0,
        ]);
        foreach (['CGD', 'BPI'] as $bank) {
            FundingSimulationMap::create([
                'proposal_id' => $proposal->id, 'scenario_index' => 0, 'scenario_name' => 'Cenário 1',
                'bank_name' => $bank, 'prestacao' => '350,00€', 'duracao' => '30',
                'seguro_vida' => '40,00€', 'multirriscos' => '20,00€',
            ]);
        }

        return $proposal->fresh();
    }

    private function fine(Proposal $proposal, string $bank): BankFine
    {
        $path = "fines/{$proposal->id}/" . Str::slug($bank) . '.pdf';
        Storage::disk('private')->put($path, '%PDF-1.4 ' . $bank);

        return BankFine::create(['proposal_id' => $proposal->id, 'bank_name' => $bank, 'path' => $path]);
    }

    public function test_the_client_is_served_only_the_fines_of_banks_in_the_map(): void
    {
        Storage::fake('private');
        $proposal = $this->makeBankChoice();
        $cgd = $this->fine($proposal, 'CGD');
        $outside = $this->fine($proposal, 'Santander'); // não é coluna do Mapa
        $token = $proposal->bank_choice_token;

        $this->get("/publico/escolha/{$token}/fine/{$cgd->id}")->assertOk();
        $this->get("/publico/escolha/{$token}/fine/{$outside->id}")->assertNotFound();

        // Se o GC acrescenta o banco ao Mapa, passa a ser oferta e a FINE é servida.
        FundingSimulationMap::create([
            'proposal_id' => $proposal->id, 'scenario_index' => 0, 'scenario_name' => 'Cenário 1',
            'bank_name' => 'Santander', 'prestacao' => '340,00€', 'duracao' => '30',
            'seguro_vida' => '40,00€', 'multirriscos' => '20,00€',
        ]);
        $this->get("/publico/escolha/{$token}/fine/{$outside->id}")->assertOk();
    }
}
