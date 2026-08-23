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
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100091 — Mida writes the FINE report from the GC-APPROVED simulation map.
 *
 * Behavioural guarantees (the AI call is faked, so we assert our own logic):
 *  - the recommendation is the cheapest bank by RECURRING monthly cost, and a
 *    one-off escritura cost never flips it (blocker 1);
 *  - the map's despesas_totais is authoritative over the naive part-sum
 *    (blocker 2);
 *  - the recommendation never crosses scenario boundaries (blocker 5);
 *  - the recommendation is bound in PHP; a model that names a different bank is
 *    rejected (blocker 6);
 *  - the generate endpoint writes ONLY ai_draft, never body, sends no mail, and
 *    records audit fields;
 *  - authorization is enforced and the feature flag gates the endpoint.
 */
class FineReportWriterTest extends TestCase
{
    use RefreshDatabase;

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
                return 'fake-model';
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

    private function bank(Proposal $p, array $attrs): FundingSimulationMap
    {
        return FundingSimulationMap::create(array_merge([
            'proposal_id'    => $p->id,
            'scenario_index' => 0,
        ], $attrs));
    }

    private function userWithRole(string $role): User
    {
        Role::findOrCreate($role, 'web');
        $u = User::factory()->create();
        $u->assignRole($role);
        return $u;
    }

    public function test_writer_recommends_cheapest_by_recurring_monthly_cost(): void
    {
        $p = $this->makeProposal();
        // despesas_totais is the recurring monthly total; CGD cheaper.
        $this->bank($p, ['bank_name' => 'CGD', 'loan_amount' => '150.000,00', 'prestacao' => '620,00', 'seguro_vida' => '25,00', 'multirriscos' => '15,00', 'despesas_totais' => '660,00', 'spread' => '0,90', 'euribor' => '3,20']);
        $this->bank($p, ['bank_name' => 'BPI', 'loan_amount' => '150.000,00', 'prestacao' => '700,00', 'seguro_vida' => '30,00', 'multirriscos' => '18,00', 'despesas_totais' => '748,00', 'spread' => '1,20', 'euribor' => '3,20']);

        $captured = new \stdClass();
        $writer = new FineReportWriter($this->fakeProvider('Resumo por banco.', $captured));
        $result = $writer->writeFor($p, 0);

        $this->assertSame('CGD', $result['recommendation']['bank_name']);
        // Map values reached the model; rate labelled TAN (not "Euribor + spread").
        $this->assertStringContainsString('CGD', $captured->user);
        $this->assertStringContainsString('TAN (taxa anual nominal do mapa)', $captured->user);
        $this->assertStringContainsString('Valor do empréstimo (deste banco)', $captured->user);
        $this->assertSame($writer->systemPrompt(), $captured->system);
        // Recommendation bound in PHP onto the stored draft.
        $this->assertStringContainsString(FineReportWriter::RULE_LABEL, $result['draft']);
        $this->assertStringContainsString('CGD', $result['draft']);
    }

