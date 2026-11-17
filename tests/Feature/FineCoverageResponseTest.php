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
 * LF-1524 — a análise diz ao diálogo de revisão que páginas leu
 * (`coverage`), e o tamanho máximo do PDF vem de FINE_MAX_UPLOAD_MB (era 20 MB
 * fixo; uma FINE de 87 páginas digitalizada a 150 dpi tem ~30 MB).
 */
class FineCoverageResponseTest extends TestCase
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

    private function analyze(array $extra, int $kilobytes = 10)
    {
        $this->mock(FineExtractionService::class, function ($mock) use ($extra) {
            $mock->shouldReceive('extractFromPdf')->andReturn([
                'extracted' => ['prazo_meses' => ['value' => 360, 'raw' => '360']],
                'confidence' => [],
                'mapped' => ['prazo' => ['value' => '30 anos', 'source' => 'prazo_meses', 'confidence' => 0.9]],
                'scenarios' => [],
                'raw_response' => '{}',
                'source' => 'text',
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

        return $this->actingAs($gc)->postJson(route('process.analyze-fine', $proposal->id), [
            'fine' => UploadedFile::fake()->create('fine.pdf', $kilobytes, 'application/pdf'),
        ]);
    }

    public function test_a_partial_read_reaches_the_review_dialog(): void
    {
        $coverage = ['pages_read' => 45, 'pages_total' => 87, 'parts_read' => 1, 'parts' => 3, 'skipped_table_pages' => []];

        $this->analyze(['coverage' => $coverage])
            ->assertOk()
            ->assertJsonPath('coverage.pages_read', 45)
            ->assertJsonPath('coverage.pages_total', 87);
    }

    public function test_an_old_result_without_coverage_says_nothing(): void
    {
        $this->analyze([])->assertOk()->assertJsonPath('coverage', null);
    }

    public function test_a_30_mb_fine_is_accepted_by_default(): void
    {
        $this->analyze([], 30 * 1024)->assertOk()->assertJsonPath('success', true);
    }

    public function test_the_upload_limit_comes_from_config_and_says_its_size(): void
    {
        config(['services.fine.max_upload_mb' => 25]);

        $this->analyze([], 30 * 1024)
            ->assertStatus(422)
            ->assertJsonPath('errors.fine.0', 'A FINE não pode exceder 25 MB.');
    }
}
