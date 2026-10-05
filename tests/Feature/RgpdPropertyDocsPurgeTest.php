<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\ProposalRgpdConsent;
use App\Services\PropertyDocumentRequestService;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesPropertyDocsProcesses;
use Tests\TestCase;

/**
 * LF-1460 — os ficheiros dos documentos do imóvel são documentos do processo
 * (`documents`, disco privado), por isso o expurgo da retirada de
 * consentimento alcança-os como aos outros; e o link deixa de os aceitar.
 * Nenhuma tabela nova: as colunas novas de `proposals` são datas, uma flag e
 * um id de utilizador (nada de texto livre a classificar no inventário).
 */
class RgpdPropertyDocsPurgeTest extends TestCase
{
    use MakesPropertyDocsProcesses;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPropertyDocs();
        (new \App\Models\ProposalStatus())->forceFill([
            'slug' => 'funding-rgpd-rejected', 'name' => 'Recusado RGPD', 'business_sector_id' => 2,
        ])->save();
    }

    public function test_withdrawal_purges_the_property_files_and_closes_the_section(): void
    {
        $proposal = $this->makeProcess(stage: 'Banco Selecionado', attributes: ['selected_bank_name' => 'CGD']);
        $proposal->forceFill(['property_docs_requested_at' => now()])->save();
        $slot = FundingRequiredDocument::query()->propertySlots()->first();
        $doc = $this->propertyFile($proposal, $slot);
        $this->assertTrue(Storage::disk('private')->exists($doc->path));

        $consent = ProposalRgpdConsent::where('proposal_id', $proposal->id)->firstOrFail();
        $this->assertSame(
            RgpdConsentWithdrawalService::RESULT_OK,
            RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'))
        );

        $this->assertFalse(Storage::disk('private')->exists($doc->path));
        $purged = Document::find($doc->id);
        $this->assertTrue($purged === null || $purged->purged_at !== null);

        // O link morre (404) e nada volta a entrar, nem pelo lembrete.
        $token = $proposal->docs_request_token;
        if ($token) {
            $this->post(route('public.docs.upload', ['token' => $token]), [
                'required_document_id' => $slot->id,
                'file'                 => UploadedFile::fake()->create('plantas.pdf', 20, 'application/pdf'),
            ])->assertNotFound();
        }
        $this->assertNotNull(PropertyDocumentRequestService::requestRefusal($proposal->fresh()));
        $this->assertSame(0, Document::where('proposal_id', $proposal->id)->whereNull('purged_at')->count());
    }
}
