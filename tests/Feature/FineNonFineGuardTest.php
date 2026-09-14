<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\FineExtraction;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Fine\FineExtractionService;
use App\Services\Fine\FineFieldMapper;
use App\Services\Mida\Contracts\MidaProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100211 (S1) — stress test de 10/09: um PDF que não é uma FINE (bank_fines 3,
 * processo 215) foi analisado 3 vezes, voltou 3 vezes como SUCESSO com todos os
 * campos vazios, e o diálogo oferecia «Aplicar e submeter FINE». Sem nenhum dos
 * números de uma FINE (montante, prazo, taxas, prestação) a análise falha com
 * uma mensagem que diz o que se passa.
 */
class FineNonFineGuardTest extends TestCase
{
    use RefreshDatabase;

    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->cleanup) as $path) {
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }
        parent::tearDown();
    }

    private function stubPdftotext(): void
    {
        $dir = sys_get_temp_dir() . '/fine-s1-' . uniqid();
        mkdir($dir, 0700, true);
        $stub = $dir . '/pdftotext';
        file_put_contents($stub, "#!/bin/bash\necho 'Contrato de arrendamento — Cláusula 1.ª'\n");
        chmod($stub, 0755);
        config(['services.fine.pdftotext_bin' => $stub]);
        $this->cleanup = array_merge($this->cleanup, [$dir, $stub]);
    }

    private function service(array $fields): FineExtractionService
    {
        $provider = new class(json_encode(['fields' => $fields])) implements MidaProvider {
            public function __construct(private string $reply) {}

            public function chat(array $messages, array $tools = []): array
            {
                return ['content' => $this->reply, 'tool_calls' => [], 'finish_reason' => 'stop', 'prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];
            }

            public function name(): string
            {
                return 'fake';
            }
        };

        return new FineExtractionService($provider, new FineFieldMapper());
    }

    private function pdf(): string
    {
        $this->stubPdftotext();
        $pdf = sys_get_temp_dir() . '/fine-s1-' . uniqid() . '.pdf';
        file_put_contents($pdf, '%PDF-1.4 dummy');
        $this->cleanup[] = $pdf;

        return $pdf;
    }

    public static function notAFine(): array
    {
        return [
            'everything null' => [[
                'mutuante_nome' => ['value' => null, 'confidence' => 0],
                'cenarios' => [['tipo_cenario' => ['value' => null, 'confidence' => 0], 'montante_credito' => ['value' => null, 'confidence' => 0]]],
            ]],
            'only a bank name and costs' => [[
                'mutuante_nome' => ['value' => 'Banco BPI, S.A.', 'confidence' => 0.9],
                'cenarios' => [['despesas_escritura' => ['value' => 450, 'confidence' => 0.5]]],
            ]],
            'empty object' => [[]],
            // Revisão P-5: marcadores nos campos-chave não são números de uma FINE.
            'placeholders in the key fields' => [[
                'mutuante_nome' => ['value' => 'Banco BPI, S.A.', 'confidence' => 0.9],
                'cenarios' => [[
                    'montante_credito' => ['value' => 'n/d', 'confidence' => 0.5],
                    'prazo_meses' => ['value' => '-', 'confidence' => 0.5],
                    'tan' => ['value' => 'não aplicável', 'confidence' => 0.5],
                    'taxa_fixa_taxa' => ['value' => 0, 'confidence' => 0.5],
                    'spread' => ['value' => '0,00 %', 'confidence' => 0.5],
                    'prestacao' => ['value' => '0', 'confidence' => 0.5],
                ]],
            ]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notAFine')]
    public function test_an_extraction_without_any_key_fine_field_fails(array $fields): void
    {
        try {
            $this->service($fields)->extractFromPdf($this->pdf());
            $this->fail('um PDF sem montante, prazo, taxas nem prestação não é uma FINE');
        } catch (RuntimeException $e) {
            $this->assertSame(FineExtractionService::NOT_A_FINE_MESSAGE, $e->getMessage());
            $this->assertStringStartsWith('Este PDF não parece uma FINE', $e->getMessage());
        }
    }

    public function test_one_key_field_in_any_scenario_is_enough(): void
    {
        $result = $this->service([
            'mutuante_nome' => ['value' => 'CGD', 'confidence' => 1],
            'cenarios' => [
                ['tipo_cenario' => ['value' => 'mista', 'confidence' => 1]],
                ['tipo_cenario' => ['value' => 'fixa', 'confidence' => 1], 'prestacao' => ['value' => 812.4, 'confidence' => 1]],
            ],
        ])->extractFromPdf($this->pdf());

        $this->assertCount(2, $result['scenarios']);
    }

    /**
     * Revisão L-15: uma FINE verdadeira cujos números o mapper recusa não é
     * «não parece uma FINE» — os campos ficam vazios para a GC.
     */
    public function test_a_fine_whose_key_values_do_not_parse_is_still_a_fine(): void
    {
        $result = $this->service([
            'mutuante_nome' => ['value' => 'Banco BPI, S.A.', 'confidence' => 1],
            'cenarios' => [[
                'tipo_cenario' => ['value' => 'mista', 'confidence' => 1],
                'montante_credito' => ['value' => '200,000', 'confidence' => 1],
                'prazo_meses' => ['value' => '30 anos (300 meses)', 'confidence' => 1],
            ]],
        ])->extractFromPdf($this->pdf());

        $extracted = $result['scenarios'][0]['extracted'];
        $this->assertNull($extracted['montante_credito']['value']);
        $this->assertSame('200,000', $extracted['montante_credito']['raw']);
        $this->assertNull($extracted['prazo_meses']['value']);
    }

    public function test_the_analyze_endpoint_returns_the_message_and_keeps_nothing(): void
    {
        foreach (['CreditTeamManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        config(['services.fine.enabled' => true]);
        Storage::fake('private');
        $this->stubPdftotext();
        $this->app->instance(FineExtractionService::class, $this->service(['mutuante_nome' => ['value' => null, 'confidence' => 0]]));

        $status = new ProposalStatus();
        $status->forceFill(['slug' => 'funding-pending-validation-s1', 'name' => 'Pendente', 'business_sector_id' => 2])->save();
        $gc = User::factory()->create();
        $gc->assignRole('CreditTeamManager');
        $creator = User::factory()->create();
        $creator->assignRole('Consultant');
        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => $creator->id,
            'credit_manager_id' => $gc->id,
            'stage' => 'Novo',
            'priority' => 'media',
        ]);

        $this->actingAs($gc)
            ->post(route('process.analyze-fine', $proposal->id), ['fine' => UploadedFile::fake()->create('arrendamento.pdf', 10, 'application/pdf')])
            ->assertStatus(422)
            ->assertJson(['success' => false, 'message' => FineExtractionService::NOT_A_FINE_MESSAGE]);

        $extraction = FineExtraction::where('proposal_id', $proposal->id)->latest('id')->first();
        $this->assertSame('failed', $extraction->status);
        $this->assertNull($extraction->stored_path);
        $this->assertSame([], Storage::disk('private')->allFiles('fines/' . $proposal->id));
    }
}
