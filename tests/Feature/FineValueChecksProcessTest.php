<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Fine\FineExtractionService;
use App\Services\Fine\FineFieldMapper;
use App\Services\Mida\Contracts\MidaProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100212 — a análise da FINE confere o montante com o pedido no processo
 * (o mesmo valor que semeia «Valor do empréstimo» no mapa): muito diferente,
 * a célula vem com «Rever» e o motivo. Corre a extração verdadeira (só o
 * modelo e o pdftotext são falsos), por isso prova o caminho todo:
 * controller → FineExtractionService::finish → FineFieldMapper.
 */
class FineValueChecksProcessTest extends TestCase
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

        $dir = sys_get_temp_dir() . '/fine_checks_' . uniqid();
        mkdir($dir);
        file_put_contents($dir . '/text.txt', str_repeat('Ficha de Informação Normalizada Europeia. Montante do empréstimo 200.000,00 EUR. TAN 2,85%. ', 20));
        $stub = $dir . '/pdftotext.sh';
        file_put_contents($stub, "#!/bin/bash\ncat " . escapeshellarg($dir . '/text.txt') . "\n");
        chmod($stub, 0755);
        config(['services.fine.pdftotext_bin' => $stub]);

        $this->content = [
            'tipo_cenario' => ['value' => 'mista', 'confidence' => 1],
            'montante_credito' => ['value' => 200000, 'confidence' => 1],
            'prazo_meses' => ['value' => 360, 'confidence' => 1],
            'taxa_fixa_meses' => ['value' => 24, 'confidence' => 1],
            'taxa_fixa_taxa' => ['value' => 2.85, 'confidence' => 1],
            'tan' => ['value' => 2.85, 'confidence' => 1],
            'spread' => ['value' => 0.7, 'confidence' => 1],
            'prestacao' => ['value' => 827.11, 'confidence' => 1],
        ];
    }

    /** O cenário que o modelo falso devolve (cada teste pode mudá-lo). */
    private array $content = [];

    private function bindService(): void
    {
        $content = json_encode(['fields' => ['cenarios' => [$this->content]]]);
        $provider = new class($content) implements MidaProvider {
            public function __construct(private string $content)
            {
            }

            public function chat(array $messages, array $tools = []): array
            {
                return ['content' => $this->content, 'tool_calls' => [], 'finish_reason' => 'stop',
                    'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
            }

            public function name(): string
            {
                return 'fake';
            }
        };
        $this->app->instance(FineExtractionService::class, new FineExtractionService($provider, new FineFieldMapper()));
    }

    private function analyze(?float $loanCapital, ?float $requested = null, ?string $financingType = null)
    {
        $this->bindService();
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
        if ($loanCapital !== null || $requested !== null) {
            FundingProposal::create([
                'proposal_id' => $proposal->id,
                'requested_capital' => $requested ?? $loanCapital,
                'loan_capital' => $loanCapital,
                'financing_type' => $financingType,
            ]);
        }

        return $this->actingAs($gc)->post(route('process.analyze-fine', $proposal->id), [
            'fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'),
        ]);
    }

    /** LF-1596 — o aviso, em pt-PT: 4 dígitos sem grupo, 5+ com espaço duro. */
    private static function note(int $fine, int $process): string
    {
        $f = fn (int $n) => (strlen((string) $n) >= 5 ? number_format($n, 0, '', "\u{00A0}") : (string) $n) . "\u{00A0}€";

        return 'O montante da FINE (' . $f($fine) . ') difere do montante do processo (' . $f($process) . '). Confirme qual está correto.';
    }

    public function test_any_difference_from_the_process_amount_warns_even_a_small_one(): void
    {
        // 200 000 vs 210 000 está dentro dos 30 % antigos: agora avisa também.
        $response = $this->analyze(210000)->assertOk();
        $this->assertSame([self::note(200000, 210000)], $response->json('scenarios.0.mapped.valorEmprestimo.notes'));
    }

    public function test_equal_amounts_raise_no_amount_warning(): void
    {
        $response = $this->analyze(200000)->assertOk();
        $this->assertNull($response->json('scenarios.0.mapped.valorEmprestimo.notes'));
    }

    public function test_four_digit_amounts_are_not_grouped_in_the_warning(): void
    {
        $this->content['montante_credito'] = ['value' => 1500, 'confidence' => 1];
        $response = $this->analyze(1200)->assertOk();
        $this->assertSame([self::note(1500, 1200)], $response->json('scenarios.0.mapped.valorEmprestimo.notes'));
    }

    public function test_an_amount_far_from_the_request_comes_back_as_a_note(): void
    {
        $response = $this->analyze(90000)->assertOk()->assertJsonPath('success', true);

        $cell = $response->json('scenarios.0.mapped.valorEmprestimo');
        $this->assertSame([self::note(200000, 90000)], $cell['notes']);
        $this->assertArrayNotHasKey('review', $cell);
        $this->assertEquals(1.0, $cell['confidence']);
        // A prestação é coerente: nada a apontar.
        $this->assertArrayNotHasKey('review', $response->json('scenarios.0.mapped.prestacao'));
    }

    public function test_the_requested_capital_is_used_when_there_is_no_loan_capital(): void
    {
        $response = $this->analyze(null, 400000)->assertOk();

        $this->assertSame(
            [self::note(200000, 400000)],
            $response->json('scenarios.0.mapped.valorEmprestimo.notes')
        );
    }

    public function test_a_zero_loan_capital_does_not_hide_the_requested_capital(): void
    {
        $response = $this->analyze(0.0, 400000)->assertOk();

        $this->assertSame(
            [self::note(200000, 400000)],
            $response->json('scenarios.0.mapped.valorEmprestimo.notes')
        );
    }

    public function test_the_process_financing_type_reaches_the_range_checks(): void
    {
        // 200 000 € a 30 anos é crédito habitação; num processo de Crédito
        // Pessoal não há intervalos, num de habitação o prazo de 30 meses salta.
        $this->content['prazo_meses'] = ['value' => 30, 'confidence' => 1];
        $this->content['prestacao'] = ['value' => round(\App\Services\Fine\FineValueChecks::annuity(200000, 2.85, 30), 2), 'confidence' => 1];

        $mortgage = $this->analyze(210000, null, 'Nova Aquisição')->assertOk();
        $this->assertNotEmpty($mortgage->json('scenarios.0.mapped.duracao.review'));

        $personal = $this->analyze(210000, null, 'Crédito Pessoal')->assertOk();
        $this->assertNull($personal->json('scenarios.0.mapped.duracao.review'));
    }

    public function test_an_amount_close_to_the_request_raises_nothing(): void
    {
        $response = $this->analyze(210000)->assertOk();

        foreach ($response->json('scenarios.0.mapped') as $column => $cell) {
            $this->assertArrayNotHasKey('review', $cell, $column);
        }
        $this->assertEquals(1.0, $response->json('scenarios.0.mapped.valorEmprestimo.confidence'));
    }
}