    public function test_despesas_totais_is_authoritative_over_the_naive_sum(): void
    {
        $p = $this->makeProposal();
        // If the naive part-sum were used, BPI (parts 500) would beat CGD (parts
        // 900). despesas_totais says the opposite — CGD 600 < BPI 650 — and MUST win.
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '860,00', 'seguro_vida' => '20,00', 'multirriscos' => '20,00', 'despesas_totais' => '600,00']);
        $this->bank($p, ['bank_name' => 'BPI', 'prestacao' => '470,00', 'seguro_vida' => '15,00', 'multirriscos' => '15,00', 'despesas_totais' => '650,00']);

        $writer = new FineReportWriter($this->fakeProvider('x'));
        $result = $writer->writeFor($p, 0);

        $this->assertSame('CGD', $result['recommendation']['bank_name']);
        $this->assertEqualsWithDelta(600.0, $result['recommendation']['monthly_total'], 0.001);
    }

    public function test_one_off_escritura_cost_never_flips_the_recommendation(): void
    {
        $p = $this->makeProposal();
        // No despesas_totais → fallback recurring sum. CGD monthly 680 (+ huge
        // one-off 5000 in outras_obrigacoes) vs BPI monthly 738. The one-off must
        // NOT be added — CGD stays the pick.
        $this->bank($p, ['bank_name' => 'CGD', 'prestacao' => '640,00', 'seguro_vida' => '25,00', 'multirriscos' => '15,00', 'outras_obrigacoes' => '5.000,00', 'custos_operacao' => '900,00']);
        $this->bank($p, ['bank_name' => 'BPI', 'prestacao' => '698,00', 'seguro_vida' => '25,00', 'multirriscos' => '15,00', 'outras_obrigacoes' => '0,00']);

        $writer = new FineReportWriter($this->fakeProvider('x'));
        $result = $writer->writeFor($p, 0);

        $this->assertSame('CGD', $result['recommendation']['bank_name']);
        $this->assertEqualsWithDelta(680.0, $result['recommendation']['monthly_total'], 0.001);
    }

    public function test_recommendation_never_crosses_scenario_boundaries(): void
    {
        $p = $this->makeProposal();
        // Scenario 0: CGD 700. Scenario 1: BPI 500 (globally cheaper). The report
        // for scenario 0 must recommend CGD, never the cheaper bank in scenario 1.
        $this->bank($p, ['scenario_index' => 0, 'scenario_name' => 'Taxa fixa', 'bank_name' => 'CGD', 'despesas_totais' => '700,00']);
        $this->bank($p, ['scenario_index' => 1, 'scenario_name' => 'Taxa variável', 'bank_name' => 'BPI', 'despesas_totais' => '500,00']);

        $writer = new FineReportWriter($this->fakeProvider('x'));

        $s0 = $writer->writeFor($p, 0);
        $this->assertSame('CGD', $s0['recommendation']['bank_name']);
        $this->assertSame(0, $s0['scenario_index']);

        $s1 = $writer->writeFor($p, 1);
        $this->assertSame('BPI', $s1['recommendation']['bank_name']);
        $this->assertSame(1, $s1['scenario_index']);
    }

    public function test_model_recommending_a_different_bank_is_rejected(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'despesas_totais' => '600,00']);
        $this->bank($p, ['bank_name' => 'BPI', 'despesas_totais' => '750,00']);

        // Computed pick is CGD; the model disobeys and recommends BPI.
        $writer = new FineReportWriter($this->fakeProvider('Recomendamos o BPI como melhor opção.'));

        $this->expectException(\RuntimeException::class);
        $writer->writeFor($p, 0);
    }

    public function test_recommendation_is_bound_in_php_even_if_model_omits_it(): void
    {
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'despesas_totais' => '600,00']);
        $this->bank($p, ['bank_name' => 'BPI', 'despesas_totais' => '750,00']);

        // The model writes no recommendation at all.
        $writer = new FineReportWriter($this->fakeProvider('Resumo neutro sem escolha.'));
        $result = $writer->writeFor($p, 0);

        $this->assertStringContainsString(FineReportWriter::RULE_LABEL, $result['draft']);
        $this->assertStringContainsString('CGD', $result['draft']);
        $this->assertStringContainsString('600,00', $result['draft']);
    }

    public function test_row_340_never_claims_the_fines_life_insurance_is_ours_without_provenance(): void
    {
        // On main the provenance column is absent, so the seguro line must be
        // labelled unconfirmed — never "nosso — Real Vida".
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'seguro_vida' => '25,00', 'despesas_totais' => '600,00']);

        $captured = new \stdClass();
        $writer = new FineReportWriter($this->fakeProvider('x', $captured));
        $writer->writeFor($p, 0);

        $this->assertStringContainsString('proveniência não confirmada', $captured->user);
        $this->assertStringNotContainsString('nosso — Real Vida', $captured->user);
    }

    public function test_writer_throws_when_map_is_empty(): void
    {
        $p = $this->makeProposal();
        $writer = new FineReportWriter($this->fakeProvider('unused'));

        $this->expectException(\RuntimeException::class);
        $writer->writeFor($p, null);
    }

    public function test_endpoint_writes_ai_draft_never_touches_body_and_records_audit(): void
    {
        config(['services.fine.enabled' => true]);
        Mail::fake();

        $gc = $this->userWithRole('CreditTeamManager');
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'despesas_totais' => '600,00']);

        ProposalClientReport::create([
            'proposal_id' => $p->id,
            'body'        => 'Texto escrito à mão pela GC.',
            'status'      => 'draft',
        ]);

        $this->app->instance(MidaProvider::class, $this->fakeProvider('Rascunho da Mida.'));

        $res = $this->actingAs($gc)->postJson(route('process.client-report.ai-draft', ['id' => $p->id]), ['scenario_index' => 0]);

        $res->assertOk()->assertJson(['success' => true]);

        $report = ProposalClientReport::where('proposal_id', $p->id)->first();
        $this->assertStringContainsString('Rascunho da Mida.', $report->ai_draft); // written
        $this->assertSame('Texto escrito à mão pela GC.', $report->body);          // NEVER overwritten
        $this->assertSame('draft', $report->status);                               // not "sent"
        $this->assertSame($gc->id, $report->updated_by);                           // audit
        $this->assertSame('fake-model', $report->ai_draft_model);                  // audit
        $this->assertSame('CGD', $report->ai_draft_recommendation['bank_name']);   // audit
        $this->assertNotNull($report->ai_draft_generated_at);

        // Draft generation sends nothing — the "Enviar" gate is untouched.
        Mail::assertNothingSent();
    }

    public function test_endpoint_creates_a_report_row_when_none_exists(): void
    {
        config(['services.fine.enabled' => true]);

        $gc = $this->userWithRole('CEO');
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'despesas_totais' => '600,00']);

        $this->assertDatabaseMissing('proposal_client_reports', ['proposal_id' => $p->id]);

        $this->app->instance(MidaProvider::class, $this->fakeProvider('Rascunho novo.'));

        $this->actingAs($gc)
            ->postJson(route('process.client-report.ai-draft', ['id' => $p->id]), ['scenario_index' => 0])
            ->assertOk();

        $report = ProposalClientReport::where('proposal_id', $p->id)->first();
        $this->assertNotNull($report);
        $this->assertStringContainsString('Rascunho novo.', $report->ai_draft);
        $this->assertTrue(in_array($report->body, [null, ''], true)); // no body invented
        $this->assertSame('draft', $report->status);
    }

    public function test_endpoint_authorization_matrix(): void
    {
        config(['services.fine.enabled' => true]);
        $p = $this->makeProposal();
        $this->bank($p, ['bank_name' => 'CGD', 'despesas_totais' => '600,00']);
        $this->app->instance(MidaProvider::class, $this->fakeProvider('ok'));

        // A Consultant passes checkAccess but is not a bank manager → 403.
        $consultant = $this->userWithRole('Consultant');
        $this->actingAs($consultant)
            ->postJson(route('process.client-report.ai-draft', ['id' => $p->id]), ['scenario_index' => 0])
            ->assertForbidden();

        // CEO is allowed.
        $ceo = $this->userWithRole('CEO');
        $this->actingAs($ceo)
            ->postJson(route('process.client-report.ai-draft', ['id' => $p->id]), ['scenario_index' => 0])
            ->assertOk();
    }

    public function test_endpoint_is_404_when_feature_flag_off(): void
    {
        config(['services.fine.enabled' => false]);

        $gc = $this->userWithRole('CreditTeamManager');
        $p = $this->makeProposal();
        $this->app->instance(MidaProvider::class, $this->fakeProvider('unused'));

        $this->actingAs($gc)
            ->postJson(route('process.client-report.ai-draft', ['id' => $p->id]), ['scenario_index' => 0])
            ->assertNotFound();
    }
}
