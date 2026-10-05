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
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * O portão RGPD, pelo HTTP — o que não tinha uma única linha de cobertura.
 *
 * O bug: "zero linhas em proposal_rgpd_consents" era lido como "ninguém está
 * pendente" (Proposal::pendingRgpdHolderNames / isManagedByOnlineDocsFlow),
 * enquanto rgpdFullyAccepted() lia o mesmo input como "não aceite". Os dois
 * defaults opostos no mesmo model eram o bug.
 *
 * E esse estado é alcançável sem exceção nenhuma:
 * ProposalRgpdConsent::dispatchForProposal() devolve false e não cria nada
 * quando a proposta fica sem proposalDetails ou sem titulares, e os três
 * chamadores descartavam o retorno dentro de catch (\Throwable) silenciosos.
 *
 * Resultado: um processo sem um único consentimento comportava-se, para toda a
 * vida, como um processo "legacy" anterior ao fluxo — o staff avançava-o até
 * «Escriturado» e a página PÚBLICA aceitava CC, recibos e extratos do cliente
 * sem qualquer RGPD registado.
 *
 * A distinção legacy-vs-partido passa a ser explícita:
 * proposals.rgpd_consent_flow_exempt (backfill único na migração
 * 2026_08_30_090000). Ausência de linhas só abre o portão quando essa coluna
 * diz que o processo antecede o fluxo.
 */
