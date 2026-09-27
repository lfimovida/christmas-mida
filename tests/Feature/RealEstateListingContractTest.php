<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\House;
use App\Models\RealEstateProcess;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-1166 F2 — contrato de angariação: registo (exclusivo|aberto, início,
 * fim, comissão) + upload do PDF assinado via `documents`, com quem/quando,
 * no disco privado e servido só a quem vê o processo.
 */
class RealEstateListingContractTest extends TestCase
{
    use RefreshDatabase;
    use MakesRealEstateProcesses;

    private User $consultant;
    private RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Storage::fake('private');
        $this->consultant = $this->userWithRole('Consultant', $this->userWithRole('TeamDirector'));
        $this->process = $this->makeProcess($this->consultant);
    }

    private function upload(User $user, array $override = [])
    {
        return $this->actingAs($user)
            ->from(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->post(route('real-estate.process.save-contract', ['id' => $this->process->id]), $override + [
                'listing_contract_type' => 'exclusivo',
                'listing_contract_starts_at' => '2026-09-01',
                'listing_contract_ends_at' => '2027-03-01',
                'listing_commission_pct' => '5',
                'file' => UploadedFile::fake()->create('contrato-assinado.pdf', 120, 'application/pdf'),
            ]);
    }

    public function test_the_signed_pdf_is_stored_privately_and_linked_to_the_process(): void
    {
        $this->upload($this->consultant)->assertSessionHasNoErrors();

        $fresh = $this->process->fresh();
        $this->assertSame('exclusivo', $fresh->listing_contract_type);
        $this->assertSame('2026-09-01', $fresh->listing_contract_starts_at->toDateString());
        $this->assertSame('2027-03-01', $fresh->listing_contract_ends_at->toDateString());
        $this->assertSame(5.0, (float) $fresh->listing_commission_pct);
        $this->assertSame($this->consultant->id, $fresh->listing_contract_registered_by);
        $this->assertNotNull($fresh->listing_contract_registered_at);
        $this->assertTrue($fresh->hasListingContract());
        $this->assertNull($fresh->gateBlockReason() ? null : 'x');

        $doc = Document::find($fresh->listing_contract_document_id);
        $this->assertNotNull($doc);
        $this->assertSame($fresh->id, $doc->real_estate_process_id);
        $this->assertSame($this->consultant->id, $doc->created_by);
        $this->assertSame('listing_contract', $doc->document_type);
        $this->assertSame('contrato-assinado.pdf', $doc->name);
        $this->assertFalse((bool) $doc->is_public);
        Storage::disk('private')->assertExists($doc->path);
        $this->assertStringStartsWith('real-estate-processes/' . $fresh->id . '/contract/', $doc->path);
    }

    public function test_only_pdf_and_a_type_are_accepted(): void
    {
        $this->upload($this->consultant, [
            'file' => UploadedFile::fake()->image('contrato.png'),
        ])->assertSessionHasErrors(['file']);

        $this->upload($this->consultant, ['listing_contract_type' => 'misto'])->assertSessionHasErrors(['listing_contract_type']);
        $this->upload($this->consultant, ['listing_contract_ends_at' => '2026-01-01'])->assertSessionHasErrors(['listing_contract_ends_at']);

        $this->assertNull($this->process->fresh()->listing_contract_document_id);
        $this->assertSame(0, Document::count());
    }

    /**
     * The signed PDF is no longer required to save: the terms (and the
     * prepared contract) are saved first on the link route, before any signed
     * copy exists. What the PDF still decides is whether a contract is
     * REGISTERED — saving without it must not register anything, nor stamp
     * «registado em X por Y» on a contract that does not exist.
     */
    public function test_only_the_signed_pdf_registers_the_contract_and_later_edits_keep_it(): void
    {
        $this->upload($this->consultant, ['file' => null])->assertSessionHasNoErrors();
        $fresh = $this->process->fresh();
        $this->assertFalse($fresh->hasListingContract());
        $this->assertNull($fresh->listing_contract_registered_at);

        $this->upload($this->consultant)->assertSessionHasNoErrors();
        $first = $this->process->fresh()->listing_contract_document_id;

        // Mudar o tipo sem novo ficheiro mantém o PDF.
        $this->upload($this->consultant, ['listing_contract_type' => 'aberto', 'file' => null])->assertSessionHasNoErrors();
        $fresh = $this->process->fresh();
        $this->assertSame('aberto', $fresh->listing_contract_type);
        $this->assertSame($first, $fresh->listing_contract_document_id);

        // Um novo PDF substitui o anterior — só há um contrato válido.
        $this->upload($this->consultant)->assertSessionHasNoErrors();
        $fresh = $this->process->fresh();
        $this->assertNotSame($first, $fresh->listing_contract_document_id);
        $this->assertNull(Document::find($first));
        $this->assertSame(1, Document::count());
    }

    public function test_the_contract_pdf_is_served_only_to_whoever_sees_the_process(): void
    {
        $this->upload($this->consultant);
        $docId = $this->process->fresh()->listing_contract_document_id;

        $this->actingAs($this->consultant)->get(route('documents.view', ['id' => $docId]))->assertOk();
        $this->actingAs(User::find($this->consultant->supervisor_id))->get(route('documents.view', ['id' => $docId]))->assertOk();
        $this->actingAs($this->userWithRole('RealEstateManager'))->get(route('documents.view', ['id' => $docId]))->assertOk();

        $this->actingAs($this->userWithRole('Consultant'))->get(route('documents.view', ['id' => $docId]))->assertForbidden();
        $this->actingAs($this->userWithRole('Trainee'))->get(route('documents.view', ['id' => $docId]))->assertForbidden();
    }

    /**
     * H1 da revisão: com house_id o contrato entrava no ramo dos documentos do
     * IMÓVEL e ficava legível por qualquer agente imobiliário / marketing, e
     * listado (apagável) na página do imóvel em Gestão de Imóveis.
     */
    public function test_the_contract_is_not_a_house_document(): void
    {
        $this->upload($this->consultant);
        $docId = $this->process->fresh()->listing_contract_document_id;
        $this->assertNull(Document::find($docId)->house_id);

        // (AdministrativeCoordinator e OperationsDirector não entram aqui: são
        // administradores de TODOS os documentos no DocumentsController, com
        // ou sem house_id — regra anterior a este módulo, igual para o crédito.)
        foreach (['RealEstateAgent', 'MarketingDirector'] as $role) {
            $outsider = $this->userWithRole($role);
            $this->actingAs($outsider)->get(route('documents.view', ['id' => $docId]))->assertForbidden();
            $this->actingAs($outsider)->get(route('documents.download', ['id' => $docId]))->assertForbidden();
        }

        // O agente DONO da casa (LF-100348: um agente só abre as suas casas).
        $agent = $this->userWithRole('RealEstateAgent');
        House::whereKey($this->process->house_id)->update(['agent_id' => $agent->id]);
        $this->actingAs($agent)->get(route('admin.houses.edit', ['id' => $this->process->house_id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('house.documents', fn ($docs) => ! collect($docs)->pluck('id')->contains($docId)));
    }

    public function test_a_replaced_contract_id_answers_404_not_500(): void
    {
        $this->upload($this->consultant);
        $first = $this->process->fresh()->listing_contract_document_id;
        $this->upload($this->consultant);

        $this->actingAs($this->consultant)->get(route('documents.view', ['id' => $first]))->assertNotFound();
        $this->actingAs($this->consultant)->get(route('documents.download', ['id' => $first]))->assertNotFound();
    }

    public function test_the_detail_carries_the_badge_and_the_document(): void
    {
        $this->upload($this->consultant);

        $this->actingAs($this->consultant)->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->assertInertia(fn ($page) => $page
                ->where('process.contract.type', 'exclusivo')
                ->where('process.contract.type_label', 'Exclusivo')
                ->where('process.contract.complete', true)
                ->where('process.contract.registered_by', $this->consultant->name)
                ->where('process.contract.document.name', 'contrato-assinado.pdf')
                ->where('process.contract.document.uploaded_by', $this->consultant->name));

        $this->actingAs($this->consultant)->get(route('real-estate.process.stage', ['stage' => 'Novo']))
            ->assertInertia(fn ($page) => $page->where('processes.0.contractType', 'exclusivo'));
    }

    public function test_a_stranger_cannot_upload_a_contract(): void
    {
        $this->upload($this->userWithRole('Consultant'))->assertNotFound();
        $this->upload($this->userWithRole('OperationsDirector'))->assertForbidden();
    }
}
