<?php

namespace Tests\Feature;

use App\Http\Controllers\DocumentUploadController;
use App\Models\Document;
use App\Models\FundingRequiredDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\MakesPropertyDocsProcesses;
use Tests\TestCase;

/**
 * LF-1934 (1) — validação do Francisco (18/11, GC 5112): na página dos
 * documentos do crédito, um .txt mostrava a regra técnica «O campo "file"
 * deve ser um ficheiro do tipo: pdf, jpg, jpeg, png.». Passa a ser a frase da
 * página do proprietário.
 */
class DocsUploadTypeMessageTest extends TestCase
{
    use MakesPropertyDocsProcesses;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPropertyDocs();
    }

    public function test_a_text_file_gets_the_client_sentence_on_the_credit_documents_page(): void
    {
        $proposal = $this->makeProcess(stage: 'Documentos requisitados', attributes: [
            'docs_submitted_at' => null, 'docs_approved_at' => null,
        ]);
        $slot = FundingRequiredDocument::forType('Nova Aquisição')->where('is_per_holder', true)->firstOrFail();
        $holderId = $proposal->proposalDetails()->first()->accountHolders()->value('id');

        $response = $this->post(route('public.docs.upload', ['token' => $proposal->docs_request_token]), [
            'required_document_id' => $slot->id,
            'account_holder_id' => $holderId,
            'file' => UploadedFile::fake()->create('notas.txt', 2, 'text/plain'),
        ]);

        $response->assertSessionHasErrors(['file' => 'O documento tem de ser um PDF ou uma fotografia (JPG ou PNG).']);
        $this->assertStringNotContainsString('"file"', json_encode(session('errors')->get('file'), JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, Document::where('proposal_id', $proposal->id)->count());
    }

    public function test_the_sentence_is_the_owner_pages_one(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/RealEstatePropertyDocsController.php'));

        $this->assertStringContainsString("'file.mimes' => '".DocumentUploadController::FILE_TYPE_MESSAGE."'", $source);
    }
}