class RgpdConsentGateTest extends TestCase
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

        $this->creditManager = User::factory()->create(['is_interno' => true]);
        $this->creditManager->assignRole('CreditManager');
    }

    // ——— Fixtures ———

    private function statusId(): int
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        return $status->id;
    }

    /**
     * Um processo de financiamento com dois titulares e um link público de
     * documentos vivo. `$consents` controla o ponto do bug: false = nenhuma
     * linha em proposal_rgpd_consents (o estado que dispatchForProposal()
     * produz ao devolver false).
     */
    private function makeProcess(
        string $stage = 'Documentos requisitados',
        bool $consents = true,
        bool $legacyExempt = false
    ): Proposal {
        $proposal = Proposal::create([
            'business_sector_id'       => 2,
            'proposal_status_id'       => $this->statusId(),
            'creator_id'               => $this->creditManager->id,
            'stage'                    => $stage,
            'priority'                 => 'media',
            'number'                   => 'TST-' . uniqid(),
            'docs_request_token'       => Str::random(64),
            'docs_request_sent_at'     => now()->subDay(),
            'rgpd_consent_flow_exempt' => $legacyExempt,
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        foreach ([['João Silva', 'joao@teste.pt', true], ['Maria Santos', 'maria@teste.pt', false]] as [$name, $email, $first]) {
            (new AccountHolder())->forceFill([
                'funding_proposal_id' => $details->id,
                'name'                => $name,
                'email'               => $email,
                'phone_number'        => '912345678',
                'first_holder'        => $first,
            ])->save();
        }

        if ($consents) {
            foreach ($details->accountHolders()->get() as $holder) {
                (new ProposalRgpdConsent())->forceFill([
                    'proposal_id'       => $proposal->id,
                    'account_holder_id' => $holder->id,
                    'client_email'      => $holder->email,
                    'client_name'       => $holder->name,
                    'token'             => Str::random(48),
                    'sent_at'           => now()->subDays(2),
                    'signed_at'         => now()->subDay(),
                ])->save();
            }
        }

        return $proposal->fresh();
    }

    private function firstRequirement(): FundingRequiredDocument
    {
        return FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->where('is_required', true)->orderBy('order')->firstOrFail();
    }

    private function holders(Proposal $proposal)
    {
        $proposal->loadProposalDetails();

        return $proposal->proposalDetails->accountHolders()
            ->orderByDesc('first_holder')->orderBy('id')->get();
    }

    // ——— ① O portão do staff (avanço de etapa) ———

    /**
     * O caminho central do bug: sem uma única linha de consentimento, o portão
     * abria e o processo avançava. «RGPD Submetido» é usado por não estar nem na
     * lista de bypass (Novo / RGPD enviado / Cancelado / Descontinuado) nem
     * entre as etapas auto-geridas.
     */
    public function test_a_process_with_zero_consents_cannot_be_advanced_past_the_gate(): void
    {
        $proposal = $this->makeProcess('RGPD enviado', consents: false);

        $this->actingAs($this->creditManager)
            ->patch(route('process.update-stage', ['id' => $proposal->id]), [
                'stage' => 'RGPD Submetido',
            ])
            ->assertSessionHasErrors('stage');

        $this->assertSame(
            'RGPD enviado',
            Proposal::find($proposal->id)->stage,
            'um processo sem qualquer consentimento RGPD avançou de etapa'
        );
    }

    /** O fim da linha do mesmo buraco: escriturar sem RGPD nenhum. */
    public function test_a_process_with_zero_consents_cannot_be_marked_escriturado(): void
    {
        $proposal = $this->makeProcess('Documentos Aprovados', consents: false);

        $this->actingAs($this->creditManager)
            ->patch(route('process.update-stage', ['id' => $proposal->id]), [
                'stage' => 'Escriturado',
            ])
            ->assertSessionHasErrors('stage');

        $this->assertSame('Documentos Aprovados', Proposal::find($proposal->id)->stage);
    }

    /** A regressão que interessa evitar: o processo genuinamente antigo passa. */
    public function test_a_genuine_legacy_process_still_advances(): void
    {
        $proposal = $this->makeProcess('RGPD enviado', consents: false, legacyExempt: true);

        $this->actingAs($this->creditManager)
            ->patch(route('process.update-stage', ['id' => $proposal->id]), [
                'stage' => 'RGPD Submetido',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('RGPD Submetido', Proposal::find($proposal->id)->stage);
    }

    /**
     * O latch não pode sobreviver à entrada no fluxo: um processo legacy
     * movido para «RGPD enviado» ganha um consentimento real — a partir daí é
     * gerido pelo fluxo e os portões (o público incluído) voltam a aplicar-se
     * enquanto o consentimento não for assinado. Sem isto,
     * documentsBlockedByPendingRgpd() curto-circuitava para sempre no exempt.
     */
    public function test_entering_the_flow_clears_the_legacy_exemption(): void
    {
        $proposal = $this->makeProcess('Novo', consents: false, legacyExempt: true);

        $this->actingAs($this->creditManager)
            ->patch(route('process.update-stage', ['id' => $proposal->id]), [
                'stage' => 'RGPD enviado',
            ])
            ->assertSessionHasNoErrors();

        $proposal = Proposal::find($proposal->id);
        $this->assertSame('RGPD enviado', $proposal->stage);
        // One consent per titular, not one per process: the LF-100147 dispatch
        // covers every holder, and the fixture has two.
        $this->assertSame(2, $proposal->proposalRgpdConsents()->count());
        foreach ($this->holders($proposal) as $holder) {
            $this->assertNotNull(
                $proposal->proposalRgpdConsents()->where('account_holder_id', $holder->id)->first(),
                "titular {$holder->name} ficou sem pedido de RGPD"
            );
        }
        $this->assertFalse($proposal->rgpd_consent_flow_exempt, 'exemption must clear when a consent is created');
        $this->assertTrue(
            $proposal->documentsBlockedByPendingRgpd(),
            'with a pending (unsigned) consent the public docs gate must apply again'
        );
    }

    /** E um processo com todos os consentimentos assinados continua a passar. */
    public function test_a_fully_signed_process_still_advances(): void
    {
        $proposal = $this->makeProcess('RGPD enviado', consents: true);

        $this->actingAs($this->creditManager)
            ->patch(route('process.update-stage', ['id' => $proposal->id]), [
                'stage' => 'RGPD Submetido',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('RGPD Submetido', Proposal::find($proposal->id)->stage);
    }

    // ——— ① O portão público (upload do cliente) ———

    /**
     * O lado mais grave: a rota é PÚBLICA (só o token) e aceitava o cartão de
     * cidadão, os recibos de vencimento e os extratos bancários do cliente sem
     * consentimento nenhum registado.
     */
    public function test_the_public_upload_refuses_a_process_with_zero_consents(): void
    {
        $proposal = $this->makeProcess('Documentos requisitados', consents: false);

        $this->post(route('public.docs.upload', ['token' => $proposal->docs_request_token]), [
            'required_document_id' => $this->firstRequirement()->id,
            'account_holder_id'    => $this->holders($proposal)[0]->id,
            'file'                 => UploadedFile::fake()->create('recibo.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors('file');

        $this->assertSame(
            0,
            Document::where('proposal_id', $proposal->id)->count(),
            'a página pública guardou um documento num processo sem qualquer RGPD'
        );
    }

    /** Mesma rota, processo verdadeiramente legacy: tem de continuar a aceitar. */
    public function test_the_public_upload_still_works_for_a_genuine_legacy_process(): void
    {
        $proposal = $this->makeProcess('Documentos requisitados', consents: false, legacyExempt: true);

        $this->post(route('public.docs.upload', ['token' => $proposal->docs_request_token]), [
            'required_document_id' => $this->firstRequirement()->id,
            'account_holder_id'    => $this->holders($proposal)[0]->id,
            'file'                 => UploadedFile::fake()->create('recibo.pdf', 10, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, Document::where('proposal_id', $proposal->id)->count());
    }

    /**
     * E a submissão final também não passa sem consentimentos — pelo motivo
     * CERTO. A mensagem é verificada de propósito: submit() também exige o
     * Cartão de Cidadão de cada titular, pelo que um simples "tem erros" passava
     * na mesma com o código antigo, pelo motivo errado.
     */
    public function test_the_public_submit_refuses_a_process_with_zero_consents(): void
    {
        $proposal = $this->makeProcess('Documentos requisitados', consents: false);

        $response = $this->post(route('public.docs.submit', ['token' => $proposal->docs_request_token]));
        $response->assertSessionHasErrors('submit');

        $message = (string) session('errors')->first('submit');
        $this->assertStringContainsString(
            'RGPD',
            $message,
            'a submissão foi recusada, mas não pelo portão RGPD: ' . $message
        );
        $this->assertNull(Proposal::find($proposal->id)->docs_submitted_at);
    }

    /**
     * A discordância entre os dois defaults, medida diretamente: com o mesmo
     * input, rgpdFullyAccepted() sempre disse "não aceite" e
     * pendingRgpdHolderNames() dizia "ninguém pendente".
     */
    public function test_the_two_model_methods_agree_on_a_process_with_zero_consents(): void
    {
        $proposal = $this->makeProcess('Documentos requisitados', consents: false);

        $this->assertFalse($proposal->rgpdFullyAccepted());
        $this->assertNotSame(
            [],
            $proposal->pendingRgpdHolderNames(),
            'pendingRgpdHolderNames() ainda abre onde rgpdFullyAccepted() fecha'
        );
        $this->assertTrue($proposal->documentsBlockedByPendingRgpd());
    }

    // ——— ③ account_holder_id sem scope na rota pública ———

    /**
     * `exists:account_holders,id` não é um scope: aceitava o id de um titular de
     * OUTRA proposta, e FundingDocumentRequestService::storeUploadedDocument()
     * gravava-o tal e qual em documents.account_holder_id. viewDocument() da
     * página pública autoriza documentos POR TITULAR — logo o ficheiro passava a
     * ser servido ao cliente do outro processo.
     */
    public function test_the_public_upload_rejects_an_account_holder_of_another_proposal(): void
    {
        $proposal = $this->makeProcess('Documentos requisitados');
        $other    = $this->makeProcess('Documentos requisitados');
        $foreign  = $this->holders($other)[0];

        $this->post(route('public.docs.upload', ['token' => $proposal->docs_request_token]), [
            'required_document_id' => $this->firstRequirement()->id,
            'account_holder_id'    => $foreign->id,
            'file'                 => UploadedFile::fake()->create('recibo.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors('account_holder_id');

        $this->assertSame(
            0,
            Document::where('account_holder_id', $foreign->id)->count(),
            'um documento foi arquivado no titular de outro processo'
        );
        $this->assertSame(0, Document::where('proposal_id', $proposal->id)->count());
    }

    /** O caminho normal continua aberto: titular do próprio processo. */
    public function test_the_public_upload_accepts_an_account_holder_of_this_proposal(): void
    {
        $proposal = $this->makeProcess('Documentos requisitados');
        $holder   = $this->holders($proposal)[1];

        $this->post(route('public.docs.upload', ['token' => $proposal->docs_request_token]), [
            'required_document_id' => $this->firstRequirement()->id,
            'account_holder_id'    => $holder->id,
            'file'                 => UploadedFile::fake()->create('recibo.pdf', 10, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, Document::where('account_holder_id', $holder->id)->count());
    }

    /** E um documento comum (sem titular) continua a poder ser carregado. */
    public function test_the_public_upload_still_accepts_a_shared_document(): void
    {
        $proposal = $this->makeProcess('Documentos requisitados');

        // LF-100480: um slot por titular (o CC, por exemplo) exige o titular; o comum não.
        $shared = FundingRequiredDocument::create([
            'financing_type' => 'Crédito Pessoal', 'title' => 'Comprovativo comum', 'order' => 99,
            'is_required' => false, 'is_per_holder' => false,
        ]);

        $this->post(route('public.docs.upload', ['token' => $proposal->docs_request_token]), [
            'required_document_id' => $shared->id,
            'file'                 => UploadedFile::fake()->create('extrato.pdf', 10, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, Document::where('proposal_id', $proposal->id)->count());
    }
}
