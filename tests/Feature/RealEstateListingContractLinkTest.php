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

    private function sendLink(array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->consultant)->post(
            route('real-estate.process.request-contract', ['id' => $this->process->id]),
            array_merge([
                'listing_contract_type' => 'exclusivo',
                'listing_commission_pct' => 5,
                'listing_contract_starts_at' => '2026-09-22',
                'listing_contract_ends_at' => '2027-03-22',
            ], $overrides)
        );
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

        $this->sendLink()->assertSessionHasErrors('owner_email');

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
}
