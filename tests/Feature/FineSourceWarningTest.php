<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Fine\FineExtractionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100447 — o diálogo de revisão da FINE avisa quando o texto veio de OCR ou
 * de imagens. A análise devolve `source` (text|ocr|vision) e `ocr_low_quality`;
 * nada disto se grava nem entra no prompt.
 */
class FineSourceWarningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        config(['services.fine.enabled' => true]);
        Storage::fake('private');
    }

    private function analyze(array $extra)
    {
        $this->mock(FineExtractionService::class, function ($mock) use ($extra) {
            $mock->shouldReceive('extractFromPdf')->andReturn([
                'extracted' => ['prazo_meses' => ['value' => 360, 'raw' => '360']],
                'confidence' => [],
                'mapped' => ['prazo' => ['value' => '30 anos', 'source' => 'prazo_meses', 'confidence' => 0.9]],
                'scenarios' => [],
                'raw_response' => '{}',
            ] + $extra);
        });

        $gc = User::factory()->create();
        $gc->assignRole('CreditTeamManager');
        $creator = User::factory()->create();
        $creator->assignRole('Consultant');
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first() ?? tap(new ProposalStatus(), fn ($s) => $s->forceFill([
            'slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2,
        ])->save());
        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $status->id, 'creator_id' => $creator->id,
            'credit_manager_id' => $gc->id, 'stage' => 'Novo', 'priority' => 'media',
        ]);

        return $this->actingAs($gc)->post(route('process.analyze-fine', $proposal->id), [
            'fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'),
        ]);
    }

    public function test_an_ocr_extraction_tells_the_dialog_where_the_text_came_from(): void
    {
        $this->analyze(['source' => 'ocr', 'ocr_low_quality' => true])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('source', 'ocr')
            ->assertJsonPath('ocr_low_quality', true);
    }

    public function test_a_text_extraction_reports_text_and_no_low_quality(): void
    {
        $this->analyze(['source' => 'text'])
            ->assertOk()
            ->assertJsonPath('source', 'text')
            ->assertJsonPath('ocr_low_quality', false);
    }

    public function test_an_old_result_without_source_defaults_to_text(): void
    {
        $this->analyze([])->assertOk()->assertJsonPath('source', 'text');
    }
}
