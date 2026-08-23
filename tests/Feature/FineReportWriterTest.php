<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Models\ProposalClientReport;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Fine\FineReportWriter;
use App\Services\Mida\Contracts\MidaProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100091 — Mida writes the FINE report from the GC-APPROVED simulation map.
 *
 * Guarantees under test:
 *  - the writer's inputs come from the funding_simulation_maps rows (the map),
 *    NOT from any FINE PDF;
 *  - the recommendation is deterministic (lowest total monthly cost) and
 *    labelled rule-based;
 *  - the generate endpoint writes ONLY the new ai_draft column and never
 *    touches the GC's `body`;
 *  - nothing is sent — the "Enviar" gate is untouched.
 *
 * The AI call is faked so we assert our contract with the model.
 */
class FineReportWriterTest extends TestCase
{
    use RefreshDatabase;

    /** Fake provider that records the messages it was asked to send. */
    private function fakeProvider(string $reply, ?\stdClass $captured = null): MidaProvider
    {
        $captured = $captured ?? new \stdClass();
        $captured->system = null;
        $captured->user = null;

        return new class($captured, $reply) implements MidaProvider {
            public function __construct(private \stdClass $captured, private string $reply)
            {
            }

            public function chat(array $messages, array $tools = []): array
            {
                foreach ($messages as $m) {
                    if (($m['role'] ?? null) === 'system') {
                        $this->captured->system = $m['content'];
                    }
                    if (($m['role'] ?? null) === 'user') {
                        $this->captured->user = $m['content'];
                    }
                }

                return [
                    'content' => $this->reply,
                    'tool_calls' => [],
                    'finish_reason' => 'stop',
                    'prompt_tokens' => 0,
                    'completion_tokens' => 0,
                    'total_tokens' => 0,
                ];
            }

            public function name(): string
            {
                return 'fake';
            }
        };
    }

    private function makeProposal(): Proposal
    {
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'stage'              => 'Documentos Aprovados',
            'priority'           => 'media',
        ]);
    }

    /** Two banks in the approved map — CGD cheaper, BPI dearer. */
    private function seedMap(Proposal $proposal): void
    {
        FundingSimulationMap::create([
            'proposal_id'   => $proposal->id,
            'scenario_index' => 0,
            'bank_name'     => 'CGD',
            'mensalidade'   => '150.000,00',   // "Valor do crédito"
            'prestacao'     => '620,00',
            'duracao'       => '360',
            'seguro_vida'   => '25,00',
            'multirriscos'  => '15,00',
            'outras_obrigacoes' => '10,00',
            'despesas_totais'   => '670,00',
            'spread'        => '0,90',
            'euribor'       => '3,20',
        ]);

        FundingSimulationMap::create([
            'proposal_id'   => $proposal->id,
            'scenario_index' => 0,
            'bank_name'     => 'BPI',
            'mensalidade'   => '150.000,00',
            'prestacao'     => '700,00',
            'duracao'       => '360',
            'seguro_vida'   => '30,00',
            'multirriscos'  => '18,00',
            'outras_obrigacoes' => '12,00',
            'despesas_totais'   => '760,00',
            'spread'        => '1,20',
            'euribor'       => '3,20',
        ]);
    }

    public function test_writer_reads_the_map_and_recommends_the_cheapest_bank(): void
    {
        $proposal = $this->makeProposal();
        $this->seedMap($proposal);

        $captured = new \stdClass();
        $writer = new FineReportWriter($this->fakeProvider('RELATÓRIO GERADO', $captured));

        $result = $writer->writeFor($proposal);

        // The draft is exactly what the (faked) model returned.
        $this->assertSame('RELATÓRIO GERADO', $result['draft']);

        // Inputs came from the approved MAP: the map's bank names and values are
        // in the user turn (there is no FINE PDF anywhere in this flow).
        $this->assertStringContainsString('CGD', $captured->user);
        $this->assertStringContainsString('BPI', $captured->user);
        $this->assertStringContainsString('MAPA DE SIMULAÇÕES APROVADO', $captured->user);
        $this->assertStringContainsString('620,00', $captured->user); // CGD prestação from the map

        // Deterministic rule-based recommendation: cheapest total monthly cost = CGD.
        $this->assertSame('CGD', $result['recommendation']['bank_name']);
        $this->assertStringContainsString(FineReportWriter::RULE_LABEL, $captured->user);

        // The hard rules travelled in the system turn.
        $this->assertSame($writer->systemPrompt(), $captured->system);
    }

    public function test_writer_never_uses_the_fines_own_life_insurance(): void
    {
        $proposal = $this->makeProposal();
        $this->seedMap($proposal);

        $captured = new \stdClass();
        $writer = new FineReportWriter($this->fakeProvider('ok', $captured));
        $writer->writeFor($proposal);

        // The only seguro de vida in play is the map's (our Real Vida value),
        // flagged as ours in the payload.
        $this->assertStringContainsString('Seguro de vida (o NOSSO', $captured->user);
    }

    public function test_writer_throws_when_map_is_empty(): void
    {
        $proposal = $this->makeProposal();

        $writer = new FineReportWriter($this->fakeProvider('unused'));

        $this->expectException(\RuntimeException::class);
        $writer->writeFor($proposal);
    }

    public function test_endpoint_writes_ai_draft_and_never_touches_body(): void
    {
        config(['services.fine.enabled' => true]);

        Role::findOrCreate('CreditTeamManager', 'web');
        $gc = User::factory()->create();
        $gc->assignRole('CreditTeamManager');

        $proposal = $this->makeProposal();
        $this->seedMap($proposal);

        // A human report already exists — its body must survive untouched.
        ProposalClientReport::create([
            'proposal_id' => $proposal->id,
            'body'        => 'Texto escrito à mão pela GC.',
            'status'      => 'draft',
        ]);

        $this->app->instance(MidaProvider::class, $this->fakeProvider('Rascunho da Mida.'));

        $response = $this->actingAs($gc)
            ->postJson(route('process.client-report.ai-draft', ['id' => $proposal->id]));

        $response->assertOk();
        $response->assertJson(['success' => true, 'ai_draft' => 'Rascunho da Mida.']);

        $report = ProposalClientReport::where('proposal_id', $proposal->id)->first();
        $this->assertSame('Rascunho da Mida.', $report->ai_draft);         // written
        $this->assertSame('Texto escrito à mão pela GC.', $report->body);   // NEVER overwritten
        $this->assertNotNull($report->ai_draft_generated_at);
        $this->assertSame('draft', $report->status);                        // not "sent"
    }

    public function test_endpoint_is_404_when_feature_flag_off(): void
    {
        config(['services.fine.enabled' => false]);

        Role::findOrCreate('CreditTeamManager', 'web');
        $gc = User::factory()->create();
        $gc->assignRole('CreditTeamManager');

        $proposal = $this->makeProposal();

        $this->app->instance(MidaProvider::class, $this->fakeProvider('unused'));

        $this->actingAs($gc)
            ->postJson(route('process.client-report.ai-draft', ['id' => $proposal->id]))
            ->assertNotFound();
    }
}
