<?php

namespace Tests\Feature\Mida;

use App\Models\Lead;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1863 — a Mida conta e mostra as leads como o Relatório e o quadro de
 * Leads: o relatório só com as leads da pessoa e da estrutura, o Centro de
 * Leads à parte, os campos do cartão e o filtro de origem.
 */
class MidaLeadsParityTest extends TestCase
{
    use RefreshDatabase;

    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite(); // the screen props are what we compare, not the bundle
        foreach ([...\Tests\Fixtures\MidaEvalGrader::ALL_ROLES, 'CreditTeamManager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->consultant = User::factory()->create();
        $this->consultant->assignRole('Consultant');
    }

    private function lead(array $attributes): Lead
    {
        static $n = 0;
        $n++;

        return Lead::create($attributes + ['name' => "Lead Sintética {$n}", 'email' => "lead{$n}@example.test",
            'phone' => '9120000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), 'interest' => 'seguro', 'status' => 'novo', 'source' => 'pessoal']);
    }

    private function callTool(string $tool, array $args = []): array
    {
        $r = app(MidaToolRegistry::class)->execute($tool, $args, $this->consultant);
        $this->assertTrue($r['ok'], (string) $r['content']);

        return json_decode($r['content'], true);
    }

    private function fixtures(): void
    {
        $me = ['owner_id' => $this->consultant->id, 'assigned_consultant_id' => $this->consultant->id];
        $this->lead($me);                                                       // nova
        $this->lead($me + ['attempt_count' => 1, 'first_attempt_at' => now()]); // novo com tentativa = em tratamento
        $this->lead($me + ['status' => 'contactado', 'source' => 'centro_lf', 'priority_flag' => true, 'rating' => 4]);
        $this->lead($me + ['status' => 'ganho']);
        $this->lead($me + ['status' => 'perdido', 'source' => 'site_simulador']); // legado -> centro_lf
        $this->lead(['pool_state' => Lead::POOL_AVAILABLE_STATES[0], 'source' => 'centro_lf']); // Centro de Leads
        $this->lead([]);                                                         // de ninguém
    }

    public function test_lead_counts_match_the_leads_report_and_keep_the_pool_apart(): void
    {
        $this->fixtures();
        $page = $this->actingAs($this->consultant)->get(route('leads.report'))->assertOk()->viewData('page')['props']['summary'];
        $mida = $this->callTool('get_leads_pipeline_counts');

        $this->assertSame(5, $page['total'], 'âncora: o relatório conta só as 5 da pessoa');
        foreach (['total' => 'total', 'novas' => 'novas', 'em_tratamento' => 'tratamento', 'ganhas' => 'ganho', 'perdidas' => 'perdido'] as $m => $p) {
            $this->assertSame($page[$p], $mida['report'][$m], "report.{$m} = Relatório.{$p}");
        }
        $this->assertEquals($page['conversion_rate'], $mida['report']['taxa_conversao_pct']);
        $this->assertSame(5, $mida['by_whose']['sua']);
        $this->assertSame(1, $mida['by_whose']['centro_de_leads']);
        $this->assertSame(7, $mida['total'], 'o total continua a ser tudo o que é visível');
    }

    public function test_lead_rows_carry_the_board_fields_and_filter_by_origin(): void
    {
        $this->fixtures();
        $rows = collect($this->callTool('list_leads', ['limit' => 40])['leads']);
        $hot = $rows->firstWhere('status', 'contactado');
        $this->assertTrue($hot['priority']);
        $this->assertSame(4, $hot['rating']);
        $this->assertSame(1, $rows->where('attempts', 1)->count());

        $centro = collect($this->callTool('list_leads', ['source' => 'centro_lf', 'limit' => 40])['leads']);
        $this->assertCount(3, $centro, 'centro_lf + o legado site_simulador + a do Centro de Leads');
        $this->assertSame(['centro_lf'], $centro->pluck('source')->unique()->values()->all());
        $this->assertCount(4, $this->callTool('list_leads', ['source' => 'pessoal', 'limit' => 40])['leads']);
    }

    /** LF-101075: «quantas leads do centro tenho ativas e qual é o meu máximo?» = o `pool` do ecrã de Leads. */
    public function test_pool_numbers_match_the_leads_screen_not_the_new_leads(): void
    {
        $this->fixtures(); // 2 leads «novo» da pessoa, nenhuma do Centro atribuída
        $mine = ['assigned_consultant_id' => $this->consultant->id, 'pool_state' => 'distributed', 'source' => 'centro_lf'];
        $this->lead($mine);
        $this->lead($mine + ['status' => 'contactado']);
        $this->lead($mine + ['status' => 'ganho']); // fechada: não conta

        $page = $this->actingAs($this->consultant)->get(route('leads.index'))->assertOk()->viewData('page')['props']['pool'];
        $this->assertSame(2, $page['active_count'], 'âncora: o ecrã mostra 2 ativas');

        foreach (['get_leads_pipeline_counts', 'list_leads'] as $tool) {
            $pool = $this->callTool($tool)['pool'];
            $this->assertSame($page['active_count'], $pool['active_count'], "{$tool}.pool.active_count = ecrã");
            $this->assertSame($page['max_active'], $pool['max_active'], "{$tool}.pool.max_active = ecrã");
            $this->assertSame($page['at_max'], $pool['at_max'], "{$tool}.pool.at_max = ecrã");
        }
    }
}
