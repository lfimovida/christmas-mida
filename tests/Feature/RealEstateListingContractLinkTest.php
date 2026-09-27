<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\RealEstateListingContractRequest;
use App\Models\RealEstateProcess;
use App\Models\User;
use App\Services\DocumentStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * O contrato de angariação pedido ao proprietário por link (Ricardo,
 * 22/09/2026) — a segunda coisa que ele nos devolve, agora pela mesma via que
 * o RGPD já usava.
 *
 * O que estes testes protegem, acima de tudo, é a fronteira entre RECEBIDO e
 * REGISTADO. O proprietário envia; nada acontece ao processo. O consultor
 * valida; aí sim. Um teste que só verificasse que o ficheiro chega passaria na
 * mesma se o processo andasse sozinho — que é exactamente o que não pode
 * acontecer.
 */
class RealEstateListingContractLinkTest extends TestCase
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
        Storage::fake('public');

        $this->consultant = $this->userWithRole('Consultant');
        $this->process = $this->makeProcess($this->consultant, ['stage' => 'Angariação do Imóvel']);
        $this->signRgpd($this->process);
    }

    private function terms(array $overrides = []): array
    {
        return array_merge([
            'listing_contract_type' => 'exclusivo',
            'listing_commission_pct' => 5,
            'listing_contract_starts_at' => '2026-09-22',
            'listing_contract_ends_at' => '2027-03-22',
        ], $overrides);
    }

    private function draft(): UploadedFile
    {
        return UploadedFile::fake()->create('contrato-preparado.pdf', 40, 'application/pdf');
    }

    /** Asks by link, carrying the prepared contract unless told otherwise. */
    private function sendLink(array $overrides = [], bool $withDraft = true): \Illuminate\Testing\TestResponse
    {
        $payload = $this->terms($overrides);
        if ($withDraft) {
            $payload['draft'] = $this->draft();
        }

        return $this->actingAs($this->consultant)->post(
            route('real-estate.process.request-contract', ['id' => $this->process->id]),
            $payload
        );
    }

    private function saveContract(array $files = [], array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->consultant)->post(
            route('real-estate.process.save-contract', ['id' => $this->process->id]),
            $this->terms($overrides) + $files
        );
    }

    /** A process whose owner has been asked for the RGPD but has not signed. */
    private function unsignedProcess(): RealEstateProcess
    {
        $process = $this->makeProcess($this->consultant, ['stage' => 'Consentimento RGPD']);
        $process->rgpdConsents()->create([
            'consultant_id' => $process->assigned_user_id,
            'client_email' => $process->owner_email,
            'client_name' => $process->owner_name,
            'sent_at' => now(),
        ]);

        return $process->fresh();
    }

    private function signThroughThePublicPage(RealEstateProcess $process): void
    {
        $consent = $process->rgpdConsents()->latest('id')->first();

        $this->post(route('public.real-estate-rgpd.accept', ['token' => $consent->token]), [
            'name' => 'Maria Proprietária',
            'email' => $process->owner_email,
            'nif' => '123456789',
            'phone' => '912345678',
            'terms_accepted' => 'on',
        ])->assertSessionHasNoErrors();
    }

    public function test_the_consultant_sends_the_link_and_the_terms_are_saved_with_it(): void
    {
        $this->sendLink()->assertSessionHasNoErrors();

        $request = RealEstateListingContractRequest::activeFor($this->process->fresh());

        $this->assertNotNull($request);
        $this->assertNotNull($request->sent_at);
        $this->assertSame(64, strlen($request->token));

        // As condições têm de estar gravadas ANTES de o email sair: é isso que
        // a página pública mostra ao proprietário.
        $this->assertSame('exclusivo', $this->process->fresh()->listing_contract_type);
        $this->assertSame('5.00', (string) $this->process->fresh()->listing_commission_pct);
    }

    public function test_the_link_is_not_sent_when_the_owner_has_no_email(): void
    {
        $this->process->update(['owner_email' => null]);

        $this->sendLink()->assertSessionHasErrors('contract_request');

        $this->assertNull(RealEstateListingContractRequest::activeFor($this->process->fresh()));
    }

    public function test_the_owner_uploads_but_the_process_does_not_move(): void
    {
        $this->sendLink();
        $request = RealEstateListingContractRequest::activeFor($this->process->fresh());

        $this->post(
            route('public.real-estate-listing-contract.upload', ['token' => $request->token]),
            ['file' => UploadedFile::fake()->create('contrato.pdf', 40, 'application/pdf')]
        )->assertSessionHasNoErrors();

        $request->refresh();
        $process = $this->process->fresh();

        $this->assertNotNull($request->document_id, 'o ficheiro do proprietário tem de ficar preso ao pedido');
        $this->assertNotNull($request->uploaded_at);
        $this->assertTrue($request->awaitsValidation());

        // A fronteira: recebido não é registado.
        $this->assertNull($process->listing_contract_document_id);
        $this->assertFalse($process->hasListingContract());
        $this->assertSame('Angariação do Imóvel', $process->stage);
        $this->assertNotNull($process->gateBlockReason());
    }

    public function test_validating_registers_the_contract_and_the_process_advances(): void
    {
        $this->sendLink();
        $request = RealEstateListingContractRequest::activeFor($this->process->fresh());
        $this->post(
            route('public.real-estate-listing-contract.upload', ['token' => $request->token]),
            ['file' => UploadedFile::fake()->create('contrato.pdf', 40, 'application/pdf')]
        );

        $this->actingAs($this->consultant)->post(
            route('real-estate.process.validate-contract', ['id' => $this->process->id])
        )->assertSessionHasNoErrors();

        $process = $this->process->fresh();
        $request->refresh();

        $this->assertSame($request->document_id, $process->listing_contract_document_id);
        $this->assertTrue($process->hasListingContract());
        $this->assertNull($process->gateBlockReason());
        $this->assertNotNull($request->validated_at);

        // O RGPD já estava assinado, por isso validar fecha o portão e o
        // automatismo leva o processo para a requisição de documentos.
        $this->assertSame('Requisição de Documentos do Imóvel', $process->stage);

        // The owner has no account: the detail says the file came from him
        // and who validated it, instead of «carregado por —».
        $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn ($page) => $page
                ->where('process.contract.document.from_owner', true)
                ->where('process.contract.registered_by', $this->consultant->name));
    }

    public function test_there_is_nothing_to_validate_before_the_owner_uploads(): void
    {
        $this->sendLink();

        $this->actingAs($this->consultant)->post(
            route('real-estate.process.validate-contract', ['id' => $this->process->id])
        )->assertSessionHasErrors('contract_request');

        $this->assertNull($this->process->fresh()->listing_contract_document_id);
    }

    public function test_a_validated_link_stops_accepting_uploads_and_shows_nothing(): void
    {
        $this->sendLink();
        $request = RealEstateListingContractRequest::activeFor($this->process->fresh());
        $this->post(
            route('public.real-estate-listing-contract.upload', ['token' => $request->token]),
            ['file' => UploadedFile::fake()->create('contrato.pdf', 40, 'application/pdf')]
        );
        $this->actingAs($this->consultant)->post(
            route('real-estate.process.validate-contract', ['id' => $this->process->id])
        );

        // O link do email continua a existir na caixa do proprietário; o que
        // não pode é continuar a servir.
        $this->post(
            route('public.real-estate-listing-contract.upload', ['token' => $request->token]),
            ['file' => UploadedFile::fake()->create('outro.pdf', 40, 'application/pdf')]
        )->assertNotFound();

        // E a página fechada não pode devolver os dados do proprietário: quem
        // tiver o link encaminhado não fica a saber quem ele é nem o que tem.
        $this->get(route('public.real-estate-listing-contract.show', ['token' => $request->token]))
            ->assertInertia(fn ($page) => $page
                ->where('state', 'expired')
                ->where('clientName', null)
                ->where('propertyLabel', null)
                ->where('terms', null));
    }

    public function test_the_owner_can_replace_the_file_while_it_is_not_validated(): void
    {
        $this->sendLink();
        $request = RealEstateListingContractRequest::activeFor($this->process->fresh());

        $this->post(
            route('public.real-estate-listing-contract.upload', ['token' => $request->token]),
            ['file' => UploadedFile::fake()->create('errado.pdf', 40, 'application/pdf')]
        );
        $first = $request->fresh()->document_id;

        $this->post(
            route('public.real-estate-listing-contract.upload', ['token' => $request->token]),
            ['file' => UploadedFile::fake()->create('certo.pdf', 40, 'application/pdf')]
        )->assertSessionHasNoErrors();

        $request->refresh();
        $this->assertNotSame($first, $request->document_id);
        $this->assertSame('certo.pdf', $request->document->name);

        // O enganado não fica no disco nem na tabela: só há um ficheiro por
        // pedido, senão acumulavam-se PDFs do proprietário no disco privado.
        $this->assertNull(Document::find($first));
    }

    public function test_an_executable_is_not_accepted_as_a_contract(): void
    {
        $this->sendLink();
        $request = RealEstateListingContractRequest::activeFor($this->process->fresh());

        $this->post(
            route('public.real-estate-listing-contract.upload', ['token' => $request->token]),
            ['file' => UploadedFile::fake()->create('contrato.exe', 40, 'application/x-msdownload')]
        )->assertSessionHasErrors('file');

        $this->assertNull($request->fresh()->document_id);

        // E o que ele consegue mesmo produzir continua a passar — uma regra
        // que recusasse tudo passaria a asserção de cima e partia a funcionalidade.
        $this->post(
            route('public.real-estate-listing-contract.upload', ['token' => $request->token]),
            ['file' => UploadedFile::fake()->image('contrato.jpg')]
        )->assertSessionHasNoErrors();

        $this->assertNotNull($request->fresh()->document_id);
    }

    public function test_a_stranger_cannot_validate_the_contract(): void
    {
        $this->sendLink();
        $request = RealEstateListingContractRequest::activeFor($this->process->fresh());
        $this->post(
            route('public.real-estate-listing-contract.upload', ['token' => $request->token]),
            ['file' => UploadedFile::fake()->create('contrato.pdf', 40, 'application/pdf')]
        );

        $stranger = $this->userWithRole('Consultant');

        $this->actingAs($stranger)->post(
            route('real-estate.process.validate-contract', ['id' => $this->process->id])
        )->assertNotFound();

        $this->assertNull($this->process->fresh()->listing_contract_document_id);
    }

    // ---------------------------------------------------------------------
    // The prepared contract, and what must be true for the link to go out.
    // Every refusal has its positive twin: a rule that refused everything
    // would pass the refusal assertions and break the feature.
    // ---------------------------------------------------------------------

    public function test_the_link_is_refused_before_the_owner_consents(): void
    {
        $this->process = $this->unsignedProcess();

        $this->sendLink()->assertSessionHasErrors('contract_request');

        $this->assertNull(RealEstateListingContractRequest::activeFor($this->process->fresh()));
        // Refused before anything is written: no prepared contract stored for
        // an owner who has not consented yet.
        $this->assertNull($this->process->fresh()->listing_contract_draft_document_id);
    }

    public function test_the_link_is_refused_without_a_prepared_contract(): void
    {
        $this->sendLink([], withDraft: false)->assertSessionHasErrors('contract_request');

        $this->assertNull(RealEstateListingContractRequest::activeFor($this->process->fresh()));
    }

    public function test_the_link_is_refused_without_the_contract_type(): void
    {
        $this->sendLink(['listing_contract_type' => ''])->assertSessionHasErrors('listing_contract_type');

        $this->assertNull(RealEstateListingContractRequest::activeFor($this->process->fresh()));
    }

    public function test_the_paper_route_needs_none_of_it(): void
    {
        // No RGPD signed digitally, no prepared contract: whoever has both on
        // paper must still be able to register what already happened.
        $this->process = $this->unsignedProcess();

        $this->saveContract(['file' => UploadedFile::fake()->create('assinado.pdf', 40, 'application/pdf')])
            ->assertSessionHasNoErrors();

        $process = $this->process->fresh();
        $this->assertTrue($process->hasListingContract());
        $this->assertNotNull($process->listing_contract_registered_at);
    }

    public function test_saving_terms_and_a_draft_does_not_register_a_contract(): void
    {
        $this->process = $this->unsignedProcess();

        $this->saveContract(['draft' => $this->draft()])->assertSessionHasNoErrors();

        $process = $this->process->fresh();
        $this->assertNotNull($process->listing_contract_draft_document_id);
        $this->assertFalse($process->hasListingContract());
        // The old code stamped «registado em X por Y» here, on a contract that
        // did not exist.
        $this->assertNull($process->listing_contract_registered_at);
        $this->assertNull($process->listing_contract_registered_by);
        $this->assertSame('Consentimento RGPD', $process->stage);
    }

    public function test_signing_the_rgpd_with_everything_ready_sends_the_contract_by_itself(): void
    {
        $this->process = $this->unsignedProcess();
        $this->saveContract(['draft' => $this->draft()]);
        $this->assertNull(RealEstateListingContractRequest::activeFor($this->process->fresh()));

        $this->signThroughThePublicPage($this->process);

        $request = RealEstateListingContractRequest::activeFor($this->process->fresh());
        $this->assertNotNull($request, 'the signature is the moment the contract can be asked for');
        $this->assertNotNull($request->sent_at);
        $this->assertSame('Angariação do Imóvel', $this->process->fresh()->stage);
    }

    public function test_signing_the_rgpd_with_something_missing_waits_and_says_what(): void
    {
        $this->process = $this->unsignedProcess();
        $this->saveContract(); // terms, no prepared contract

        $this->signThroughThePublicPage($this->process);

        $this->assertNull(RealEstateListingContractRequest::activeFor($this->process->fresh()));

        $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn ($page) => $page->where(
                'process.contract.request_block_reason',
                'Falta carregar o contrato preparado — é o documento que o proprietário vai descarregar e assinar.'
            ));
    }

    public function test_completing_what_was_missing_sends_it_at_that_moment(): void
    {
        $this->saveContract(); // RGPD signed in setUp, terms but no draft
        $this->assertNull(RealEstateListingContractRequest::activeFor($this->process->fresh()));

        $this->saveContract(['draft' => $this->draft()])->assertSessionHasNoErrors();

        $this->assertNotNull(RealEstateListingContractRequest::activeFor($this->process->fresh()));
    }

    public function test_the_draft_and_the_signed_contract_together_never_ask_by_link(): void
    {
        $this->saveContract([
            'draft' => $this->draft(),
            'file' => UploadedFile::fake()->create('assinado.pdf', 40, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $this->assertTrue($this->process->fresh()->hasListingContract());
        $this->assertSame(0, RealEstateListingContractRequest::count(), 'a registered contract must not be asked for again');
    }

    public function test_before_the_consent_the_detail_does_not_talk_about_the_contract(): void
    {
        $this->process = $this->unsignedProcess();

        $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn ($page) => $page->where('process.contract.request_block_reason', null));
    }

    public function test_the_owner_downloads_the_prepared_contract_through_the_link(): void
    {
        $this->sendLink();
        $request = RealEstateListingContractRequest::activeFor($this->process->fresh());

        $this->get(route('public.real-estate-listing-contract.show', ['token' => $request->token]))
            ->assertInertia(fn ($page) => $page->where('hasDocument', true));

        $this->get(route('public.real-estate-listing-contract.document', ['token' => $request->token]))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_a_closed_link_no_longer_serves_the_contract(): void
    {
        $this->sendLink();
        $request = RealEstateListingContractRequest::activeFor($this->process->fresh());
        $this->post(
            route('public.real-estate-listing-contract.upload', ['token' => $request->token]),
            ['file' => UploadedFile::fake()->create('contrato.pdf', 40, 'application/pdf')]
        );
        $this->actingAs($this->consultant)->post(route('real-estate.process.validate-contract', ['id' => $this->process->id]));

        $this->get(route('public.real-estate-listing-contract.document', ['token' => $request->token]))
            ->assertNotFound();
    }

    /**
     * Inside «Angariação do Imóvel» the ball changes hands three times, and
     * the page must follow it: the consultant prepares, the owner signs and
     * returns, the consultant validates. It used to say «Proprietário» the
     * whole time — while the reminders card beside it said the opposite.
     */
    public function test_the_pending_side_follows_the_contract_within_angariacao(): void
    {
        // setUp: RGPD signed, stage Angariação, nothing asked yet.
        $this->assertSame('C', $this->process->fresh()->effectivePendingSide());

        $this->sendLink();
        $this->assertSame('Proprietário', $this->process->fresh()->effectivePendingSide());

        $request = RealEstateListingContractRequest::activeFor($this->process->fresh());
        $this->post(
            route('public.real-estate-listing-contract.upload', ['token' => $request->token]),
            ['file' => UploadedFile::fake()->create('contrato.pdf', 40, 'application/pdf')]
        );
        $this->assertSame('C', $this->process->fresh()->effectivePendingSide());

        // And the detail page shows the same thing it computes.
        $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn ($page) => $page->where('process.pending_side', 'C'));
    }

    public function test_a_side_pinned_by_hand_still_wins_in_angariacao(): void
    {
        $this->process->update(['pending_side' => 'LF', 'pending_side_manual' => true]);

        $this->assertSame('LF', $this->process->fresh()->effectivePendingSide());
    }

    // ---------------------------------------------------------------------
    // The terms a contract cannot go out without (Ricardo, 23/09/2026): an
    // empty «Guardar» used to save «exclusivo» because the radio came ticked,
    // and the type alone was enough to ask the owner for a contract with no
    // fee and no duration.
    // ---------------------------------------------------------------------

    public function test_an_empty_save_is_refused_and_chooses_nothing(): void
    {
        $this->actingAs($this->consultant)->post(
            route('real-estate.process.save-contract', ['id' => $this->process->id]),
            []
        )->assertSessionHasErrors('contract');

        $this->assertNull($this->process->fresh()->listing_contract_type);
    }

    public function test_agreed_terms_can_be_saved_without_the_type(): void
    {
        $this->saveContract([], ['listing_contract_type' => '', 'listing_contract_starts_at' => '', 'listing_contract_ends_at' => ''])
            ->assertSessionHasNoErrors();

        $process = $this->process->fresh();
        $this->assertNull($process->listing_contract_type, 'an unchosen type must stay unchosen');
        $this->assertSame(5.0, (float) $process->listing_commission_pct);
    }

    public function test_the_link_is_refused_without_the_fee_or_the_duration(): void
    {
        $this->sendLink(['listing_commission_pct' => '', 'listing_contract_starts_at' => '', 'listing_contract_ends_at' => ''])
            ->assertSessionHasErrors(['listing_commission_pct', 'listing_contract_starts_at', 'listing_contract_ends_at']);

        $this->assertNull(RealEstateListingContractRequest::activeFor($this->process->fresh()));
    }

    public function test_a_signed_contract_is_not_registered_without_all_the_terms(): void
    {
        $this->saveContract(
            ['file' => UploadedFile::fake()->create('assinado.pdf', 40, 'application/pdf')],
            ['listing_commission_pct' => '']
        )->assertSessionHasErrors('listing_commission_pct');

        $this->assertFalse($this->process->fresh()->hasListingContract());
    }

    public function test_the_automatic_request_waits_for_the_full_terms_and_names_them(): void
    {
        $this->saveContract(['draft' => $this->draft()], ['listing_contract_type' => '', 'listing_contract_ends_at' => ''])
            ->assertSessionHasNoErrors();

        $this->assertNull(RealEstateListingContractRequest::activeFor($this->process->fresh()));

        $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn ($page) => $page->where(
                'process.contract.request_block_reason',
                'Faltam condições do contrato: o tipo (exclusivo ou aberto) e a data de fim.'
            ));
    }
}
